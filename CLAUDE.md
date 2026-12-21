# Rentflow — Rental Management System

Multi-landlord rental management SaaS for Kenya. Landlords manage properties, units, tenants and
monthly bills; tenants view bills and payments in a separate portal. The first landlord account is
Kims Properties (`Database\Seeders\KimsPropertiesSeeder`).

- **Backend (this repo):** Laravel 13, PHP 8.3+, Sanctum SPA auth, MySQL 8 / MariaDB for dev, SQLite in-memory for tests
- **Frontends:** `../frontend`, a pnpm + Turborepo monorepo: `apps/admin` (:5173) and `apps/portal` (:5174), React + TypeScript,
  shared packages `@rentflow/ui|api|core|config` (see `../frontend/CLAUDE.md`)
- **Currency/locale:** KES, Africa/Nairobi (per account), phone numbers in E.164 (+2547…)
- **Installed but not used yet:** Horizon (needs Redis), Socialite, Folio

Design notes: `docs/SCHEMA.md` (tables, ERD, billing logic) and `docs/SETUP.md` (how the config is wired).

## Two portals, two guards

- **Admin portal** — `users` table, `web`/Sanctum guard, routes under `api/admin` with `auth:sanctum` + `actor:user` + `account`.
  `users.role` (`App\Enums\UserRole`) is only `super_admin` (no account, sees all) or `staff`; what staff may do comes
  from Spatie roles + permissions per account (see decision #4).
- **Tenant portal** — `tenants` table, `tenant` guard (provider `accountless-eloquent`), routes under
  `api/portal` with `auth:tenant,sanctum` + `actor:tenant` + `account` (cookie session on the web, API token
  in the Android/iOS apps). Login with email OR national ID + password.
- **`actor` middleware** (`EnsureActor`) keeps each portal to its own login type: a tenant's token can't reach
  `api/admin`, an admin token/session can't act as a tenant (both 401). Add it to any new route group.
- **API tokens** (`App\Models\PersonalAccessToken`, abilities `admin` / `portal`) load their owner without the
  account scope, because the token is what establishes the account. CORS (`config/cors.php`,
  `CORS_ALLOWED_ORIGINS`) allows the app origins `https://localhost` + `capacitor://localhost`; never put bare
  `localhost` in `SANCTUM_STATEFUL_DOMAINS`.
  Landlord creates the tenant and sends an invitation link (`tenant_auth_tokens`); the tenant sets a password from it.

## Confirmed decisions — do not change without asking

1. **Tenants are scoped per landlord account.** A person renting from two landlords has two
   `tenants` rows. `TenantService::findForPortalLogin()` returns all matches; the login UI asks which landlord.
2. **Rates are versioned, never edited.** `charge_rates` rows are frozen once created (only
   `effective_to` may change). Change a price with `ChargeRateService::change()`. Unit-level rows override
   property-wide ones (`ChargeRateService::resolve()`).
3. **Arrears are a running balance per lease:**
   `opening_balance + Σ invoices.current_charges (not void) − Σ confirmed payments − Σ excused balances (not undone)
   + Σ arrears adjustments (signed, not undone)` (adjustments added 18 Dec 2026)
   (`LeaseLedgerService::balance()`). Each new bill snapshots it into `invoices.balance_brought_forward`.
4. **Authorization = Spatie roles/permissions per landlord account** (teams, key `account_id`; `CurrentAccount` is the
   team resolver). Permissions are the `App\Enums\Permission` catalogue (`php artisan permissions:sync`). Built-in role
   templates (`App\Enums\SystemRole`: Owner locked/all, Manager, Caretaker, Accountant) have `account_id` NULL and are
   edited only by super admins; landlords (`roles.manage`) make their own roles. Policies check `$user->can(Permission::X->value)`;
   property scope = `properties.view_all`, else only properties where `caretaker_id` = them (`Services\Properties\Visibility`).
   Every account keeps an active Owner; nobody changes their own roles or suspends/removes themselves.
5. **Billing day, not a rolling cycle.** Each lease bills on one day of the month (1–28): its unit's `billing_day`, else its
   property's, else `accounts.billing_day` (default 5) — `LeaseService::billingDayForUnit()` (per property/unit added 28 Oct 2026).
   Monthly bill = rent + fixed charges for the coming month (billing day → day before the next) + metered usage up to
   the billing day + arrears. Changing a day moves running leases to the first new day on or after their next bill; that
   bill also charges the days in between (`rent_adjustment` line, rent × days ÷ 30, `BillingCalendar::gapRent`).
6. **Move-in bill = deposit + prorated rent**: rent × days(move-in → next billing day) ÷ **30** (always 30), rounded to
   the shilling, max one month; moving in on the billing day = a full month. The landlord must choose per
   new tenant (`lease.move_in_billing`, no default, added 16 Dec 2026): `prorated` (this rule) or `full_month` (a full month's rent
   for the same days; the next bill is still on the next billing day). Made with the lease (`MoveInService` →
   `CreateMoveInInvoice`). Rules live in `app/Services/Billing/BillingCalendar.php` only (mirrored in
   `../frontend/packages/core/src/billing.ts`; keep `BillingCalendarTest` and `billing.test.ts` in step).

Working assumption: rent is configured per occupancy on `leases.monthly_rent`
(`units.default_rent` is only a pre-fill).

## Architecture — event driven (read `docs/ARCHITECTURE.md`)

- **Controllers** validate (FormRequest + `toData()` DTO), authorize, dispatch ONE intent event
  (`app/Events/Commands`, `*Requested`/`*Submitted`) and return **202**. They never write.
- **Listeners** (`app/Listeners`, auto-discovered) handle intent events by calling a service.
  Intent listeners are sync by default so service validation errors still return 422.
- **Services** (`app/Services/<Domain>`) hold ALL domain logic and writes, and dispatch past-tense
  fact events (`app/Events`, `ShouldDispatchAfterCommit`) for side effects.
- **Models** are data only: fillable, casts, relations, query-free predicates. No `booted()` hooks,
  no queries, no writes. `tests/Unit/ArchitectureTest.php` enforces this.

## Conventions

- **Multi-tenancy:** every landlord-owned model uses `App\Models\Concerns\BelongsToAccount`.
  The `AccountScope` reads `App\Support\CurrentAccount` and **fails closed** — with no context,
  queries return nothing. HTTP requests get context from the `account` middleware
  (`SetCurrentAccount`). Jobs, commands, seeders and tests must set it explicitly:
  `app(CurrentAccount::class)->actingAs($account, fn () => ...)`.
  Use `withoutScope()` only for genuinely cross-account work (super admin, tenant login lookup).
- **Seeders must not use `WithoutModelEvents`** — model events fill `account_id` and lease billing dates.
- **Money:** never use floats for arithmetic; use `App\Support\Money` (integer cents).
  DB columns are `decimal(12,2)`.
- **Bills snapshot everything:** invoice items copy readings, quantity and rate so old bills never change.
- Status fields use backed enums in `app/Enums`.
- Morph map is enforced (`AppServiceProvider`); add new polymorphic models to it.

## Reference bill (test fixture: `tests/Feature/ReferenceBillTest.php`)

House 7-7: Rent 15,000 · Electricity 100→180 = 80 units × 30 = 2,400 · Water 70→75 = 5 × 170 = 850 ·
Garbage 250 · current charges 18,500 · Arrears 1,000 · **Total 19,500**.
This is the **5 Nov monthly bill**: rent 5 Nov – 4 Dec, usage up to 4 Nov's readings, due 10 Nov. Produced end to end by
`php artisan billing:run --date=2026-11-05` after `migrate:fresh --seed` (Kims bills on the 5th; Jane moved in 1 Sep,
before Rentflow). Move-in fixture (`tests/Feature/MoveInBillTest.php`): move in 20 Oct, rent 15,000 → deposit 15,000 +
rent 20 Oct – 4 Nov (16 of 30 days) 8,000 = **23,000**.

## Done

- Billing: `App\Jobs\GenerateDueInvoices` (scheduled daily 06:00 Nairobi in `routes/console.php`; one
  `BillingRunRequested` per active account), `billing:run` by hand, and `POST /api/admin/billing-runs` →
  `BillingRunRequested` → queued `BillingService`. Idempotent; skips leases missing readings.
- **Billing day per property / unit:** `PUT properties/{id}` and `PUT units/{id}` take `billing_day` (1–28 or null = inherit;
  units: omit = unchanged); resources return `billing_day` + `effective_billing_day`. `LeaseService::reschedule()` moves running
  leases; `InvoiceBuilder` adds the gap line, `InvoiceVoidService` rolls it back. Tests: `BillingDayOverrideTest`.
- **Billing day** (`accounts.billing_day`, decision #5; `LeaseService::nextBillingPeriod/advanceCycle`), **move-in bills**
  (`CreateMoveInInvoice`, `invoices.type` = `move_in`, `leases.deposit_invoiced_at` guards the deposit). Voiding a monthly
  bill rolls the lease back to that billing day; voiding a move-in bill frees the deposit but isn't re-made automatically yet.
- Bill emails: `InvoiceIssued` → `QueueInvoiceNotifications` → `DeliverNotification` → `InvoiceIssuedMail`
  (HTML + PDF via `InvoicePdf`), one `notification_deliveries` row per channel, never sent twice;
  `notifications:retry-failed` resends failures. Needs the scheduler + a queue worker (`docs/SETUP.md`).
- **API docs (Scalar)** at `/docs` (local/staging), generated by Scramble from controllers, FormRequests
  and Resources. Get a token with `POST /api/admin/auth/token` (a sync controller, see
  `docs/ARCHITECTURE.md`). Keep controller PHPDoc + rule docblocks up to date: they ARE the docs.
- **WhatsApp bills** from each landlord's OWN number (Meta WhatsApp Cloud API, `docs/WHATSAPP.md`):
  `PUT /api/admin/whatsapp` stores encrypted credentials; template `rentflow_bill_issued` (PDF header +
  7 variables, order matters); delivery webhook `/api/webhooks/whatsapp/{slug}` signed with the
  landlord's app secret. Default channels: email + WhatsApp. Meta is always mocked in tests (`Http::fake`).
- **SPA cookie auth** (Sanctum) for both portals: `POST /api/admin/auth/login|logout` (`AdminAuthService`,
  shared with the token login) and `POST /api/portal/auth/login|logout` (`TenantAuthService`; several landlords
  matching → `{choose_home: true, homes}`, post again with `tenant_id`). Logout only ends that guard and
  regenerates the session, so an admin and a tenant login can share a browser. `GET /api/portal/user` → `TenantResource`.
- **App tokens** (Android/iOS via Capacitor, `../frontend/apps/*/android|ios`): `POST|DELETE /api/portal/auth/token`
  (`TenantAuthService::issueToken`, same choose-home flow) and the existing `POST|DELETE /api/admin/auth/token`.
- **Landlord sign-up** `POST /api/admin/auth/register` → `LandlordRegistrationSubmitted` → `AccountRegistrationService`
  (new `Account` + landlord `User`, phone normalized by `App\Support\Phone`) → `LandlordRegistered`. Returns 202;
  the page then logs in normally. Tenants never sign up (they're invited).
- **Continue with Google** (existing logins only): `POST /api/{admin,portal}/auth/google[/token]`, ID token checked
  by `GoogleIdTokenVerifier` (`GOOGLE_CLIENT_IDS`, see `docs/SETUP.md`). Tests fake Google with `FakesGoogleSignIn`.
- Payments: `POST /api/admin/payments` → `PaymentSubmitted` → `PaymentService` → `PaymentRecorded`
  → `RefreshInvoicePaymentStatus`. Reads: `GET /api/admin/payments`, `GET /api/admin/invoices/{id}`.
- **Payment receipts:** a confirmed payment gets `receipt_number` (`ReceiptNumberGenerator`, `RCT-{year}-000001` per account)
  and `balance_after` (frozen) in `PaymentService`; `PaymentRecorded` → queued `QueueReceiptNotifications` →
  `PaymentReceiptNotificationService` (delivery `payment_receipt`, channels via `NotificationChannels`, shared with bills) →
  `PaymentReceiptMail` / `WhatsAppReceiptSender` (template `rentflow_payment_receipt`), PDF `ReceiptPdf` (`pdf.receipt`).
  Downloads: `GET /api/admin/payments/{id}/receipt` (policy `view` + `Visibility`), `GET /api/portal/payments/{id}/receipt`.
- **Admin API** (all `api/admin`, permission policies + `Services\Properties\Visibility`):
  properties/units/meters (`PropertyService`, `UnitService`, `MeterService`; replacing a meter deactivates the old one),
  tenants (`TenantDirectory` reads, edit, resend invitation), **move-in** `POST units/{unit}/move-in` → `MoveInService`
  (tenant + lease + unit occupied + opening readings + invitation, one transaction), **move-out** `POST leases/{lease}/end`,
  **charge rates** `GET|POST properties/{property}/charge-rates` (versioned via `ChargeRateService::change`, unit overrides
  inherit the property charge), **account billing settings** `GET account`, `PUT account/billing`, **meter readings**
  `GET|POST readings` (`ReadingTasks`, batch save, same-day typo fix unless billed), **dashboard** `GET dashboard`
  (`DashboardService`). Lists use `LeaseLedgerService::balances()` (batched).
- **One reading rule for billing and the readings screen:** `MeterReadingService::pendingReading()` — previous = last billed
  reading, else the move-in reading (on/before lease start), else the meter's initial reading; so a first bill never charges
  usage from before move-in, and a lease without a newer reading is skipped.
- **Tenant invitations:** `TenantInvitationService` issues the link → `TenantInvitationIssued` → queued `SendTenantInvitation`
  → `TenantInvitationMail` (`{PORTAL_URL}/invite/{token}`, 72 h), and queued `QueueTenantInvitationMessages` →
  `TenantInvitationNotificationService::queuePhone` → delivery `tenant_invitation` → `WhatsAppInvitationSender` / `SmsSender` (template
  `rentflow_tenant_invitation`, link button; raw token encrypted in `notification_deliveries.payload`; a used/expired link is
  never sent). App links: `TENANT_APP_ANDROID_URL|IOS_URL` (`App\Support\TenantAppLinks`). Email is still required to invite.
  Portal: `GET|POST /api/portal/invitations/{token}` sets the password and logs in (session, or token with `device_name`).
- **Meter readings & setup:** `GET readings?days=0..31|all&property_id&search` (`ReadingTasks`, any time, not just 7 days),
  `POST readings` with `reading_date` (same meter + same day = correction unless billed), `GET meters/{id}/readings`
  (history + which bill used each) and `PUT meter-readings/{id}` (`MeterReadingService::correct`, never a billed reading).
  Bulk meter setup: `GET properties/{id}/meter-setup`, `POST properties/{id}/meters` (`MeterService::setup/fitMany`, all or none,
  errors `meters.N.*`). **Existing tenants** (landlord joining Rentflow): move-in with `lease.existing` → no move-in bill,
  deposit marked held, opening readings dated today, `leases.onboarded_on` = today (first bill counts usage from that reading),
  first bill = `lease.first_bill_date` ?? next billing day. Getting-started checklist: `GET setup` (`AccountSetupProgress`).
- **Fixed or metered utilities per unit:** `POST|PUT units` take `utilities: [{charge_code, billing_type, amount}]` (a property
  metered charge → by meter or a fixed KES amount a month; `ChargeRateService::setUnitBilling`, a fixed unit override,
  from the unit's next bill / today if vacant). `GET properties/{id}/units` returns `utilities` (with `pending`). Switch-over
  bills: `ChargeRateService::forBill()` (see `docs/SCHEMA.md`). Fixed utilities need no meter or readings (move-in,
  readings screen, meter setup `fixed`). Tests: `UnitUtilityBillingTest`.
- **Bills (admin):** `GET invoices` (`InvoiceDirectory`: search, `status=unpaid|…`, `property_id`, `month`, `meta.summary`
  totals; scoped by `Visibility`), `GET invoices/{id}` (+ `deliveries`, void info), `GET invoices/{id}/pdf` (`InvoicePdf`),
  `POST invoices/{id}/resend` (`InvoiceNotificationService::resend`, new `bill_resent` deliveries), `POST invoices/{id}/void`
  (`InvoiceVoidService`: latest bill of the lease, nothing paid; sets void + reason, clears `billing_key`, rolls the lease back
  one cycle so the next run re-bills the period). Resend/void need permission `invoices.manage` (Manager, Accountant, Owner).
  Idempotency is now `invoices.billing_key` (unique, `"{lease}:{period_start}"`, null when void), not unique(lease_id, period_start).
- **How tenants pay (per property):** `properties.payment_details` (paybill with the house number or a fixed account number, till, phone,
  bank, note; `POST|PUT properties`, left out = unchanged, sent = replaced as a whole, null = cleared). Worded only by
  `App\Support\PaymentInstructions` → `payment_instructions` on one bill (`GET invoices/{id}`, portal bill) and each portal home, plus the
  bill email + PDF (`mail.partials.payment-instructions`; WhatsApp gets it in the PDF). Always the property's current details, never
  snapshotted on a bill. Tests: `PaymentInstructionsTest`, `PropertiesApiTest`, `InvoiceEmailTest`, `TenantPortalApiTest`.
- **Change rent / re-bill one tenant:** `PUT leases/{id}/rent` (`leases.manage`) → `LeaseRentChangeSubmitted` →
  `LeaseService::changeRent` (updates `leases.monthly_rent`, history row in `lease_rent_changes`, `LeaseRentChanged`; from the next
  bill, old bills keep theirs); `GET leases/{id}/rent-changes`. `POST invoices/{id}/rebill` (`invoices.manage`) → `InvoiceRebillService`:
  void (`InvoiceVoidService` rules: latest bill, nothing paid) + rebuild for that lease only in one transaction (monthly via
  `InvoiceBuilder`, move-in via `CreateMoveInInvoice`), same period/issue/due dates, new number, `invoices.replaces_invoice_id`;
  a missing reading → 422 and nothing changes. Admin UI: tenant page "Change rent…" + rent history, bill page "Re-bill…".
  Tests: `LeaseRentChangeTest`, `InvoiceRebillTest`.
- **Bill now (one lease):** `POST leases/{id}/bill` (`billing.run` + `Visibility`) → `LeaseBillRequested` → `BillingService::billLeaseNow`:
  the lease's due monthly bill (skipped by the run), issued today, one period at a time; 422 if nothing due / moved out / reading
  missing / already billed. `bill_due` (`Lease::isBillDue`, today via `CurrentAccount::today()`) on tenant + unit leases. Switching a
  unit to fixed with no closing reading drops the last-usage line (`forBill()['final']`). Admin UI: tenant page + units list "Bill now".
  Tests: `BillLeaseNowTest`, `UnitUtilityBillingTest`.
- **Excuse a tenant from a charge:** `lease_charge_exclusions` (per lease, `starts_on`/`ends_on` = billing days). `GET leases/{id}/charges`,
  `POST leases/{id}/charge-exclusions` `{charge_code, reason}`, `DELETE leases/{id}/charge-exclusions/{code}` (`rates.manage` + `Visibility`)
  → `ChargeExclusionService` (from the next bill; removing a spell that never reached a bill deletes it). Billing, readings screen and
  reading restarts all go through `ChargeExclusionService::forLeaseBill()` (wraps `ChargeRateService::forBill`, same switch-over rules:
  first excused bill keeps last usage if read, usage restarts the bill after charging again; `MeterReadingService` restart = latest of
  both `meteredSince`). Admin UI: tenant page "Charges" card. Tests: `ChargeExclusionTest`.
- **Excuse a balance:** `GET|POST leases/{id}/balance-excusals` `{amount, reason}`, `DELETE leases/{id}/balance-excusals/{id}` (undo, row kept);
  permission `balances.excuse` (Owner, Manager) + `Visibility` → `BalanceExcusalService` (at most what's owed; moved-out tenants too).
  Not a payment: billed/collected don't change, no receipt. `LeaseLedgerService::refreshInvoiceStatus` keeps `invoices.amount_excused` (bills up to
  the excusal's `invoice_id`; later ones already carry less arrears; excusing the whole balance settles them all). Tenants never see
  it: `amount_excused` is admin-only, and messages ask for `Invoice::amountToPay()`. Admin UI: tenant page "Excuse balance…". Tests: `BalanceExcusalTest`.
- **Adjust arrears (add or take off by hand):** `GET|POST leases/{id}/balance-adjustments` `{amount (signed), reason}`,
  `DELETE leases/{id}/balance-adjustments/{id}` (undo, row kept); permission `balances.adjust` (Owner, Manager) + `Visibility` →
  `BalanceAdjustmentService`. For arrears forgotten/mistyped when an existing tenant was moved in. Old bills never change: an addition
  shows in the next bill's `balance_brought_forward`; a reduction stops at what's owed and lowers open bills like an excusal
  (`LeaseLedgerService::excusedCents`). Tenant isn't messaged. `reason` is private; optional `bill_note` (additions only, not editable) is
  snapshotted by `BalanceAdjustmentService::attachNotes` (from `InvoiceBuilder` / `CreateMoveInInvoice`) into `invoices.arrears_notes` on the
  first bill that carries it (`balance_adjustments.billed_invoice_id`; shown only if that bill has arrears; a void releases it for the
  replacement), shown as "Includes X: note" under the arrears (bill page, portal, email, PDF). Admin UI: tenant page "Adjust arrears…".
  Tests: `BalanceAdjustmentTest`.
- **Failed messages (landlord):** `GET messages/failed`, `GET messages/{id}` (+ `tries`), `POST messages/{id}/resend`, `POST messages/failed/resend`,
  `POST|DELETE messages/{id}/dismissal` (see = `invoices.view`, act = `invoices.manage`, + `Visibility`) → `FailedMessages`: failed, not dismissed,
  no newer message for the same thing on that channel, bill not void. Resending reuses the row, goes to the tenant's CURRENT contact and the normal
  `NotificationQueued` path. Every try is a `notification_attempts` row; `DeliveryError` turns the exception / webhook into source + code + message
  and strips mail logins, servers and tokens (landlords see it). The dashboard's `failed_messages` is the same count. Admin UI: `/admin/messages`.
  Tests: `FailedMessagesTest`.
- **Team & roles:** `GET permissions`, `GET|POST|PUT|DELETE roles` (`RoleService`), `GET|POST team`, `PUT team/{user}`,
  `PATCH team/{user}/status`, `POST team/{user}/invitation`, `DELETE team/{user}` (`TeamService`). Invites create a user with
  status `invited` → `StaffInvited` → queued `SendStaffInvitation` → `AdminPasswordLinkMail` (`{ADMIN_URL}/set-password`,
  broker `staff_invites`, 72 h). `POST auth/forgot-password` (60 min link) and `POST auth/set-password` (sync, logs in).
- **Platform (super admins, `api/platform/*`, `super` middleware; services in `app/Services/Platform`):**
  `GET overview` (`PlatformOverview`); accounts `GET|POST accounts`, `GET|PUT accounts/{id}`, `PATCH accounts/{id}/status`
  (active/suspended/closed: revokes the account's app tokens; login + billing already refuse non-active accounts),
  `POST accounts/{id}/billing-runs` (`AccountProvisioningService`: a new account's owner is invited via `TeamService::invite`);
  `GET billing-runs[/{id}]` (`PlatformBilling`); `GET deliveries[/stats]`, `POST deliveries/{id}/retry`,
  `POST deliveries/retry-failed`, `GET whatsapp-connections` (`PlatformMessaging`, never secrets); `GET|PUT role-templates`;
  `GET|POST admins`, `PATCH admins/{id}/status`, `POST admins/{id}/invitation`, `DELETE admins/{id}` (`PlatformAdminService`:
  always one active admin, not yourself); `GET audit-log[/actions]`. Platform reads cross accounts with `DB::table` or
  `CurrentAccount::withoutScope()`. Super admins act inside an account with `X-Account-Id` on the admin API.
- **Landlord subscriptions:** `account_subscriptions` (one per account: own price, `period_months`, dates, `grace_days`; NO row = not limited),
  `subscription_changes` (history), `subscription_notices` (emails, unique `dedupe_key`). Platform-owned, so not account-scoped. Date rules only in
  `Services/Subscriptions/SubscriptionState` (none/trial/active/grace/ended, landlord's time zone; `periodEnd` mirrored in core `subscriptions.ts`).
  Ended = view only: `subscription` middleware (`EnsureSubscription`) on `api/admin` answers writes with 402 `subscription_ended` (not super admins,
  not `auth/*`, not the tenant portal) and `BillingService::billableAccounts()` skips the account. New accounts get a 30-day trial (`config/subscription.php`).
  Super admins: `PUT|DELETE platform/accounts/{id}/subscription`, `POST …/renewals` (`expected_ends_on` stops double renewals), `POST …/notices/{id}/resend`;
  owners read `GET admin/subscription`. Emails: `SendSubscriptionNotices` daily 08:00 (14/7/1 days before, the day, ended, view only) and
  `SubscriptionRenewed` → `SubscriptionNotices` → `SubscriptionMail`. Tests: `SubscriptionTest`, `SubscriptionNoticesTest`.
- **Message usage & WhatsApp cost (super admins):** `GET platform/message-usage?month=YYYY-MM` (`Platform\MessageUsage`): emails and WhatsApp per landlord
  (Nairobi months, `App\Support\UsageMonth`), counted from `sent_messages` (`Messaging\SentMessages`: one row per message that went out to a tenant, resends
  too; written by `NotificationDeliveryService::markSent` and the invitation / reset email listeners; webhook sets status, `billable`, category).
  Estimated USD = non-failed, billable WhatsApp × `whatsapp_prices` on the day (`GET|PUT platform/whatsapp-prices`); Meta's own figure = `whatsapp_costs`,
  fetched daily 05:00 (`FetchWhatsAppCosts`, `pricing_analytics`; by hand `whatsapp:costs 2026-11`). Add it up with `UsdMicros`, never floats. Tests: `MessageUsageTest`.
- **Activity log** (`audit_logs`, `AuditLogService`): a wildcard listener on `App\Events\Commands\*` (`RecordAuditEntry`,
  registered in `AppServiceProvider`) records every ACCEPTED intent (it runs after the event's own listener, so a 422 isn't
  logged) with actor, account, `via_platform`, subject and the payload with any `password|token|secret` key redacted;
  `RecordAuthEntry` logs logins/logouts/app tokens. New intents get a readable summary in `AuditLogService::SUMMARIES`.
- **Tenant portal (after login):** `GET portal/home` (each current lease, or the last after moving out: balance, latest bill
  with lines; last 5 payments), `GET portal/invoices[/{id}[/pdf]]`, `GET portal/payments`. All reads through
  `Services\Portal\TenantStatement`, always `tenant_id` = the logged-in tenant (another tenant's bill → 404); draft/void
  bills and unconfirmed payments are never shown; payments use `TenantPaymentResource` (no landlord notes).
- **Passwords:** tenant forgot password `POST portal/auth/forgot-password` (email or national ID → `TenantPasswordResetService::request`,
  one 1 h link per matching landlord, email only, same 202 either way) → `TenantPasswordResetIssued` → queued `SendTenantPasswordReset`
  → `TenantPasswordResetMail` (`{PORTAL_URL}/reset-password/{token}`); `GET|POST portal/password-reset/{token}` (sync, logs in like invitations,
  revokes the tenant's app tokens). Landlord (`tenants.manage`): `PUT tenants/{id}/password` (`TenantService::setPassword`, only tenants
  with a login) and `POST tenants/{id}/password-reset` (24 h link, `messages` = email). Change your own: `PUT admin/auth/password`
  (`AdminPasswordService::change`) and `PUT portal/auth/password` (`TenantService::changePassword`); sync, keep the current token/session,
  revoke the other app tokens, audit `auth.password_changed`. Admin UI: tenant page "Password" panel, `/admin|platform/account`;
  portal: `/forgot-password`, `/reset-password/:token`, Profile → Change password. Tests: `TenantPasswordResetTest`, `PasswordChangeTest`.
- **Send alerts:** send actions return `messages` in their 202 (`Services\Notifications\MessagePlan`: per channel `to`, or
  `sending: false` + `note`; resend-all gives `count`): tenant invitation, move-in, bill resend, payment (receipt), platform
  retry / retry-failed. The admin app shows them with `MessagesNotice` (`@rentflow/ui`). Tests: `SendAlertsTest`.
- **SMS (Africa's Talking)** from each landlord's OWN AT account (`docs/SMS.md`): `PUT|GET|DELETE /api/admin/sms` (`sms.manage`,
  `SmsConnectionService`, key encrypted, checked with AT's balance call; username `sandbox` = AT sandbox). SMS is a normal channel
  (`NotificationChannels::SUPPORTED`, default channels email + WhatsApp + SMS, only sent once connected): bills, receipts and invitations
  (`TenantInvitationNotificationService::queuePhone`, listener `QueueTenantInvitationMessages`) → `NotificationSender` → `SmsSender`
  (texts only in `Sms\SmsMessages`, GSM-7; bill = amount, due, `PaymentInstructions::short`, portal link). AT codes 401–406 = permanent.
  Delivery reports `POST /api/webhooks/sms/{slug}/{token}` → `applySmsStatus`. `sent_messages.cost/currency` = what AT charged;
  `platform/message-usage` returns `sms` + `sms_cost` (KES), `GET platform/sms-connections`. AT is always `Http::fake`d (`FakesSms`).
  Tests: `SmsConnectionApiTest`, `SmsMessagingTest`, `SmsWebhookTest`, `MessageUsageTest`.
- **Rentflow default WhatsApp / SMS + on/off:** super admins set Rentflow's own number / AT account (`platform_whatsapp_connections`,
  `platform_sms_connections`; `GET|PUT|DELETE platform/messaging-defaults/{whatsapp|sms}`, same intents as landlords with `accountId` null).
  ONE rule in `Services\Messaging\Senders`: blocked by Rentflow (`accounts.*_blocked_at`, `PATCH platform/accounts/{id}/messaging`) → none,
  landlord can't re-enable (422) · turned off by the landlord (`accounts.*_enabled`, `PATCH admin/{whatsapp|sms}/status`) → none · own active →
  own · default active → Rentflow's · else none. `WhatsApp|SmsConnectionService::activeOrFail/isActive` go through it, so every sender, plan and
  failed-message check follows. `GET admin/{whatsapp|sms}` = `{data: own|null, using, enabled, blocked, default}`. `sent_messages.via_default` →
  usage `*_via_rentflow` + `sms_cost_via_rentflow`, `*_using`. Default webhooks `webhooks/platform/whatsapp`, `webhooks/platform/sms/{token}`
  (`DefaultSenderWebhooks::byAccount`). Admin UI: Settings → WhatsApp/SMS "How tenants get…" card; platform: Messaging → Default accounts,
  account page "sends from" + Turn off/on. Tests: `MessagingDefaultsTest`.
- **CI/CD:** `.github/workflows/dev.yml` (here and in `../frontend`): PRs into `dev` run Pint + tests; a merge into `dev`
  deploys with `deploy/deploy.sh` (secret `DEPLOY_SSH_KEY`, host key in `deploy/known_hosts`; `deploy/README.md`). Server PHP is 8.4
  (`php8.4`; `/usr/bin/php` there is 8.3).

## Next steps (in order)

1. **Admin API gaps** — bills list + void, reading photos.
2. **Tenant portal extras** — profile edit (bills, payments, home and passwords are done).
3. **M-Pesa** — STK push / C2B callbacks dispatching `PaymentSubmitted`.
4. Frontend screens for each new API (`../frontend`, designed screens show "Coming soon" until wired).

<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>
