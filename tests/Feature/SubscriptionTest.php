<?php

namespace Tests\Feature;

use App\Jobs\GenerateDueInvoices;
use App\Mail\SubscriptionMail;
use App\Models\Account;
use App\Models\AccountSubscription;
use App\Models\BillingRun;
use App\Models\SubscriptionChange;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\TestCase;

/** Landlord subscriptions: own price and dates per landlord, view only once ended, renewals. */
class SubscriptionTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, RefreshDatabase;

    private const PROPERTY = ['name' => 'New Court', 'address' => 'Ngong Road', 'town' => 'Nairobi'];

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims(); // today = 5 Nov 2026
        Mail::fake();
        $this->super = User::factory()->superAdmin()->create();
    }

    private function subscribe(string $endsOn, array $with = []): AccountSubscription
    {
        return AccountSubscription::create(['account_id' => $this->kims->id, 'price' => '5000', 'period_months' => 1, 'starts_on' => '2026-01-01', 'ends_on' => $endsOn, 'grace_days' => 7, ...$with]);
    }

    private function url(string $path = ''): string
    {
        return "/api/platform/accounts/{$this->kims->id}/subscription{$path}";
    }

    private function body(array $with = []): array
    {
        return ['price' => '5000', 'period_months' => 1, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'grace_days' => 7, ...$with];
    }

    private function renewal(array $with = []): array
    {
        return ['price' => '5000', 'starts_on' => '2026-11-11', 'ends_on' => '2026-12-10', 'expected_ends_on' => '2026-11-10', ...$with];
    }

    public function test_a_landlord_without_a_subscription_is_not_limited(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/admin/user')->assertJsonPath('user.subscription.state', 'none');
        $this->postJson('/api/admin/properties', self::PROPERTY)->assertAccepted();
    }

    /** Ends 31 Dec with 7 days' grace: full access through 7 Jan, view only from 8 Jan (Nairobi time). */
    #[DataProvider('days')]
    public function test_state_on_each_day(string $nowUtc, string $state, bool $trial = false): void
    {
        $this->subscribe('2026-12-31', ['is_trial' => $trial]);
        Carbon::setTestNow($nowUtc);

        $this->assertSame($state, app(SubscriptionService::class)->state($this->kims->id)->state);
    }

    public static function days(): array
    {
        return [
            'well before' => [Carbon::parse('2026-11-05 10:00', 'Africa/Nairobi')->utc()->toDateTimeString().' UTC', 'active'],
            'trial' => ['2026-11-05 10:00:00 UTC', 'trial', true],
            'last day' => ['2026-12-31 20:59:00 UTC', 'active'], // 23:59 in Nairobi
            'day after' => ['2026-12-31 21:00:00 UTC', 'grace'], // midnight in Nairobi
            'last grace day' => ['2027-01-07 20:59:00 UTC', 'grace'],
            'view only' => ['2027-01-07 21:00:00 UTC', 'ended'],
        ];
    }

    public function test_ended_is_view_only_for_the_landlords_staff(): void
    {
        $this->subscribe('2026-10-20');
        $this->actingAsAdmin();

        $this->getJson('/api/admin/user')->assertOk()->assertJsonPath('user.subscription.state', 'ended');
        $this->getJson('/api/admin/dashboard')->assertOk();
        $this->getJson('/api/admin/tenants')->assertOk();
        $this->postJson('/api/admin/properties', self::PROPERTY)->assertStatus(402)->assertJsonPath('code', 'subscription_ended');
        $this->putJson('/api/admin/account/billing', [])->assertStatus(402);
        $this->postJson('/api/admin/billing-runs', [])->assertStatus(402);
        $this->deleteJson('/api/admin/whatsapp')->assertStatus(402);
        // Their own login still works (422 = reached the form).
        $this->putJson('/api/admin/auth/password', [])->assertUnprocessable();
    }

    public function test_logins_super_admins_and_tenants_are_not_limited(): void
    {
        $this->subscribe('2026-10-20');

        $token = $this->postJson('/api/admin/auth/token', ['email' => 'landlord@rentflow.test', 'password' => 'password'])->assertOk()->json('token');
        $this->postJson('/api/admin/properties', self::PROPERTY, ['Authorization' => "Bearer {$token}"])->assertStatus(402);

        $this->app['auth']->forgetGuards();
        $tenant = $this->postJson('/api/portal/auth/token', ['identifier' => 'jane@rentflow.test', 'password' => 'password'])->assertOk()->json('token');
        $this->getJson('/api/portal/home', ['Authorization' => "Bearer {$tenant}"])->assertOk();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->super);
        $this->postJson('/api/admin/properties', self::PROPERTY, ['X-Account-Id' => (string) $this->kims->id])->assertAccepted();
    }

    public function test_ended_landlords_are_not_billed_until_renewed(): void
    {
        $sub = $this->subscribe('2026-10-20');

        dispatch_sync(new GenerateDueInvoices);
        $this->runBilling();
        $this->assertSame(0, BillingRun::withoutGlobalScopes()->count());

        Sanctum::actingAs($this->super);
        $this->getJson("/api/platform/accounts/{$this->kims->id}")->assertJsonPath('data.subscription.leases_behind', 1)
            // Already view only, so the next period starts today.
            ->assertJsonPath('data.subscription.next_period', ['starts_on' => '2026-11-05', 'ends_on' => '2026-12-04']);
        $this->postJson($this->url('/renewals'), $this->renewal(['starts_on' => '2026-11-05', 'ends_on' => '2026-12-04', 'expected_ends_on' => '2026-10-20']))->assertAccepted();

        $this->assertSame('2026-12-04', $sub->fresh()->ends_on->toDateString());
        dispatch_sync(new GenerateDueInvoices);
        $this->assertSame('18500.00', $this->firstInvoice()->current_charges);

        $this->actingAsAdmin();
        $this->postJson('/api/admin/properties', self::PROPERTY)->assertAccepted();
    }

    public function test_a_landlord_still_in_grace_has_full_access_and_is_billed(): void
    {
        $this->subscribe('2026-11-01');
        $this->runBilling();
        $this->assertNotNull($this->firstInvoice());

        $this->actingAsAdmin();
        $this->postJson('/api/admin/properties', self::PROPERTY)->assertAccepted();
    }

    public function test_super_admins_give_each_landlord_their_own_price_and_dates(): void
    {
        $other = Account::factory()->create();
        Sanctum::actingAs($this->super);

        $this->putJson($this->url(), $this->body())->assertAccepted();
        $this->putJson("/api/platform/accounts/{$other->id}/subscription", $this->body(['price' => '1500.50', 'period_months' => 12, 'ends_on' => '2027-10-31', 'grace_days' => 0]))->assertAccepted();
        $this->putJson($this->url(), $this->body(['price' => '6000', 'ends_on' => '2026-12-15', 'note' => 'Two weeks extra']))->assertAccepted();

        $this->assertSame(['6000.00', '1500.50'], AccountSubscription::orderBy('account_id')->pluck('price')->all());
        $this->getJson("/api/platform/accounts/{$this->kims->id}")->assertOk()
            ->assertJsonPath('data.subscription.ends_on', '2026-12-15')
            ->assertJsonPath('data.subscription.view_only_from', '2026-12-23')
            ->assertJsonPath('data.subscription.history.0.type', 'edited')
            ->assertJsonPath('data.subscription.history.0.note', 'Two weeks extra')
            ->assertJsonPath('data.subscription.history.0.by', $this->super->name)
            ->assertJsonPath('data.subscription.history.1.type', 'set');
        Mail::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'subscription.submitted', 'account_id' => $this->kims->id]);

        // Removing it lifts every limit; the history stays.
        $this->deleteJson($this->url())->assertAccepted();
        $this->assertSame('none', app(SubscriptionService::class)->state($this->kims->id)->state);
        $this->assertSame('removed', SubscriptionChange::where('account_id', $this->kims->id)->latest('id')->value('type'));
    }

    public function test_bad_values_are_refused(): void
    {
        Sanctum::actingAs($this->super);

        $this->putJson($this->url(), $this->body(['price' => null]))->assertJsonValidationErrors('price');
        $this->putJson($this->url(), $this->body(['price' => '-1']))->assertJsonValidationErrors('price');
        $this->putJson($this->url(), $this->body(['ends_on' => '2026-10-31']))->assertJsonValidationErrors('ends_on');
        $this->putJson($this->url(), $this->body(['period_months' => 0, 'grace_days' => -1]))->assertJsonValidationErrors(['period_months', 'grace_days']);
        $this->putJson($this->url(), $this->body(['price' => null, 'is_trial' => true]))->assertAccepted();
        $this->putJson($this->url(), $this->body(['price' => '0']))->assertAccepted();
        $this->putJson('/api/platform/accounts/99999/subscription', $this->body())->assertNotFound();
    }

    public function test_landlords_cannot_change_subscriptions(): void
    {
        $this->subscribe('2026-11-10');
        $this->actingAsAdmin();

        $this->putJson($this->url(), $this->body(['price' => '0']))->assertForbidden();
        $this->postJson($this->url('/renewals'), $this->renewal())->assertForbidden();
        $this->deleteJson($this->url())->assertForbidden();
    }

    public function test_renewing_early_adds_to_the_end_and_only_goes_through_once(): void
    {
        $sub = $this->subscribe('2026-11-10', ['is_trial' => true]);
        Sanctum::actingAs($this->super);

        $this->getJson("/api/platform/accounts/{$this->kims->id}")
            ->assertJsonPath('data.subscription.next_period', ['starts_on' => '2026-11-11', 'ends_on' => '2026-12-10']);

        $this->postJson($this->url('/renewals'), $this->renewal(['price' => '4500', 'reference' => 'SKJ123']))->assertAccepted();
        $this->postJson($this->url('/renewals'), $this->renewal(['price' => '4500']))->assertJsonValidationErrors('expected_ends_on');

        $sub->refresh();
        $this->assertSame('2026-12-10', $sub->ends_on->toDateString());
        $this->assertFalse($sub->is_trial);
        $this->assertSame('5000.00', $sub->price); // the discount was for this renewal only
        $this->assertSame('4500.00', SubscriptionChange::where('type', 'renewed')->sole()->price);
        Mail::assertSent(SubscriptionMail::class, collect([$this->kims->email, 'landlord@rentflow.test'])->filter()->unique()->count());

        $this->postJson($this->url('/renewals'), $this->renewal(['expected_ends_on' => '2026-12-10']))->assertJsonValidationErrors('ends_on');
    }

    public function test_renewing_needs_a_subscription(): void
    {
        Sanctum::actingAs($this->super);
        $this->postJson($this->url('/renewals'), $this->renewal())->assertJsonValidationErrors('subscription');
    }

    public function test_new_landlords_start_on_a_trial_unless_they_pay_from_the_start(): void
    {
        $this->postJson('/api/admin/auth/register', ['business_name' => 'Mwangi Homes', 'name' => 'Peter Mwangi', 'email' => 'peter@example.com', 'phone' => '0712345678', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'terms' => true])->assertAccepted();

        Sanctum::actingAs($this->super);
        $account = ['owner_name' => 'Tom', 'business_name' => 'Tom Homes', 'owner_email' => 'tom@example.com'];
        $this->postJson('/api/platform/accounts', $account)->assertAccepted();
        $this->postJson('/api/platform/accounts', [...$account, 'business_name' => 'Ann Homes', 'owner_email' => 'ann@example.com', 'subscription_price' => '9000', 'subscription_months' => 3])->assertAccepted();
        $this->postJson('/api/platform/accounts', [...$account, 'owner_email' => 'x@example.com', 'subscription_price' => '9000'])->assertJsonValidationErrors('subscription_months');

        $subs = AccountSubscription::with('account')->get()->keyBy('account.name');
        foreach (['Mwangi Homes', 'Tom Homes'] as $name) {
            $this->assertTrue($subs[$name]->is_trial);
            $this->assertSame('2026-12-05', $subs[$name]->ends_on->toDateString());
        }
        $this->assertFalse($subs['Ann Homes']->is_trial);
        $this->assertSame('9000.00', $subs['Ann Homes']->price);
        $this->assertSame('2027-02-04', $subs['Ann Homes']->ends_on->toDateString());
    }

    public function test_owners_see_their_subscription_and_other_staff_only_its_state(): void
    {
        $this->subscribe('2026-11-10');

        $this->actingAsAdmin();
        $this->getJson('/api/admin/subscription')->assertOk()->assertJsonPath('data.price', '5000.00')->assertJsonPath('data.ending_soon', true);

        $this->actingAsAdmin('caretaker@rentflow.test');
        $this->getJson('/api/admin/subscription')->assertForbidden();
        $this->getJson('/api/admin/user')->assertJsonPath('user.subscription.days_left', 5)->assertJsonMissingPath('user.subscription.price');
    }

    public function test_the_platform_lists_and_counts_subscriptions(): void
    {
        $this->subscribe('2026-10-20');
        Account::factory()->create();
        Sanctum::actingAs($this->super);

        $this->getJson('/api/platform/overview')->assertJsonPath('data.attention.subscriptions_ended', 1)->assertJsonPath('data.attention.subscriptions_ending_soon', 0);
        $this->getJson('/api/platform/accounts?subscription=ended')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.subscription.state', 'ended');
        $this->getJson('/api/platform/accounts?subscription=none')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/platform/accounts?subscription=ending_soon')->assertJsonPath('meta.total', 0);
    }
}
