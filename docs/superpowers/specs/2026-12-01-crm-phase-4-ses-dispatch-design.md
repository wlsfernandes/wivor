# CRM Phase 4 — Sending campaigns through Amazon SES

Date: 2026-12-01
Status: Design approved in conversation; awaiting written spec review
Related: `docs/crm/implementation_plan.md` (Phase 4), `docs/crm/IMPLEMENTATION_NOTES.md`

## 1. Goal

Today the CRM can only send a test email to the signed-in administrator. Scheduling a campaign stores a recipient snapshot (`crm_campaign_recipients`, status `pending`), but nothing ever sends it.

Phase 4 makes scheduled campaigns actually send:

- through Amazon SES, at a safe global rate,
- with a working unsubscribe link and one-click unsubscribe headers,
- with SES bounces and spam complaints turned into suppressions automatically,
- with automatic pausing when something goes wrong, and an administrator button to resume.

Phase 4 is the prerequisite for the next feature: a `photographers` campaign audience for messages about upcoming events. That feature is out of scope here.

### Success criteria

- A scheduled campaign moves to `sending` at its send time and to `completed` when every recipient has a final status.
- No more than the configured rate (default 1 per second) and daily limit (default 2,000 per rolling 24 hours) are sent, across all campaigns together.
- An address that unsubscribes, bounces permanently or complains is never sent another CRM email of the blocked category, including the remaining emails of a campaign that is already sending.
- Receipts, password resets and other transactional mail keep using the current Resend SMTP mailer and are not affected by anything in this phase.
- Every behavior listed in section 9 has an automated test.

## 2. Decisions made

| Decision | Choice |
|---|---|
| Provider for CRM campaigns | Amazon SES (account already approved for production). CRM campaigns only. |
| Transactional mail | Stays on Resend SMTP. No change. |
| Limits | Conservative defaults, configurable: 1 email/second, 2,000 emails per rolling 24 hours. Raise later through env values once the real SES quota is checked. |
| Bounces and complaints | Included in Phase 4 through SES → SNS → HTTPS endpoint. |
| Dispatcher architecture | Scheduler tick every minute claims a batch and queues one job per recipient with spaced delays (option A). No Redis. |
| Photographer emails (next feature) | Operational consent category. Recorded here because the unsubscribe design depends on it (section 5). |
| Open/click tracking, reports | Out of scope (Phase 5). |

## 3. Data model changes

One new migration. No existing column is changed or dropped.

### 3.1 `crm_campaign_recipients` — new columns

| Column | Type | Purpose |
|---|---|---|
| `sent_at` | `timestampTz`, nullable, indexed | When SES accepted the email. Used to count the rolling 24-hour total. |
| `next_attempt_at` | `timestampTz`, nullable | Earliest time a temporarily failed recipient may be claimed again. |
| `provider_message_id` | `string(100)`, nullable, unique | SES `MessageId`. Links SNS bounce and complaint notifications back to the recipient and campaign. |
| `last_error` | `string(500)`, nullable | Short error description for administrators. Never contains the email address. |

Indexes: `sent_at` (rolling daily count), unique `provider_message_id` (notification lookup). The existing `(crm_campaign_id, status)` index serves claiming.

### 3.2 New table `crm_delivery_state`

A single row that holds the global sending switch.

| Column | Type | Purpose |
|---|---|---|
| `id` | `bigint` | Always 1. |
| `is_paused` | `boolean`, NOT NULL, default false | When true, nothing is claimed or sent. |
| `pause_reason` | `string(500)`, nullable | Shown on the CRM dashboard. |
| `paused_at` | `timestampTz`, nullable | |
| `resumed_by` | FK `users`, nullable, `nullOnDelete` | Last administrator who resumed. |
| `resumed_at` | `timestampTz`, nullable | |
| timestamps | | |

The migration inserts the row. `down()` drops the table and the new recipient columns, so the migration is reversible.

### 3.3 Recipient statuses

`CrmCampaignRecipient` gets constants for:

- `pending` — waiting to be claimed (existing)
- `queued` — claimed by the dispatcher, a send job is on the queue
- `sent` — accepted by SES (not proof of inbox delivery)
- `failed` — permanent error, retries exhausted, or ambiguous result
- `skipped` — not sent because of suppression, revoked consent or campaign cancellation
- `bounced` — SES reported a permanent bounce for this message
- `complained` — the recipient marked this message as spam

`CrmCampaign` already has `sending`, `paused`, `completed`, `cancelled` and `failed`.

