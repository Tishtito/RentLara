<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\SystemRole;
use App\Mail\InvoiceIssuedMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BalanceExcusal;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\NotificationDelivery;
use App\Models\Payment;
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

/** Excusing what a tenant owes. Seed: House 7-7's 5 Nov bill is 18,500 + 1,000 arrears = 19,500, due 10 Nov. */
class BalanceExcusalTest extends TestCase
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

    public function test_excusing_part_lowers_whats_owed_but_not_billed_or_collected(): void
    {
        $owner = $this->actingAsAdmin();
        $this->runBilling();
        $this->pay('5000');
        $sent = $this->asKims(fn () => NotificationDelivery::count());

        $this->excuse('3000')->assertAccepted();

        $this->assertBalance('11500.00');
        $bill = $this->bill('2026-11-05');
        $this->assertSame(['19500.00', '5000.00', '3000.00', InvoiceStatus::PartiallyPaid], [$bill->total_due, $bill->amount_paid, $bill->amount_excused, $bill->status]);
        $this->assertSame('16500.00', $bill->amountToPay());
        $this->getJson("/api/admin/invoices/{$bill->id}")->assertJsonPath('data.balance_remaining', '11500.00')->assertJsonPath('data.amount_excused', '3000.00');
        $this->getJson('/api/admin/invoices')
            ->assertJsonPath('data.0.balance_remaining', '11500.00')
            ->assertJsonPath('meta.summary.amount_paid', '5000.00')
            ->assertJsonPath('meta.summary.outstanding', '11500.00');

        $this->travelTo('2026-11-14 09:00:00');
        $this->getJson('/api/admin/dashboard')
            ->assertJsonPath('data.cycle.billed', '18500.00')
            ->assertJsonPath('data.cycle.collected', '5000.00')
            ->assertJsonPath('data.arrears.total', '11500.00')
            ->assertJsonPath('data.attention.overdue_bills', ['count' => 1, 'amount' => '11500.00']);

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.amount', '3000.00')
            ->assertJsonPath('data.0.reason', 'Agreed with tenant')
            ->assertJsonPath('data.0.created_by', $owner->name)
            ->assertJsonPath('data.0.undone_at', null);
        $this->assertSame(1, AuditLog::where('action', 'balance_excusal.submitted')->count());
        $this->assertSame([1, $sent], $this->asKims(fn () => [Payment::count(), NotificationDelivery::count()])); // no payment, nothing sent

        // The rest is paid: the bill closes.
        $this->pay('11500');
        $this->assertSame(InvoiceStatus::Paid, $this->bill('2026-11-05')->status);
        $this->assertBalance('0.00');

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/platform/overview')->assertJsonPath('data.balance_outstanding', '0.00');
        $this->getJson("/api/platform/accounts/{$this->kims->id}")->assertJsonPath('data.balance_outstanding', '0.00');
    }

    public function test_the_next_bill_carries_less_and_isnt_reduced_twice(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->excuse('3000')->assertAccepted();
        $this->billDecember();

        $dec = $this->bill('2026-12-05');
        $this->assertSame('16500.00', $dec->balance_brought_forward);
        $this->pay('100');
        $dec = $this->bill('2026-12-05');
        $this->assertSame(['0.00', '100.00'], [$dec->amount_excused, $dec->amount_paid]);
    }

    public function test_excusing_everything_settles_every_open_bill_and_undo_reopens_them(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->billDecember();
        $this->pay('10000'); // linked to December: November still shows 19,500 left
        $balance = $this->asKims(fn () => app(LeaseLedgerService::class)->balance($this->lease));
        $this->travelTo('2026-12-20 09:00:00');

        $this->excuse($balance)->assertAccepted();
        $this->assertBalance('0.00');
        $this->assertSame([InvoiceStatus::Paid, InvoiceStatus::Paid], [$this->bill('2026-11-05')->status, $this->bill('2026-12-05')->status]);
        $this->getJson('/api/admin/dashboard')
            ->assertJsonPath('data.arrears', ['total' => '0.00', 'leases' => 0])
            ->assertJsonPath('data.attention.overdue_bills', ['count' => 0, 'amount' => '0.00']);
        $this->getJson('/api/admin/invoices')->assertJsonPath('meta.summary.outstanding', '0.00');

        $id = $this->asKims(fn () => BalanceExcusal::sole()->id);
        $this->deleteJson($this->url($id))->assertAccepted();
        $this->assertBalance($balance);
        $nov = $this->bill('2026-11-05');
        $this->assertSame([InvoiceStatus::Overdue, '0.00'], [$nov->status, $nov->amount_excused]);
        $this->assertSame(InvoiceStatus::Overdue, $this->bill('2026-12-05')->status);
        $this->assertNotNull($this->getJson($this->url())->json('data.0.undone_at'));

        $this->deleteJson($this->url($id))->assertUnprocessable()->assertJsonValidationErrors('excusal');
        $this->deleteJson($this->url(9999))->assertNotFound();
    }

    public function test_guards_and_moved_out_tenants(): void
    {
        $this->actingAsAdmin();

        $this->postJson($this->url(), [])->assertUnprocessable()->assertJsonValidationErrors(['amount', 'reason']);
        $this->excuse('0')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->excuse('1000.01')->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Moved out, never billed here: the opening 1,000 can still be excused.
        $this->postJson("/api/admin/leases/{$this->lease->id}/end", ['end_date' => '2026-11-04'])->assertAccepted();
        $this->excuse('1000')->assertAccepted();
        $this->assertBalance('0.00');
        $this->excuse('1')->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_rebilling_an_excused_bill_keeps_the_excusal(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->excuse('3000')->assertAccepted();

        $this->postJson("/api/admin/invoices/{$this->firstInvoice()->id}/rebill", ['reason' => 'Wrong price'])->assertAccepted();

        $new = $this->bill('2026-11-05');
        $this->assertSame(['-2000.00', '16500.00'], [$new->balance_brought_forward, $new->total_due]);
        $this->assertBalance('16500.00');
    }

    public function test_the_tenant_only_sees_a_lower_balance(): void
    {
        $this->actingAsAdmin();
        $this->runBilling();
        $this->excuse('3000')->assertAccepted();
        $bill = $this->bill('2026-11-05');

        $this->asKims(function () use ($bill) {
            $mail = new InvoiceIssuedMail($bill->load(['items', 'tenant', 'unit.property', 'account']));
            $mail->assertSeeInHtml('Please pay KES 16,500.00');
            $mail->assertHasSubject("Your bill {$bill->invoice_number} from {$bill->account->name} — KES 16,500.00 due 10 Nov");
        });

        $this->app['auth']->forgetGuards();
        $jane = Tenant::withoutGlobalScopes()->where('email', 'jane@rentflow.test')->firstOrFail();
        $this->actingAs($jane, 'tenant')->getJson('/api/portal/home')->assertOk()
            ->assertJsonPath('homes.0.balance', '16500.00')
            ->assertJsonPath('homes.0.latest_invoice.balance_remaining', '16500.00')
            ->assertJsonMissingPath('homes.0.latest_invoice.amount_excused');
        $this->getJson("/api/portal/invoices/{$bill->id}")->assertOk()->assertJsonMissingPath('data.amount_excused');
        $this->getJson('/api/portal/invoices')->assertOk()->assertJsonMissingPath('data.0.amount_excused');
    }

    public function test_permissions(): void
    {
        $this->actingAsAdmin('caretaker@rentflow.test');
        $this->getJson($this->url())->assertOk();
        $this->excuse('500')->assertForbidden();
        $this->deleteJson($this->url(1))->assertForbidden();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Accountant)->create(['account_id' => $this->kims->id]));
        $this->excuse('500')->assertForbidden();

        $other = Account::factory()->create();
        Sanctum::actingAs(User::factory()->withRole(SystemRole::Owner)->create(['account_id' => $other->id]));
        $this->excuse('500')->assertNotFound();

        Sanctum::actingAs(User::factory()->withRole(SystemRole::Manager)->create(['account_id' => $this->kims->id]));
        $this->excuse('500')->assertAccepted();
        $this->assertBalance('500.00');
    }

    private function url(?int $id = null): string
    {
        return "/api/admin/leases/{$this->lease->id}/balance-excusals".($id ? "/{$id}" : '');
    }

    private function excuse(string $amount)
    {
        return $this->postJson($this->url(), ['amount' => $amount, 'reason' => 'Agreed with tenant']);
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
