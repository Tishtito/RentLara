<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A note the tenant sees on their bill for arrears added by hand (the reason stays private), and the bill that first
 * carried it. Each bill snapshots its notes in invoices.arrears_notes, so old bills never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('balance_adjustments', function (Blueprint $table) {
            $table->string('bill_note', 200)->nullable()->after('reason');
            // Set when a bill shows the note; cleared when that bill is voided so its replacement shows it again.
            $table->foreignId('billed_invoice_id')->nullable()->after('bill_note')->constrained('invoices')->nullOnDelete();
        });

        Schema::table('invoices', function (Blueprint $table) {
            // [{amount, note}]: arrears added by hand that this bill is the first to carry (tenant-facing).
            $table->json('arrears_notes')->nullable()->after('balance_brought_forward');
        });
    }

    public function down(): void
    {
        Schema::table('balance_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billed_invoice_id');
            $table->dropColumn('bill_note');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('arrears_notes');
        });
    }
};
