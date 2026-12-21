<?php

namespace Tests\Feature;

use App\Enums\TenantStatus;
use App\Events\NotificationQueued;
use App\Mail\TenantInvitationMail;
use App\Models\NotificationDelivery;
use App\Models\Property;
use App\Models\SentMessage;
use App\Models\SmsConnection;
use App\Models\Tenant;
use App\Services\Notifications\NotificationSender;
use App\Services\Sms\SmsApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesSms;
use Tests\TestCase;

/** Bills, receipts and tenant invitations by SMS from the landlord's own Africa's Talking account. */
class SmsMessagingTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, FakesSms, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
        config(['app.portal_url' => 'https://portal.rentflow.test']);
        $this->asKims(fn () => Property::query()->update(['payment_details' => json_encode(['paybill' => ['number' => '123456', 'account' => 'house']])]));
    }

    public function test_bill_goes_out_by_sms_and_email(): void
    {
        $this->connectSms($this->kims);
        $this->fakeSms();

        $this->runBilling();

        $invoice = $this->firstInvoice();
        $deliveries = $this->deliveries()->keyBy(fn ($d) => $d->channel->value);
        $this->assertSame(['email', 'sms'], $deliveries->keys()->sort()->values()->all());
        $sms = $deliveries['sms'];
        $this->assertSame(['sent', 'africastalking', 'ATXid_abc123', '+254712345678'], [$sms->status, $sms->provider, $sms->provider_message_id, $sms->recipient]);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.africastalking.com/version1/messaging'
            && $r->hasHeader('apiKey', 'atsk_test_key_123')
            && $r['username'] === 'kimsproperties'
            && $r['from'] === 'KIMSPROP'
            && $r['to'] === '+254712345678'
            && $r['message'] === 'Hi Jane, your Kims Properties bill for House 7-7 (5 Nov - 4 Dec 2026) is KES 19,500.00, due 10 Nov 2026.'
                ." Pay by M-Pesa Paybill 123456, account 7-7. Bill {$invoice->invoice_number}: https://portal.rentflow.test/bills/{$invoice->id}");

        // Counted with the price Africa's Talking charged.
        $sent = $this->asKims(fn () => SentMessage::where('channel', 'sms')->sole());
        $this->assertSame(['0.8000', 'KES', 'bill_issued'], [$sent->cost, $sent->currency, $sent->type]);
    }

    public function test_nothing_goes_by_sms_until_connected_or_when_the_tenant_opted_out(): void
    {
        $this->fakeSms();
        $this->runBilling();
        $this->assertSame(['email'], $this->deliveries()->map(fn ($d) => $d->channel->value)->all());

        $this->connectSms($this->kims, ['status' => 'disabled']);
        $this->runBilling('2026-12-05');
        $this->assertNotContains('sms', $this->deliveries()->map(fn ($d) => $d->channel->value)->all());

        $this->asKims(fn () => SmsConnection::query()->update(['status' => 'active']));
        $this->asKims(fn () => Tenant::query()->update(['notification_channels' => json_encode(['email'])]));
        $this->runBilling('2027-01-05');
        $this->assertNotContains('sms', $this->deliveries()->map(fn ($d) => $d->channel->value)->all());
        Http::assertNothingSent();
    }

    public function test_receipt_goes_out_by_sms(): void
    {
        $this->runBilling();
        $this->connectSms($this->kims);
        $this->fakeSms();
        $this->actingAsAdmin();

        $this->postJson('/api/admin/payments', [
            'lease_id' => $this->firstInvoice()->lease_id, 'amount' => '5000', 'method' => 'mpesa',
            'reference' => 'SJK1A2B3C4', 'paid_at' => now()->toDateTimeString(),
        ])->assertAccepted()
            ->assertJsonFragment(['channel' => 'sms', 'to' => '+254712345678', 'sending' => true, 'note' => null]);

        $sms = $this->deliveries()->where('type', 'payment_receipt')->firstWhere(fn ($d) => $d->channel->value === 'sms');
        $this->assertSame('sent', $sms->status);
        Http::assertSent(fn (Request $r) => ($r['message'] ?? '') === 'Hi Jane, Kims Properties received KES 5,000.00 on 5 Nov 2026.'
            .' Receipt RCT-2026-000001. Your balance is now KES 14,500.00.');
    }

    public function test_invitation_goes_out_by_sms_with_the_link(): void
    {
        $this->connectSms($this->kims);
        $this->fakeSms();
        $jane = $this->asKims(function () {
            $jane = Tenant::where('email', 'jane@rentflow.test')->firstOrFail();
            $jane->forceFill(['status' => TenantStatus::Invited])->save();

            return $jane;
        });
        $this->actingAsAdmin();

        $this->postJson("/api/admin/tenants/{$jane->id}/invitation")->assertAccepted()
            ->assertJsonFragment(['channel' => 'sms', 'to' => '+254712345678', 'sending' => true, 'note' => null]);

        $link = null;
        Mail::assertSent(TenantInvitationMail::class, function (TenantInvitationMail $m) use (&$link) {
            $link = $m->link;

            return true;
        });

        $sms = $this->deliveries()->sole();
        $this->assertSame(['tenant_invitation', 'sms', 'sent'], [$sms->type, $sms->channel->value, $sms->status]);
        Http::assertSent(fn (Request $r) => ($r['message'] ?? '') === 'Hi Jane, Kims Properties set up your Rentflow account for House 7-7, Kims Apartments.'
            ." Choose your password here (expires in 3 days): {$link}");
    }

    public function test_a_bad_number_fails_for_good_and_a_network_error_is_retried(): void
    {
        $this->connectSms($this->kims);
        $this->fakeSms(Http::sequence()
            ->pushResponse($this->smsAccepted(code: 403, status: 'InvalidPhoneNumber', cost: '0'))
            ->push('Service unavailable', 503));
        $this->runBilling();

        $sms = $this->deliveries()->firstWhere(fn ($d) => $d->channel->value === 'sms');
        $this->assertSame('failed', $sms->status);
        $this->assertSame("Africa's Talking error 403: InvalidPhoneNumber", $sms->error);
        $attempt = $this->asKims(fn () => $sms->tries()->sole());
        $this->assertSame(['sms', '403'], [$attempt->source, $attempt->error_code]);
        $this->assertSame(0, $this->asKims(fn () => SentMessage::where('channel', 'sms')->count()));

        // Africa's Talking down: the queue is asked to try again.
        $this->asKims(fn () => $sms->forceFill(['status' => 'queued'])->save());
        $this->expectException(SmsApiException::class);
        $this->asKims(fn () => app(NotificationSender::class)->send($sms->fresh()));
    }

    public function test_resending_a_bill_by_sms(): void
    {
        Event::fake([NotificationQueued::class]);
        $this->runBilling();
        $this->actingAsAdmin();
        $invoice = $this->firstInvoice();

        $this->postJson("/api/admin/invoices/{$invoice->id}/resend", ['channels' => ['sms']])
            ->assertUnprocessable()->assertJsonPath('errors.channels.0', "SMS isn't connected (Settings → SMS).");

        $this->connectSms($this->kims);
        $this->postJson("/api/admin/invoices/{$invoice->id}/resend", ['channels' => ['sms']])->assertAccepted()
            ->assertJsonPath('messages', [['channel' => 'sms', 'to' => '+254712345678', 'sending' => true, 'note' => null]]);
        $this->assertSame(1, $this->deliveries()->where('type', 'bill_resent')->count());
    }

    private function deliveries()
    {
        return $this->asKims(fn () => NotificationDelivery::orderBy('id')->get());
    }
}
