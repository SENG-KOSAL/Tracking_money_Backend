<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Wallet extends Model
{
    protected $table = 'wallets';

    protected $fillable = [
        'name',
        'balance',
        'currency',
        // other fields...
    ];

    protected $casts = [
        'balance' => 'decimal:2',
    ];
}