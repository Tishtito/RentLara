<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each landlord pays to use Rentflow, set by super admins. An account with no account_subscriptions row isn't
 * limited, so accounts from before this migration keep full access until one is set up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('price', 12, 2)->nullable(); // per period; null = not agreed yet (trial)
            $table->unsignedSmallInteger('period_months')->default(1);
            $table->date('starts_on');
            $table->date('ends_on'); // last paid day
            $table->unsignedSmallInteger('grace_days');
            $table->boolean('is_trial')->default(false);
            $table->timestamps();

            $table->index('ends_on');
        });

        Schema::create('subscription_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // trial, set, edited, renewed, removed
            $table->decimal('price', 12, 2)->nullable(); // renewed: what was paid
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('subscription_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('change_id')->nullable()->constrained('subscription_changes')->nullOnDelete(); // renewed
            $table->string('type', 20); // ending_14, ending_7, ending_1, ends_today, grace, view_only, renewed
            $table->date('ends_on');
            $table->string('dedupe_key')->unique(); // each notice goes out once
            $table->string('status', 10)->default('queued'); // queued, sent, failed, skipped
            $table->json('sent_to')->nullable(); // addresses already sent, so a retry never repeats them
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_notices');
        Schema::dropIfExists('subscription_changes');
        Schema::dropIfExists('account_subscriptions');
    }
};
