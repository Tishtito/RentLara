<?php

namespace Tests\Feature;

use App\Enums\NotificationChannel;
use App\Enums\SystemRole;
use App\Enums\TenantStatus;
use App\Events\NotificationQueued;
use App\Mail\InvoiceIssuedMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Lease;
use App\Models\NotificationAttempt;
use App\Models\NotificationDelivery;
use App\Models\Tenant;
use App\Models\TenantAuthToken;
use App\Models\User;
use App\Services\Notifications\DeliveryError;
use App\Services\Notifications\NotificationDeliveryService;
use App\Services\Notifications\NotificationSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesWhatsApp;
use Tests\TestCase;

/** The landlord's failed messages: list, why (WhatsApp's / the mail server's own error), resend, dismiss. */
class FailedMessagesTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, FakesWhatsApp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
    }

    public function test_a_whatsapp_failure_shows_metas_own_error_and_resends_to_the_corrected_number(): void
    {
        $this->actingAsAdmin();
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp(Http::sequence()
            ->push(['error' => [
                'message' => '(#131026) Message undeliverable', 'type' => 'OAuthException', 'code' => 131026, 'error_subcode' => 2494073,
                'error_data' => ['messaging_product' => 'whatsapp', 'details' => 'Recipient is not on WhatsApp'], 'fbtrace_id' => 'Axyz123',
            ]], 400)
            ->push(['error' => ['message' => 'Template paused', 'code' => 132015]], 400)
            ->push(['messages' => [['id' => 'wamid.NEW']]]));
        $this->runBilling();
        $id = $this->failed()->id;

        $this->getJson('/api/admin/messages/failed')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.type', 'bill_issued')
            ->assertJsonPath('data.0.reference', 'INV-2026-000001')
            ->assertJsonPath('data.0.unit_number', '7-7')
            ->assertJsonPath('data.0.failure.source', 'whatsapp')
            ->assertJsonPath('data.0.failure.code', '131026')
            ->assertJsonPath('data.0.blocked', null)
            ->assertJsonMissingPath('data.0.payload')
            ->assertJsonMissingPath('data.0.tries');
        $this->getJson('/api/admin/dashboard')->assertJsonPath('data.attention.failed_messages', 1);

        $this->getJson("/api/admin/messages/{$id}")->assertOk()
            ->assertJsonPath('data.tries.0.http_status', 400)
            ->assertJsonPath('data.tries.0.details.trace_id', 'Axyz123')
            ->assertJsonPath('data.tries.0.details.subcode', '2494073')
            ->assertJsonPath('data.tries.0.details.details', 'Recipient is not on WhatsApp');

        // Fix the number, resend: fails again (both tries kept), then goes through.
        $this->asKims(fn () => Tenant::query()->update(['whatsapp_phone' => '+254799000111']));
        $this->postJson("/api/admin/messages/{$id}/resend")->assertAccepted()->assertJsonPath('messages.0.to', '+254799000111');
        $this->getJson('/api/admin/messages/failed')->assertJsonPath('data.0.failure.code', '132015');
        $this->getJson("/api/admin/messages/{$id}")->assertJsonCount(2, 'data.tries')
            ->assertJsonPath('data.tries.0.recipient', '+254799000111')
            ->assertJsonPath('data.tries.1.code', '131026');

        $this->postJson("/api/admin/messages/{$id}/resend")->assertAccepted();
        $this->getJson('/api/admin/messages/failed')->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/dashboard')->assertJsonPath('data.attention.failed_messages', 0);
        $delivery = $this->asKims(fn () => NotificationDelivery::findOrFail($id));
        $this->assertSame(['sent', 'wamid.NEW', '+254799000111'], [$delivery->status, $delivery->provider_message_id, $delivery->recipient]);
        $this->assertSame(2, AuditLog::where('action', 'failed_message_resend.requested')->count());

        $this->postJson("/api/admin/messages/{$id}/resend")->assertUnprocessable()->assertJsonValidationErrors('message');
    }

    public function test_a_double_click_sends_once(): void
    {
        $this->actingAsAdmin();
        $id = $this->failedEmail()->id;
        Event::fake([NotificationQueued::class]); // still waiting for the queue

        $this->postJson("/api/admin/messages/{$id}/resend")->assertAccepted();
        $this->postJson("/api/admin/messages/{$id}/resend")->assertUnprocessable();

        Event::assertDispatchedTimes(NotificationQueued::class, 1);
    }

    public function test_whatsapp_can_refuse_it_later_by_webhook(): void
    {
        $this->actingAsAdmin();
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp();
        $this->runBilling();

        $this->asKims(fn () => app(NotificationDeliveryService::class)->applyWhatsAppStatus(['id' => 'wamid.ABC', 'status' => 'failed', 'errors' => [
            ['code' => 131049, 'title' => 'Not delivered', 'error_data' => ['details' => 'To keep a healthy ecosystem']],
        ]]));

        $this->getJson('/api/admin/messages/failed')->assertJsonPath('data.0.failure.code', '131049');
        $this->getJson('/api/admin/messages/'.$this->failed()->id)
            ->assertJsonPath('data.tries.0.details.title', 'Not delivered')
            ->assertJsonPath('data.tries.1.status', 'sent');
    }

    public function test_mail_server_errors_are_kept_without_our_login_or_server(): void
    {
        config(['mail.mailers.smtp.host' => 'smtp.secret-host.test', 'mail.mailers.smtp.username' => 'postmaster@secret.test', 'mail.mailers.smtp.password' => 'hunter2-secret']);

        $bounce = DeliveryError::from(new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 <jane@x.test>: mailbox unavailable".'));
        $this->assertSame(['email', '550'], [$bounce->source, $bounce->code]);
        $this->assertStringContainsString('mailbox unavailable', $bounce->message);

        foreach ([
            'Connection could not be established with host "ssl://smtp.secret-host.test:465": timed out',
            'Failed to authenticate on SMTP server with username "postmaster@secret.test" using: hunter2-secret',
        ] as $raw) {
            $this->assertStringNotContainsString('secret', DeliveryError::from(new TransportException($raw))->message);
        }

        $this->assertSame('whatsapp', DeliveryError::from(new ConnectionException('cURL error 28: timed out for https://graph.facebook.com/v23.0/1/messages'))->source);
        $this->assertStringNotContainsString('EAAG', DeliveryError::redact('Bad token EAAG-test-token-123'));

        // Our own crash: the landlord gets a general message, super admins the real one.
        $this->runBilling();
        $delivery = $this->asKims(fn () => NotificationDelivery::firstOrFail());
        $this->asKims(fn () => app(NotificationDeliveryService::class)->markFailed($delivery, DeliveryError::from(new RuntimeException('SQLSTATE secret table'))));
        $this->actingAsAdmin();
        foreach (["/api/admin/messages/{$delivery->id}", '/api/admin/messages/failed', "/api/admin/invoices/{$delivery->notifiable_id}"] as $url) {
            $this->assertStringNotContainsString('SQLSTATE', $this->getJson($url)->assertOk()->getContent());
        }
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/platform/deliveries?status=failed')->assertJsonPath('data.0.error', 'RuntimeException: SQLSTATE secret table');
    }

    public function test_the_sender_records_a_real_mail_failure(): void
    {
        $delivery = $this->failedEmail();
        $this->asKims(fn () => $delivery->forceFill(['status' => 'queued'])->save());
        Mail::shouldReceive('to')->andThrow(new TransportException('Expected response code "250" but got code "421", with message "421 4.7.0 try later".'));

        try {
            $this->asKims(fn () => app(NotificationSender::class)->send($delivery));
            $this->fail('A mail failure is rethrown for the queue.');
        } catch (TransportException) {
        }

        $this->assertSame('421', $this->asKims(fn () => NotificationAttempt::latest('id')->first()->error_code));
    }

    public function test_handled_failures_leave_the_list(): void
    {
        $this->actingAsAdmin();
        $first = $this->failedEmail();
        $this->assertListed([$first->id]);

        // Sent again from the bill page.
        $this->postJson("/api/admin/invoices/{$first->notifiable_id}/resend", ['channels' => ['email']])->assertAccepted();
        $this->assertListed([]);

        // That one fails too: only the newest shows; a void bill isn't worth sending.
        $second = $this->asKims(fn () => NotificationDelivery::latest('id')->first());
        $this->markAsFailed($second);
        $this->assertListed([$second->id]);
        $this->postJson("/api/admin/invoices/{$first->notifiable_id}/void", ['reason' => 'Wrong'])->assertAccepted();
        $this->assertListed([]);
        $this->postJson("/api/admin/messages/{$second->id}/resend")->assertUnprocessable();
    }

    public function test_receipts_and_invitations_are_listed_too(): void
    {
        $this->actingAsAdmin();
        $this->connectWhatsApp($this->kims);
        $this->fakeWhatsApp();
        $lease = $this->asKims(fn () => Lease::firstOrFail());
        $this->postJson('/api/admin/payments', ['lease_id' => $lease->id, 'amount' => '500', 'method' => 'cash', 'paid_at' => '2026-11-05 05:00:00'])->assertAccepted();
        $receipt = $this->asKims(fn () => NotificationDelivery::where('type', 'payment_receipt')->where('channel', 'email')->sole());
        $this->markAsFailed($receipt);

        $invitation = $this->asKims(function () use ($lease) {
            Tenant::query()->update(['status' => TenantStatus::Invited]);
            $token = TenantAuthToken::create(['account_id' => $this->kims->id, 'tenant_id' => $lease->tenant_id, 'purpose' => 'invitation', 'token_hash' => hash('sha256', 'raw-secret'), 'expires_at' => now()->addDay()]);

            return NotificationDelivery::create([
                'account_id' => $this->kims->id, 'tenant_id' => $lease->tenant_id, 'notifiable_type' => 'tenant_auth_token', 'notifiable_id' => $token->id,
                'type' => 'tenant_invitation', 'channel' => NotificationChannel::WhatsApp, 'recipient' => '+254712345678', 'payload' => ['token' => 'raw-secret'], 'status' => 'failed', 'error' => 'WhatsApp error 132001: Template does not exist',
            ]);
        });

        $list = $this->assertListed([$receipt->id, $invitation->id]);
        $this->assertStringNotContainsString('raw-secret', $list->getContent());
        $row = collect($list->json('data'))->firstWhere('id', $invitation->id);
        $this->assertSame(['whatsapp', '132001', '7-7', null], [$row['failure']['source'], $row['failure']['code'], $row['unit_number'], $row['blocked']]);

        // The link expired: send a new invitation instead.
        $this->asKims(fn () => TenantAuthToken::query()->update(['expires_at' => now()->subMinute()]));
        $this->getJson("/api/admin/messages/{$invitation->id}")->assertJsonPath('data.blocked.reason', 'invitation');
        $this->postJson("/api/admin/messages/{$invitation->id}/resend")->assertUnprocessable();

        // The tenant set up their login: no longer needed.
        $this->asKims(fn () => Tenant::query()->update(['status' => TenantStatus::Active]));
        $this->assertListed([$receipt->id]);
    }

    public function test_resend_all_skips_what_cant_be_sent_and_says_why(): void
    {
        $this->actingAsAdmin();
        $email = $this->failedEmail();
        $whatsapp = $this->asKims(fn () => NotificationDelivery::create([...$email->only(['account_id', 'tenant_id', 'notifiable_type', 'notifiable_id', 'type']), 'channel' => NotificationChannel::WhatsApp, 'recipient' => '+254712345678', 'status' => 'failed', 'error' => 'x']));

        $this->getJson("/api/admin/messages/{$whatsapp->id}")->assertJsonPath('data.blocked.reason', 'whatsapp'); // not connected
        $this->postJson('/api/admin/messages/failed/resend')->assertAccepted()
            ->assertJsonPath('messages.0', ['channel' => 'email', 'to' => null, 'count' => 1, 'sending' => true, 'note' => null])
            ->assertJsonPath('messages.1.sending', false)
            ->assertJsonPath('messages.1.note', "WhatsApp isn't connected. Connect your number first.");
        $this->assertListed([$whatsapp->id]);
        Mail::assertSent(InvoiceIssuedMail::class, 2); // the billing run's, then this one

        $this->markAsFailed($email);
        $this->asKims(fn () => Tenant::query()->update(['email' => null]));
        $this->getJson("/api/admin/messages/{$email->id}")->assertJsonPath('data.blocked.reason', 'contact');
    }

    public function test_dismiss_undo_and_filters(): void
    {
        $this->actingAsAdmin();
        $id = $this->failedEmail()->id;

        $this->assertListed([$id], '?search=Jane 7-7&channel=email');
        $this->assertListed([], '?search=nobody');
        $this->assertListed([], '?channel=whatsapp');

        $this->postJson("/api/admin/messages/{$id}/dismissal")->assertAccepted();
        $this->assertListed([]);
        $this->deleteJson("/api/admin/messages/{$id}/dismissal")->assertAccepted();
        $this->assertListed([$id]);
    }

    public function test_who_can_see_and_act(): void
    {
        $id = $this->failedEmail()->id;

        $this->actingAsAdmin('caretaker@rentflow.test'); // looks after the property
        $this->assertListed([$id]);
        $this->postJson("/api/admin/messages/{$id}/resend")->assertForbidden();
        $this->postJson('/api/admin/messages/failed/resend')->assertForbidden();
        $this->postJson("/api/admin/messages/{$id}/dismissal")->assertForbidden();

        Sanctum::actingAs(User::factory()->caretaker()->create(['account_id' => $this->kims->id]));
        $this->assertListed([]);
        $this->getJson("/api/admin/messages/{$id}")->assertNotFound();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Owner)->create(['account_id' => Account::factory()->create()->id]));
        $this->assertListed([]);
        $this->getJson("/api/admin/messages/{$id}")->assertNotFound();
        $this->postJson("/api/admin/messages/{$id}/resend")->assertNotFound();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Accountant)->create(['account_id' => $this->kims->id]));
        $this->postJson("/api/admin/messages/{$id}/resend")->assertAccepted();
    }

    private function assertListed(array $ids, string $query = '')
    {
        $response = $this->getJson("/api/admin/messages/failed{$query}")->assertOk();
        $this->assertEqualsCanonicalizing($ids, array_column($response->json('data'), 'id'));

        return $response;
    }

    private function failed(): NotificationDelivery
    {
        return $this->asKims(fn () => NotificationDelivery::where('status', 'failed')->sole());
    }

    /** The billing run's email, marked failed. */
    private function failedEmail(): NotificationDelivery
    {
        $this->runBilling();
        $delivery = $this->asKims(fn () => NotificationDelivery::where('channel', 'email')->sole());
        $this->markAsFailed($delivery);

        return $delivery->refresh();
    }

    private function markAsFailed(NotificationDelivery $delivery): void
    {
        DB::table('notification_deliveries')->where('id', $delivery->id)->update(['status' => 'failed', 'error' => 'Connection refused by server']);
    }
}
