# SMS (Africa's Talking)

Bills, payment receipts and tenant invitations go out by SMS from **each landlord's own Africa's Talking (AT)
account**: the landlord pays AT for their own messages, and tenants see the landlord's sender ID.

## What the landlord does

1. Sign up at <https://account.africastalking.com>, create a team and an **app** (the app's *username* is what Rentflow
   needs, not the login email). Top up the app's balance.
2. Optional: apply for an **alphanumeric sender ID** (e.g. `KIMSPROP`) under SMS → Sender IDs. Without one AT sends
   from its shared default.
3. In the app: Settings → API Key → generate a key.
4. Rentflow admin → Settings → SMS: enter username, API key and sender ID. Rentflow checks them with AT (and shows the
   balance); a refusal is a 422 on `api_key`.
5. Copy the **delivery report URL** shown there into AT: SMS → SMS Callback URLs → Delivery Reports.

To test, use username `sandbox` and the sandbox API key: messages go to AT's simulator, not to phones.

## How it works

- `PUT|GET|DELETE /api/admin/sms` (`SmsConnectionController`, permission `sms.manage`) → `SmsConnectionService`
  (`sms_connections`, API key encrypted, never returned).
- SMS is a channel like email / WhatsApp (`NotificationChannels`): a tenant gets SMS when it's in their channels (the
  default is email + WhatsApp + SMS) **and** the landlord has an active SMS connection. Recipient = `tenants.phone`.
- Bills / receipts: `InvoiceNotificationService` / `PaymentReceiptNotificationService` queue one SMS delivery;
  invitations: `TenantInvitationNotificationService::queuePhone` (WhatsApp + SMS).
- `NotificationSender` → `SmsSender` → `AfricasTalkingClient::send` (POST `version1/messaging`). The texts live in
  `SmsMessages` (GSM-7 characters only, so each part holds 160 characters):
  - bill: amount to pay, due date, the property's first payment method (`PaymentInstructions::short`), bill number and
    portal link `{PORTAL_URL}/bills/{id}`. No PDF.
  - receipt: amount, date, receipt number, balance sentence.
  - invitation: the one-time link `{PORTAL_URL}/invite/{token}` (a used / expired link is never sent).
- AT recipient codes 401–406 (risk hold, bad sender ID, bad number, unsupported number, no balance, blacklisted) fail
  the delivery for good; other errors / timeouts are retried by the queue. Errors show as source `sms`.
- Delivery reports: `POST /api/webhooks/sms/{account-slug}/{token}` (AT doesn't sign them, so the URL carries a random
  per-landlord token; wrong token = 404). `Success` → delivered, `Failed` / `Rejected` → failed with AT's
  `failureReason`, `Sent` / `Submitted` / `Buffered` → sent. Never moves backwards.

## Usage (super admins)

Each SMS that went out is a `sent_messages` row with the `cost` AT charged (from the send answer, e.g. `KES 0.8000`).
`GET /api/platform/message-usage?month=YYYY-MM` returns `sms` (count) and `sms_cost` (KES) per landlord and in total;
`GET /api/platform/sms-connections` lists each landlord's AT username, sender ID, last balance and 7-day sent / failed.

## Rentflow's default accounts, the landlord's switch and Rentflow's lock

Super admins set up **Rentflow's default WhatsApp number and Africa's Talking account** (Platform → Messaging → Default
accounts; `GET|PUT|DELETE /api/platform/messaging-defaults/{whatsapp|sms}`, same fields as a landlord's own, checked the same way).
What a landlord sends from is decided only in `App\Services\Messaging\Senders`, per channel:

1. turned off by Rentflow for that landlord (`PATCH /api/platform/accounts/{id}/messaging {channel, enabled}`,
   `accounts.*_blocked_at`) → nothing, and the landlord can't turn it back on (422);
2. turned off by the landlord (`PATCH /api/admin/{whatsapp|sms}/status {enabled}`, `accounts.*_enabled`) → nothing;
3. the landlord's own account, active → theirs;
4. Rentflow's default, active → Rentflow's (Rentflow pays: `sent_messages.via_default`, "via Rentflow" on the usage page);
5. otherwise nothing (email only).

`GET /api/admin/{whatsapp|sms}` returns `data` (the landlord's own, or null) plus `using` (own / default / off / blocked / null),
`enabled`, `blocked` and `default` (Rentflow's number or sender, never secrets). Disconnecting their own = back to Rentflow's.
Rentflow's default webhooks: WhatsApp `GET|POST /api/webhooks/platform/whatsapp` (verify token / app secret of the default Meta
app) and SMS `POST /api/webhooks/platform/sms/{token}`; each status is applied to the landlord whose message it is
(`DefaultSenderWebhooks::byAccount`).
