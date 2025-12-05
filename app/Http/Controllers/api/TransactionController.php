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

class TransactionController extends Controller
{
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
}