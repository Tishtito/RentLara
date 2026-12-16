<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the rent on the move-in bill is charged (App\Enums\MoveInBilling), kept so re-billing a move-in bill
 * uses the same choice. Null = tenants already living there (no move-in bill) and older leases (prorated).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            $table->string('move_in_billing', 20)->nullable()->after('start_date');
        });
    }

    public function down(): void
    {
        Schema::table('leases', fn (Blueprint $table) => $table->dropColumn('move_in_billing'));
    }
};
