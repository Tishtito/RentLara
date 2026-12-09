<?php

namespace Tests\Feature;

use App\Jobs\SendSubscriptionNotices;
use App\Mail\SubscriptionMail;
use App\Models\AccountSubscription;
use App\Models\SubscriptionNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\BillsKimsProperties;
use Tests\TestCase;

/** Emails to landlords when their subscription is ending, has ended or is renewed. */
class SubscriptionNoticesTest extends TestCase
{
    use BillsKimsProperties, RefreshDatabase;

    private AccountSubscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
        $this->kims->update(['email' => 'office@kims.test']);
        $this->sub = AccountSubscription::create(['account_id' => $this->kims->id, 'price' => '5000', 'period_months' => 1, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'grace_days' => 7]);
    }

    private function runOn(string $date): void
    {
        Carbon::setTestNow(Carbon::parse("{$date} 08:00", 'Africa/Nairobi')->utc());
        dispatch_sync(new SendSubscriptionNotices);
    }

    /** @return list<string> */
    private function types(): array
    {
        return SubscriptionNotice::orderBy('id')->pluck('type')->all();
    }

    public function test_every_notice_goes_out_once_on_its_day(): void
    {
        for ($day = Carbon::parse('2026-12-10'); $day->lte('2027-01-20'); $day->addDay()) {
            $this->runOn($day->toDateString());
            $this->runOn($day->toDateString());
        }

        $sent = SubscriptionNotice::where('status', 'sent')->orderBy('id')->get()->mapWithKeys(fn ($n) => [$n->type => $n->sent_at->setTimezone('Africa/Nairobi')->toDateString()])->all();
        $this->assertSame([
            'ending_14' => '2026-12-17', 'ending_7' => '2026-12-24', 'ending_1' => '2026-12-30',
            'ends_today' => '2026-12-31', 'grace' => '2027-01-01', 'view_only' => '2027-01-08',
        ], $sent);
        // Each to the account's email and the owner.
        Mail::assertSent(SubscriptionMail::class, 12);
        Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->hasTo('office@kims.test'));
        Mail::assertSent(SubscriptionMail::class, fn ($m) => $m->hasTo('landlord@rentflow.test'));
        Mail::assertNotSent(SubscriptionMail::class, fn ($m) => $m->hasTo('caretaker@rentflow.test'));
    }

    public function test_missed_days_send_only_the_latest_notice(): void
    {
        $this->runOn('2026-12-29'); // 14- and 7-day reminders were missed

        $this->assertSame(['ending_7'], $this->types());
    }

    public function test_an_address_used_twice_gets_one_email(): void
    {
        $this->kims->update(['email' => 'Landlord@Rentflow.test']);
        $this->runOn('2026-12-31');

        Mail::assertSent(SubscriptionMail::class, 1);
    }

    public function test_a_new_end_date_starts_the_reminders_again(): void
    {
        $this->runOn('2026-12-30');
        $this->sub->update(['ends_on' => '2027-01-31']);
        $this->runOn('2026-12-31');
        $this->assertSame(['ending_1'], $this->types());

        $this->runOn('2027-01-30');
        $this->assertSame(['ending_1', 'ending_1'], $this->types());
    }

    public function test_suspended_landlords_get_no_ending_notices(): void
    {
        $this->kims->update(['status' => 'suspended']);
        $this->runOn('2026-12-31');

        $this->assertSame([], $this->types());
    }

    public function test_a_renewal_emails_the_landlord_the_amount_and_dates(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/platform/accounts/{$this->kims->id}/subscription/renewals", ['price' => '4500', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'expected_ends_on' => '2026-12-31', 'reference' => 'SKJ123'])->assertAccepted();

        Mail::assertSent(SubscriptionMail::class, function (SubscriptionMail $m) {
            $m->assertSeeInHtml('4,500.00');
            $m->assertSeeInHtml('SKJ123');

            return $m->envelope()->subject === 'Your Rentflow subscription is renewed until 31 January 2027';
        });
    }

    public function test_each_email_says_what_happens_next(): void
    {
        foreach (['ending_14' => 'You&#039;ll keep full access until <strong>7 January 2027</strong>', 'ends_today' => '5,000.00', 'grace' => 'full access until <strong>7 January 2027</strong>', 'view_only' => 'now <strong>view only</strong>'] as $type => $text) {
            $notice = SubscriptionNotice::create(['account_id' => $this->kims->id, 'type' => $type, 'ends_on' => '2026-12-31', 'dedupe_key' => $type])->load('account');
            $html = html_entity_decode((new SubscriptionMail($notice, $this->sub))->render(), ENT_QUOTES);
            $this->assertStringContainsString(strip_tags(html_entity_decode($text, ENT_QUOTES)), strip_tags($html));
        }
    }

    public function test_a_failed_email_is_recorded_and_sent_again_only_to_who_missed_it(): void
    {
        $fails = true;
        $reached = [];
        Mail::shouldReceive('to')->andReturnUsing(function (string $email) use (&$fails, &$reached) {
            return new class($email, $fails, $reached)
            {
                public function __construct(private string $email, private bool &$fails, private array &$reached) {}

                public function send(): void
                {
                    if ($this->fails && $this->email === 'landlord@rentflow.test') {
                        throw new TransportException('Expected response code "250" but got code "550", with message "550 5.1.1 mailbox unavailable"');
                    }
                    $this->reached[] = $this->email;
                }
            };
        });

        $this->runOn('2026-12-31');
        $notice = SubscriptionNotice::sole();
        $this->assertSame('failed', $notice->status);
        $this->assertStringContainsString('mailbox unavailable', $notice->error);
        $this->assertSame(['office@kims.test'], $notice->sent_to);

        $fails = false;
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $url = "/api/platform/accounts/{$this->kims->id}/subscription/notices/{$notice->id}/resend";
        $this->postJson($url)->assertAccepted();
        $this->assertSame(['office@kims.test', 'landlord@rentflow.test'], $reached);
        $this->assertSame('sent', $notice->fresh()->status);

        // Once the dates change the old email would be wrong.
        $this->sub->update(['ends_on' => '2027-03-31']);
        $this->postJson($url)->assertJsonValidationErrors('notice');
        $this->postJson("/api/platform/accounts/99999/subscription/notices/{$notice->id}/resend")->assertNotFound();
    }
}
