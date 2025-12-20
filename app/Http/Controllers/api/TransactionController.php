<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTransactionRequest;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Models\Budget;
use App\Models\MonthlySummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Requests\UpdateTransactionRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
class TransactionController extends Controller
{
    /**
     * List all transactions (no auth required).
     */
    public function index(): JsonResponse
    {
        $transactions = Transaction::with(['category', 'wallet'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'transactions' => $transactions,
        ], 200);
    }

    /**
     * Store a new transaction (income or expense).
     *
     * Behavior:
     * - Validates input (amount > 0, type is income|expense, category exists).
     * - Persists transaction.
     * - If expense: increment related budget's used_amount (if a Budget record exists).
     * - If wallet_id present: update wallet balance (+= income, -= expense).
     * - Update monthly summary (total_income / total_expense).
     *
     * Returns created transaction, updated wallet balance (if any), and updated monthly summary.
     */
    public function store(StoreTransactionRequest $request): JsonResponse
    {
        $data = $request->validated();
        // Normalize date
        $date = Carbon::parse($data['date']);
        $monthKey = $date->format('Y-m'); // e.g. '2025-12'

        DB::beginTransaction();
        try {
            // Create transaction
            $transaction = Transaction::create([
                'amount' => $data['amount'],
                'type' => $data['type'],
                'category_id' => $data['category_id'],
                'wallet_id' => $data['wallet_id'] ?? null,
                'note' => $data['note'] ?? null,
                'date' => $date->toDateString(),
            ]);

            $updatedWallet = null;

            // If wallet exists, update balance (lock row to prevent race conditions)
            if (!empty($data['wallet_id'])) {
                // Use SELECT ... FOR UPDATE via query builder
                /** @var Wallet $wallet */
                $wallet = Wallet::where('id', $data['wallet_id'])->lockForUpdate()->first();

                if ($wallet) {
                    if ($data['type'] === 'income') {
                        $wallet->balance = $wallet->balance + $data['amount'];
                    } else { // expense
                        $wallet->balance = $wallet->balance - $data['amount'];
                    }
                    $wallet->save();

                    $updatedWallet = [
                        'id' => $wallet->id,
                        'balance' => (float) $wallet->balance,
                    ];
                }
            }

            // If expense: increase monthly used budget for the transaction's category (if budget exists)
            if ($data['type'] === 'expense') {
                // Try to find a budget for the same category and month.
                // Assume Budget has fields: id, category_id, month (YYYY-MM), amount, used_amount
                $budget = Budget::where('category_id', $data['category_id'])
                    ->where('month', $monthKey)
                    ->lockForUpdate()
                    ->first();

                if ($budget) {
                    $budget->used_amount = $budget->used_amount + $data['amount'];
                    $budget->save();
                }
            }

            // Update monthly summary (aggregate totals for the monthKey)
            // MonthlySummary fields: month (YYYY-MM), total_income, total_expense
            $monthlySummary = MonthlySummary::where('month', $monthKey)->lockForUpdate()->first();
            if (! $monthlySummary) {
                $monthlySummary = MonthlySummary::create([
                    'month' => $monthKey,
                    'total_income' => 0,
                    'total_expense' => 0,
                ]);
            }

            if ($data['type'] === 'income') {
                $monthlySummary->total_income = $monthlySummary->total_income + $data['amount'];
            } else {
                $monthlySummary->total_expense = $monthlySummary->total_expense + $data['amount'];
            }
            $monthlySummary->save();

            DB::commit();

            return response()->json([
                'status' => 'success',
                'transaction' => $transaction,
                'wallet' => $updatedWallet,
                'monthly_summary' => $monthlySummary,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            // Log error in real app
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create transaction.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    public function update(UpdateTransactionRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();

        DB::beginTransaction();
        try {
            // Lock the transaction row to avoid concurrent edits
            /** @var Transaction $transaction */
            $transaction = Transaction::where('id', $id)->lockForUpdate()->firstOrFail();

            // Old values
            $oldAmount = (float) $transaction->amount;
            $oldType = $transaction->type;
            $oldWalletId = $transaction->wallet_id;
            $oldCategoryId = $transaction->category_id;
            $oldDate = Carbon::parse($transaction->date);
            $oldMonthKey = $oldDate->format('Y-m');

            // Build new values by merging existing and provided
            $newAmount = array_key_exists('amount', $data) ? (float) $data['amount'] : $oldAmount;
            $newType = $data['type'] ?? $oldType;
            $newWalletId = array_key_exists('wallet_id', $data) ? ($data['wallet_id'] ?? null) : $oldWalletId;
            $newCategoryId = $data['category_id'] ?? $oldCategoryId;
            $newDate = array_key_exists('date', $data) ? Carbon::parse($data['date']) : $oldDate;
            $newMonthKey = $newDate->format('Y-m');
            $newNote = array_key_exists('note', $data) ? $data['note'] : $transaction->note;

            $affectedWallets = [];
            $affectedMonthlySummaries = [];

            // 1) Reverse old wallet effect (if any)
            if (!empty($oldWalletId)) {
                $oldWallet = Wallet::where('id', $oldWalletId)->lockForUpdate()->first();
                if ($oldWallet) {
                    if ($oldType === 'income') {
                        // Subtract the old income
                        $oldWallet->balance = $oldWallet->balance - $oldAmount;
                    } else { // expense
                        // Refund the old expense
                        $oldWallet->balance = $oldWallet->balance + $oldAmount;
                    }
                    $oldWallet->save();
                    $affectedWallets[$oldWallet->id] = ['id' => $oldWallet->id, 'balance' => (float) $oldWallet->balance];
                }
            }

            // 2) Reverse old budget/summary effects
            if ($oldType === 'expense') {
                // Budget for old category & month
                $oldBudget = Budget::where('category_id', $oldCategoryId)
                    ->where('month', $oldMonthKey)
                    ->lockForUpdate()
                    ->first();
                if ($oldBudget) {
                    $oldBudget->used_amount = max(0, $oldBudget->used_amount - $oldAmount);
                    $oldBudget->save();
                }
            }

            // Monthly summary reverse (old month)
            $oldMonthlySummary = MonthlySummary::where('month', $oldMonthKey)->lockForUpdate()->first();
            if ($oldMonthlySummary) {
                if ($oldType === 'income') {
                    $oldMonthlySummary->total_income = max(0, $oldMonthlySummary->total_income - $oldAmount);
                } else {
                    $oldMonthlySummary->total_expense = max(0, $oldMonthlySummary->total_expense - $oldAmount);
                }
                $oldMonthlySummary->save();
                $affectedMonthlySummaries[$oldMonthlySummary->month] = $oldMonthlySummary->fresh();
            }

            // 3) Apply new wallet effect (if any)
            if (!empty($newWalletId)) {
                // If wallet changed and it's the same id as old, it was already locked above; but we locked oldWallet only when oldWalletId existed.
                // For simplicity, lock the new wallet row now (it's safe even if it's the same).
                $newWallet = Wallet::where('id', $newWalletId)->lockForUpdate()->first();
                if ($newWallet) {
                    if ($newType === 'income') {
                        $newWallet->balance = $newWallet->balance + $newAmount;
                    } else { // expense
                        $newWallet->balance = $newWallet->balance - $newAmount;
                    }
                    $newWallet->save();
                    $affectedWallets[$newWallet->id] = ['id' => $newWallet->id, 'balance' => (float) $newWallet->balance];
                }
            }

            // 4) Apply new budget/summary effects (new month / new category)
            if ($newType === 'expense') {
                $newBudget = Budget::where('category_id', $newCategoryId)
                    ->where('month', $newMonthKey)
                    ->lockForUpdate()
                    ->first();

                if (! $newBudget) {
                    // Only create budget record if you want automatic budget creation.
                    // If you prefer not to create budgets automatically, skip creation and only update if exists.
                    $newBudget = Budget::create([
                        'category_id' => $newCategoryId,
                        'month' => $newMonthKey,
                        'amount' => 0,
                        'used_amount' => 0,
                    ]);
                }

                if ($newBudget) {
                    $newBudget->used_amount = $newBudget->used_amount + $newAmount;
                    $newBudget->save();
                }
            }

            // Monthly summary apply (new month)
            $newMonthlySummary = MonthlySummary::where('month', $newMonthKey)->lockForUpdate()->first();
            if (! $newMonthlySummary) {
                $newMonthlySummary = MonthlySummary::create([
                    'month' => $newMonthKey,
                    'total_income' => 0,
                    'total_expense' => 0,
                ]);
            }

            if ($newType === 'income') {
                $newMonthlySummary->total_income = $newMonthlySummary->total_income + $newAmount;
            } else {
                $newMonthlySummary->total_expense = $newMonthlySummary->total_expense + $newAmount;
            }
            $newMonthlySummary->save();
            $affectedMonthlySummaries[$newMonthlySummary->month] = $newMonthlySummary->fresh();

            // 5) Persist transaction changes
            $transaction->amount = $newAmount;
            $transaction->type = $newType;
            $transaction->category_id = $newCategoryId;
            $transaction->wallet_id = $newWalletId;
            $transaction->date = $newDate->toDateString();
            $transaction->note = $newNote;
            $transaction->save();

            DB::commit();

            // Build response: include updated transaction, affected wallets and monthly summaries
            return response()->json([
                'status' => 'success',
                'transaction' => $transaction->fresh(),
                'wallets' => array_values($affectedWallets),
                'monthly_summaries' => array_values($affectedMonthlySummaries),
            ], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Transaction not found.',
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            // In production, log the error instead of returning it
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update transaction.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    public function destroy(int $id): JsonResponse
    {
        DB::beginTransaction();
        try {
            /** @var Transaction $transaction */
            $transaction = Transaction::where('id', $id)->lockForUpdate()->firstOrFail();

            $amount = (float) $transaction->amount;
            $type = $transaction->type;
            $walletId = $transaction->wallet_id;
            $categoryId = $transaction->category_id;
            $date = Carbon::parse($transaction->date);
            $monthKey = $date->format('Y-m');

            $updatedWallet = null;
            $updatedBudget = null;
            $updatedMonthlySummary = null;

            // Reverse wallet effect
            if (!empty($walletId)) {
                $wallet = Wallet::where('id', $walletId)->lockForUpdate()->first();
                if ($wallet) {
                    if ($type === 'income') {
                        // Removing an income => subtract it from wallet
                        $wallet->balance = $wallet->balance - $amount;
                    } else { // expense
                        // Removing an expense => refund it to wallet
                        $wallet->balance = $wallet->balance + $amount;
                    }
                    $wallet->save();
                    $updatedWallet = ['id' => $wallet->id, 'balance' => (float) $wallet->balance];
                }
            }

            // Reverse budget usage if expense
            if ($type === 'expense') {
                $budget = Budget::where('category_id', $categoryId)
                    ->where('month', $monthKey)
                    ->lockForUpdate()
                    ->first();
                if ($budget) {
                    $budget->used_amount = max(0, $budget->used_amount - $amount);
                    $budget->save();
                    $updatedBudget = $budget->fresh();
                }
            }

            // Update monthly summary
            $monthlySummary = MonthlySummary::where('month', $monthKey)->lockForUpdate()->first();
            if ($monthlySummary) {
                if ($type === 'income') {
                    $monthlySummary->total_income = max(0, $monthlySummary->total_income - $amount);
                } else {
                    $monthlySummary->total_expense = max(0, $monthlySummary->total_expense - $amount);
                }
                $monthlySummary->save();
                $updatedMonthlySummary = $monthlySummary->fresh();
            }

            // Delete the transaction
            $transaction->delete();

            DB::commit();

            return response()->json([
                'status' => 'success',
                'deleted_transaction_id' => $id,
                'wallet' => $updatedWallet,
                'budget' => $updatedBudget,
                'monthly_summary' => $updatedMonthlySummary,
            ], 200);
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Transaction not found.',
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            // Log exception as needed in production
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete transaction.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
