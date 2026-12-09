<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Failed messages page: dismissing a failure, and one notification_attempts row per try with the error the other
 * service (WhatsApp, the mail server) gave. notification_deliveries.error only keeps the latest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('notification_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_delivery_id')->constrained()->cascadeOnDelete();
            $table->string('recipient');
            $table->string('status', 10);                    // sent | failed
            $table->string('source', 10)->nullable();        // who refused it: whatsapp | email | rentflow
            $table->string('error_code', 20)->nullable();    // Meta error code or SMTP code
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('message')->nullable();             // safe to show the landlord
            $table->json('details')->nullable();             // Meta's other fields
            $table->text('internal_error')->nullable();      // unexpected Rentflow errors: super admins only
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_attempts');
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dismissed_by');
            $table->dropColumn('dismissed_at');
        });
    }
};
