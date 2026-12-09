<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How many messages each landlord sends and what their WhatsApp costs (super admins, Messaging page).
 * sent_messages is separate from notification_deliveries because a delivery row is reused when it's resent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_delivery_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 10);
            $table->string('type', 50);
            $table->string('provider_message_id')->nullable()->index();
            $table->string('status', 10)->default('sent');       // sent | delivered | failed
            $table->string('price_category', 40)->nullable();    // from Meta's webhook; null = utility
            $table->boolean('billable')->nullable();             // from Meta's webhook; null = not told
            $table->timestamp('sent_at')->nullable();

            $table->index(['account_id', 'sent_at']);
            $table->index('sent_at');
        });

        Schema::create('whatsapp_prices', function (Blueprint $table) {
            $table->id();
            $table->string('category', 40);
            $table->decimal('price_usd', 10, 6);
            $table->date('effective_from');
            $table->timestamps();

            $table->unique(['category', 'effective_from']);
        });

        Schema::create('whatsapp_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 64);
            $table->char('month', 7);                            // 2026-11
            $table->decimal('cost', 14, 6)->nullable();
            $table->char('currency', 3)->nullable();
            $table->text('error')->nullable();                   // why the last fetch gave no figure
            $table->timestamp('fetched_at')->nullable();         // last successful fetch
            $table->timestamps();

            $table->unique(['account_id', 'phone_number_id', 'month']);
        });

        // Meta's price list for Kenya ("Rest of Africa") from 1 Oct 2026. Super admins edit these.
        foreach (['utility' => '0.004000', 'marketing' => '0.022500'] as $category => $price) {
            DB::table('whatsapp_prices')->insert([
                'category' => $category, 'price_usd' => $price, 'effective_from' => '2026-10-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Messages already sent.
        DB::table('sent_messages')->insertUsing(
            ['account_id', 'notification_delivery_id', 'channel', 'type', 'provider_message_id', 'status', 'sent_at'],
            DB::table('notification_deliveries')
                ->whereIn('status', ['sent', 'delivered'])->whereNotNull('sent_at')
                ->select('account_id', 'id', 'channel', 'type', 'provider_message_id', 'status', 'sent_at'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_costs');
        Schema::dropIfExists('whatsapp_prices');
        Schema::dropIfExists('sent_messages');
    }
};
