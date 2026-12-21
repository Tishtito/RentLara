<?php

namespace Tests\Feature;

use App\Events\TenantInvitationIssued;
use App\Jobs\FetchWhatsAppCosts;
use App\Models\Account;
use App\Models\NotificationDelivery;
use App\Models\SentMessage;
use App\Models\Tenant;
use App\Models\TenantAuthToken;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppPrice;
use App\Services\Notifications\NotificationDeliveryService;
use App\Support\CurrentAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesWhatsApp;
use Tests\TestCase;

/** Messages each landlord sends per month and channel, and the WhatsApp cost (estimated and from Meta). */
class MessageUsageTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, FakesWhatsApp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims(); // today = 5 Nov 2026
        Mail::fake();
    }

    private function sent(array $with = [], ?Account $account = null): SentMessage
    {
        return app(CurrentAccount::class)->actingAs($account ?? $this->kims, fn () => SentMessage::forceCreate([
            'account_id' => ($account ?? $this->kims)->id, 'channel' => 'whatsapp', 'type' => 'bill_issued', 'sent_at' => '2026-11-05 06:00:00', ...$with,
        ]));
    }

    private function usage(string $month = '2026-11'): array
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        return $this->getJson("/api/platform/message-usage?month={$month}")->assertOk()->json('data');
    }

    private function kimsRow(string $month = '2026-11'): array
    {
        return collect($this->usage($month)['accounts'])->firstWhere('account_id', $this->kims->id);
    }

    private function webhookStatus(array $status): void
    {
        $this->asKims(fn () => app(NotificationDeliveryService::class)->applyWhatsAppStatus($status));
    }

    public function test_bills_are_counted_per_channel_and_resends_count_again(): void
    {
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp();
        $this->runBilling();

        $row = $this->kimsRow();
        $this->assertSame([1, 1, '0.004000'], [$row['email'], $row['whatsapp'], $row['estimated_cost']]);

        // The same delivery row failed after sending, then was resent.
        $this->webhookStatus(['id' => 'wamid.ABC', 'status' => 'failed', 'errors' => [['code' => 131026]]]);
        $row = $this->kimsRow();
        $this->assertSame([0, '0.000000'], [$row['whatsapp'], $row['estimated_cost']]);

        $this->asKims(function () {
            $email = NotificationDelivery::where('channel', 'email')->sole();
            app(NotificationDeliveryService::class)->markSent($email, 'smtp');
        });
        $this->assertSame(2, $this->kimsRow()['email']);
    }

    public function test_a_failed_send_is_not_counted(): void
    {
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp($this->whatsAppError(131026, 'Message undeliverable'));
        $this->runBilling();

        $this->assertSame(0, $this->kimsRow()['whatsapp']);
        $this->assertSame(1, $this->kimsRow()['email']);
    }

    public function test_invitation_and_password_reset_emails_count(): void
    {
        $this->postJson('/api/portal/auth/forgot-password', ['identifier' => 'jane@rentflow.test'])->assertAccepted();
        $this->assertSame(1, $this->kimsRow()['email']);

        $this->app['auth']->forgetGuards();
        $this->actingAsAdmin();
        $jane = $this->asKims(fn () => Tenant::where('email', 'jane@rentflow.test')->sole());
        $this->asKims(fn () => TenantInvitationIssued::dispatch(
            TenantAuthToken::forceCreate([
                'account_id' => $this->kims->id, 'tenant_id' => $jane->id, 'purpose' => 'invitation',
                'token_hash' => hash('sha256', 'raw'), 'expires_at' => now()->addDay(),
            ]), 'raw'));
        $this->assertSame(2, $this->kimsRow()['email']);
        $this->assertEqualsCanonicalizing(['password_reset', 'tenant_invitation'], $this->asKims(fn () => SentMessage::pluck('type')->all()));
    }

    public function test_landlords_are_kept_apart_and_months_follow_nairobi(): void
    {
        $other = Account::factory()->create(['name' => 'Other Homes']);
        $quiet = Account::factory()->create(['name' => 'Quiet Homes', 'status' => 'suspended']);
        $this->sent(['sent_at' => '2026-10-31 20:59:59']); // 31 Oct 23:59:59 in Nairobi
        $this->sent(['sent_at' => '2026-10-31 21:00:00']); // 1 Nov 00:00
        $this->sent(['sent_at' => '2026-11-30 21:00:00']); // 1 Dec
        $this->sent([], $other);
        $this->sent([], $other);

        $usage = $this->usage();
        $rows = collect($usage['accounts'])->keyBy('account_id');
        $this->assertSame(1, $rows[$this->kims->id]['whatsapp']);
        $this->assertSame(2, $rows[$other->id]['whatsapp']);
        $this->assertFalse($rows->has($quiet->id)); // suspended, sent nothing
        $this->assertSame(3, $usage['totals']['whatsapp']);
        $this->assertSame('0.012000', $usage['totals']['estimated_cost']);
        $this->assertNull($usage['totals']['reported_cost']);

        $this->sent([], $quiet);
        $this->assertContains($quiet->id, array_column($this->usage()['accounts'], 'account_id'));
    }

    public function test_the_price_on_the_day_applies(): void
    {
        WhatsAppPrice::create(['category' => 'utility', 'price_usd' => '0.01', 'effective_from' => '2026-11-10']);
        $this->sent(['sent_at' => '2026-11-09 20:59:59']);                    // 0.004
        $this->sent(['sent_at' => '2026-11-09 21:00:00']);                    // 10 Nov in Nairobi: 0.01
        $this->sent(['price_category' => 'marketing', 'billable' => true]);   // 0.0225
        $this->sent(['price_category' => 'service', 'billable' => false]);    // free
        $this->sent(['channel' => 'email']);

        $this->assertSame('0.036500', $this->kimsRow()['estimated_cost']);
        $this->assertSame(4, $this->kimsRow()['whatsapp']);
    }

    public function test_metas_pricing_is_saved_even_when_the_status_is_not_new(): void
    {
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp();
        $this->runBilling();

        $this->webhookStatus(['id' => 'wamid.ABC', 'status' => 'sent', 'pricing' => ['billable' => false, 'category' => 'utility']]);
        $this->assertSame('0.000000', $this->kimsRow()['estimated_cost']);

        // A status without pricing doesn't wipe it, and a late failure doesn't undo delivered.
        $this->webhookStatus(['id' => 'wamid.ABC', 'status' => 'delivered']);
        $this->webhookStatus(['id' => 'wamid.ABC', 'status' => 'failed']);
        $message = $this->asKims(fn () => SentMessage::where('channel', 'whatsapp')->sole());
        $this->assertSame(['delivered', false], [$message->status, $message->billable]);
    }

    public function test_earlier_messages_are_filled_in(): void
    {
        $this->runBilling();
        $migration = require database_path('migrations/2026_12_08_000003_create_message_usage.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('sent_messages'));
        DB::table('notification_deliveries')->insert(['account_id' => $this->kims->id, 'type' => 'bill_issued', 'channel' => 'whatsapp', 'recipient' => '+254', 'status' => 'failed', 'sent_at' => now()]);
        $migration->up();
        // Columns a later migration (SMS) added to sent_messages.
        Schema::table('sent_messages', function ($table) {
            $table->decimal('cost', 10, 4)->nullable();
            $table->char('currency', 3)->nullable();
        });

        $this->assertSame([1, 0], [$this->kimsRow()['email'], $this->kimsRow()['whatsapp']]);
    }

    public function test_sms_are_counted_with_what_africas_talking_charged(): void
    {
        $this->sent(['channel' => 'sms', 'cost' => '0.8000', 'currency' => 'KES']);
        $this->sent(['channel' => 'sms', 'cost' => '0.8000', 'currency' => 'KES', 'status' => 'delivered']);
        $this->sent(['channel' => 'sms', 'cost' => '1.6000', 'currency' => 'KES']); // two parts
        $this->sent(['channel' => 'sms', 'cost' => '0.8000', 'currency' => 'KES', 'sent_at' => '2026-10-31 20:00:00']); // October in Nairobi
        app(CurrentAccount::class)->actingAs($this->kims, fn () => DB::table('sms_connections')->insert([
            'account_id' => $this->kims->id, 'username' => 'kims', 'api_key' => encrypt('k'), 'webhook_token' => 't', 'status' => 'active',
        ]));

        $usage = $this->usage();
        $row = collect($usage['accounts'])->firstWhere('account_id', $this->kims->id);

        $this->assertSame([3, '3.20', true], [$row['sms'], $row['sms_cost'], $row['sms_connected']]);
        $this->assertSame([3, '3.20'], [$usage['totals']['sms'], $usage['totals']['sms_cost']]);

        $this->getJson('/api/platform/sms-connections')->assertOk()
            ->assertJsonPath('data.0.username', 'kims')
            ->assertJsonMissingPath('data.0.api_key');
    }

    public function test_only_super_admins(): void
    {
        $this->actingAsAdmin();
        $this->getJson('/api/platform/message-usage')->assertForbidden();
        $this->getJson('/api/platform/whatsapp-prices')->assertForbidden();
        $this->getJson('/api/platform/sms-connections')->assertForbidden();
        $this->putJson('/api/platform/whatsapp-prices', ['category' => 'utility', 'price' => '1', 'effective_from' => '2026-11-01'])->assertForbidden();
    }

    public function test_changing_a_price(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $save = fn (array $with) => $this->putJson('/api/platform/whatsapp-prices', ['category' => 'utility', 'price' => '0.005', 'effective_from' => '2026-11-05', ...$with]);

        $save([])->assertAccepted();
        $save(['price' => '0.006'])->assertAccepted(); // same date: a correction
        $save(['price' => '0.009', 'effective_from' => '2027-01-01'])->assertAccepted();

        $utility = $this->getJson('/api/platform/whatsapp-prices')->assertOk()->json('data.0');
        $this->assertSame('0.006000', $utility['current']);
        $this->assertSame(['2027-01-01', '2026-11-05', '2026-10-01'], array_column($utility['history'], 'effective_from'));
        $this->assertDatabaseHas('audit_logs', ['summary' => 'Changed a WhatsApp price']);

        $save(['price' => '-1'])->assertUnprocessable();
        $save(['price' => '0.0000001'])->assertUnprocessable();
        $save(['category' => 'other'])->assertUnprocessable();
        $this->getJson('/api/platform/message-usage?month=nope')->assertUnprocessable();
    }

    private function report(array $points, string $currency = 'USD')
    {
        return Http::response(['id' => '1', 'currency' => $currency, 'pricing_analytics' => ['data' => [['data_points' => $points]]]]);
    }

    public function test_metas_own_cost_is_stored_and_refreshed(): void
    {
        Carbon::setTestNow('2026-11-20 06:00:00');
        $this->connectWhatsApp($this->kims, ['business_account_id' => 'waba1']);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->pushResponse($this->report([['volume' => 3, 'cost' => 0.012], ['volume' => 1, 'cost' => 0.004]]))
            ->pushResponse($this->report([['volume' => 5, 'cost' => 0.02]]))
            ->pushResponse($this->whatsAppError(190, 'Token expired', 401))]);

        FetchWhatsAppCosts::dispatch();
        $row = $this->kimsRow();
        $this->assertSame(['0.016000', 'USD', null], [$row['reported']['cost'], $row['reported']['currency'], $row['reported']['error']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/waba1?') && str_contains($r['fields'], 'phone_numbers(["254700000001"])')
            && str_contains($r['fields'], 'start('.Carbon::parse('2026-10-31 21:00:00')->timestamp.')')
            && str_contains($r['fields'], 'end('.now()->timestamp.')'));

        FetchWhatsAppCosts::dispatch();
        $this->assertSame('0.020000', $this->usage()['totals']['reported_cost']);

        // A failure keeps the last figure and says why.
        FetchWhatsAppCosts::dispatch();
        $row = $this->kimsRow();
        $this->assertSame('0.020000', $row['reported']['cost']);
        $this->assertStringContainsString('Token expired', $row['reported']['error']);
    }

    public function test_one_landlords_failure_does_not_stop_the_others(): void
    {
        Carbon::setTestNow('2026-11-20 06:00:00');
        $other = Account::factory()->create(['name' => 'Other Homes']);
        $euro = Account::factory()->create(['name' => 'Euro Homes']);
        $silent = Account::factory()->create(['name' => 'Silent Homes']);
        foreach ([[$this->kims, 'bad'], [$other, 'good'], [$euro, 'euro'], [$silent, 'silent']] as [$account, $waba]) {
            WhatsAppConnection::factory()->create(['account_id' => $account->id, 'business_account_id' => $waba]);
        }
        Http::fake([
            '*/bad?*' => $this->whatsAppError(190, 'Token expired', 401),
            '*/good?*' => $this->report([['volume' => 1, 'cost' => 0.004]]),
            '*/euro?*' => $this->report([['volume' => 1, 'cost' => 0.5]], 'EUR'),
            '*/silent?*' => $this->report([['volume' => 4]]), // counts messages but gives no cost
        ]);

        FetchWhatsAppCosts::dispatch();

        $usage = $this->usage();
        $rows = collect($usage['accounts'])->keyBy('account_id');
        $this->assertNull($rows[$this->kims->id]['reported']['cost']);
        $this->assertSame('0.004000', $rows[$other->id]['reported']['cost']);
        $this->assertSame('EUR', $rows[$euro->id]['reported']['currency']);
        $this->assertSame("Meta doesn't report costs for this WhatsApp account.", $rows[$silent->id]['reported']['error']);
        $this->assertSame('0.004000', $usage['totals']['reported_cost']); // dollars only
    }

    public function test_last_month_is_fetched_again_early_in_the_month(): void
    {
        Carbon::setTestNow('2026-12-02 06:00:00');
        $this->connectWhatsApp($this->kims);
        Http::fake(['*' => $this->report([])]);

        FetchWhatsAppCosts::dispatch();

        $this->assertSame(['2026-11', '2026-12'], DB::table('whatsapp_costs')->orderBy('month')->pluck('month')->all());
        $this->assertSame('0.000000', $this->kimsRow()['reported']['cost']);
    }
}
