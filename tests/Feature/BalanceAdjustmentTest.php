<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\SystemRole;
use App\Mail\InvoiceIssuedMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BalanceAdjustment;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\NotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\LeaseLedgerService;
use App\Services\Meters\MeterReadingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\BillsKimsProperties;
use Tests\TestCase;

/**
 * Adding arrears to / taking them off a tenant's balance by hand. Seed: House 7-7 has 1,000 opening arrears; its
 * 5 Nov bill is 18,500 + 1,000 arrears = 19,500, due 10 Nov.
 */
class BalanceAdjustmentTest extends TestCase
{
    use ActsAsAdmin, BillsKimsProperties, RefreshDatabase;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedKims();
        Mail::fake();
        $this->lease = $this->asKims(fn () => Lease::firstOrFail());
    }

    public function test_adding_arrears_before_the_first_bill_reaches_it(): void
    {
        $owner = $this->actingAsAdmin();

        $this->adjust('2500')->assertAccepted();
        $this->assertBalance('3500.00');
        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.amount', '2500.00')
            ->assertJsonPath('data.0.reason', 'Forgot at move-in')
            ->assertJsonPath('data.0.created_by', $owner->name)
            ->assertJsonPath('data.0.undone_at', null);
        $this->assertSame(1, AuditLog::where('action', 'balance_adjustment.submitted')->count());

        $this->runBilling();
        $nov = $this->bill('2026-11-05');
        $this->assertSame(['3500.00', '22000.00'], [$nov->balance_brought_forward, $nov->total_due]);
        $this->assertBalance('22000.00');
    }

    public function test_adding_after_a_bill_leaves_it_alone_and_shows_on_the_next(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $sent = $this->asKims(fn () => NotificationDelivery::count());

        $this->adjust('2000')->assertAccepted();

        $nov = $this->bill('2026-11-05');
        $this->assertSame(['19500.00', '0.00', InvoiceStatus::Issued], [$nov->total_due, $nov->amount_excused, $nov->status]);
        $this->assertBalance('21500.00');
        $this->assertSame($sent, $this->asKims(fn () => NotificationDelivery::count())); // tenant not messaged

        $this->pay('19500');
        $this->assertSame(InvoiceStatus::Paid, $this->bill('2026-11-05')->status);
        $this->assertBalance('2000.00');

        $this->billDecember();
        $this->assertSame('2000.00', $this->bill('2026-12-05')->balance_brought_forward);
    }

    public function test_taking_off_lowers_open_bills_like_an_excusal(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();

        $this->adjust('-1000')->assertAccepted(); // opening arrears were wrong
        $this->assertBalance('18500.00');
        $nov = $this->bill('2026-11-05');
        $this->assertSame(['19500.00', '1000.00', '18500.00'], [$nov->total_due, $nov->amount_excused, $nov->amountToPay()]);

        // Taking off everything settles the bill; undo reopens it.
        $this->adjust('-18500')->assertAccepted();
        $this->assertBalance('0.00');
        $this->assertSame(InvoiceStatus::Paid, $this->bill('2026-11-05')->status);

        $id = $this->asKims(fn () => BalanceAdjustment::latest('id')->firstOrFail()->id);
        $this->deleteJson($this->url($id))->assertAccepted();
        $this->assertBalance('18500.00');
        $this->assertSame(InvoiceStatus::Issued, $this->bill('2026-11-05')->status);
        $this->assertNotNull($this->getJson($this->url())->json('data.0.undone_at'));
        $this->assertSame(1, AuditLog::where('action', 'balance_adjustment_undo.requested')->count());

        $this->deleteJson($this->url($id))->assertUnprocessable()->assertJsonValidationErrors('adjustment');
        $this->deleteJson($this->url(9999))->assertNotFound();
    }

    public function test_undoing_an_addition(): void
    {
        $this->actingAsAdmin();
        $this->adjust('2500')->assertAccepted();
        $id = $this->asKims(fn () => BalanceAdjustment::sole()->id);

        $this->deleteJson($this->url($id))->assertAccepted();
        $this->assertBalance('1000.00');
    }

    public function test_guards_and_moved_out_tenants(): void
    {
        $this->actingAsAdmin();

        $this->postJson($this->url(), [])->assertUnprocessable()->assertJsonValidationErrors(['amount', 'reason']);
        $this->adjust('0')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust('abc')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust('-1000.01')->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->postJson("/api/admin/leases/{$this->lease->id}/end", ['end_date' => '2026-11-04'])->assertAccepted();
        $this->adjust('-1000')->assertAccepted();
        $this->assertBalance('0.00');
        $this->adjust('-1')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust('300.50')->assertAccepted();
        $this->assertBalance('300.50');
    }

    public function test_lists_dashboard_platform_and_tenant_see_the_new_balance(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->adjust('2000')->assertAccepted();

        $this->getJson('/api/admin/dashboard')->assertJsonPath('data.arrears.total', '21500.00');

        $this->app['auth']->forgetGuards();
        $jane = Tenant::withoutGlobalScopes()->where('email', 'jane@rentflow.test')->firstOrFail();
        $this->actingAs($jane, 'tenant')->getJson('/api/portal/home')->assertOk()
            ->assertJsonPath('homes.0.balance', '21500.00');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/platform/overview')->assertJsonPath('data.balance_outstanding', '21500.00');
        $this->getJson("/api/platform/accounts/{$this->kims->id}")->assertJsonPath('data.balance_outstanding', '21500.00');
    }

    public function test_the_bill_note_shows_on_the_next_bill_only_and_the_reason_never(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->adjust('2000', 'Water arrears for Aug 2026')->assertAccepted();
        $this->getJson($this->url())->assertJsonPath('data.0.bill_note', 'Water arrears for Aug 2026')->assertJsonPath('data.0.billed_invoice', null);

        $this->billDecember();
        $dec = $this->bill('2026-12-05');
        $this->assertSame([['amount' => '2000.00', 'note' => 'Water arrears for Aug 2026']], $dec->arrears_notes);
        $this->assertSame([], $this->bill('2026-11-05')->arrears_notes ?? []);
        $this->getJson($this->url())->assertJsonPath('data.0.billed_invoice.id', $dec->id);

        $this->asKims(function () use ($dec) {
            $mail = new InvoiceIssuedMail($dec->load(['items', 'tenant', 'unit.property', 'account']));
            $mail->assertSeeInHtml('Includes 2,000.00: Water arrears for Aug 2026');
            $mail->assertDontSeeInHtml('Forgot at move-in');
        });

        $this->app['auth']->forgetGuards();
        $jane = Tenant::withoutGlobalScopes()->where('email', 'jane@rentflow.test')->firstOrFail();
        $this->actingAs($jane, 'tenant')->getJson("/api/portal/invoices/{$dec->id}")->assertOk()
            ->assertJsonPath('data.arrears_notes', [['amount' => '2000.00', 'note' => 'Water arrears for Aug 2026']])
            ->assertDontSee('Forgot at move-in');
    }

    public function test_no_note_for_reductions_blank_notes_or_undone_additions(): void
    {
        $this->actingAsAdmin();
        $this->adjust('-500', 'Should not show')->assertAccepted();
        $this->adjust('700', '  ')->assertAccepted();
        $this->adjust('900', 'Undone before billing')->assertAccepted();
        $this->assertSame([null, null], $this->asKims(fn () => BalanceAdjustment::orderBy('id')->take(2)->pluck('bill_note')->all()));
        $undo = $this->asKims(fn () => BalanceAdjustment::latest('id')->firstOrFail()->id);
        $this->deleteJson($this->url($undo))->assertAccepted();

        $this->runBilling();
        $nov = $this->bill('2026-11-05');
        $this->assertSame('1200.00', $nov->balance_brought_forward);
        $this->assertNull($nov->arrears_notes);
    }

    public function test_undoing_after_the_bill_keeps_the_note_on_it(): void
    {
        $this->actingAsAdmin();
        $this->adjust('2500', 'Arrears from before Rentflow')->assertAccepted();
        $this->runBilling();
        $id = $this->asKims(fn () => BalanceAdjustment::sole()->id);

        $this->deleteJson($this->url($id))->assertAccepted();
        $this->assertSame([['amount' => '2500.00', 'note' => 'Arrears from before Rentflow']], $this->bill('2026-11-05')->arrears_notes);
    }

    public function test_a_rebilled_bill_shows_the_note_again(): void
    {
        $this->actingAsAdmin();
        $this->adjust('2500', 'Arrears from before Rentflow')->assertAccepted();
        $this->runBilling();
        $old = $this->bill('2026-11-05');

        $this->postJson("/api/admin/invoices/{$old->id}/rebill", ['reason' => 'Wrong price'])->assertAccepted();

        $new = $this->bill('2026-11-05');
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame([['amount' => '2500.00', 'note' => 'Arrears from before Rentflow']], $new->arrears_notes);
        $this->assertSame($new->id, $this->asKims(fn () => BalanceAdjustment::sole()->billed_invoice_id));
    }

    public function test_a_bill_with_no_arrears_left_shows_no_note_and_later_bills_dont_repeat_it(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->adjust('2000', 'Water arrears for Aug 2026')->assertAccepted();
        $this->pay('21500'); // everything, the added arrears too

        $this->billDecember();
        $dec = $this->bill('2026-12-05');
        $this->assertSame(['0.00', null], [$dec->balance_brought_forward, $dec->arrears_notes]);
        $this->assertSame($dec->id, $this->asKims(fn () => BalanceAdjustment::sole()->billed_invoice_id));
    }

    public function test_permissions(): void
    {
        $this->actingAsAdmin('caretaker@rentflow.test');
        $this->getJson($this->url())->assertOk();
        $this->adjust('500')->assertForbidden();
        $this->deleteJson($this->url(1))->assertForbidden();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Accountant)->create(['account_id' => $this->kims->id]));
        $this->adjust('500')->assertForbidden();

        $other = Account::factory()->create();
        Sanctum::actingAs(User::factory()->withRole(SystemRole::Owner)->create(['account_id' => $other->id]));
        $this->adjust('500')->assertNotFound();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Manager)->create(['account_id' => $this->kims->id]));
        $this->adjust('500')->assertAccepted();
        $this->assertBalance('1500.00');
    }

    private function url(?int $id = null): string
    {
        return "/api/admin/leases/{$this->lease->id}/balance-adjustments".($id ? "/{$id}" : '');
    }

    private function adjust(string $amount, ?string $billNote = null)
    {
        return $this->postJson($this->url(), ['amount' => $amount, 'reason' => 'Forgot at move-in', 'bill_note' => $billNote]);
    }

    private function pay(string $amount): void
    {
        $this->postJson('/api/admin/payments', ['lease_id' => $this->lease->id, 'amount' => $amount, 'method' => 'cash', 'paid_at' => now()->subHour()->toDateTimeString()])->assertAccepted();
    }

    private function assertBalance(string $expected): void
    {
        $ledger = app(LeaseLedgerService::class);
        $this->assertSame([$expected, $expected], $this->asKims(fn () => [$ledger->balance($this->lease), $ledger->balances([$this->lease])[$this->lease->id]]));
    }

    private function bill(string $periodStart): Invoice
    {
        return $this->asKims(fn () => Invoice::where('lease_id', $this->lease->id)->where('status', '!=', InvoiceStatus::Void)->whereDate('period_start', $periodStart)->sole());
    }

    private function billDecember(): void
    {
        $this->asKims(function () {
            foreach (['electricity' => '200', 'water' => '80'] as $code => $value) {
                app(MeterReadingService::class)->record(Meter::where('unit_id', $this->lease->unit_id)->where('charge_code', $code)->firstOrFail(), CarbonImmutable::parse('2026-12-04'), $value);
            }
        });
        Carbon::setTestNow('2026-12-05 06:00:00');
        $this->runBilling('2026-12-05');
    }
}
