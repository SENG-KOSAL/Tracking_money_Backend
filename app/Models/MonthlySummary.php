<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonthlySummary extends Model
{
    protected $table = 'monthly_summaries';

    protected $fillable = [
        'month', // 'YYYY-MM'
        'total_income',
        'total_expense',
    ];

    protected $casts = [
        'total_income' => 'decimal:2',
        'total_expense' => 'decimal:2',
    ];

    public $timestamps = true;
}