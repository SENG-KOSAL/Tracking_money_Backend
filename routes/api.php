<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\TransactionController;
Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/transactions', [TransactionController::class, 'store']);
});