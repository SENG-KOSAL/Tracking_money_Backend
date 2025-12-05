<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 15, 2);
            $table->enum('type', ['income', 'expense'])->index();
            $table->foreignId('category_id')->constrained()->onDelete('restrict');
            $table->foreignId('wallet_id')->nullable()->constrained()->onDelete('set null');
            $table->text('note')->nullable();
            $table->date('date')->index();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('cascade');
            $table->timestamps();

            // Useful composite index for monthly queries by user
            $table->index(['user_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};