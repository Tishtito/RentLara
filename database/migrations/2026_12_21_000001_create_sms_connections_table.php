<?php

use App\Services\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * sms_connections = a landlord's own Africa's Talking account, used to send bills, receipts and invitations by SMS.
 * The API key is stored encrypted (APP_KEY). AT doesn't sign delivery reports, so the report URL carries a random token.
 * sent_messages gets the cost Africa's Talking charged per SMS (super admins' usage page).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('accounts')->cascadeOnDelete();
            $table->string('username', 100);                 // Africa's Talking app username ("sandbox" for testing)
            $table->text('api_key');                         // encrypted
            $table->string('sender_id', 20)->nullable();     // approved alphanumeric sender ID / short code; null = AT's default
            $table->string('webhook_token', 64);             // in the delivery-report URL
            $table->string('balance', 40)->nullable();       // "KES 1,234.00", from the last credential check
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::table('sent_messages', function (Blueprint $table) {
            $table->decimal('cost', 10, 4)->nullable()->after('billable'); // what the provider charged (SMS)
            $table->char('currency', 3)->nullable()->after('cost');
        });

        // New permission "sms.manage" (Owner gets every permission on sync).
        app(PermissionCatalog::class)->sync();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('sent_messages', function (Blueprint $table) {
            $table->dropColumn(['cost', 'currency']);
        });
        Schema::dropIfExists('sms_connections');
    }
};