## 4. Sending

### 4.1 Configuration (`config/crm.php`)

| Key | Env | Default |
|---|---|---|
| `mailer` | `CRM_MAILER` | `crm_ses` |
| `ses.configuration_set` | `CRM_SES_CONFIGURATION_SET` | `wivor-crm` |
| `ses.sns_topic_arn` | `CRM_SES_SNS_TOPIC_ARN` | empty |
| `send_rate_per_second` | `CRM_SEND_RATE_PER_SECOND` | `1` |
| `daily_limit` | `CRM_DAILY_LIMIT` | `2000` |
| `pause_bounce_rate` | `CRM_PAUSE_BOUNCE_RATE` | `0.04` |
| `pause_complaint_rate` | `CRM_PAUSE_COMPLAINT_RATE` | `0.0008` |
| `pause_minimum_sent` | `CRM_PAUSE_MINIMUM_SENT` | `100` |
| `max_attempts` | (constant) | `3` |

Separate SES credentials: `config/mail.php` gets a `crm_ses` mailer (transport `ses`) whose keys come from `CRM_SES_KEY` / `CRM_SES_SECRET` / `CRM_SES_REGION`, falling back to `AWS_*` when empty. This allows a least-privilege IAM user that can only call `ses:SendRawEmail` and is separate from the S3 photo storage key. `.env.example` gets every key with an empty or default value, never a real secret.

### 4.2 Dispatcher command `crm:dispatch-campaigns`

Scheduled every minute in `app/Console/Kernel.php` with `withoutOverlapping()->onOneServer()`. Logic lives in a `CrmCampaignDispatcher` service; the command only calls it.

Each run:

1. If `crm_delivery_state.is_paused` is true, stop.
2. Move `scheduled` campaigns whose `scheduled_at` is now or earlier to `sending`.
3. Compute the budget: `min(60 × send_rate_per_second, daily_limit − sent in the last 24 hours − currently queued)`. If the budget is zero or less, stop.
4. In one transaction, lock and claim up to the budget of `pending` recipients that belong to `sending` campaigns and whose `next_attempt_at` is null or due. Oldest campaign first, then recipient id. Set them to `queued`.
5. After the transaction commits, queue one `SendCrmCampaignEmail` job per claimed recipient on the `crm` queue, with delays 0, 1/rate, 2/rate … seconds so the sends spread over the minute.
6. Move every `sending` campaign that has no `pending` or `queued` recipients left to `completed`.

Only the dispatcher claims recipients, and only one dispatcher runs at a time, so workers never compete for the budget. The claim uses `lockForUpdate()`; SQLite tests cannot prove the lock, so a manual PostgreSQL check is documented (section 9).

A recipient left in `queued` for more than 30 minutes (for example, the worker died) is returned to `pending` by the dispatcher at the start of a run, without counting an attempt.

### 4.3 Send job `SendCrmCampaignEmail`

Queue `crm`, `$tries = 1`. Retries are driven by the recipient status and `next_attempt_at`, not by Laravel job retries, so a retry always goes back through the rate budget.

