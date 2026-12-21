<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SmsConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesSms;
use Tests\TestCase;

/** PUT|GET|DELETE /api/admin/sms: the landlord's own Africa's Talking account. */
class SmsConnectionApiTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, FakesSms, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
    }

    public function test_connecting_checks_the_details_with_africas_talking(): void
    {
        $this->actingAsAdmin();
        $this->fakeSms();

        $this->getJson('/api/admin/sms')->assertOk()->assertJsonPath('data', null)->assertJsonPath('using', null);

        $this->putJson('/api/admin/sms', ['username' => 'kimsproperties', 'api_key' => 'atsk_secret', 'sender_id' => 'KIMSPROP'])
            ->assertAccepted();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.africastalking.com/version1/user?username=kimsproperties')
            && $r->hasHeader('apiKey', 'atsk_secret'));

        $json = $this->getJson('/api/admin/sms')->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.username', 'kimsproperties')
            ->assertJsonPath('data.sender_id', 'KIMSPROP')
            ->assertJsonPath('data.balance', 'KES 1234.5000')
            ->assertJsonPath('data.sandbox', false)
            ->json('data');

        $this->assertArrayNotHasKey('api_key', $json);
        $this->assertStringNotContainsString('atsk_secret', json_encode($json));
        $token = $this->asKims(fn () => SmsConnection::sole()->webhook_token);
        $this->assertStringEndsWith("/api/webhooks/sms/kims-properties/{$token}", $json['delivery_report_url']);

        // Stored encrypted, and never in the activity log.
        $this->assertStringNotContainsString('atsk_secret', (string) DB::table('sms_connections')->value('api_key'));
        $log = $this->asKims(fn () => AuditLog::query()->where('action', 'sms_connection.submitted')->sole());
        $this->assertStringNotContainsString('atsk_secret', json_encode($log->data));
    }

    public function test_updating_without_the_key_keeps_it_and_sandbox_uses_the_sandbox_api(): void
    {
        $this->actingAsAdmin();
        $this->fakeSms();
        $this->connectSms($this->kims);

        $this->putJson('/api/admin/sms', ['username' => 'Sandbox'])->assertAccepted();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.sandbox.africastalking.com/version1/user')
            && $r->hasHeader('apiKey', 'atsk_test_key_123'));
        $this->getJson('/api/admin/sms')->assertJsonPath('data.sandbox', true)->assertJsonPath('data.username', 'sandbox')->assertJsonPath('data.sender_id', null);
    }

    public function test_rejected_details_are_a_422_and_nothing_is_saved(): void
    {
        $this->actingAsAdmin();
        Http::fake(['*africastalking.com/*' => Http::response('The supplied authentication is invalid', 401)]);

        $this->putJson('/api/admin/sms', ['username' => 'kimsproperties', 'api_key' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('api_key');

        $this->assertSame(0, $this->asKims(fn () => SmsConnection::count()));
    }

    public function test_the_key_is_required_the_first_time(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/admin/sms', ['username' => 'kimsproperties'])->assertUnprocessable()->assertJsonValidationErrors('api_key');
    }

    public function test_disconnecting_keeps_the_details(): void
    {
        $this->actingAsAdmin();
        $this->connectSms($this->kims);

        $this->deleteJson('/api/admin/sms')->assertAccepted();

        $this->getJson('/api/admin/sms')->assertOk()->assertJsonPath('data.status', 'disabled');
    }

    public function test_needs_sms_manage(): void
    {
        $this->actingAsAdmin('caretaker@rentflow.test');

        $this->getJson('/api/admin/sms')->assertForbidden();
        $this->putJson('/api/admin/sms', ['username' => 'x', 'api_key' => 'y'])->assertForbidden();
    }
}
