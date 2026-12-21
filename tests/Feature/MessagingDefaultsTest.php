<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\NotificationDelivery;
use App\Models\PlatformSmsConnection;
use App\Models\PlatformWhatsAppConnection;
use App\Models\SentMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesSms;
use Tests\Concerns\FakesWhatsApp;
use Tests\TestCase;

/**
 * Rentflow's default WhatsApp number and SMS account (super admins) are used by landlords without their own; landlords
 * can switch to their own or turn a channel off; super admins can turn a channel off for a landlord for good.
 */
class MessagingDefaultsTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, FakesSms, FakesWhatsApp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
    }

    public function test_super_admin_sets_the_defaults_and_secrets_never_come_back(): void
    {
        Http::fake([
            '*africastalking.com/*' => Http::response(['UserData' => ['balance' => 'KES 5000.0000']]),
            'graph.facebook.com/*' => Http::response(['display_phone_number' => '+254 700 111222', 'verified_name' => 'Rentflow']),
        ]);
        $this->asSuperAdmin();

        $this->getJson('/api/platform/messaging-defaults/sms')->assertOk()->assertJsonPath('data', null);
        $this->putJson('/api/platform/messaging-defaults/sms', ['username' => 'rentflow', 'api_key' => 'atsk_rentflow', 'sender_id' => 'RENTFLOW'])->assertAccepted();
        $this->putJson('/api/platform/messaging-defaults/whatsapp', [
            'phone_number_id' => '555', 'business_account_id' => '666', 'access_token' => 'EAAG-rentflow', 'app_secret' => 'rentflow-secret',
        ])->assertAccepted();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'version1/user?username=rentflow') && $r->hasHeader('apiKey', 'atsk_rentflow'));

        $sms = $this->getJson('/api/platform/messaging-defaults/sms')->assertOk()
            ->assertJsonPath('data.sender_id', 'RENTFLOW')->assertJsonPath('data.balance', 'KES 5000.0000')->json();
        $whatsapp = $this->getJson('/api/platform/messaging-defaults/whatsapp')->assertOk()
            ->assertJsonPath('data.display_phone_number', '+254 700 111222')->json();
        $this->assertStringNotContainsString('atsk_rentflow', json_encode($sms));
        $this->assertStringNotContainsString('EAAG-rentflow', json_encode($whatsapp));
        $this->assertStringNotContainsString('rentflow-secret', json_encode($whatsapp));
        $this->assertStringContainsString('/api/webhooks/platform/sms/', $sms['data']['delivery_report_url']);

        // The landlord sees they're on Rentflow's default (never its secrets).
        $this->actingAsAdmin();
        $landlord = $this->getJson('/api/admin/sms')->assertOk()
            ->assertJsonPath('data', null)->assertJsonPath('using', 'default')->assertJsonPath('default.sender_id', 'RENTFLOW')->json();
        $this->assertStringNotContainsString('atsk_rentflow', json_encode($landlord));
        $this->getJson('/api/admin/whatsapp')->assertJsonPath('using', 'default')->assertJsonPath('default.display_phone_number', '+254 700 111222');
    }

    public function test_landlord_without_their_own_account_sends_through_rentflows_and_it_is_counted(): void
    {
        $this->defaultSms();
        $this->fakeSms();

        $this->runBilling();

        $sms = $this->delivery('sms');
        $this->assertSame('sent', $sms->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'version1/messaging')
            && $r->hasHeader('apiKey', 'atsk_rentflow') && $r['username'] === 'rentflow' && $r['from'] === 'RENTFLOW');
        $this->assertTrue($this->asKims(fn () => SentMessage::where('channel', 'sms')->sole()->via_default));

        $row = $this->usageRow();
        $this->assertSame([1, 1, '0.80', '0.80', 'default'], [$row['sms'], $row['sms_via_rentflow'], $row['sms_cost'], $row['sms_cost_via_rentflow'], $row['sms_using']]);
    }

    public function test_the_landlords_own_account_wins_and_disconnecting_falls_back_to_rentflows(): void
    {
        $this->defaultSms();
        $this->connectSms($this->kims);
        $this->fakeSms();

        $this->runBilling();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'version1/messaging') && $r->hasHeader('apiKey', 'atsk_test_key_123'));
        $this->assertFalse($this->asKims(fn () => SentMessage::where('channel', 'sms')->sole()->via_default));

        $this->actingAsAdmin();
        $this->deleteJson('/api/admin/sms')->assertAccepted();
        $this->getJson('/api/admin/sms')->assertJsonPath('using', 'default')->assertJsonPath('data.status', 'disabled');
    }

    public function test_landlord_can_turn_sms_off_and_on(): void
    {
        $this->defaultSms();
        $this->connectSms($this->kims);
        $this->fakeSms();
        $this->actingAsAdmin();

        $this->patchJson('/api/admin/sms/status', ['enabled' => false])->assertAccepted();
        $this->getJson('/api/admin/sms')->assertJsonPath('using', 'off')->assertJsonPath('enabled', false);

        $this->runBilling();
        $this->assertNull($this->delivery('sms'));
        Http::assertNothingSent();

        $invoice = $this->asKims(fn () => Invoice::firstOrFail());
        $this->postJson("/api/admin/invoices/{$invoice->id}/resend", ['channels' => ['sms']])
            ->assertUnprocessable()->assertJsonPath('errors.channels.0', 'SMS is turned off (Settings → SMS).');

        $this->patchJson('/api/admin/sms/status', ['enabled' => true])->assertAccepted();
        $this->getJson('/api/admin/sms')->assertJsonPath('using', 'own');
    }

    public function test_a_super_admin_block_stops_sending_and_only_a_super_admin_can_lift_it(): void
    {
        $this->defaultSms();
        $this->connectSms($this->kims);
        $this->fakeSms();
        $this->asSuperAdmin();

        $this->patchJson("/api/platform/accounts/{$this->kims->id}/messaging", ['channel' => 'sms', 'enabled' => false])->assertAccepted();
        $this->getJson("/api/platform/accounts/{$this->kims->id}")->assertJsonPath('data.messaging.sms.using', 'blocked')
            ->assertJsonPath('data.messaging.sms.blocked', true)->assertJsonPath('data.messaging.whatsapp.blocked', false);

        $this->runBilling();
        $this->assertNull($this->delivery('sms'));

        $this->actingAsAdmin();
        $this->getJson('/api/admin/sms')->assertJsonPath('using', 'blocked')->assertJsonPath('blocked', true);
        $this->patchJson('/api/admin/sms/status', ['enabled' => true])->assertUnprocessable()
            ->assertJsonPath('errors.enabled.0', 'Rentflow has turned SMS off for your account. Contact Rentflow support.');
        $this->patchJson('/api/admin/sms/status', ['enabled' => false])->assertAccepted(); // turning off is always fine

        $this->asSuperAdmin();
        $this->patchJson("/api/platform/accounts/{$this->kims->id}/messaging", ['channel' => 'sms', 'enabled' => true])->assertAccepted();
        $this->actingAsAdmin();
        $this->getJson('/api/admin/sms')->assertJsonPath('blocked', false)->assertJsonPath('using', 'off'); // the landlord's own switch is kept
        $this->patchJson('/api/admin/sms/status', ['enabled' => true])->assertAccepted();
        $this->getJson('/api/admin/sms')->assertJsonPath('using', 'own');
    }

    public function test_landlords_cannot_touch_the_defaults_or_the_lock(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/platform/messaging-defaults/sms')->assertForbidden();
        $this->putJson('/api/platform/messaging-defaults/sms', ['username' => 'x', 'api_key' => 'y'])->assertForbidden();
        $this->patchJson("/api/platform/accounts/{$this->kims->id}/messaging", ['channel' => 'sms', 'enabled' => true])->assertForbidden();
    }

    public function test_default_sms_delivery_reports_reach_the_right_landlord(): void
    {
        $this->defaultSms();
        $this->fakeSms();
        $this->runBilling();

        $this->post('/api/webhooks/platform/sms/wrong', ['id' => 'ATXid_abc123', 'status' => 'Success'])->assertNotFound();
        $this->post('/api/webhooks/platform/sms/rentflow-report-token', ['id' => 'ATXid_abc123', 'status' => 'Success'])->assertOk();

        $this->assertSame('delivered', $this->delivery('sms')->status);
    }

    public function test_default_whatsapp_webhook_is_signed_with_rentflows_secret(): void
    {
        PlatformWhatsAppConnection::query()->forceCreate([
            'phone_number_id' => '555', 'business_account_id' => '666', 'access_token' => 'EAAG-rentflow', 'app_secret' => 'rentflow-secret',
            'webhook_verify_token' => 'rentflow-verify', 'display_phone_number' => '+254 700 111222', 'status' => 'active',
        ]);
        $this->fakeWhatsApp();
        $this->runBilling();

        $whatsapp = $this->delivery('whatsapp');
        $this->assertSame('sent', $whatsapp->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/555/messages') && $r->hasHeader('Authorization', 'Bearer EAAG-rentflow'));

        $this->get('/api/webhooks/platform/whatsapp?hub_mode=subscribe&hub_verify_token=rentflow-verify&hub_challenge=42')->assertOk()->assertSee('42');

        $body = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.ABC', 'status' => 'delivered']]]]]]]]);
        $post = fn (string $secret) => $this->call('POST', '/api/webhooks/platform/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);

        $post('wrong-secret')->assertForbidden();
        $post('rentflow-secret')->assertOk();
        $this->assertSame('delivered', $whatsapp->fresh()->status);
    }

    private function defaultSms(): void
    {
        PlatformSmsConnection::query()->forceCreate([
            'username' => 'rentflow', 'api_key' => 'atsk_rentflow', 'sender_id' => 'RENTFLOW',
            'webhook_token' => 'rentflow-report-token', 'status' => 'active',
        ]);
    }

    private function delivery(string $channel): ?NotificationDelivery
    {
        return $this->asKims(fn () => NotificationDelivery::where('channel', $channel)->where('type', 'bill_issued')->first());
    }

    private function usageRow(): array
    {
        $this->asSuperAdmin();

        return collect($this->getJson('/api/platform/message-usage?month=2026-11')->assertOk()->json('data.accounts'))
            ->firstWhere('account_id', $this->kims->id);
    }

    private function asSuperAdmin(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
    }
}