1. Reload the recipient. If it is no longer `queued`, stop.
2. If the campaign is `paused` or CRM sending is paused, set the recipient back to `pending` and stop.
3. If the campaign is `cancelled`, set the recipient to `skipped` and stop.
4. Check eligibility again with the same rules as `CrmAudienceBuilder` for this one contact (suppression or revoked consent since scheduling). If not eligible, set `skipped` and stop.
5. Render with `CrmCampaignRenderer`, passing the signed unsubscribe URL (section 5).
6. Add headers: `List-Unsubscribe: <url>`, `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, `X-SES-CONFIGURATION-SET: <configuration set>`.
7. Send with `Mail::mailer(config('crm.mailer'))`.
8. On success: `sent`, `sent_at`, `provider_message_id` from the `X-SES-Message-ID` header that Laravel's SES transport adds.

On failure, read the AWS error code from the `AwsException` wrapped in Laravel's `TransportException`:

| Error | Action |
|---|---|
| `Throttling` (rate), HTTP 5xx, connection refused before sending | Back to `pending`, `attempt_count + 1`, `next_attempt_at = now + 2^attempt minutes + random 0–60 s`. After `max_attempts`, `failed`. |
| `MessageRejected`, invalid address | `failed`, no retry. |
| `AccessDenied`, `InvalidClientTokenId`, `SignatureDoesNotMatch`, `AccountSendingPausedException`, `MailFromDomainNotVerified`, daily quota exceeded | Pause CRM sending with the error code as reason. Recipient back to `pending`, attempt not counted. |
| Timeout or connection lost after the request was sent | `failed` with `last_error = "Unknown result — the email may have been delivered."` No retry, because a duplicate email is worse than a missed one. |
| Anything else | `failed`, error class and code in `last_error`, logged as an error. |

Logs carry `crm_campaign_id`, `crm_campaign_recipient_id` and the AWS error code. They never carry the email address or the email body.

### 4.4 Campaign pause, resume and cancel

- Pause (per campaign): `sending` → `paused`. Its `queued` jobs put recipients back to `pending` when they run.
- Resume (per campaign): `paused` → `sending`.
- Cancel: now also allowed while `sending`. Remaining `pending` recipients become `skipped`; `queued` ones become `skipped` when their job runs.
- Global resume: clears `crm_delivery_state.is_paused`, records the administrator. Nothing resumes by itself.

All actions are POST routes under `admin/crm`, behind the existing `auth` + `can:access-admin` middleware, and are logged with the administrator id.

## 5. Unsubscribe

- Each email gets `URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id])`. The signature is an HMAC with the application key, so the link cannot be guessed or edited. The URL has no expiry, because people unsubscribe from old emails.
- `GET` shows a small public page ("Stop emails from WiVor?") with two buttons. It does not unsubscribe: email security scanners open links and would otherwise unsubscribe people by accident.
  - "Stop emails like this" → `crm_suppressions` row with reason `unsubscribe`, category = the campaign's consent category (`operational` or `marketing`), no event scope.
  - "Stop all WiVor emails" → same, category `all`.
- One-click (RFC 8058): a `POST` with body `List-Unsubscribe=One-Click` to the same URL records the category-only suppression. The route is excluded from CSRF verification; the signature protects it.
- An invalid or missing signature returns 403. The route is rate limited with `throttle:30,1`. Repeating the action does not create a duplicate suppression.
- The suppression takes effect immediately, because the send job checks eligibility right before sending.
- Known limitation: photographers (future audience) and event participants share the `operational` category. A photographer who chooses "Stop emails like this" also stops event photo notifications sent to the same address. Accepted for now.

## 6. Bounces and complaints

### 6.1 SES setup (done by the owner in the AWS console; steps go in the deploy notes)

1. Verify the sending domain in SES with Easy DKIM.
2. Set a custom MAIL FROM domain (SPF alignment).
3. Publish a DMARC record for the domain, starting with `p=none`.
4. Create configuration set `wivor-crm`.
5. Create SNS topic `wivor-crm-ses-events`. Add an event destination on the configuration set for `Bounce` and `Complaint` events to that topic.
6. Add an HTTPS subscription on the topic to `https://<site>/crm/ses/notifications`. The endpoint confirms it automatically.
7. Create IAM user `wivor-crm-ses` with only `ses:SendRawEmail` (optionally restricted to the configuration set), and put its keys in `CRM_SES_KEY` / `CRM_SES_SECRET`.

### 6.2 Endpoint `POST /crm/ses/notifications`

- Verify the SNS message signature with `aws/aws-php-sns-message-validator` (**new Composer dependency, official AWS package; approval requested in the spec review**). Reject with 403 if the signature is invalid or the `TopicArn` differs from `CRM_SES_SNS_TOPIC_ARN`. Log the rejection without the payload.
- Excluded from CSRF. Rate limited.
- `SubscriptionConfirmation` for the configured topic → call the `SubscribeURL` once (the validator has already checked it comes from SNS).
- `Notification` with SES event type:
  - `Bounce` with `bounceType = Permanent` → suppression reason `bounce`, category `all`, for each bounced address. Recipient found by `mail.messageId` → `bounced`.
  - `Bounce` with `Transient` or `Undetermined` → log only, no suppression.
  - `Complaint` → suppression reason `complaint`, category `all`. Recipient → `complained`.
- The same notification delivered twice does not create duplicate suppressions or change status twice.
- Processing runs in a queued job (`ProcessSesNotification`) so the endpoint answers SNS quickly; the signature check happens before queuing.

### 6.3 Automatic pause

After each processed bounce or complaint, the campaign's rates are checked once it has at least `pause_minimum_sent` sent emails:

- bounced ÷ sent greater than `pause_bounce_rate` (4%), or
- complained ÷ sent greater than `pause_complaint_rate` (0.08%)

→ pause CRM sending globally with a reason that names the campaign and the rate, and log a warning. The thresholds are below the levels at which AWS reviews an account (5% bounces, 0.1% complaints).

