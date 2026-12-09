<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Part or all of what a tenant owes, written off (BalanceExcusalService). Not a payment: billed and collected don't change. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('balance_excusals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lease_id')->constrained()->cascadeOnDelete();
            // The lease's newest bill at the time: it and older bills are reduced; later ones already carry less arrears.
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->boolean('clears_balance'); // the whole balance: every bill up to invoice_id is settled
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lease_id', 'undone_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_excusals');
    }
};
