<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    /**
     * Return categories visible to the current user:
     * - Global categories (user_id IS NULL)
     * - User's own categories (user_id = auth id) if authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $query = Category::whereNull('user_id');

        // If user is authenticated, also include their own categories
        if ($request->user()) {
            $query->orWhere('user_id', $request->user()->id);
        }

        $categories = $query->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'categories' => $categories,
        ], 200);
    }

    /**
     * Create a new category (assigned to the authenticated user if logged in).
     * If not authenticated, category is created with user_id = NULL (global).
     * Returns the full category list (global + user).
     */
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        
        // If user is authenticated, assign to user; otherwise leave NULL (global)
        if ($request->user()) {
            $data['user_id'] = $request->user()->id;
        }

        $category = Category::create($data);

        // Return updated list
        return $this->index($request)->setStatusCode(201);
    }

    /**
     * Update an existing category.
     * Only categories owned by the current user can be updated.
     * Returns the full category list after update.
     */
    public function update(UpdateCategoryRequest $request, int $id): JsonResponse
    {
        // If user is not authenticated, they can only update global (user_id IS NULL) categories
        if (!$request->user()) {
            $category = Category::where('id', $id)
                ->whereNull('user_id')
                ->first();

            if (!$category) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Category not found or not editable.',
                ], 404);
            }
        } else {
            // Authenticated user can only update their own categories
            $category = Category::where('id', $id)
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$category) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Category not found or not editable by you.',
                ], 404);
            }
        }

        $category->fill($request->validated());
        $category->save();

        // Return updated list
        return $this->index($request);
    }

    /**
     * Delete a category if it has no transactions.
     * Only categories owned by the user can be deleted.
     * If not authenticated, only global categories (user_id IS NULL) can be deleted.
     * Returns the full category list after deletion.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        // If user is not authenticated, they can only delete global (user_id IS NULL) categories
        if (!$request->user()) {
            $category = Category::where('id', $id)
                ->whereNull('user_id')
                ->first();

            if (!$category) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Category not found or not deletable.',
                ], 404);
            }
        } else {
            // Authenticated user can only delete their own categories
            $category = Category::where('id', $id)
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$category) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Category not found or not deletable by you.',
                ], 404);
            }
        }

        $hasTransactions = Transaction::where('category_id', $category->id)->exists();

        if ($hasTransactions) {
            return response()->json([
                'status' => 'error',
                'message' => 'Category cannot be deleted because it has transactions. Reassign or remove transactions first.',
            ], 422);
        }

        $category->delete();

        // Return updated list
        return $this->index($request);
    }
}