`Delivery` events are not processed. "Sent" means accepted by SES, and the UI says so.

## 7. Admin UI

Existing Blade and Bootstrap patterns; no new frontend dependency.

- **CRM dashboard:** red banner while sending is paused, with the reason, the time and a "Resume sending" button. A usage line: "N of 2,000 sent in the last 24 hours · 1 per second".
- **Campaign show page:** counts per recipient status, bounce rate and complaint rate, and Pause / Resume / Cancel buttons according to status. Note: "Sent means accepted by Amazon SES. It does not prove the email reached the inbox."
- **Campaign list:** status labels for `sending`, `paused` and `completed`.
- **Unsubscribe page:** public, minimal, uses the existing email/brand styles, no login.

## 8. Deployment

1. `composer require aws/aws-php-sns-message-validator` (after approval).
2. `php artisan migrate`.
3. Set the CRM env values in production (section 4.1) and run `php artisan config:cache`.
4. Make the queue worker also process the `crm` queue, for example `queue:work --queue=default,crm --timeout=180`, and restart it.
5. Confirm the scheduler runs every minute.
6. Complete the SES setup in section 6.1; confirm the SNS subscription shows "Confirmed".
7. Send a test campaign to a small directory list of internal addresses, then check the SES mailbox simulator (`bounce@simulator.amazonses.com`, `complaint@simulator.amazonses.com`) produces suppressions.

Rollback: pause sending from the dashboard, deploy the previous release (which has no scheduler entry for `crm:dispatch-campaigns`), then run `php artisan migrate:rollback --step=1` to remove the new columns and table. Emails already sent cannot be recalled.

## 9. Tests

PHPUnit on SQLite, following the existing `tests/Feature/Crm*` files. SES is replaced by a fake mailer transport that can be told to succeed with a message id or throw a `TransportException` wrapping an `AwsException` with a chosen error code.

- **Dispatcher:** due campaign moves to `sending`; future campaign does not; budget respects the per-minute rate and the rolling daily limit, including already queued recipients; paused CRM claims nothing; stale `queued` recipients return to `pending`; campaign completes when nothing is left; jobs are queued with spaced delays.
- **Send job:** sends with unsubscribe link and the three headers through the CRM mailer only; stores message id and `sent_at`; contact suppressed after scheduling is skipped; paused campaign returns recipient to `pending`; cancelled campaign skips; `Throttling` schedules a retry with backoff and fails after the third attempt; `MessageRejected` fails without retry; `AccessDenied` pauses CRM sending and does not count an attempt; ambiguous timeout fails without retry; logs contain no email address.
- **Unsubscribe:** GET shows the page and records nothing; POST "like this" records the campaign category; POST "all" records `all`; one-click POST works without a CSRF token; invalid signature is 403; repeated POST creates one row.
- **SNS endpoint:** invalid signature 403; wrong topic 403; subscription confirmation calls the URL once; permanent bounce suppresses `all` and marks the recipient; transient bounce does nothing; complaint suppresses and marks; duplicate notification is harmless; crossing the bounce or complaint threshold pauses sending; below `pause_minimum_sent` it does not.
- **Admin:** non-admin gets 403 on global resume and on campaign pause/resume/cancel; resume records the administrator.
- **Transactional mail:** a receipt email still uses the default mailer when `CRM_MAILER` is `crm_ses`.
- **Not automated:** the `lockForUpdate()` claim under concurrent dispatchers. Manual check on PostgreSQL: run two `crm:dispatch-campaigns` processes at once against one campaign and confirm no recipient is queued twice and the budget holds.

## 10. Risks and open items

- **Postal address.** Commit `5f8557e` removed the postal address from all email footers at the owner's request. U.S. CAN-SPAM requires a valid physical postal address (a P.O. box or registered mailbox is acceptable) in commercial messages, which includes promotions and newsletters. Once Phase 4 makes real sending possible, those categories would go out without one. This spec does not change it; the owner should decide before sending any promotional campaign.
- **Real SES quota unknown.** Defaults are conservative. Check SES › Account dashboard and raise `CRM_DAILY_LIMIT` / `CRM_SEND_RATE_PER_SECOND` to about 80% of the real values.
- **Imported lists.** Old participant lists may bounce heavily. Automatic pause protects the account, but the first campaign to a new import should be small.
- **Shared operational category** between photographers and participants (section 5).
- **Production queue connection** must be `database` (not `sync`); already listed as an open risk in the CRM notes.
