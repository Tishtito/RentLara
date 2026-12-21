<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rentflow's own default WhatsApp number and Africa's Talking account (set by super admins), used by every landlord
 * who hasn't connected their own. At most one row each; not account-scoped.
 *
 * accounts.*_enabled = the landlord's own on/off switch; accounts.*_blocked_at = turned off by a super admin (the
 * landlord can't turn it back on). sent_messages.via_default = sent through Rentflow's default (Rentflow pays).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_whatsapp_connections', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number_id', 64);
            $table->string('business_account_id', 64);
            $table->text('access_token');                    // encrypted
            $table->text('app_secret');                      // encrypted
            $table->string('webhook_verify_token', 64);
            $table->string('display_phone_number', 32)->nullable();
            $table->string('verified_name')->nullable();
            $table->string('template_name', 100)->default('rentflow_bill_issued');
            $table->string('invitation_template_name', 100)->nullable();
            $table->string('receipt_template_name', 100)->nullable();
            $table->string('template_language', 20)->default('en');
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_sms_connections', function (Blueprint $table) {
            $table->id();
            $table->string('username', 100);
            $table->text('api_key');                         // encrypted
            $table->string('sender_id', 20)->nullable();
            $table->string('webhook_token', 64);
            $table->string('balance', 40)->nullable();
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('whatsapp_enabled')->default(true);
            $table->boolean('sms_enabled')->default(true);
            $table->timestamp('whatsapp_blocked_at')->nullable();
            $table->foreignId('whatsapp_blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sms_blocked_at')->nullable();
            $table->foreignId('sms_blocked_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('sent_messages', function (Blueprint $table) {
            $table->boolean('via_default')->default(false)->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('sent_messages', fn (Blueprint $table) => $table->dropColumn('via_default'));
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('whatsapp_blocked_by');
            $table->dropConstrainedForeignId('sms_blocked_by');
            $table->dropColumn(['whatsapp_enabled', 'sms_enabled', 'whatsapp_blocked_at', 'sms_blocked_at']);
        });
        Schema::dropIfExists('platform_sms_connections');
        Schema::dropIfExists('platform_whatsapp_connections');
    }
};
