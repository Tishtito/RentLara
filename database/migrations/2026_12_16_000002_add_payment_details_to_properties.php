<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How tenants of a property pay (paybill, till, phone, bank, note), shown on bills and in the portal. Null = not
 * set. Shape and wording: App\Support\PaymentInstructions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->json('payment_details')->nullable()->after('billing_day');
        });
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('payment_details'));
    }
};
