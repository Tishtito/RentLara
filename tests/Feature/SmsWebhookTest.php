<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\NotificationDelivery;
use App\Models\SentMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BillsKimsProperties;
use Tests\Concerns\FakesSms;
use Tests\TestCase;

/** Africa's Talking delivery reports: POST /api/webhooks/sms/{slug}/{token}. */
class SmsWebhookTest extends TestCase
{
    use BillsKimsProperties, FakesSms, RefreshDatabase;

    private NotificationDelivery $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
        $this->connectSms($this->kims);
        $this->fakeSms();
        $this->runBilling();
        $this->sms = $this->asKims(fn () => NotificationDelivery::where('channel', 'sms')->sole());
    }

    public function test_success_marks_it_delivered_and_never_goes_back(): void
    {
        $this->report(['status' => 'Success'])->assertOk();
        $this->assertSame('delivered', $this->sms->fresh()->status);
        $this->assertSame('delivered', $this->asKims(fn () => SentMessage::where('channel', 'sms')->sole()->status));

        $this->report(['status' => 'Buffered'])->assertOk();
        $this->assertSame('delivered', $this->sms->fresh()->status);
    }

    public function test_failure_keeps_the_reason(): void
    {
        $this->report(['status' => 'Failed', 'failureReason' => 'AbsentSubscriber'])->assertOk();

        $sms = $this->sms->fresh();
        $this->assertSame('failed', $sms->status);
        $this->assertSame("Africa's Talking: SMS Failed (Absent Subscriber)", $sms->error);
    }

    public function test_a_wrong_token_or_another_landlord_is_refused(): void
    {
        $this->postJson('/api/webhooks/sms/kims-properties/wrong-token', ['id' => 'ATXid_abc123', 'status' => 'Success'])->assertNotFound();

        $other = Account::factory()->create(['slug' => 'other-landlord']);
        $this->connectSms($other, ['webhook_token' => 'other-token']);
        $this->post('/api/webhooks/sms/other-landlord/other-token', ['id' => 'ATXid_abc123', 'status' => 'Success'])->assertOk();

        $this->assertSame('sent', $this->sms->fresh()->status);
    }

    private function report(array $fields)
    {
        // Africa's Talking posts form fields.
        return $this->post('/api/webhooks/sms/kims-properties/sms-report-token', $fields + [
            'id' => 'ATXid_abc123', 'phoneNumber' => '+254712345678', 'networkCode' => '63902', 'retryCount' => '0',
        ]);
    }
}
