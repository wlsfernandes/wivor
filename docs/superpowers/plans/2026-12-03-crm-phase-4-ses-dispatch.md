# CRM Phase 4 — Sending Campaigns Through Amazon SES Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make scheduled CRM campaigns actually send through Amazon SES at a safe global rate. Add working unsubscribe links, turn SES bounces and complaints into suppressions, and pause sending automatically when something goes wrong.

**Architecture:** A scheduler tick every minute (`crm:dispatch-campaigns`) starts due campaigns. It claims at most one minute of recipients within the global rate and the rolling daily limit, then queues one `SendCrmCampaignEmail` job per recipient with spaced delays. The job re-checks eligibility, renders the email with a signed unsubscribe URL, and sends through a dedicated `crm_ses` mailer. It then sorts failures into retry, reject, pause or ambiguous. An SNS HTTPS endpoint verifies AWS signatures and queues `ProcessSesNotification`. That job records suppressions and pauses sending when bounce or complaint rates pass the limits.

**Tech Stack:** Laravel 13, PHP 8.3, PHPUnit 12 on SQLite in memory (PostgreSQL in production), Blade + Bootstrap, `aws/aws-sdk-php` (already installed), new dependency `aws/aws-php-sns-message-validator` ^1.10 (approved with the spec).

**Spec:** `docs/superpowers/specs/2026-12-01-crm-phase-4-ses-dispatch-design.md`

## Global Constraints

- CRM campaigns only go through the mailer named by `config('crm.mailer')` (default `crm_ses`). Receipts, password resets and other transactional mail keep the default mailer. Do not touch them.
- Defaults: `CRM_SEND_RATE_PER_SECOND=1`, `CRM_DAILY_LIMIT=2000` (rolling 24 hours), `CRM_PAUSE_BOUNCE_RATE=0.04`, `CRM_PAUSE_COMPLAINT_RATE=0.0008`, `CRM_PAUSE_MINIMUM_SENT=100`, `CRM_SES_CONFIGURATION_SET=wivor-crm`, max attempts `3`.
- Queue name for CRM jobs: `crm`.
- Logs and `last_error` never contain an email address, an email body or a raw AWS error message. They carry `crm_campaign_id`, `crm_campaign_recipient_id` and the AWS error code only.
- One new migration only. Do not edit any committed migration. `down()` must fully reverse it.
- `.env.example` gets every new key with an empty or default value. Never a real secret. Never read or edit `.env`.
- No new dependency besides `aws/aws-php-sns-message-validator`. No new frontend dependency.
- Admin actions live under `admin/crm` inside the existing `auth` + `can:access-admin` route group. They are logged with the administrator id.
- Code style: match the existing CRM files. That means typed properties and returns, `final` value objects, constants for magic values, `Log::info('…', ['event' => 'crm.…', …])` context style, and tests named as sentences with private helpers. The repository has no Pint. Format by hand to match the neighbouring code.
- Run the test suite with `php artisan test`. Single file: `php artisan test tests/Feature/<File>.php`.

## Review Focus

1. **AWS error text that contains the recipient address.** SES `MessageRejected` messages can name the address ("…failed the check: ana@example.com"). Expected: `last_error` and every log line omit it. Test: Task 6, `test_failure_details_never_include_the_email_address`.
2. **Worker down, then back.** If the queue worker dies, queued jobs pile up and the dispatcher keeps claiming. Expected: already-queued recipients count against the per-minute budget, so at most one minute of jobs is ever waiting. Test: Task 7, `test_recipients_already_queued_use_up_this_minutes_budget`.
3. **Bounce address in a different case than the contact.** SES may report `Ana@Example.com` for contact `ana@example.com`. Expected: the suppression is stored normalized and blocks the contact. Test: Task 10, `test_permanent_bounce_suppresses_every_category_and_marks_the_recipient`.
4. **Notification for an unknown message id.** For example, the recipient row was deleted with its contact. Expected: the address is still suppressed, and nothing crashes. Test: Task 10, `test_bounce_for_an_unknown_message_still_suppresses_the_address`.
5. **Recipient gone or already handled when its job runs.** For example, the contact was deleted (cascade) or a stale job runs twice. Expected: the job does nothing and sends nothing. Test: Task 6, `test_job_does_nothing_when_the_recipient_is_gone_or_no_longer_queued`.

## Deviations From The Spec (for the reviewer)

- The per-minute budget also subtracts recipients already queued: `min(60 × rate − queued, daily_limit − sent_24h − queued)`. The spec subtracted `queued` only from the daily part. Without this, a worker outage lets jobs pile up and then fire in one burst (Review Focus 2).
- Campaign completion (dispatcher step 6) runs even when the budget is zero. Otherwise a finished campaign would stay `sending` until the daily budget frees up.
- The `crm_ses` mailer sets `retries => 0` and HTTP timeouts. The AWS SDK retries throttling, 5xx and timeouts by default. A retry after a timeout can deliver the same email twice, which the spec forbids. The send job owns retries.
- The pause list also contains the real SES codes `MailFromDomainNotVerifiedException` and `ConfigurationSetDoesNotExist`. A missing configuration set would otherwise fail every recipient of the campaign one by one.
- Cancelling a `scheduled` campaign also marks its `pending` recipients `skipped`, the same as cancelling a `sending` campaign.
- `CrmCampaignService::cancel()` gains a `User $administrator` parameter so the action can be logged with the administrator id. Its two existing callers are updated. The existing test `test_cancel_stops_draft_or_scheduled_campaigns_only` is renamed to `test_cancelled_campaign_cannot_be_cancelled_again`, because sending campaigns can now be cancelled too. Its assertions do not change.
- The campaign list already prints `ucfirst($campaign->status)`, so `Sending`, `Paused` and `Completed` already appear. That view does not change.

## File Structure

**Create**

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_03_000000_add_crm_campaign_delivery_tracking.php` | Recipient delivery columns and the `crm_delivery_state` table with its single row |
| `app/Models/CrmDeliveryState.php` | The single global sending switch row |
| `app/Services/CrmDeliveryControl.php` | Pause and resume all CRM sending |
| `app/Services/CrmSendFailure.php` | Enum of failure kinds |
| `app/Services/CrmSendFailureClassifier.php` | Map a send exception to a failure kind and an AWS error code |
| `app/Services/CrmSuppressionRecorder.php` | Idempotent WiVor-wide suppression by address |
| `app/Services/CrmCampaignSender.php` | Send one queued recipient and record the outcome |
| `app/Services/CrmSendBudget.php` | Rate and rolling daily limit arithmetic |
| `app/Services/CrmCampaignDispatcher.php` | One dispatcher run: release stale, start due, claim, queue, complete |
| `app/Services/CrmCampaignDeliveryReport.php` | Per-status counts and bounce and complaint rates |
| `app/Services/CrmSesNotificationHandler.php` | Apply one SES bounce or complaint event |
| `app/Jobs/SendCrmCampaignEmail.php` | Thin queued wrapper around `CrmCampaignSender` |
| `app/Jobs/ProcessSesNotification.php` | Thin queued wrapper around `CrmSesNotificationHandler` |
| `app/Console/Commands/DispatchCrmCampaigns.php` | `crm:dispatch-campaigns` |
| `app/Http/Controllers/CrmUnsubscribeController.php` | Public unsubscribe page and one-click endpoint |
| `app/Http/Requests/CrmUnsubscribeRequest.php` | Validate the unsubscribe choice |
| `app/Http/Controllers/CrmSesNotificationController.php` | Verify SNS messages, confirm the subscription, queue notifications |
| `app/Http/Controllers/Admin/CrmDeliveryController.php` | Global "Resume sending" |
| `resources/views/crm/unsubscribe.blade.php` | Public unsubscribe page |
| `tests/Support/FakeSesTransport.php` | Test transport that returns message ids or throws chosen AWS errors |
| `tests/Support/BuildsCrmSendingFixtures.php` | Shared fixtures for campaigns, recipients, admins and the fake mailer |
| `tests/Support/SignsSnsMessages.php` | Signs SNS messages with a test certificate |
| `tests/Feature/CrmDeliveryControlTest.php`, `tests/Feature/CrmMailerTest.php`, `tests/Unit/CrmSendFailureClassifierTest.php`, `tests/Feature/CrmSuppressionAndEligibilityTest.php`, `tests/Feature/CrmUnsubscribeTest.php`, `tests/Feature/SendCrmCampaignEmailTest.php`, `tests/Feature/CrmCampaignDispatcherTest.php`, `tests/Feature/CrmCampaignLifecycleTest.php`, `tests/Feature/CrmDeliveryAdminTest.php`, `tests/Feature/CrmSesNotificationTest.php` | Tests |

**Modify**

| File | Change |
|---|---|
| `app/Models/CrmCampaignRecipient.php` | Status constants and date casts |
| `config/crm.php`, `config/mail.php`, `.env.example` | CRM sending configuration and the `crm_ses` mailer |
| `app/Mail/CrmCampaignMail.php` | Optional extra headers |
| `app/Services/CrmAudienceBuilder.php` | `isEligible()` for one contact |
| `app/Services/CrmCampaignService.php` | `pause()`, `resume()`, and `cancel()` while sending |
| `app/Console/Kernel.php` | Schedule the dispatcher every minute |
| `routes/web.php` | Public unsubscribe and SNS routes |
| `routes/admin.php` | Pause, resume and global resume routes |
| `app/Http/Controllers/Admin/CrmCampaignActionController.php`, `CrmCampaignController.php`, `CrmDashboardController.php` | Admin actions and delivery data |
| `resources/views/admin/crm/dashboard.blade.php`, `resources/views/admin/crm/campaigns/show.blade.php` | Pause banner, usage line, delivery counts, buttons |
| `tests/Feature/CrmCampaignSchedulingTest.php` | `cancel()` call sites (new parameter) |
| `composer.json`, `composer.lock` | SNS validator |
| `infrastructure/README.md`, `docs/crm/IMPLEMENTATION_NOTES.md`, `docs/crm/implementation_plan.md` | Deployment steps, notes, checklist |

---

### Task 0: Branch

- [ ] **Step 1: Create the feature branch**

```bash
git switch -c feature/crm-phase-4-ses-dispatch
```

- [ ] **Step 2: Record the baseline**

Run: `php artisan test`
Expected: all tests pass. If any test fails before your change, stop and report it. Do not fix it.

---

### Task 1: Delivery schema and the global sending switch

**Files:**
- Create: `database/migrations/2026_12_03_000000_add_crm_campaign_delivery_tracking.php`
- Create: `app/Models/CrmDeliveryState.php`
- Create: `app/Services/CrmDeliveryControl.php`
- Modify: `app/Models/CrmCampaignRecipient.php`
- Test: `tests/Feature/CrmDeliveryControlTest.php`

**Interfaces:**
- Produces:
  - `CrmCampaignRecipient::STATUS_PENDING|STATUS_QUEUED|STATUS_SENT|STATUS_FAILED|STATUS_SKIPPED|STATUS_BOUNCED|STATUS_COMPLAINED` (strings), `CrmCampaignRecipient::STATUSES` (list).
  - Recipient columns `sent_at`, `next_attempt_at`, `provider_message_id`, `last_error`. The two dates are cast to Carbon.
  - `CrmDeliveryState::current(): CrmDeliveryState`, `CrmDeliveryState::SINGLETON_ID = 1`.
  - `CrmDeliveryControl::isPaused(): bool`, `pause(string $reason): bool` (true when this call paused), `resume(User $administrator): void`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmDeliveryControlTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CrmDeliveryState;
use App\Models\User;
use App\Services\CrmDeliveryControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CrmDeliveryControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_sending_starts_unpaused(): void
    {
        $this->assertFalse(app(CrmDeliveryControl::class)->isPaused());
        $this->assertDatabaseCount('crm_delivery_state', 1);
    }

    public function test_pause_records_the_reason_and_time(): void
    {
        $this->travelTo(now()->startOfMinute());

        $hasPaused = app(CrmDeliveryControl::class)->pause('Amazon SES error AccessDenied.');

        $state = CrmDeliveryState::current();
        $this->assertTrue($hasPaused);
        $this->assertTrue($state->is_paused);
        $this->assertSame('Amazon SES error AccessDenied.', $state->pause_reason);
        $this->assertSame(now()->toDateTimeString(), $state->paused_at->toDateTimeString());
    }

    public function test_second_pause_keeps_the_first_reason(): void
    {
        $deliveryControl = app(CrmDeliveryControl::class);
        $deliveryControl->pause('First problem.');

        $hasPaused = $deliveryControl->pause('Second problem.');

        $this->assertFalse($hasPaused);
        $this->assertSame('First problem.', CrmDeliveryState::current()->pause_reason);
    }

    public function test_resume_clears_the_pause_and_records_the_administrator(): void
    {
        $administrator = User::factory()->createOne();
        $deliveryControl = app(CrmDeliveryControl::class);
        $deliveryControl->pause('Problem.');

        $deliveryControl->resume($administrator);

        $state = CrmDeliveryState::current();
        $this->assertFalse($state->is_paused);
        $this->assertSame($administrator->id, $state->resumed_by);
        $this->assertNotNull($state->resumed_at);
    }

    public function test_recipients_have_delivery_tracking_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('crm_campaign_recipients', ['sent_at', 'next_attempt_at', 'provider_message_id', 'last_error']));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmDeliveryControlTest.php`
Expected: FAIL with `Class "App\Models\CrmDeliveryState" not found`.

- [ ] **Step 3: Write the migration**

`database/migrations/2026_12_03_000000_add_crm_campaign_delivery_tracking.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Track delivery per recipient and add the single global CRM sending switch. */
    public function up(): void
    {
        Schema::table('crm_campaign_recipients', function (Blueprint $table): void {
            // Counts the rolling 24-hour total against the daily limit.
            $table->timestampTz('sent_at')->nullable()->index();
            $table->timestampTz('next_attempt_at')->nullable();
            // SES MessageId; links bounce and complaint notifications back to the recipient.
            $table->string('provider_message_id', 100)->nullable()->unique();
            $table->string('last_error', 500)->nullable();
        });

        Schema::create('crm_delivery_state', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_paused')->default(false);
            $table->string('pause_reason', 500)->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->foreignId('resumed_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('resumed_at')->nullable();
            $table->timestampsTz();
        });

        DB::table('crm_delivery_state')->insert([
            'id' => 1,
            'is_paused' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Remove the switch table and the recipient delivery columns. */
    public function down(): void
    {
        Schema::dropIfExists('crm_delivery_state');

        Schema::table('crm_campaign_recipients', function (Blueprint $table): void {
            $table->dropUnique(['provider_message_id']);
            $table->dropIndex(['sent_at']);
            $table->dropColumn(['sent_at', 'next_attempt_at', 'provider_message_id', 'last_error']);
        });
    }
};
```

- [ ] **Step 4: Write the model**

`app/Models/CrmDeliveryState.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single row that switches all CRM sending on or off.
 *
 * @property int $id
 * @property bool $is_paused
 * @property string|null $pause_reason
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property int|null $resumed_by
 * @property \Illuminate\Support\Carbon|null $resumed_at
 */
class CrmDeliveryState extends Model
{
    public const SINGLETON_ID = 1;

    protected $table = 'crm_delivery_state';

    /** @var array<string, string> */
    protected $casts = [
        'is_paused' => 'boolean',
        'paused_at' => 'datetime',
        'resumed_at' => 'datetime',
    ];

    public static function current(): self
    {
        return self::query()->findOrFail(self::SINGLETON_ID);
    }

    public function resumedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resumed_by');
    }
}
```

- [ ] **Step 5: Write the service**

`app/Services/CrmDeliveryControl.php`:

```php
<?php

namespace App\Services;

use App\Models\CrmDeliveryState;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pause and resume all CRM sending. Nothing resumes by itself; an administrator must resume.
 */
class CrmDeliveryControl
{
    private const PAUSE_REASON_MAX_LENGTH = 500;

    public function isPaused(): bool
    {
        return CrmDeliveryState::current()->is_paused;
    }

    /** Pause sending; keeps the first reason when sending is already paused. Returns whether this call paused it. */
    public function pause(string $reason): bool
    {
        $reason = Str::limit($reason, self::PAUSE_REASON_MAX_LENGTH - 3);

        $pausedRows = CrmDeliveryState::query()
            ->whereKey(CrmDeliveryState::SINGLETON_ID)
            ->where('is_paused', false)
            ->update(['is_paused' => true, 'pause_reason' => $reason, 'paused_at' => now(), 'updated_at' => now()]);

        if ($pausedRows === 0) {
            return false;
        }

        Log::warning('CRM sending paused.', ['event' => 'crm.delivery.paused', 'reason' => $reason]);

        return true;
    }

    public function resume(User $administrator): void
    {
        CrmDeliveryState::query()
            ->whereKey(CrmDeliveryState::SINGLETON_ID)
            ->update(['is_paused' => false, 'resumed_by' => $administrator->id, 'resumed_at' => now(), 'updated_at' => now()]);

        Log::info('CRM sending resumed.', ['event' => 'crm.delivery.resumed', 'user_id' => $administrator->id]);
    }
}
```

- [ ] **Step 6: Add recipient statuses and casts**

In `app/Models/CrmCampaignRecipient.php`, update the docblock and replace the single constant:

```php
/**
 * One contact in a campaign's recipient snapshot, with the event used to personalize the message.
 *
 * @property int $id
 * @property int $crm_campaign_id
 * @property int $crm_contact_id
 * @property int|null $event_id
 * @property string $status
 * @property int $attempt_count
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $next_attempt_at
 * @property string|null $provider_message_id
 * @property string|null $last_error
 */
class CrmCampaignRecipient extends Model
{
    /** Waiting for the dispatcher to claim it. */
    public const STATUS_PENDING = 'pending';
    /** Claimed by the dispatcher; a send job is on the queue. */
    public const STATUS_QUEUED = 'queued';
    /** Accepted by Amazon SES; not proof of inbox delivery. */
    public const STATUS_SENT = 'sent';
    /** Permanent error, retries used up, or an unknown result. */
    public const STATUS_FAILED = 'failed';
    /** Not sent because of suppression, revoked consent or campaign cancellation. */
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_COMPLAINED = 'complained';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_QUEUED,
        self::STATUS_SENT,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
        self::STATUS_BOUNCED,
        self::STATUS_COMPLAINED,
    ];

    /** @var array<string, string> */
    protected $casts = [
        'sent_at' => 'datetime',
        'next_attempt_at' => 'datetime',
    ];
```

Keep the three existing relation methods unchanged.

- [ ] **Step 7: Run the test to verify it passes**

Run: `php artisan test tests/Feature/CrmDeliveryControlTest.php`
Expected: PASS (5 tests).

- [ ] **Step 8: Prove the migration reverses**

Run this. It uses a throwaway SQLite file in the scratchpad. Never run it against your real database.

```bash
SCRATCH_DB="$(mktemp -d)/rollback.sqlite"; touch "$SCRATCH_DB"
DB_CONNECTION=sqlite DB_DATABASE="$SCRATCH_DB" php artisan migrate --force
DB_CONNECTION=sqlite DB_DATABASE="$SCRATCH_DB" php artisan migrate:rollback --step=1 --force
DB_CONNECTION=sqlite DB_DATABASE="$SCRATCH_DB" php artisan migrate --force
```

Expected: the rollback prints `2026_12_03_000000_add_crm_campaign_delivery_tracking ... DONE`, and the second migrate runs it again without error.

- [ ] **Step 9: Run the CRM suite**

Run: `php artisan test --filter=Crm`
Expected: PASS.

- [ ] **Step 10: Commit**

```bash
git add database/migrations/2026_12_03_000000_add_crm_campaign_delivery_tracking.php app/Models/CrmDeliveryState.php app/Services/CrmDeliveryControl.php app/Models/CrmCampaignRecipient.php tests/Feature/CrmDeliveryControlTest.php
git commit -m "Add CRM delivery tracking columns and a global sending switch

Phase 4 needs to know when SES accepted each email, link SES
notifications back to recipients, and stop all sending when
something goes wrong until an administrator resumes it."
```

---

### Task 2: CRM mailer, configuration and test fixtures

**Files:**
- Modify: `config/crm.php`
- Modify: `config/mail.php`
- Modify: `.env.example`
- Modify: `app/Mail/CrmCampaignMail.php`
- Create: `tests/Support/FakeSesTransport.php`
- Create: `tests/Support/BuildsCrmSendingFixtures.php`
- Test: `tests/Feature/CrmMailerTest.php`

**Interfaces:**
- Consumes: Task 1 `CrmCampaignRecipient` statuses.
- Produces:
  - Config keys `crm.mailer`, `crm.ses.configuration_set`, `crm.ses.sns_topic_arn`, `crm.send_rate_per_second` (float), `crm.daily_limit` (int), `crm.pause_bounce_rate` (float), `crm.pause_complaint_rate` (float), `crm.pause_minimum_sent` (int).
  - Mailer `mail.mailers.crm_ses`.
  - `new CrmCampaignMail(CrmRenderedEmail $email, array $extraHeaders = [])`.
  - `Tests\Support\FakeSesTransport` with `public array $sentEmails` (list of `Symfony\Component\Mime\Email`), `failNextSendWith(Throwable)`, static `awsFailure(string $awsErrorCode, string $message = 'AWS error', int $statusCode = 400): TransportException`, static `connectionFailure(int $curlErrorNumber): TransportException`. Message ids are `fake-ses-0001`, `fake-ses-0002`, ….
  - Trait `Tests\Support\BuildsCrmSendingFixtures`: `useFakeSesMailer(): FakeSesTransport`, `crmEvent(string $title = 'River Run'): Event`, `campaignInStatus(string $status, string $category = CrmCampaign::CATEGORY_EVENT_NOTIFICATION): CrmCampaign`, `campaignRecipient(CrmCampaign $campaign, string $email, array $attributes = []): CrmCampaignRecipient`, `crmAdmin(): User`, `defaultMailerMessageCount(): int`.

- [ ] **Step 1: Write the fake transport**

`tests/Support/FakeSesTransport.php`:

```php
<?php

namespace Tests\Support;

use Aws\Command;
use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Stands in for Laravel's SES transport: adds the X-SES-Message-ID header the real transport adds,
 * or throws the same TransportException-wrapping-AwsException shape the real transport throws.
 */
final class FakeSesTransport extends AbstractTransport
{
    /** @var list<Email> */
    public array $sentEmails = [];

    private ?Throwable $nextFailure = null;

    private int $messageNumber = 0;

    public function failNextSendWith(Throwable $failure): void
    {
        $this->nextFailure = $failure;
    }

    public static function awsFailure(string $awsErrorCode, string $message = 'AWS error', int $statusCode = 400): TransportException
    {
        $awsException = new AwsException($message, new Command('SendRawEmail'), [
            'code' => $awsErrorCode,
            'message' => $message,
            'response' => new Response($statusCode),
        ]);

        return new TransportException("Request to AWS SES API failed. Reason: {$message}.", 0, $awsException);
    }

    public static function connectionFailure(int $curlErrorNumber): TransportException
    {
        $connectException = new ConnectException(
            "cURL error {$curlErrorNumber}",
            new Request('POST', 'https://email.us-east-1.amazonaws.com'),
            null,
            ['errno' => $curlErrorNumber]
        );
        $awsException = new AwsException('Error executing "SendRawEmail"', new Command('SendRawEmail'), [
            'connection_error' => true,
            'exception' => $connectException,
        ], $connectException);

        return new TransportException('Request to AWS SES API failed.', 0, $awsException);
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->nextFailure !== null) {
            $failure = $this->nextFailure;
            $this->nextFailure = null;

            throw $failure;
        }

        $this->messageNumber++;
        $original = $message->getOriginalMessage();
        $original->getHeaders()->addTextHeader('X-SES-Message-ID', sprintf('fake-ses-%04d', $this->messageNumber));
        $this->sentEmails[] = $original;
    }

    public function __toString(): string
    {
        return 'fake-ses';
    }
}
```

- [ ] **Step 2: Write the shared fixtures trait**

`tests/Support/BuildsCrmSendingFixtures.php`:

```php
<?php

namespace Tests\Support;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContact;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** Fixtures for CRM sending tests: campaigns in any status, recipients, an admin and the fake SES mailer. */
trait BuildsCrmSendingFixtures
{
    protected function useFakeSesMailer(): FakeSesTransport
    {
        $fakeSes = new FakeSesTransport();
        Mail::extend('fake-ses', fn (): FakeSesTransport => $fakeSes);
        config(['mail.mailers.crm_ses' => ['transport' => 'fake-ses'], 'crm.mailer' => 'crm_ses']);
        Mail::purge('crm_ses');

        return $fakeSes;
    }

    protected function crmEvent(string $title = 'River Run'): Event
    {
        return Event::create(['title' => $title, 'slug' => Event::generateUniqueSlug($title), 'content' => 'CRM fixture.']);
    }

    protected function campaignInStatus(string $status, string $category = CrmCampaign::CATEGORY_EVENT_NOTIFICATION): CrmCampaign
    {
        $campaign = CrmCampaign::create([
            'title' => 'Photos live',
            'category' => $category,
            'audience_type' => CrmCampaign::AUDIENCE_EVENTS,
            'subject' => 'Your photos are live',
            'body_html' => '<p>Hello {{first_name}}</p>',
        ]);
        $campaign->events()->attach($this->crmEvent());
        $campaign->forceFill(['status' => $status, 'scheduled_at' => now()->subMinute()])->save();

        return $campaign->refresh();
    }

    /** @param array<string, mixed> $attributes recipient column overrides */
    protected function campaignRecipient(CrmCampaign $campaign, string $email, array $attributes = []): CrmCampaignRecipient
    {
        $contact = CrmContact::create(['email_normalized' => CrmContact::normalizeEmail($email), 'email_original' => $email]);
        $contact->events()->attach($campaign->events()->first());

        return CrmCampaignRecipient::query()->forceCreate(array_merge([
            'crm_campaign_id' => $campaign->id,
            'crm_contact_id' => $contact->id,
            'event_id' => null,
            'status' => CrmCampaignRecipient::STATUS_PENDING,
        ], $attributes))->refresh();
    }

    protected function crmAdmin(): User
    {
        /** @var User $admin */
        $admin = User::factory()->createOne();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    /** Messages the default (transactional) mailer sent; tests run it on the array transport. */
    protected function defaultMailerMessageCount(): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    }
}
```

- [ ] **Step 3: Write the failing test**

`tests/Feature/CrmMailerTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Mail\CrmCampaignMail;
use App\Models\Event;
use App\Models\Order;
use App\Services\CrmRenderedEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmMailerTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_crm_ses_mailer_leaves_retries_to_the_send_job(): void
    {
        $this->assertSame('crm_ses', config('crm.mailer'));
        $this->assertSame('ses', config('mail.mailers.crm_ses.transport'));
        $this->assertSame(0, config('mail.mailers.crm_ses.retries'));
    }

    public function test_campaign_mail_carries_extra_headers_and_returns_the_ses_message_id(): void
    {
        $fakeSes = $this->useFakeSesMailer();
        $mail = new CrmCampaignMail(new CrmRenderedEmail('Subject', '<p>Hi</p>', 'Hi'), ['List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);

        $sentMessage = Mail::mailer('crm_ses')->to('ana@example.com')->send($mail);

        $this->assertSame('fake-ses-0001', $sentMessage->getOriginalMessage()->getHeaders()->get('X-SES-Message-ID')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $fakeSes->sentEmails[0]->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    public function test_receipt_email_keeps_the_default_mailer_when_crm_uses_ses(): void
    {
        $fakeSes = $this->useFakeSesMailer();

        $this->actingAs($this->crmAdmin())->post(route('payments.resend-receipt', $this->paidOrder()));

        $this->assertSame([], $fakeSes->sentEmails);
        $this->assertSame(1, $this->defaultMailerMessageCount());
    }

    private function paidOrder(): Order
    {
        $event = Event::create([
            'title' => 'City Run', 'slug' => 'city-run', 'content' => 'A city road race.', 'status' => Event::STATUS_PUBLISHED,
            'published' => true, 'price_cents' => 1000, 'timezone' => 'America/New_York', 'country_code' => 'US',
        ]);

        return Order::create([
            'event_id' => $event->id, 'customer_email' => 'buyer@example.com', 'currency' => 'usd',
            'photo_count' => 1, 'unit_price_cents' => 1000, 'subtotal_cents' => 1000, 'commission_percentage' => 20,
            'total_cents' => 1000, 'payment_status' => Order::PAYMENT_PAID, 'fulfillment_status' => Order::FULFILLMENT_READY,
        ]);
    }
}
```

- [ ] **Step 4: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmMailerTest.php`
Expected: FAIL. `test_crm_ses_mailer_leaves_retries_to_the_send_job` fails because `crm.mailer` is null. The header test fails with `Too many arguments` or a missing header.

- [ ] **Step 5: Add the configuration**

Replace `config/crm.php` with:

```php
<?php

return [
    // Sender for CRM campaigns; falls back to the application's MAIL_FROM_* identity.
    'from_address' => env('CRM_FROM_ADDRESS'),
    'from_name' => env('CRM_FROM_NAME'),

    // Mailer used only for CRM campaigns; transactional mail keeps the default mailer.
    'mailer' => env('CRM_MAILER', 'crm_ses'),

    'ses' => [
        // Configuration set whose event destination publishes bounces and complaints to SNS.
        'configuration_set' => env('CRM_SES_CONFIGURATION_SET', 'wivor-crm'),
        // Only SNS messages from this topic are accepted by /crm/ses/notifications.
        'sns_topic_arn' => env('CRM_SES_SNS_TOPIC_ARN'),
    ],

    // Global limits across all campaigns. Raise to about 80% of the real SES quota once checked.
    'send_rate_per_second' => (float) env('CRM_SEND_RATE_PER_SECOND', 1),
    'daily_limit' => (int) env('CRM_DAILY_LIMIT', 2000),

    // Sending pauses when a campaign passes these rates, below the levels at which AWS reviews an account.
    'pause_bounce_rate' => (float) env('CRM_PAUSE_BOUNCE_RATE', 0.04),
    'pause_complaint_rate' => (float) env('CRM_PAUSE_COMPLAINT_RATE', 0.0008),
    'pause_minimum_sent' => (int) env('CRM_PAUSE_MINIMUM_SENT', 100),
];
```

In `config/mail.php`, add this entry inside `'mailers' => [`, directly after the existing `'ses' => [...]` entry:

```php
        // CRM campaigns only. Use a least-privilege IAM user that can only call ses:SendRawEmail.
        'crm_ses' => [
            'transport' => 'ses',
            'key' => env('CRM_SES_KEY') ?: env('AWS_ACCESS_KEY_ID'),
            'secret' => env('CRM_SES_SECRET') ?: env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('CRM_SES_REGION') ?: env('AWS_DEFAULT_REGION', 'us-east-1'),
            // The send job owns retries: an SDK retry after a timeout could deliver the same email twice.
            'retries' => 0,
            'http' => ['connect_timeout' => 5, 'timeout' => 30],
        ],
```

In `.env.example`, replace the block that starts with `# Optional CRM sender` with:

```dotenv
# Optional CRM sender; defaults to MAIL_FROM_ADDRESS / MAIL_FROM_NAME.
CRM_FROM_ADDRESS=
CRM_FROM_NAME=
# CRM campaigns send through Amazon SES; transactional mail keeps MAIL_MAILER.
CRM_MAILER=crm_ses
# Keys of the IAM user limited to ses:SendRawEmail; empty falls back to AWS_*.
CRM_SES_KEY=
CRM_SES_SECRET=
CRM_SES_REGION=
CRM_SES_CONFIGURATION_SET=wivor-crm
CRM_SES_SNS_TOPIC_ARN=
CRM_SEND_RATE_PER_SECOND=1
CRM_DAILY_LIMIT=2000
CRM_PAUSE_BOUNCE_RATE=0.04
CRM_PAUSE_COMPLAINT_RATE=0.0008
CRM_PAUSE_MINIMUM_SENT=100
```

- [ ] **Step 6: Let the campaign mail carry headers**

In `app/Mail/CrmCampaignMail.php`, add `use Illuminate\Mail\Mailables\Headers;`, then replace the constructor and add `headers()`:

```php
    /** @param array<string, string> $extraHeaders list-unsubscribe and SES headers added for real sends */
    public function __construct(public CrmRenderedEmail $email, public array $extraHeaders = [])
    {
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->extraHeaders);
    }
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `php artisan test tests/Feature/CrmMailerTest.php tests/Feature/CrmCampaignHttpTest.php`
Expected: PASS. The existing campaign HTTP tests still pass, because test sends use no extra headers.

- [ ] **Step 8: Commit**

```bash
git add config/crm.php config/mail.php .env.example app/Mail/CrmCampaignMail.php tests/Support/FakeSesTransport.php tests/Support/BuildsCrmSendingFixtures.php tests/Feature/CrmMailerTest.php
git commit -m "Add a dedicated SES mailer and sending limits for CRM campaigns

CRM campaigns must go through Amazon SES with their own IAM user,
while receipts and password resets stay on the default mailer.
SDK retries are off so a timeout can never send an email twice."
```

---

### Task 3: Classify send failures

**Files:**
- Create: `app/Services/CrmSendFailure.php`
- Create: `app/Services/CrmSendFailureClassifier.php`
- Test: `tests/Unit/CrmSendFailureClassifierTest.php`

**Interfaces:**
- Consumes: `Tests\Support\FakeSesTransport::awsFailure()`, `::connectionFailure()` (Task 2).
- Produces:
  - `enum CrmSendFailure: string { Retry, Reject, PauseSending, Ambiguous, Unexpected }`.
  - `CrmSendFailureClassifier::classify(Throwable $failure): CrmSendFailure`.
  - `CrmSendFailureClassifier::awsErrorCode(Throwable $failure): ?string`.

- [ ] **Step 1: Write the failing test**

`tests/Unit/CrmSendFailureClassifierTest.php`:

```php
<?php

namespace Tests\Unit;

use App\Services\CrmSendFailure;
use App\Services\CrmSendFailureClassifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FakeSesTransport;

class CrmSendFailureClassifierTest extends TestCase
{
    private const CURL_COULDNT_RESOLVE_HOST = 6;
    private const CURL_COULDNT_CONNECT = 7;
    private const CURL_OPERATION_TIMEDOUT = 28;
    private const CURL_RECV_ERROR = 56;

    public function test_rate_throttling_is_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));
    }

    public function test_daily_quota_throttling_pauses_sending(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::PauseSending, FakeSesTransport::awsFailure('Throttling', 'Daily message quota exceeded.'));
    }

    public function test_server_errors_are_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::awsFailure('ServiceUnavailable', 'Service unavailable', 503));
    }

    public function test_connection_failures_before_sending_are_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::connectionFailure(self::CURL_COULDNT_CONNECT));
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::connectionFailure(self::CURL_COULDNT_RESOLVE_HOST));
    }

    public function test_timeouts_and_lost_connections_are_ambiguous(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Ambiguous, FakeSesTransport::connectionFailure(self::CURL_OPERATION_TIMEDOUT));
        $this->assertClassifiedAs(CrmSendFailure::Ambiguous, FakeSesTransport::connectionFailure(self::CURL_RECV_ERROR));
    }

    public function test_rejected_messages_fail_without_retry(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Reject, FakeSesTransport::awsFailure('MessageRejected'));
        $this->assertClassifiedAs(CrmSendFailure::Reject, FakeSesTransport::awsFailure('InvalidParameterValue', 'Illegal address'));
    }

    public function test_account_and_credential_errors_pause_sending(): void
    {
        foreach (['AccessDenied', 'InvalidClientTokenId', 'SignatureDoesNotMatch', 'AccountSendingPausedException', 'MailFromDomainNotVerifiedException', 'ConfigurationSetDoesNotExist'] as $awsErrorCode) {
            $this->assertClassifiedAs(CrmSendFailure::PauseSending, FakeSesTransport::awsFailure($awsErrorCode), $awsErrorCode);
        }
    }

    public function test_other_errors_are_unexpected(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Unexpected, FakeSesTransport::awsFailure('SomethingNew'));
        $this->assertClassifiedAs(CrmSendFailure::Unexpected, new RuntimeException('View failed to render.'));
    }

    public function test_aws_error_code_is_read_from_the_wrapped_exception(): void
    {
        $classifier = new CrmSendFailureClassifier();

        $this->assertSame('MessageRejected', $classifier->awsErrorCode(FakeSesTransport::awsFailure('MessageRejected')));
        $this->assertNull($classifier->awsErrorCode(new RuntimeException('No AWS involved.')));
    }

    private function assertClassifiedAs(CrmSendFailure $expected, \Throwable $failure, string $message = ''): void
    {
        $this->assertSame($expected, (new CrmSendFailureClassifier())->classify($failure), $message);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Unit/CrmSendFailureClassifierTest.php`
Expected: FAIL with `Class "App\Services\CrmSendFailure" not found`.

- [ ] **Step 3: Write the enum**

`app/Services/CrmSendFailure.php`:

```php
<?php

namespace App\Services;

/** What the send job does after Amazon SES or the mailer throws. */
enum CrmSendFailure: string
{
    /** Temporary problem: back to pending with backoff, until the attempts run out. */
    case Retry = 'retry';
    /** SES refused this message: failed, no retry. */
    case Reject = 'reject';
    /** Account or credential problem that affects every email: pause all CRM sending. */
    case PauseSending = 'pause_sending';
    /** The request may have reached SES: failed, no retry, because a duplicate is worse than a miss. */
    case Ambiguous = 'ambiguous';
    /** Anything else: failed and logged as an error. */
    case Unexpected = 'unexpected';
}
```

- [ ] **Step 4: Write the classifier**

`app/Services/CrmSendFailureClassifier.php`:

```php
<?php

namespace App\Services;

use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Map an exception from Laravel's SES transport to what the send job should do.
 * The transport wraps the SDK's AwsException in a Symfony TransportException.
 */
class CrmSendFailureClassifier
{
    private const THROTTLING_ERROR_CODE = 'Throttling';

    /** SES reports the daily quota with the same code as the rate limit; only the message differs. */
    private const DAILY_QUOTA_MESSAGE = 'Daily message quota exceeded';

    private const REJECT_ERROR_CODES = ['MessageRejected', 'InvalidParameterValue'];

    private const PAUSE_ERROR_CODES = [
        'AccessDenied',
        'AccessDeniedException',
        'InvalidClientTokenId',
        'SignatureDoesNotMatch',
        'AccountSendingPausedException',
        'MailFromDomainNotVerified',
        'MailFromDomainNotVerifiedException',
        'ConfigurationSetDoesNotExist',
    ];

    private const FIRST_SERVER_ERROR_STATUS = 500;

    /** cURL errors raised before any request bytes left: DNS lookup (6), TCP connect (7), TLS handshake (35). */
    private const NOT_SENT_CURL_ERRORS = [6, 7, 35];

    public function classify(Throwable $failure): CrmSendFailure
    {
        $awsException = $this->awsException($failure);

        if ($awsException === null) {
            return CrmSendFailure::Unexpected;
        }

        if ($awsException->isConnectionError()) {
            return $this->classifyConnectionFailure($awsException);
        }

        $awsErrorCode = (string) $awsException->getAwsErrorCode();

        if ($awsErrorCode === self::THROTTLING_ERROR_CODE) {
            return str_contains((string) $awsException->getAwsErrorMessage(), self::DAILY_QUOTA_MESSAGE)
                ? CrmSendFailure::PauseSending
                : CrmSendFailure::Retry;
        }

        if (in_array($awsErrorCode, self::PAUSE_ERROR_CODES, true)) {
            return CrmSendFailure::PauseSending;
        }

        if (in_array($awsErrorCode, self::REJECT_ERROR_CODES, true)) {
            return CrmSendFailure::Reject;
        }

        if (($awsException->getStatusCode() ?? 0) >= self::FIRST_SERVER_ERROR_STATUS) {
            return CrmSendFailure::Retry;
        }

        return CrmSendFailure::Unexpected;
    }

    public function awsErrorCode(Throwable $failure): ?string
    {
        return $this->awsException($failure)?->getAwsErrorCode();
    }

    private function awsException(Throwable $failure): ?AwsException
    {
        $previous = $failure instanceof TransportExceptionInterface ? $failure->getPrevious() : null;

        return $previous instanceof AwsException ? $previous : null;
    }

    private function classifyConnectionFailure(AwsException $awsException): CrmSendFailure
    {
        $connectException = $awsException->getPrevious();
        $curlErrorNumber = $connectException instanceof ConnectException
            ? ($connectException->getHandlerContext()['errno'] ?? null)
            : null;

        return in_array($curlErrorNumber, self::NOT_SENT_CURL_ERRORS, true)
            ? CrmSendFailure::Retry
            : CrmSendFailure::Ambiguous;
    }
}
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `php artisan test tests/Unit/CrmSendFailureClassifierTest.php`
Expected: PASS (9 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/CrmSendFailure.php app/Services/CrmSendFailureClassifier.php tests/Unit/CrmSendFailureClassifierTest.php
git commit -m "Classify Amazon SES send failures for CRM campaigns

Each SES error needs a different response: retry later, give up on
the address, pause all sending, or fail without retry when the email
may already have been delivered."
```

---

### Task 4: Suppression recorder and single-contact eligibility

**Files:**
- Create: `app/Services/CrmSuppressionRecorder.php`
- Modify: `app/Services/CrmAudienceBuilder.php`
- Test: `tests/Feature/CrmSuppressionAndEligibilityTest.php`

**Interfaces:**
- Consumes: `BuildsCrmSendingFixtures` (Task 2).
- Produces:
  - `CrmSuppressionRecorder::record(string $email, string $reason, string $category): CrmSuppression` (idempotent per address + category, WiVor-wide scope).
  - `CrmAudienceBuilder::isEligible(CrmCampaign $campaign, int $contactId): bool`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmSuppressionAndEligibilityTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CrmCampaign;
use App\Models\CrmContactConsent;
use App\Models\CrmSuppression;
use App\Services\CrmAudienceBuilder;
use App\Services\CrmSuppressionRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmSuppressionAndEligibilityTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_recording_the_same_suppression_twice_keeps_one_row(): void
    {
        $recorder = app(CrmSuppressionRecorder::class);

        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);
        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);

        $this->assertDatabaseCount('crm_suppressions', 1);
    }

    public function test_suppression_is_stored_normalized_and_linked_to_the_contact(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $recipient = $this->campaignRecipient($campaign, 'ana@example.com');

        $suppression = app(CrmSuppressionRecorder::class)->record('  Ana@Example.COM ', CrmSuppression::REASON_BOUNCE, CrmSuppression::CATEGORY_ALL);

        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame($recipient->crm_contact_id, $suppression->crm_contact_id);
        $this->assertNull($suppression->scope_event_id);
    }

    public function test_different_categories_are_separate_suppressions(): void
    {
        $recorder = app(CrmSuppressionRecorder::class);

        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);
        $recorder->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmSuppression::CATEGORY_ALL);

        $this->assertDatabaseCount('crm_suppressions', 2);
    }

    public function test_contact_suppressed_after_scheduling_is_no_longer_eligible(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $ana = $this->campaignRecipient($campaign, 'ana@example.com');
        $bo = $this->campaignRecipient($campaign, 'bo@example.com');
        $audienceBuilder = app(CrmAudienceBuilder::class);
        $this->assertTrue($audienceBuilder->isEligible($campaign, $ana->crm_contact_id));

        app(CrmSuppressionRecorder::class)->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_OPERATIONAL);

        $this->assertFalse($audienceBuilder->isEligible($campaign, $ana->crm_contact_id));
        $this->assertTrue($audienceBuilder->isEligible($campaign, $bo->crm_contact_id));
    }

    public function test_marketing_unsubscribe_does_not_block_event_notifications(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $ana = $this->campaignRecipient($campaign, 'ana@example.com');

        app(CrmSuppressionRecorder::class)->record('ana@example.com', CrmSuppression::REASON_UNSUBSCRIBE, CrmContactConsent::CATEGORY_MARKETING);

        $this->assertTrue(app(CrmAudienceBuilder::class)->isEligible($campaign, $ana->crm_contact_id));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmSuppressionAndEligibilityTest.php`
Expected: FAIL with `Class "App\Services\CrmSuppressionRecorder" not found`.

- [ ] **Step 3: Write the recorder**

`app/Services/CrmSuppressionRecorder.php`:

```php
<?php

namespace App\Services;

use App\Models\CrmContact;
use App\Models\CrmSuppression;

/**
 * Record a WiVor-wide suppression for an address. Repeated unsubscribes and duplicate SES
 * notifications return the existing row instead of adding another.
 */
class CrmSuppressionRecorder
{
    public function record(string $email, string $reason, string $category): CrmSuppression
    {
        $emailNormalized = CrmContact::normalizeEmail($email);

        return CrmSuppression::query()->firstOrCreate(
            ['email_normalized' => $emailNormalized, 'category' => $category, 'scope_event_id' => null],
            ['reason' => $reason, 'crm_contact_id' => CrmContact::query()->where('email_normalized', $emailNormalized)->value('id')]
        );
    }
}
```

- [ ] **Step 4: Add the single-contact eligibility check**

In `app/Services/CrmAudienceBuilder.php`, add after `eligibleContacts()`:

```php
    /** Re-check one contact right before sending, with the same rules used when the campaign was scheduled. */
    public function isEligible(CrmCampaign $campaign, int $contactId): bool
    {
        return $this->eligibleContacts($campaign)->whereKey($contactId)->exists();
    }
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `php artisan test tests/Feature/CrmSuppressionAndEligibilityTest.php tests/Feature/CrmAudienceBuilderTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/CrmSuppressionRecorder.php app/Services/CrmAudienceBuilder.php tests/Feature/CrmSuppressionAndEligibilityTest.php
git commit -m "Record CRM suppressions once and re-check one contact before sending

Unsubscribes and SES notifications can repeat, and an address may be
suppressed after a campaign was scheduled, so each send must check
eligibility again right before it goes out."
```

---

### Task 5: Unsubscribe page and one-click endpoint

**Files:**
- Create: `app/Http/Controllers/CrmUnsubscribeController.php`
- Create: `app/Http/Requests/CrmUnsubscribeRequest.php`
- Create: `resources/views/crm/unsubscribe.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/CrmUnsubscribeTest.php`

**Interfaces:**
- Consumes: `CrmSuppressionRecorder::record()` (Task 4), `CrmCampaign::consentCategory()` (existing), fixtures (Task 2).
- Produces: route `crm.unsubscribe` (GET) and `crm.unsubscribe.store` (POST), both `/crm/unsubscribe/{recipient}`, used with `URL::signedRoute('crm.unsubscribe', ['recipient' => $id])`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmUnsubscribeTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Http\Middleware\PreventRequestForgery;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContactConsent;
use App\Models\CrmSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmUnsubscribeTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_opening_the_link_shows_the_choice_and_records_nothing(): void
    {
        $recipient = $this->sentRecipient();

        $this->get($this->unsubscribeUrl($recipient))
            ->assertOk()
            ->assertSee('Stop emails from WiVor?')
            ->assertSee('Stop emails like this')
            ->assertSee('Stop all WiVor emails');

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_stop_emails_like_this_records_the_campaign_category(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk()->assertSee('You are unsubscribed');

        $suppression = CrmSuppression::sole();
        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame(CrmSuppression::REASON_UNSUBSCRIBE, $suppression->reason);
        $this->assertSame(CrmContactConsent::CATEGORY_OPERATIONAL, $suppression->category);
        $this->assertNull($suppression->scope_event_id);
    }

    public function test_marketing_campaign_unsubscribe_records_the_marketing_category(): void
    {
        $recipient = $this->sentRecipient(CrmCampaign::CATEGORY_NEWSLETTER);

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();

        $this->assertSame(CrmContactConsent::CATEGORY_MARKETING, CrmSuppression::sole()->category);
    }

    public function test_stop_all_records_every_category(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'all'])->assertOk();

        $this->assertSame(CrmSuppression::CATEGORY_ALL, CrmSuppression::sole()->category);
    }

    public function test_one_click_post_records_the_campaign_category_without_a_csrf_token(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertSame(CrmContactConsent::CATEGORY_OPERATIONAL, CrmSuppression::sole()->category);
        $this->assertContains(PreventRequestForgery::class, Route::getRoutes()->getByName('crm.unsubscribe.store')->excludedMiddleware());
    }

    public function test_invalid_signature_is_forbidden(): void
    {
        $recipient = $this->sentRecipient();
        $otherRecipient = $this->campaignRecipient($recipient->campaign, 'bo@example.com');
        $tamperedUrl = str_replace("/crm/unsubscribe/{$recipient->id}", "/crm/unsubscribe/{$otherRecipient->id}", $this->unsubscribeUrl($recipient));

        $this->get($tamperedUrl)->assertForbidden();
        $this->post(route('crm.unsubscribe.store', $recipient), ['scope' => 'all'])->assertForbidden();
        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_repeated_unsubscribe_creates_one_suppression(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();
        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'category'])->assertOk();

        $this->assertDatabaseCount('crm_suppressions', 1);
    }

    public function test_unknown_choice_is_rejected(): void
    {
        $recipient = $this->sentRecipient();

        $this->post($this->unsubscribeUrl($recipient), ['scope' => 'everything-forever'])->assertSessionHasErrors('scope');

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    private function sentRecipient(string $category = CrmCampaign::CATEGORY_EVENT_NOTIFICATION): CrmCampaignRecipient
    {
        return $this->campaignRecipient(
            $this->campaignInStatus(CrmCampaign::STATUS_SENDING, $category),
            'ana@example.com',
            ['status' => CrmCampaignRecipient::STATUS_SENT]
        );
    }

    private function unsubscribeUrl(CrmCampaignRecipient $recipient): string
    {
        return URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmUnsubscribeTest.php`
Expected: FAIL with `Route [crm.unsubscribe] not defined.`

- [ ] **Step 3: Write the form request**

`app/Http/Requests/CrmUnsubscribeRequest.php`:

```php
<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The unsubscribe choice from the page form, or an RFC 8058 one-click POST from a mail client. */
class CrmUnsubscribeRequest extends FormRequest
{
    public const SCOPE_CAMPAIGN_CATEGORY = 'category';
    public const SCOPE_ALL = 'all';

    private const ONE_CLICK_VALUE = 'One-Click';

    /** The signed URL is the authorization: only the emailed link carries a valid signature. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope' => ['nullable', Rule::in([self::SCOPE_CAMPAIGN_CATEGORY, self::SCOPE_ALL])],
            'List-Unsubscribe' => ['nullable', Rule::in([self::ONE_CLICK_VALUE])],
        ];
    }

    /** One-click and "Stop emails like this" both stop the campaign's category only. */
    public function wantsAllEmailsStopped(): bool
    {
        return $this->validated('scope') === self::SCOPE_ALL;
    }
}
```

- [ ] **Step 4: Write the controller**

`app/Http/Controllers/CrmUnsubscribeController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Http\Requests\CrmUnsubscribeRequest;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmSuppression;
use App\Services\CrmSuppressionRecorder;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Public unsubscribe from a CRM email. GET only shows the choice, because email security
 * scanners open links; the suppression is recorded on POST.
 */
class CrmUnsubscribeController extends Controller
{
    public function __construct(private readonly CrmSuppressionRecorder $suppressionRecorder)
    {
    }

    public function show(CrmCampaignRecipient $recipient): View
    {
        return view('crm.unsubscribe', ['stoppedCategory' => null]);
    }

    public function store(CrmUnsubscribeRequest $request, CrmCampaignRecipient $recipient): View
    {
        $category = $request->wantsAllEmailsStopped()
            ? CrmSuppression::CATEGORY_ALL
            : $recipient->campaign->consentCategory();

        $this->suppressionRecorder->record($recipient->contact->email_normalized, CrmSuppression::REASON_UNSUBSCRIBE, $category);

        Log::info('CRM unsubscribe recorded.', [
            'event' => 'crm.unsubscribe.recorded',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'category' => $category,
        ]);

        return view('crm.unsubscribe', ['stoppedCategory' => $category]);
    }
}
```

- [ ] **Step 5: Write the page**

`resources/views/crm/unsubscribe.blade.php`:

```blade
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Email preferences · WiVor</title>
    <style>
        body { margin: 0; padding: 16px; font-family: Arial, Helvetica, sans-serif; background: #f4f4f5; color: #1f2933; }
        main { max-width: 480px; margin: 48px auto; padding: 32px; background: #ffffff; border-radius: 8px; }
        h1 { font-size: 22px; margin-top: 0; }
        button { display: block; width: 100%; margin-top: 12px; padding: 12px; border: 0; border-radius: 6px; font-size: 16px; cursor: pointer; }
        .primary { background: #ff8a3d; color: #ffffff; }
        .secondary { background: #e4e7eb; color: #1f2933; }
    </style>
</head>
<body>
<main>
    @if ($stoppedCategory === null)
        <h1>Stop emails from WiVor?</h1>
        <p>Choose what you no longer want to receive at this address.</p>
        <form method="POST" action="{{ url()->full() }}">
            @csrf
            <button type="submit" class="primary" name="scope" value="category">Stop emails like this</button>
            <button type="submit" class="secondary" name="scope" value="all">Stop all WiVor emails</button>
        </form>
    @else
        <h1>You are unsubscribed</h1>
        @if ($stoppedCategory === \App\Models\CrmSuppression::CATEGORY_ALL)
            <p>WiVor will not send you any more news or event emails. Receipts for purchases you make are still sent.</p>
        @else
            <p>WiVor will not send you any more emails like this one.</p>
        @endif
    @endif
</main>
</body>
</html>
```

- [ ] **Step 6: Add the routes**

In `routes/web.php`, add the imports after `use Illuminate\Support\Facades\Auth;`:

```php
use App\Http\Controllers\CrmUnsubscribeController;
use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
```

Append at the end of the file:

```php
// Unsubscribe links in CRM emails. The signature protects them, so the one-click POST from mail clients skips CSRF.
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'show'])->name('crm.unsubscribe');
    Route::post('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'store'])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('crm.unsubscribe.store');
});
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `php artisan test tests/Feature/CrmUnsubscribeTest.php`
Expected: PASS (8 tests).

- [ ] **Step 8: Commit**

```bash
git add app/Http/Controllers/CrmUnsubscribeController.php app/Http/Requests/CrmUnsubscribeRequest.php resources/views/crm/unsubscribe.blade.php routes/web.php tests/Feature/CrmUnsubscribeTest.php
git commit -m "Add signed unsubscribe links with one-click support for CRM emails

Real campaign emails need a working unsubscribe. Opening the link
only shows a choice, so mail scanners cannot unsubscribe people; the
RFC 8058 one-click POST is accepted without a CSRF token."
```

---

### Task 6: Send one recipient through SES

**Files:**
- Create: `app/Services/CrmCampaignSender.php`
- Create: `app/Jobs/SendCrmCampaignEmail.php`
- Test: `tests/Feature/SendCrmCampaignEmailTest.php`

**Interfaces:**
- Consumes: `CrmDeliveryControl` (Task 1), `CrmSendFailureClassifier`, `CrmSendFailure` (Task 3), `CrmAudienceBuilder::isEligible()` (Task 4), route `crm.unsubscribe` (Task 5), `CrmCampaignMail` with headers (Task 2), existing `CrmCampaignRenderer::render()` and `CrmRecipientValues::forContact()`.
- Produces:
  - `CrmCampaignSender::send(int $recipientId): void`, `CrmCampaignSender::MAX_ATTEMPTS = 3`, `CrmCampaignSender::AMBIGUOUS_RESULT_ERROR`.
  - `SendCrmCampaignEmail::__construct(int $crmCampaignRecipientId)`, `SendCrmCampaignEmail::QUEUE = 'crm'`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/SendCrmCampaignEmailTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmContactConsent;
use App\Models\CrmDeliveryState;
use App\Models\CrmSuppression;
use App\Services\CrmCampaignSender;
use App\Services\CrmDeliveryControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\Support\FakeSesTransport;
use Tests\TestCase;

class SendCrmCampaignEmailTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    private const CURL_COULDNT_CONNECT = 7;
    private const CURL_OPERATION_TIMEDOUT = 28;

    private FakeSesTransport $fakeSes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSes = $this->useFakeSesMailer();
    }

    public function test_sends_through_the_crm_mailer_with_unsubscribe_link_and_list_headers(): void
    {
        $recipient = $this->queuedRecipient();

        SendCrmCampaignEmail::dispatchSync($recipient->id);

        $this->assertCount(1, $this->fakeSes->sentEmails);
        $email = $this->fakeSes->sentEmails[0];
        $headers = $email->getHeaders();
        $this->assertSame('ana@example.com', $email->getTo()[0]->getAddress());
        $this->assertStringContainsString("/crm/unsubscribe/{$recipient->id}?signature=", $headers->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertSame('wivor-crm', $headers->get('X-SES-CONFIGURATION-SET')->getBodyAsString());
        $this->assertStringContainsString("/crm/unsubscribe/{$recipient->id}?signature=", $email->getHtmlBody());
        $this->assertSame(0, $this->defaultMailerMessageCount());
    }

    public function test_successful_send_stores_the_ses_message_id_and_time(): void
    {
        $this->travelTo(now()->startOfSecond());
        $recipient = $this->queuedRecipient();

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $recipient->status);
        $this->assertSame('fake-ses-0001', $recipient->provider_message_id);
        $this->assertSame(now()->toDateTimeString(), $recipient->sent_at->toDateTimeString());
    }

    public function test_contact_suppressed_after_scheduling_is_skipped(): void
    {
        $recipient = $this->queuedRecipient();
        CrmSuppression::create(['email_normalized' => 'ana@example.com', 'reason' => CrmSuppression::REASON_UNSUBSCRIBE, 'category' => CrmContactConsent::CATEGORY_OPERATIONAL]);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_paused_campaign_returns_the_recipient_to_pending(): void
    {
        $recipient = $this->queuedRecipient(CrmCampaign::STATUS_PAUSED);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_paused_crm_sending_returns_the_recipient_to_pending(): void
    {
        $recipient = $this->queuedRecipient();
        app(CrmDeliveryControl::class)->pause('Test pause.');

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_cancelled_campaign_skips_the_recipient(): void
    {
        $recipient = $this->queuedRecipient(CrmCampaign::STATUS_CANCELLED);

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $recipient->refresh()->status);
        $this->assertSame([], $this->fakeSes->sentEmails);
    }

    public function test_job_does_nothing_when_the_recipient_is_gone_or_no_longer_queued(): void
    {
        $sentRecipient = $this->queuedRecipient(attributes: ['status' => CrmCampaignRecipient::STATUS_SENT]);
        $deletedRecipient = $this->campaignRecipient($sentRecipient->campaign, 'gone@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        $deletedRecipient->contact->delete();

        app(CrmCampaignSender::class)->send($sentRecipient->id);
        app(CrmCampaignSender::class)->send($deletedRecipient->id);

        $this->assertSame([], $this->fakeSes->sentEmails);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $sentRecipient->refresh()->status);
    }

    public function test_throttling_schedules_a_retry_with_backoff(): void
    {
        $this->travelTo(now()->startOfSecond());
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(1, $recipient->attempt_count);
        $this->assertTrue($recipient->next_attempt_at->between(now()->addMinutes(2), now()->addMinutes(3)));
        $this->assertSame('Throttling: temporary error, will retry.', $recipient->last_error);
    }

    public function test_third_temporary_failure_marks_the_recipient_failed(): void
    {
        $recipient = $this->queuedRecipient(attributes: ['attempt_count' => 2]);
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(3, $recipient->attempt_count);
        $this->assertNull($recipient->next_attempt_at);
    }

    public function test_connection_refused_before_sending_is_retried(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::connectionFailure(self::CURL_COULDNT_CONNECT));

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->refresh()->status);
        $this->assertSame(1, $recipient->attempt_count);
    }

    public function test_rejected_message_fails_without_retry(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('MessageRejected'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertSame('MessageRejected: rejected by Amazon SES.', $recipient->last_error);
    }

    public function test_access_denied_pauses_crm_sending_without_counting_an_attempt(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure('AccessDenied'));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $recipient->status);
        $this->assertSame(0, $recipient->attempt_count);
        $this->assertTrue(CrmDeliveryState::current()->is_paused);
        $this->assertStringContainsString('AccessDenied', CrmDeliveryState::current()->pause_reason);
    }

    public function test_timeout_after_sending_fails_without_retry(): void
    {
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::connectionFailure(self::CURL_OPERATION_TIMEDOUT));

        app(CrmCampaignSender::class)->send($recipient->id);

        $recipient->refresh();
        $this->assertSame(CrmCampaignRecipient::STATUS_FAILED, $recipient->status);
        $this->assertSame(CrmCampaignSender::AMBIGUOUS_RESULT_ERROR, $recipient->last_error);
    }

    public function test_failure_details_never_include_the_email_address(): void
    {
        $loggedLines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$loggedLines): void {
            $loggedLines[] = $logged->message.' '.json_encode($logged->context);
        });
        $recipient = $this->queuedRecipient();
        $this->fakeSes->failNextSendWith(FakeSesTransport::awsFailure(
            'MessageRejected',
            'Email address is not verified. The following identities failed the check in region US-EAST-1: ana@example.com'
        ));

        app(CrmCampaignSender::class)->send($recipient->id);

        $this->assertStringNotContainsString('ana@example.com', (string) $recipient->refresh()->last_error);
        $this->assertNotEmpty($loggedLines);
        foreach ($loggedLines as $loggedLine) {
            $this->assertStringNotContainsString('ana@example.com', $loggedLine);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function queuedRecipient(string $campaignStatus = CrmCampaign::STATUS_SENDING, array $attributes = []): CrmCampaignRecipient
    {
        return $this->campaignRecipient(
            $this->campaignInStatus($campaignStatus),
            'ana@example.com',
            array_merge(['status' => CrmCampaignRecipient::STATUS_QUEUED], $attributes)
        );
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/SendCrmCampaignEmailTest.php`
Expected: FAIL with `Class "App\Jobs\SendCrmCampaignEmail" not found`.

- [ ] **Step 3: Write the sender**

`app/Services/CrmCampaignSender.php`:

```php
<?php

namespace App\Services;

use App\Mail\CrmCampaignMail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Send one claimed recipient through the CRM mailer and record the outcome.
 * Retries go back to `pending` with a backoff, so they pass through the dispatcher's rate budget again.
 */
class CrmCampaignSender
{
    public const MAX_ATTEMPTS = 3;

    public const AMBIGUOUS_RESULT_ERROR = 'Unknown result — the email may have been delivered.';

    private const RETRY_JITTER_MAX_SECONDS = 60;

    private const LAST_ERROR_MAX_LENGTH = 500;

    private const SES_MESSAGE_ID_HEADER = 'X-SES-Message-ID';

    public function __construct(
        private readonly CrmAudienceBuilder $audienceBuilder,
        private readonly CrmCampaignRenderer $renderer,
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmSendFailureClassifier $failureClassifier,
    ) {
    }

    public function send(int $recipientId): void
    {
        $recipient = CrmCampaignRecipient::query()->with(['campaign', 'contact', 'event'])->find($recipientId);

        if ($recipient === null || $recipient->status !== CrmCampaignRecipient::STATUS_QUEUED) {
            return;
        }

        if ($recipient->campaign->status === CrmCampaign::STATUS_CANCELLED) {
            $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_SKIPPED);

            return;
        }

        if ($recipient->campaign->status !== CrmCampaign::STATUS_SENDING || $this->deliveryControl->isPaused()) {
            $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_PENDING);

            return;
        }

        if (! $this->audienceBuilder->isEligible($recipient->campaign, $recipient->crm_contact_id)) {
            $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_SKIPPED);

            return;
        }

        $this->deliver($recipient);
    }

    private function deliver(CrmCampaignRecipient $recipient): void
    {
        try {
            $unsubscribeUrl = URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);
            $email = $this->renderer->render($recipient->campaign, CrmRecipientValues::forContact($recipient->contact, $recipient->event), $unsubscribeUrl);
            $sentMessage = Mail::mailer(config('crm.mailer'))
                ->to($recipient->contact->email_original)
                ->send(new CrmCampaignMail($email, $this->listHeaders($unsubscribeUrl)));
        } catch (Throwable $failure) {
            $this->handleFailure($recipient, $failure);

            return;
        }

        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
            'provider_message_id' => $sentMessage?->getOriginalMessage()->getHeaders()->get(self::SES_MESSAGE_ID_HEADER)?->getBodyAsString(),
            'next_attempt_at' => null,
            'last_error' => null,
        ])->save();
    }

    /** @return array<string, string> */
    private function listHeaders(string $unsubscribeUrl): array
    {
        return [
            'List-Unsubscribe' => "<{$unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'X-SES-CONFIGURATION-SET' => (string) config('crm.ses.configuration_set'),
        ];
    }

    private function handleFailure(CrmCampaignRecipient $recipient, Throwable $failure): void
    {
        $failureKind = $this->failureClassifier->classify($failure);
        $awsErrorCode = $this->failureClassifier->awsErrorCode($failure);
        $errorLabel = $awsErrorCode ?? class_basename($failure);

        match ($failureKind) {
            CrmSendFailure::Retry => $this->scheduleRetry($recipient, $errorLabel),
            CrmSendFailure::PauseSending => $this->pauseSending($recipient, $errorLabel),
            CrmSendFailure::Reject => $this->markFailed($recipient, "{$errorLabel}: rejected by Amazon SES."),
            CrmSendFailure::Ambiguous => $this->markFailed($recipient, self::AMBIGUOUS_RESULT_ERROR),
            CrmSendFailure::Unexpected => $this->markFailed($recipient, "{$errorLabel}: unexpected error."),
        };

        // Never log the exception message: SES and Symfony put the recipient address in it.
        $context = [
            'event' => 'crm.campaign.send_failed',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'failure_kind' => $failureKind->value,
            'aws_error_code' => $awsErrorCode,
            'exception_class' => $failure::class,
        ];

        $failureKind === CrmSendFailure::Unexpected
            ? Log::error('CRM campaign email failed unexpectedly.', $context)
            : Log::warning('CRM campaign email failed.', $context);
    }

    private function scheduleRetry(CrmCampaignRecipient $recipient, string $errorLabel): void
    {
        $attemptCount = $recipient->attempt_count + 1;

        if ($attemptCount >= self::MAX_ATTEMPTS) {
            $recipient->attempt_count = $attemptCount;
            $this->markFailed($recipient, "{$errorLabel}: temporary error, gave up after ".self::MAX_ATTEMPTS.' attempts.');

            return;
        }

        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_PENDING,
            'attempt_count' => $attemptCount,
            'next_attempt_at' => now()->addMinutes(2 ** $attemptCount)->addSeconds(random_int(0, self::RETRY_JITTER_MAX_SECONDS)),
            'last_error' => "{$errorLabel}: temporary error, will retry.",
        ])->save();
    }

    /** The problem affects every email, so stop all CRM sending; this recipient goes back unharmed. */
    private function pauseSending(CrmCampaignRecipient $recipient, string $errorLabel): void
    {
        $this->deliveryControl->pause("Amazon SES error {$errorLabel} while sending campaign #{$recipient->crm_campaign_id}.");
        $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_PENDING);
    }

    private function markFailed(CrmCampaignRecipient $recipient, string $lastError): void
    {
        $recipient->forceFill([
            'status' => CrmCampaignRecipient::STATUS_FAILED,
            'next_attempt_at' => null,
            'last_error' => Str::limit($lastError, self::LAST_ERROR_MAX_LENGTH - 3),
        ])->save();
    }

    private function markRecipient(CrmCampaignRecipient $recipient, string $status): void
    {
        $recipient->forceFill(['status' => $status])->save();
    }
}
```

- [ ] **Step 4: Write the job**

`app/Jobs/SendCrmCampaignEmail.php`:

```php
<?php

namespace App\Jobs;

use App\Services\CrmCampaignSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Sends one CRM campaign email; queued by the dispatcher with a delay that spreads sends over the minute. */
class SendCrmCampaignEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'crm';

    /** Retries go through the recipient status and the dispatcher's rate budget, never Laravel job retries. */
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $crmCampaignRecipientId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(CrmCampaignSender $sender): void
    {
        $sender->send($this->crmCampaignRecipientId);
    }
}
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `php artisan test tests/Feature/SendCrmCampaignEmailTest.php`
Expected: PASS (14 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/CrmCampaignSender.php app/Jobs/SendCrmCampaignEmail.php tests/Feature/SendCrmCampaignEmailTest.php
git commit -m "Send queued CRM campaign recipients through Amazon SES

Each send re-checks eligibility, adds the signed unsubscribe link and
list headers, stores the SES message id, and handles every failure
without logging the recipient's address."
```

---

### Task 7: Dispatcher, send budget and the every-minute schedule

**Files:**
- Create: `app/Services/CrmSendBudget.php`
- Create: `app/Services/CrmCampaignDispatcher.php`
- Create: `app/Console/Commands/DispatchCrmCampaigns.php`
- Modify: `app/Console/Kernel.php`
- Test: `tests/Feature/CrmCampaignDispatcherTest.php`

**Interfaces:**
- Consumes: `CrmDeliveryControl::isPaused()` (Task 1), `SendCrmCampaignEmail` (Task 6), recipient statuses (Task 1).
- Produces:
  - `CrmSendBudget::sentInLastDay(): int`, `queuedCount(): int`, `ratePerSecond(): float`, `dailyLimit(): int`, `available(): int`.
  - `CrmCampaignDispatcher::dispatch(): array{released: int, started: int, claimed: int, completed: int}`, `CrmCampaignDispatcher::STALE_QUEUED_MINUTES = 30`.
  - Artisan command `crm:dispatch-campaigns`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmCampaignDispatcherTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Services\CrmCampaignDispatcher;
use App\Services\CrmDeliveryControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmCampaignDispatcherTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(now()->startOfMinute());
        config(['crm.send_rate_per_second' => 1, 'crm.daily_limit' => 2000]);
    }

    public function test_due_campaign_starts_sending_and_future_campaign_waits(): void
    {
        $due = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $future = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $future->forceFill(['scheduled_at' => now()->addMinute()])->save();

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_SENDING, $due->refresh()->status);
        $this->assertSame(CrmCampaign::STATUS_SCHEDULED, $future->refresh()->status);
    }

    public function test_claims_one_minute_of_sending_at_the_configured_rate(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 70);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(60, $result['claimed']);
        $this->assertSame(60, $campaign->recipients()->where('status', CrmCampaignRecipient::STATUS_QUEUED)->count());
        Queue::assertPushed(SendCrmCampaignEmail::class, 60);
    }

    public function test_jobs_are_spread_over_the_minute_on_the_crm_queue(): void
    {
        config(['crm.send_rate_per_second' => 2]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 5);

        app(CrmCampaignDispatcher::class)->dispatch();

        $delays = [];
        Queue::assertPushed(SendCrmCampaignEmail::class, function (SendCrmCampaignEmail $job) use (&$delays): bool {
            $delays[] = $job->delay;

            return $job->queue === SendCrmCampaignEmail::QUEUE;
        });
        $this->assertSame([0, 0, 1, 1, 2], $delays);
    }

    public function test_rolling_daily_limit_caps_the_claim(): void
    {
        config(['crm.daily_limit' => 10]);
        $earlierCampaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);
        foreach (range(1, 7) as $number) {
            $this->campaignRecipient($earlierCampaign, "earlier{$number}@example.com", ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHours(23)]);
        }
        $this->campaignRecipient($earlierCampaign, 'old@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHours(25)]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($campaign, 5);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(3, $result['claimed']);
    }

    public function test_recipients_already_queued_use_up_this_minutes_budget(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 50) as $number) {
            $this->campaignRecipient($campaign, "waiting{$number}@example.com", ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        }
        $this->pendingRecipients($campaign, 30);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(10, $result['claimed']);
    }

    public function test_paused_crm_sending_claims_and_starts_nothing(): void
    {
        $scheduled = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $sending = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->pendingRecipients($sending, 3);
        app(CrmDeliveryControl::class)->pause('Test pause.');

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_SCHEDULED, $scheduled->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_paused_campaign_is_not_claimed(): void
    {
        $paused = $this->campaignInStatus(CrmCampaign::STATUS_PAUSED);
        $this->pendingRecipients($paused, 3);

        app(CrmCampaignDispatcher::class)->dispatch();

        Queue::assertNothingPushed();
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $paused->refresh()->status);
    }

    public function test_retry_is_claimed_only_once_it_is_due(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $notDue = $this->campaignRecipient($campaign, 'later@example.com', ['next_attempt_at' => now()->addMinute()]);
        $due = $this->campaignRecipient($campaign, 'now@example.com', ['next_attempt_at' => now()->subSecond()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $notDue->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $due->refresh()->status);
    }

    public function test_stale_queued_recipient_returns_to_pending_without_counting_an_attempt(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_PAUSED);
        $stale = $this->campaignRecipient($campaign, 'stale@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()->subMinutes(31)]);
        $recent = $this->campaignRecipient($campaign, 'recent@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()->subMinutes(10)]);

        $result = app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(1, $result['released']);
        $this->assertSame(CrmCampaignRecipient::STATUS_PENDING, $stale->refresh()->status);
        $this->assertSame(0, $stale->attempt_count);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $recent->refresh()->status);
    }

    public function test_campaign_completes_when_every_recipient_has_a_final_status(): void
    {
        $finished = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($finished, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT]);
        $this->campaignRecipient($finished, 'skipped@example.com', ['status' => CrmCampaignRecipient::STATUS_SKIPPED]);
        $stillSending = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($stillSending, 'retry@example.com', ['next_attempt_at' => now()->addHour()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_COMPLETED, $finished->refresh()->status);
        $this->assertSame(CrmCampaign::STATUS_SENDING, $stillSending->refresh()->status);
    }

    public function test_campaign_completes_even_when_the_daily_limit_is_used_up(): void
    {
        config(['crm.daily_limit' => 1]);
        $finished = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($finished, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);

        app(CrmCampaignDispatcher::class)->dispatch();

        $this->assertSame(CrmCampaign::STATUS_COMPLETED, $finished->refresh()->status);
    }

    public function test_command_runs_the_dispatcher(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);
        $this->pendingRecipients($campaign, 1);

        $this->artisan('crm:dispatch-campaigns')->assertSuccessful();

        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
        Queue::assertPushed(SendCrmCampaignEmail::class, 1);
    }

    private function pendingRecipients(CrmCampaign $campaign, int $count): void
    {
        foreach (range(1, $count) as $number) {
            $this->campaignRecipient($campaign, "person{$campaign->id}-{$number}@example.com");
        }
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmCampaignDispatcherTest.php`
Expected: FAIL with `Class "App\Services\CrmCampaignDispatcher" not found`.

- [ ] **Step 3: Write the budget**

`app/Services/CrmSendBudget.php`:

```php
<?php

namespace App\Services;

use App\Models\CrmCampaignRecipient;

/**
 * How many CRM emails may be claimed now, across all campaigns: one minute of sending at the
 * configured rate, never past the rolling 24-hour limit. Recipients already queued count against
 * both, so jobs never pile up while a worker is down.
 */
class CrmSendBudget
{
    private const SECONDS_PER_MINUTE = 60;

    public function available(): int
    {
        $queuedCount = $this->queuedCount();
        $perMinute = (int) floor(self::SECONDS_PER_MINUTE * $this->ratePerSecond());

        return max(0, min(
            $perMinute - $queuedCount,
            $this->dailyLimit() - $this->sentInLastDay() - $queuedCount
        ));
    }

    public function sentInLastDay(): int
    {
        return CrmCampaignRecipient::query()->where('sent_at', '>=', now()->subDay())->count();
    }

    public function queuedCount(): int
    {
        return CrmCampaignRecipient::query()->where('status', CrmCampaignRecipient::STATUS_QUEUED)->count();
    }

    public function ratePerSecond(): float
    {
        return max(0.0, (float) config('crm.send_rate_per_second'));
    }

    public function dailyLimit(): int
    {
        return (int) config('crm.daily_limit');
    }
}
```

- [ ] **Step 4: Write the dispatcher**

`app/Services/CrmCampaignDispatcher.php`:

```php
<?php

namespace App\Services;

use App\Jobs\SendCrmCampaignEmail;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One dispatcher run. Only the dispatcher claims recipients, and the scheduler runs one at a time,
 * so send jobs never compete for the budget.
 */
class CrmCampaignDispatcher
{
    /** A recipient queued this long has lost its job (for example, the worker died). */
    public const STALE_QUEUED_MINUTES = 30;

    public function __construct(
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmSendBudget $budget,
    ) {
    }

    /** @return array{released: int, started: int, claimed: int, completed: int} */
    public function dispatch(): array
    {
        if ($this->deliveryControl->isPaused()) {
            return ['released' => 0, 'started' => 0, 'claimed' => 0, 'completed' => 0];
        }

        $releasedCount = $this->releaseStaleRecipients();
        $startedCount = $this->startDueCampaigns();
        $claimedIds = $this->claimRecipients($this->budget->available());
        $this->queueSendJobs($claimedIds);

        return [
            'released' => $releasedCount,
            'started' => $startedCount,
            'claimed' => count($claimedIds),
            'completed' => $this->completeFinishedCampaigns(),
        ];
    }

    /** Return lost recipients to pending without counting an attempt; their old job, if it ever runs, does nothing. */
    private function releaseStaleRecipients(): int
    {
        return CrmCampaignRecipient::query()
            ->where('status', CrmCampaignRecipient::STATUS_QUEUED)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_QUEUED_MINUTES))
            ->update(['status' => CrmCampaignRecipient::STATUS_PENDING, 'updated_at' => now()]);
    }

    private function startDueCampaigns(): int
    {
        return CrmCampaign::query()
            ->where('status', CrmCampaign::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->update(['status' => CrmCampaign::STATUS_SENDING, 'updated_at' => now()]);
    }

    /** @return list<int> claimed recipient ids, oldest campaign first */
    private function claimRecipients(int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        return DB::transaction(function () use ($limit): array {
            $recipientIds = CrmCampaignRecipient::query()
                ->join('crm_campaigns', 'crm_campaigns.id', '=', 'crm_campaign_recipients.crm_campaign_id')
                ->where('crm_campaigns.status', CrmCampaign::STATUS_SENDING)
                ->where('crm_campaign_recipients.status', CrmCampaignRecipient::STATUS_PENDING)
                ->where(fn (Builder $due) => $due
                    ->whereNull('crm_campaign_recipients.next_attempt_at')
                    ->orWhere('crm_campaign_recipients.next_attempt_at', '<=', now()))
                ->orderBy('crm_campaigns.scheduled_at')
                ->orderBy('crm_campaigns.id')
                ->orderBy('crm_campaign_recipients.id')
                ->limit($limit)
                ->lockForUpdate()
                ->pluck('crm_campaign_recipients.id')
                ->all();

            if ($recipientIds !== []) {
                CrmCampaignRecipient::query()
                    ->whereKey($recipientIds)
                    ->update(['status' => CrmCampaignRecipient::STATUS_QUEUED, 'updated_at' => now()]);
            }

            return $recipientIds;
        });
    }

    /** @param list<int> $recipientIds */
    private function queueSendJobs(array $recipientIds): void
    {
        $ratePerSecond = $this->budget->ratePerSecond();

        foreach (array_values($recipientIds) as $position => $recipientId) {
            SendCrmCampaignEmail::dispatch($recipientId)->delay((int) floor($position / $ratePerSecond));
        }
    }

    private function completeFinishedCampaigns(): int
    {
        return CrmCampaign::query()
            ->where('status', CrmCampaign::STATUS_SENDING)
            ->whereDoesntHave('recipients', fn (Builder $unfinished) => $unfinished
                ->whereIn('status', [CrmCampaignRecipient::STATUS_PENDING, CrmCampaignRecipient::STATUS_QUEUED]))
            ->update(['status' => CrmCampaign::STATUS_COMPLETED, 'updated_at' => now()]);
    }
}
```

`queueSendJobs()` never divides by zero. A rate of `0` makes `available()` return `0`, so no ids are claimed and the loop does not run.

- [ ] **Step 5: Write the command**

`app/Console/Commands/DispatchCrmCampaigns.php`:

```php
<?php

namespace App\Console\Commands;

use App\Services\CrmCampaignDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class DispatchCrmCampaigns extends Command
{
    protected $signature = 'crm:dispatch-campaigns';
    protected $description = 'Start due CRM campaigns and queue the next minute of emails within the sending limits.';

    public function handle(CrmCampaignDispatcher $dispatcher): int
    {
        $result = $dispatcher->dispatch();

        if (array_sum($result) > 0) {
            Log::info('CRM dispatcher run.', array_merge(['event' => 'crm.dispatch.run'], $result));
        }

        $this->info("Started {$result['started']}, claimed {$result['claimed']}, completed {$result['completed']}, released {$result['released']}.");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 6: Schedule it every minute**

In `app/Console/Kernel.php`, inside `schedule()`, add after the `crm:purge-import-files` line:

```php
        $schedule->command('crm:dispatch-campaigns')->everyMinute()->withoutOverlapping()->onOneServer();
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `php artisan test tests/Feature/CrmCampaignDispatcherTest.php`
Expected: PASS (12 tests).

- [ ] **Step 8: Confirm the schedule entry**

Run: `php artisan schedule:list`
Expected: a line `* * * * *  php artisan crm:dispatch-campaigns`.

- [ ] **Step 9: Commit**

```bash
git add app/Services/CrmSendBudget.php app/Services/CrmCampaignDispatcher.php app/Console/Commands/DispatchCrmCampaigns.php app/Console/Kernel.php tests/Feature/CrmCampaignDispatcherTest.php
git commit -m "Dispatch scheduled CRM campaigns every minute within sending limits

Scheduled campaigns were never sent. The dispatcher starts due
campaigns and queues at most one minute of emails at the global rate,
never past the rolling daily limit, then marks finished campaigns."
```

---

### Task 8: Pause, resume and cancel campaigns while sending

**Files:**
- Modify: `app/Services/CrmCampaignService.php`
- Modify: `app/Http/Controllers/Admin/CrmCampaignActionController.php` (cancel call site only)
- Modify: `tests/Feature/CrmCampaignSchedulingTest.php` (cancel call sites and test name)
- Test: `tests/Feature/CrmCampaignLifecycleTest.php`

**Interfaces:**
- Consumes: recipient statuses (Task 1), fixtures (Task 2).
- Produces: `CrmCampaignService::pause(CrmCampaign $campaign, User $administrator): void`, `resume(CrmCampaign $campaign, User $administrator): void`, `cancel(CrmCampaign $campaign, User $administrator): void`. All three throw `CrmCampaignStateException` when the status does not allow the action.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmCampaignLifecycleTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Exceptions\CrmCampaignStateException;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Services\CrmCampaignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmCampaignLifecycleTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_sending_campaign_can_be_paused_and_resumed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $service = app(CrmCampaignService::class);
        $administrator = $this->crmAdmin();

        $service->pause($campaign, $administrator);
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $campaign->refresh()->status);

        $service->resume($campaign, $administrator);
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_only_sending_campaigns_can_be_paused(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SCHEDULED);

        $this->expectException(CrmCampaignStateException::class);
        $this->expectExceptionMessage('Only sending campaigns can be paused.');

        app(CrmCampaignService::class)->pause($campaign, $this->crmAdmin());
    }

    public function test_only_paused_campaigns_can_be_resumed(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);

        $this->expectExceptionMessage('Only paused campaigns can be resumed.');

        app(CrmCampaignService::class)->resume($campaign, $this->crmAdmin());
    }

    public function test_cancelling_while_sending_skips_pending_recipients_only(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $pending = $this->campaignRecipient($campaign, 'pending@example.com');
        $queued = $this->campaignRecipient($campaign, 'queued@example.com', ['status' => CrmCampaignRecipient::STATUS_QUEUED]);
        $sent = $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT]);

        app(CrmCampaignService::class)->cancel($campaign, $this->crmAdmin());

        $this->assertSame(CrmCampaign::STATUS_CANCELLED, $campaign->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_SKIPPED, $pending->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_QUEUED, $queued->refresh()->status);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $sent->refresh()->status);
    }

    public function test_completed_campaign_cannot_be_cancelled(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);

        $this->expectExceptionMessage('This campaign can no longer be cancelled.');

        app(CrmCampaignService::class)->cancel($campaign, $this->crmAdmin());
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmCampaignLifecycleTest.php`
Expected: FAIL with `Call to undefined method App\Services\CrmCampaignService::pause()`.

- [ ] **Step 3: Implement pause, resume and the wider cancel**

In `app/Services/CrmCampaignService.php`, replace the `CANCELLABLE_STATUSES` constant and its comment:

```php
    /** Statuses from which a campaign may still be cancelled. */
    private const CANCELLABLE_STATUSES = [
        CrmCampaign::STATUS_DRAFT,
        CrmCampaign::STATUS_SCHEDULED,
        CrmCampaign::STATUS_SENDING,
        CrmCampaign::STATUS_PAUSED,
    ];
```

Replace the whole `cancel()` method with the following, and add `pause()`, `resume()` and the private `transition()` helper:

```php
    /**
     * Pending recipients are skipped now; queued ones are skipped by their send job when it runs.
     *
     * @throws CrmCampaignStateException
     */
    public function cancel(CrmCampaign $campaign, User $administrator): void
    {
        DB::transaction(function () use ($campaign): void {
            $cancelledRows = CrmCampaign::query()
                ->whereKey($campaign->id)
                ->whereIn('status', self::CANCELLABLE_STATUSES)
                ->update(['status' => CrmCampaign::STATUS_CANCELLED]);

            if ($cancelledRows === 0) {
                throw new CrmCampaignStateException('This campaign can no longer be cancelled.');
            }

            CrmCampaignRecipient::query()
                ->where('crm_campaign_id', $campaign->id)
                ->where('status', CrmCampaignRecipient::STATUS_PENDING)
                ->update(['status' => CrmCampaignRecipient::STATUS_SKIPPED, 'updated_at' => now()]);
        });

        Log::info('CRM campaign cancelled.', ['event' => 'crm.campaign.cancelled', 'crm_campaign_id' => $campaign->id, 'user_id' => $administrator->id]);
    }

    /**
     * Queued send jobs of a paused campaign put their recipients back to pending when they run.
     *
     * @throws CrmCampaignStateException
     */
    public function pause(CrmCampaign $campaign, User $administrator): void
    {
        $this->transition($campaign, CrmCampaign::STATUS_SENDING, CrmCampaign::STATUS_PAUSED, 'Only sending campaigns can be paused.');

        Log::info('CRM campaign paused.', ['event' => 'crm.campaign.paused', 'crm_campaign_id' => $campaign->id, 'user_id' => $administrator->id]);
    }

    /** @throws CrmCampaignStateException */
    public function resume(CrmCampaign $campaign, User $administrator): void
    {
        $this->transition($campaign, CrmCampaign::STATUS_PAUSED, CrmCampaign::STATUS_SENDING, 'Only paused campaigns can be resumed.');

        Log::info('CRM campaign resumed.', ['event' => 'crm.campaign.resumed', 'crm_campaign_id' => $campaign->id, 'user_id' => $administrator->id]);
    }

    /** @throws CrmCampaignStateException */
    private function transition(CrmCampaign $campaign, string $fromStatus, string $toStatus, string $errorMessage): void
    {
        $changedRows = CrmCampaign::query()
            ->whereKey($campaign->id)
            ->where('status', $fromStatus)
            ->update(['status' => $toStatus]);

        if ($changedRows === 0) {
            throw new CrmCampaignStateException($errorMessage);
        }
    }
```

- [ ] **Step 4: Update the two existing callers**

In `app/Http/Controllers/Admin/CrmCampaignActionController.php`, replace `cancel()`:

```php
    public function cancel(Request $request, CrmCampaign $campaign): RedirectResponse
    {
        return $this->perform(fn () => $this->campaignService->cancel($campaign, $request->user()), $campaign, 'Campaign cancelled.');
    }
```

In `tests/Feature/CrmCampaignSchedulingTest.php`, rename and update the cancel test. Only the call sites change; the assertions stay the same:

```php
    public function test_cancelled_campaign_cannot_be_cancelled_again(): void
    {
        $campaign = $this->campaign([$this->event('River Run')]);
        $service = app(CrmCampaignService::class);
        $administrator = User::factory()->createOne();

        $service->cancel($campaign, $administrator);
        $this->assertSame(CrmCampaign::STATUS_CANCELLED, $campaign->refresh()->status);

        $this->expectExceptionMessage('This campaign can no longer be cancelled.');
        $service->cancel($campaign, $administrator);
    }
```

Add `use App\Models\User;` to that file's imports.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `php artisan test tests/Feature/CrmCampaignLifecycleTest.php tests/Feature/CrmCampaignSchedulingTest.php tests/Feature/CrmCampaignHttpTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/CrmCampaignService.php app/Http/Controllers/Admin/CrmCampaignActionController.php tests/Feature/CrmCampaignSchedulingTest.php tests/Feature/CrmCampaignLifecycleTest.php
git commit -m "Let administrators pause, resume and cancel campaigns while sending

Once campaigns really send, an administrator must be able to stop one
mid-send. Cancelling skips the remaining recipients, and every action
is logged with the administrator's id."
```

---

### Task 9: Admin controls and delivery display

**Files:**
- Create: `app/Services/CrmCampaignDeliveryReport.php`
- Create: `app/Http/Controllers/Admin/CrmDeliveryController.php`
- Modify: `routes/admin.php`
- Modify: `app/Http/Controllers/Admin/CrmCampaignActionController.php`
- Modify: `app/Http/Controllers/Admin/CrmCampaignController.php`
- Modify: `app/Http/Controllers/Admin/CrmDashboardController.php`
- Modify: `resources/views/admin/crm/dashboard.blade.php`
- Modify: `resources/views/admin/crm/campaigns/show.blade.php`
- Test: `tests/Feature/CrmDeliveryAdminTest.php`

**Interfaces:**
- Consumes: `CrmDeliveryControl` (Task 1), `CrmDeliveryState::current()` (Task 1), `CrmSendBudget` (Task 7), `CrmCampaignService::pause/resume/cancel` (Task 8).
- Produces:
  - `CrmCampaignDeliveryReport::statusCounts(CrmCampaign $campaign): array<string, int>` (every status key present), `rates(CrmCampaign $campaign): array{sent: int, bounceRate: float, complaintRate: float}`. Here `sent` counts recipients with `sent_at`, which includes bounced and complained.
  - Routes `admin.crm.campaigns.pause`, `admin.crm.campaigns.resume`, `admin.crm.delivery.resume`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/CrmDeliveryAdminTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmDeliveryState;
use App\Models\User;
use App\Services\CrmCampaignDeliveryReport;
use App\Services\CrmDeliveryControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\TestCase;

class CrmDeliveryAdminTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;

    public function test_non_admin_cannot_resume_sending_or_change_a_campaign(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $user = User::factory()->createOne();

        $this->actingAs($user)->post(route('admin.crm.delivery.resume'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.pause', $campaign))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.resume', $campaign))->assertForbidden();
        $this->actingAs($user)->post(route('admin.crm.campaigns.cancel', $campaign))->assertForbidden();
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_dashboard_shows_the_pause_banner_and_usage(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'ana@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()->subHour()]);
        app(CrmDeliveryControl::class)->pause('Amazon SES error AccessDenied while sending campaign #1.');

        $this->actingAs($this->crmAdmin())->get(route('admin.crm.dashboard'))
            ->assertOk()
            ->assertSee('CRM sending is paused')
            ->assertSee('Amazon SES error AccessDenied while sending campaign #1.')
            ->assertSee('Resume sending')
            ->assertSee('1 of 2,000 sent in the last 24 hours · 1 per second');
    }

    public function test_admin_resumes_sending_and_is_recorded(): void
    {
        app(CrmDeliveryControl::class)->pause('Problem.');
        $admin = $this->crmAdmin();

        $this->actingAs($admin)->post(route('admin.crm.delivery.resume'))
            ->assertRedirect(route('admin.crm.dashboard'))
            ->assertSessionHas('success', 'CRM sending resumed.');

        $state = CrmDeliveryState::current();
        $this->assertFalse($state->is_paused);
        $this->assertSame($admin->id, $state->resumed_by);
    }

    public function test_admin_pauses_and_resumes_a_sending_campaign(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $admin = $this->crmAdmin();

        $this->actingAs($admin)->post(route('admin.crm.campaigns.pause', $campaign))->assertRedirect(route('admin.crm.campaigns.show', $campaign));
        $this->assertSame(CrmCampaign::STATUS_PAUSED, $campaign->refresh()->status);

        $this->actingAs($admin)->post(route('admin.crm.campaigns.resume', $campaign))->assertRedirect(route('admin.crm.campaigns.show', $campaign));
        $this->assertSame(CrmCampaign::STATUS_SENDING, $campaign->refresh()->status);
    }

    public function test_pausing_a_campaign_that_is_not_sending_shows_an_error(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_COMPLETED);

        $this->actingAs($this->crmAdmin())->post(route('admin.crm.campaigns.pause', $campaign))
            ->assertSessionHasErrors(['campaign' => 'Only sending campaigns can be paused.']);
    }

    public function test_campaign_page_shows_delivery_counts_rates_and_buttons(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'bounced@example.com', ['status' => CrmCampaignRecipient::STATUS_BOUNCED, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'pending@example.com');

        $this->actingAs($this->crmAdmin())->get(route('admin.crm.campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Bounce rate 50.00%')
            ->assertSee('Complaint rate 0.00%')
            ->assertSee('Sent means accepted by Amazon SES. It does not prove the email reached the inbox.')
            ->assertSee('Pause sending')
            ->assertSee('Cancel campaign')
            ->assertDontSee('the delivery engine arrives in the next phase');
    }

    public function test_report_counts_every_status_and_rates_over_accepted_emails(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->campaignRecipient($campaign, 'sent@example.com', ['status' => CrmCampaignRecipient::STATUS_SENT, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'complained@example.com', ['status' => CrmCampaignRecipient::STATUS_COMPLAINED, 'sent_at' => now()]);
        $this->campaignRecipient($campaign, 'failed@example.com', ['status' => CrmCampaignRecipient::STATUS_FAILED]);

        $report = app(CrmCampaignDeliveryReport::class);

        $this->assertSame(1, $report->statusCounts($campaign)[CrmCampaignRecipient::STATUS_FAILED]);
        $this->assertSame(0, $report->statusCounts($campaign)[CrmCampaignRecipient::STATUS_QUEUED]);
        $this->assertSame(['sent' => 2, 'bounceRate' => 0.0, 'complaintRate' => 0.5], $report->rates($campaign));
    }

    public function test_rates_are_zero_before_anything_is_sent(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);

        $this->assertSame(['sent' => 0, 'bounceRate' => 0.0, 'complaintRate' => 0.0], app(CrmCampaignDeliveryReport::class)->rates($campaign));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmDeliveryAdminTest.php`
Expected: FAIL with `Route [admin.crm.delivery.resume] not defined.`

- [ ] **Step 3: Write the delivery report**

`app/Services/CrmCampaignDeliveryReport.php`:

```php
<?php

namespace App\Services;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;

/** Delivery numbers for one campaign: recipients per status, and bounce and complaint rates over emails SES accepted. */
class CrmCampaignDeliveryReport
{
    /** @return array<string, int> */
    public function statusCounts(CrmCampaign $campaign): array
    {
        $countsByStatus = $campaign->recipients()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        return array_merge(array_fill_keys(CrmCampaignRecipient::STATUSES, 0), $countsByStatus);
    }

    /** @return array{sent: int, bounceRate: float, complaintRate: float} */
    public function rates(CrmCampaign $campaign): array
    {
        // Bounced and complained recipients were accepted by SES first, so they keep sent_at.
        $sentCount = $campaign->recipients()->whereNotNull('sent_at')->count();
        $statusCounts = $this->statusCounts($campaign);

        return [
            'sent' => $sentCount,
            'bounceRate' => $sentCount === 0 ? 0.0 : $statusCounts[CrmCampaignRecipient::STATUS_BOUNCED] / $sentCount,
            'complaintRate' => $sentCount === 0 ? 0.0 : $statusCounts[CrmCampaignRecipient::STATUS_COMPLAINED] / $sentCount,
        ];
    }
}
```

- [ ] **Step 4: Write the global resume controller**

`app/Http/Controllers/Admin/CrmDeliveryController.php`:

```php
<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CrmDeliveryControl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Resume CRM sending after an automatic or manual pause. Nothing resumes by itself. */
class CrmDeliveryController extends Controller
{
    public function resume(Request $request, CrmDeliveryControl $deliveryControl): RedirectResponse
    {
        $deliveryControl->resume($request->user());

        return redirect()->route('admin.crm.dashboard')->with('success', 'CRM sending resumed.');
    }
}
```

- [ ] **Step 5: Add the campaign pause and resume actions**

In `app/Http/Controllers/Admin/CrmCampaignActionController.php`, add after `cancel()`:

```php
    public function pause(Request $request, CrmCampaign $campaign): RedirectResponse
    {
        return $this->perform(fn () => $this->campaignService->pause($campaign, $request->user()), $campaign, 'Campaign paused.');
    }

    public function resume(Request $request, CrmCampaign $campaign): RedirectResponse
    {
        return $this->perform(fn () => $this->campaignService->resume($campaign, $request->user()), $campaign, 'Campaign resumed.');
    }
```

Update the class docblock to `Preview, test, schedule, pause, resume and cancel campaigns.`

- [ ] **Step 6: Add the routes**

In `routes/admin.php`, add `use App\Http\Controllers\Admin\CrmDeliveryController as AdminCrmDeliveryController;` with the other CRM imports. Then add after the `admin.crm.campaigns.cancel` route, inside the same group:

```php
    Route::post('/admin/crm/campaigns/{campaign}/pause', [AdminCrmCampaignActionController::class, 'pause'])->name('admin.crm.campaigns.pause');
    Route::post('/admin/crm/campaigns/{campaign}/resume', [AdminCrmCampaignActionController::class, 'resume'])->name('admin.crm.campaigns.resume');
    Route::post('/admin/crm/delivery/resume', [AdminCrmDeliveryController::class, 'resume'])->name('admin.crm.delivery.resume');
```

- [ ] **Step 7: Pass delivery data to the dashboard**

Replace `app/Http/Controllers/Admin/CrmDashboardController.php` `index()` and its imports:

```php
use App\Http\Controllers\Controller;
use App\Models\CrmContact;
use App\Models\CrmDeliveryState;
use App\Models\CrmEventContact;
use App\Models\CrmImport;
use App\Services\CrmSendBudget;
use Illuminate\View\View;

/**
 * Show administrators an overview of the CRM contact directory and the state of sending.
 */
class CrmDashboardController extends Controller
{
    public function index(CrmSendBudget $budget): View
    {
        return view('admin.crm.dashboard', [
            'summary' => [
                'contacts' => CrmContact::count(),
                'linkedEvents' => CrmEventContact::query()->distinct()->count('event_id'),
                'imports' => CrmImport::count(),
            ],
            'delivery' => [
                'state' => CrmDeliveryState::current(),
                'sentInLastDay' => $budget->sentInLastDay(),
                'dailyLimit' => $budget->dailyLimit(),
                // 1.0 → "1", 0.5 → "0.5"
                'rateLabel' => rtrim(rtrim(number_format($budget->ratePerSecond(), 2, '.', ''), '0'), '.'),
            ],
        ]);
    }
}
```

- [ ] **Step 8: Show the banner and usage line**

In `resources/views/admin/crm/dashboard.blade.php`, insert directly after `<h1 class="h3 mb-3">CRM</h1>`:

```blade
        @if (session('success'))
            <div class="alert alert-success" role="status">{{ session('success') }}</div>
        @endif

        @if ($delivery['state']->is_paused)
            <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center gap-2" role="alert">
                <div>
                    <strong>CRM sending is paused.</strong>
                    {{ $delivery['state']->pause_reason }}
                    @if ($delivery['state']->paused_at)
                        <span class="text-nowrap">(since {{ $delivery['state']->paused_at->timezone(\App\Models\CrmCampaign::SCHEDULE_TIMEZONE)->format('M j, Y g:i A T') }})</span>
                    @endif
                </div>
                <form method="POST" action="{{ route('admin.crm.delivery.resume') }}" onsubmit="return confirm('Resume CRM sending? Fix the cause first.')">
                    @csrf
                    <button class="btn btn-light">Resume sending</button>
                </form>
            </div>
        @endif

        <p class="text-muted">{{ number_format($delivery['sentInLastDay']) }} of {{ number_format($delivery['dailyLimit']) }} sent in the last 24 hours · {{ $delivery['rateLabel'] }} per second</p>
```

- [ ] **Step 9: Pass delivery data to the campaign page**

In `app/Http/Controllers/Admin/CrmCampaignController.php`, add `use App\Services\CrmCampaignDeliveryReport;`. Change `show()` to:

```php
    public function show(CrmCampaign $campaign, CrmAudienceBuilder $audienceBuilder, CrmCampaignContentValidator $contentValidator, CrmCampaignDeliveryReport $deliveryReport): View
    {
        return view('admin.crm.campaigns.show', [
            'campaign' => $campaign->load(['events:id,title', 'author:id,name']),
            'counts' => $campaign->isDraft()
                ? $audienceBuilder->counts($campaign)
                : ['candidates' => $campaign->intended_count + $campaign->ineligible_count, 'eligible' => $campaign->intended_count, 'ineligible' => $campaign->ineligible_count],
            'contentErrors' => $contentValidator->campaignErrors($campaign),
            'delivery' => $campaign->isDraft() ? null : [
                'statusCounts' => $deliveryReport->statusCounts($campaign),
                'rates' => $deliveryReport->rates($campaign),
            ],
        ]);
    }
```

- [ ] **Step 10: Show counts, rates and buttons on the campaign page**

In `resources/views/admin/crm/campaigns/show.blade.php`:

(a) Insert directly before `<div class="card mb-3"><div class="card-body">` that starts the `<dl class="row mb-0">` audience block:

```blade
        @if ($delivery !== null)
            <div class="card mb-3"><div class="card-body">
                <h2 class="h5">Delivery</h2>
                <div class="row g-3 mb-2">
                    @foreach ($delivery['statusCounts'] as $recipientStatus => $total)
                        <div class="col-6 col-md-3">
                            <p class="text-muted mb-1">{{ ucfirst($recipientStatus) }}</p>
                            <p class="h5 mb-0">{{ number_format($total) }}</p>
                        </div>
                    @endforeach
                </div>
                <p class="mb-1">Bounce rate {{ number_format($delivery['rates']['bounceRate'] * 100, 2) }}% · Complaint rate {{ number_format($delivery['rates']['complaintRate'] * 100, 2) }}%</p>
                <p class="text-muted small mb-0">Sent means accepted by Amazon SES. It does not prove the email reached the inbox.</p>
            </div></div>
        @endif
```

(b) Directly before the `@if (in_array($campaign->status, ['draft', 'scheduled', 'paused'], true))` cancel block, insert:

```blade
            @if ($campaign->status === 'sending')
                <form method="POST" action="{{ route('admin.crm.campaigns.pause', $campaign) }}">
                    @csrf
                    <button class="btn btn-outline-warning">Pause sending</button>
                </form>
            @endif

            @if ($campaign->status === 'paused')
                <form method="POST" action="{{ route('admin.crm.campaigns.resume', $campaign) }}">
                    @csrf
                    <button class="btn btn-outline-success">Resume sending</button>
                </form>
            @endif
```

(c) Change the cancel condition to include `sending`:

```blade
            @if (in_array($campaign->status, ['draft', 'scheduled', 'sending', 'paused'], true))
```

(d) Delete this line, which Phase 4 makes false:

```blade
        <p class="text-muted small mt-2">Scheduled campaigns are not sent yet: the delivery engine arrives in the next phase.</p>
```

- [ ] **Step 11: Run the tests to verify they pass**

Run: `php artisan test tests/Feature/CrmDeliveryAdminTest.php tests/Feature/CrmCampaignHttpTest.php tests/Feature/CrmAccessTest.php`
Expected: PASS.

- [ ] **Step 12: Commit**

```bash
git add app/Services/CrmCampaignDeliveryReport.php app/Http/Controllers/Admin/CrmDeliveryController.php routes/admin.php app/Http/Controllers/Admin/CrmCampaignActionController.php app/Http/Controllers/Admin/CrmCampaignController.php app/Http/Controllers/Admin/CrmDashboardController.php resources/views/admin/crm/dashboard.blade.php resources/views/admin/crm/campaigns/show.blade.php tests/Feature/CrmDeliveryAdminTest.php
git commit -m "Show CRM sending state and delivery numbers to administrators

Administrators need to see when sending is paused and why, how much
of the daily limit is used, and each campaign's delivery counts, and
to pause, resume or cancel from the page."
```

---

### Task 10: SES bounce and complaint notifications

**Files:**
- Modify: `composer.json`, `composer.lock`
- Create: `app/Http/Controllers/CrmSesNotificationController.php`
- Create: `app/Jobs/ProcessSesNotification.php`
- Create: `app/Services/CrmSesNotificationHandler.php`
- Create: `tests/Support/SignsSnsMessages.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/CrmSesNotificationTest.php`

**Interfaces:**
- Consumes: `CrmSuppressionRecorder::record()` (Task 4), `CrmDeliveryControl::pause()` (Task 1), `CrmCampaignDeliveryReport::rates()` (Task 9), config `crm.ses.sns_topic_arn`, `crm.pause_*` (Task 2), fixtures (Task 2).
- Produces: route `crm.ses.notifications` (`POST /crm/ses/notifications`). `CrmSesNotificationHandler::handle(array $sesEvent): void`. `ProcessSesNotification::__construct(array $sesEvent)`.

- [ ] **Step 1: Install the approved dependency**

Run: `composer require aws/aws-php-sns-message-validator:^1.10`
Expected: `composer.json` gains `"aws/aws-php-sns-message-validator": "^1.10"` and the lock file updates. The package API used below is `Aws\Sns\Message::fromJsonString(string)` (throws `RuntimeException` for bad JSON and `InvalidArgumentException` for missing keys), `new Aws\Sns\MessageValidator(?callable $certClient)`, `->isValid(Message): bool` and `->getStringToSign(Message): string`.

- [ ] **Step 2: Write the SNS signing helper**

`tests/Support/SignsSnsMessages.php`:

```php
<?php

namespace Tests\Support;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;

/** Signs SNS messages with a throwaway certificate that the app's MessageValidator is told to trust. */
trait SignsSnsMessages
{
    private const SNS_TOPIC_ARN = 'arn:aws:sns:us-east-1:123456789012:wivor-crm-ses-events';
    private const SNS_CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';

    private OpenSSLAsymmetricKey $snsPrivateKey;

    protected function trustTestSnsCertificate(): void
    {
        $this->snsPrivateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $this->snsPrivateKey), null, $this->snsPrivateKey, 1);
        openssl_x509_export($certificate, $certificatePem);

        $this->app->instance(MessageValidator::class, new MessageValidator(
            fn (string $certUrl): string|false => $certUrl === self::SNS_CERT_URL ? $certificatePem : false
        ));
        config(['crm.ses.sns_topic_arn' => self::SNS_TOPIC_ARN]);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    protected function signedSnsMessage(array $fields): array
    {
        $message = array_merge([
            'MessageId' => (string) Str::uuid(),
            'Timestamp' => now()->toIso8601ZuluString(),
            'TopicArn' => self::SNS_TOPIC_ARN,
            // Version 2 (SHA-256); some OpenSSL builds refuse SHA-1 signatures.
            'SignatureVersion' => '2',
            'SigningCertURL' => self::SNS_CERT_URL,
            'Signature' => '',
        ], $fields);

        $stringToSign = (new MessageValidator())->getStringToSign(new Message($message));
        openssl_sign($stringToSign, $signature, $this->snsPrivateKey, OPENSSL_ALGO_SHA256);
        $message['Signature'] = base64_encode($signature);

        return $message;
    }

    /**
     * @param array<string, mixed> $sesEvent
     * @return array<string, string>
     */
    protected function sesNotification(array $sesEvent, array $overrides = []): array
    {
        return $this->signedSnsMessage(array_merge(['Type' => 'Notification', 'Message' => json_encode($sesEvent)], $overrides));
    }

    /** SNS posts raw JSON with a text/plain content type. */
    protected function postSnsMessage(array $message): TestResponse
    {
        return $this->call('POST', route('crm.ses.notifications'), [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'], json_encode($message));
    }
}
```

- [ ] **Step 3: Write the failing test**

`tests/Feature/CrmSesNotificationTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmDeliveryState;
use App\Models\CrmSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsCrmSendingFixtures;
use Tests\Support\SignsSnsMessages;
use Tests\TestCase;

class CrmSesNotificationTest extends TestCase
{
    use BuildsCrmSendingFixtures;
    use RefreshDatabase;
    use SignsSnsMessages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTestSnsCertificate();
        Http::fake();
    }

    public function test_message_with_an_invalid_signature_is_forbidden(): void
    {
        $message = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'));
        $message['Message'] = json_encode($this->bounceEvent('msg-1', 'someone-else@example.com'));

        $this->postSnsMessage($message)->assertForbidden();

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_message_from_another_topic_is_forbidden(): void
    {
        $message = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'), ['TopicArn' => 'arn:aws:sns:us-east-1:123456789012:someone-else']);

        $this->postSnsMessage($message)->assertForbidden();

        $this->assertDatabaseCount('crm_suppressions', 0);
    }

    public function test_body_that_is_not_an_sns_message_is_rejected(): void
    {
        $this->call('POST', route('crm.ses.notifications'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')->assertBadRequest();
    }

    public function test_subscription_confirmation_visits_the_subscribe_url_once(): void
    {
        $subscribeUrl = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';

        $this->postSnsMessage($this->signedSnsMessage([
            'Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => $subscribeUrl,
        ]))->assertNoContent();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === $subscribeUrl);
    }

    public function test_subscription_confirmation_outside_sns_is_not_visited(): void
    {
        $this->postSnsMessage($this->signedSnsMessage([
            'Type' => 'SubscriptionConfirmation', 'Message' => 'Confirm', 'Token' => 'abc', 'SubscribeURL' => 'https://attacker.example.com/confirm',
        ]))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_permanent_bounce_suppresses_every_category_and_marks_the_recipient(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'Ana@Example.com')))->assertNoContent();

        $suppression = CrmSuppression::sole();
        $this->assertSame('ana@example.com', $suppression->email_normalized);
        $this->assertSame(CrmSuppression::REASON_BOUNCE, $suppression->reason);
        $this->assertSame(CrmSuppression::CATEGORY_ALL, $suppression->category);
        $this->assertSame(CrmCampaignRecipient::STATUS_BOUNCED, $recipient->refresh()->status);
    }

    public function test_transient_bounce_changes_nothing(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com', 'Transient')))->assertNoContent();

        $this->assertDatabaseCount('crm_suppressions', 0);
        $this->assertSame(CrmCampaignRecipient::STATUS_SENT, $recipient->refresh()->status);
    }

    public function test_complaint_suppresses_every_category_and_marks_the_recipient(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->complaintEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $suppression = CrmSuppression::sole();
        $this->assertSame(CrmSuppression::REASON_COMPLAINT, $suppression->reason);
        $this->assertSame(CrmSuppression::CATEGORY_ALL, $suppression->category);
        $this->assertSame(CrmCampaignRecipient::STATUS_COMPLAINED, $recipient->refresh()->status);
    }

    public function test_duplicate_notification_is_harmless(): void
    {
        $recipient = $this->sentRecipient($this->campaignInStatus(CrmCampaign::STATUS_SENDING), 'ana@example.com', 'msg-1');
        $notification = $this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com'));

        $this->postSnsMessage($notification)->assertNoContent();
        $this->postSnsMessage($notification)->assertNoContent();

        $this->assertDatabaseCount('crm_suppressions', 1);
        $this->assertSame(CrmCampaignRecipient::STATUS_BOUNCED, $recipient->refresh()->status);
    }

    public function test_bounce_for_an_unknown_message_still_suppresses_the_address(): void
    {
        $this->postSnsMessage($this->sesNotification($this->bounceEvent('unknown-message', 'ghost@example.com')))->assertNoContent();

        $this->assertSame('ghost@example.com', CrmSuppression::sole()->email_normalized);
    }

    public function test_bounce_rate_above_the_limit_pauses_sending(): void
    {
        config(['crm.pause_minimum_sent' => 4]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 3) as $number) {
            $this->sentRecipient($campaign, "ok{$number}@example.com", "ok-{$number}");
        }
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $state = CrmDeliveryState::current();
        $this->assertTrue($state->is_paused);
        $this->assertStringContainsString('bounce rate', $state->pause_reason);
        $this->assertStringContainsString("#{$campaign->id}", $state->pause_reason);
    }

    public function test_complaint_rate_above_the_limit_pauses_sending(): void
    {
        config(['crm.pause_minimum_sent' => 4]);
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        foreach (range(1, 3) as $number) {
            $this->sentRecipient($campaign, "ok{$number}@example.com", "ok-{$number}");
        }
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->complaintEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $this->assertStringContainsString('complaint rate', CrmDeliveryState::current()->pause_reason);
    }

    public function test_rates_are_not_checked_below_the_minimum_sent(): void
    {
        $campaign = $this->campaignInStatus(CrmCampaign::STATUS_SENDING);
        $this->sentRecipient($campaign, 'ana@example.com', 'msg-1');

        $this->postSnsMessage($this->sesNotification($this->bounceEvent('msg-1', 'ana@example.com')))->assertNoContent();

        $this->assertFalse(CrmDeliveryState::current()->is_paused);
    }

    private function sentRecipient(CrmCampaign $campaign, string $email, string $messageId): CrmCampaignRecipient
    {
        return $this->campaignRecipient($campaign, $email, [
            'status' => CrmCampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
            'provider_message_id' => $messageId,
        ]);
    }

    /** @return array<string, mixed> */
    private function bounceEvent(string $messageId, string $email, string $bounceType = 'Permanent'): array
    {
        return [
            'eventType' => 'Bounce',
            'mail' => ['messageId' => $messageId],
            'bounce' => ['bounceType' => $bounceType, 'bouncedRecipients' => [['emailAddress' => $email]]],
        ];
    }

    /** @return array<string, mixed> */
    private function complaintEvent(string $messageId, string $email): array
    {
        return [
            'eventType' => 'Complaint',
            'mail' => ['messageId' => $messageId],
            'complaint' => ['complainedRecipients' => [['emailAddress' => $email]]],
        ];
    }
}
```

- [ ] **Step 4: Run the test to verify it fails**

Run: `php artisan test tests/Feature/CrmSesNotificationTest.php`
Expected: FAIL with `Route [crm.ses.notifications] not defined.`

- [ ] **Step 5: Write the handler**

`app/Services/CrmSesNotificationHandler.php`:

```php
<?php

namespace App\Services;

use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\CrmSuppression;
use Illuminate\Support\Facades\Log;

/**
 * Apply one SES event from the CRM configuration set. Permanent bounces and complaints block the
 * address for every category; the recipient is marked; the campaign's rates may pause sending.
 */
class CrmSesNotificationHandler
{
    private const EVENT_BOUNCE = 'Bounce';
    private const EVENT_COMPLAINT = 'Complaint';
    private const PERMANENT_BOUNCE = 'Permanent';

    public function __construct(
        private readonly CrmSuppressionRecorder $suppressionRecorder,
        private readonly CrmDeliveryControl $deliveryControl,
        private readonly CrmCampaignDeliveryReport $deliveryReport,
    ) {
    }

    /** @param array<string, mixed> $sesEvent the decoded SES event JSON from the SNS Message field */
    public function handle(array $sesEvent): void
    {
        // Configuration-set event publishing uses eventType; identity notifications use notificationType.
        $eventType = $sesEvent['eventType'] ?? $sesEvent['notificationType'] ?? null;
        $recipient = $this->recipientFor($sesEvent['mail']['messageId'] ?? null);

        match ($eventType) {
            self::EVENT_BOUNCE => $this->handleBounce($sesEvent['bounce'] ?? [], $recipient),
            self::EVENT_COMPLAINT => $this->handleComplaint($sesEvent['complaint'] ?? [], $recipient),
            default => Log::info('SES notification ignored.', ['event' => 'crm.ses.ignored', 'ses_event_type' => $eventType]),
        };
    }

    /** @param array<string, mixed> $bounce */
    private function handleBounce(array $bounce, ?CrmCampaignRecipient $recipient): void
    {
        $bounceType = $bounce['bounceType'] ?? null;

        if ($bounceType !== self::PERMANENT_BOUNCE) {
            Log::info('SES temporary bounce.', ['event' => 'crm.ses.temporary_bounce', 'bounce_type' => $bounceType, 'crm_campaign_recipient_id' => $recipient?->id]);

            return;
        }

        $this->suppress($bounce['bouncedRecipients'] ?? [], CrmSuppression::REASON_BOUNCE);
        $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_BOUNCED);
    }

    /** @param array<string, mixed> $complaint */
    private function handleComplaint(array $complaint, ?CrmCampaignRecipient $recipient): void
    {
        $this->suppress($complaint['complainedRecipients'] ?? [], CrmSuppression::REASON_COMPLAINT);
        $this->markRecipient($recipient, CrmCampaignRecipient::STATUS_COMPLAINED);
    }

    /** @param list<array{emailAddress?: string}> $affectedRecipients */
    private function suppress(array $affectedRecipients, string $reason): void
    {
        foreach ($affectedRecipients as $affectedRecipient) {
            if (filled($affectedRecipient['emailAddress'] ?? null)) {
                $this->suppressionRecorder->record($affectedRecipient['emailAddress'], $reason, CrmSuppression::CATEGORY_ALL);
            }
        }
    }

    /** Only a sent recipient changes, so a repeated notification changes nothing twice. */
    private function markRecipient(?CrmCampaignRecipient $recipient, string $status): void
    {
        if ($recipient === null) {
            return;
        }

        $changedRows = CrmCampaignRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', CrmCampaignRecipient::STATUS_SENT)
            ->update(['status' => $status, 'updated_at' => now()]);

        if ($changedRows === 0) {
            return;
        }

        Log::info('CRM recipient marked from SES notification.', [
            'event' => 'crm.ses.recipient_marked',
            'crm_campaign_id' => $recipient->crm_campaign_id,
            'crm_campaign_recipient_id' => $recipient->id,
            'status' => $status,
        ]);

        $this->pauseIfRatesTooHigh($recipient->campaign);
    }

    private function pauseIfRatesTooHigh(CrmCampaign $campaign): void
    {
        $rates = $this->deliveryReport->rates($campaign);

        if ($rates['sent'] < (int) config('crm.pause_minimum_sent')) {
            return;
        }

        if ($rates['bounceRate'] > (float) config('crm.pause_bounce_rate')) {
            $this->deliveryControl->pause($this->rateReason($campaign, 'bounce rate', $rates['bounceRate'], (float) config('crm.pause_bounce_rate')));

            return;
        }

        if ($rates['complaintRate'] > (float) config('crm.pause_complaint_rate')) {
            $this->deliveryControl->pause($this->rateReason($campaign, 'complaint rate', $rates['complaintRate'], (float) config('crm.pause_complaint_rate')));
        }
    }

    private function rateReason(CrmCampaign $campaign, string $rateName, float $rate, float $limit): string
    {
        return sprintf('Campaign #%d "%s" %s is %.2f%%, above the %.2f%% limit.', $campaign->id, $campaign->title, $rateName, $rate * 100, $limit * 100);
    }

    private function recipientFor(?string $messageId): ?CrmCampaignRecipient
    {
        return $messageId === null
            ? null
            : CrmCampaignRecipient::query()->with('campaign')->where('provider_message_id', $messageId)->first();
    }
}
```

- [ ] **Step 6: Write the job**

`app/Jobs/ProcessSesNotification.php`:

```php
<?php

namespace App\Jobs;

use App\Services\CrmSesNotificationHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Applies one SES bounce or complaint; queued so the endpoint answers SNS quickly. Safe to repeat. */
class ProcessSesNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'crm';

    public int $tries = 3;

    /** @param array<string, mixed> $sesEvent signature already verified by the endpoint */
    public function __construct(public array $sesEvent)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(CrmSesNotificationHandler $handler): void
    {
        $handler->handle($this->sesEvent);
    }
}
```

- [ ] **Step 7: Write the endpoint**

`app/Http/Controllers/CrmSesNotificationController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSesNotification;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Receives SES bounce and complaint events through SNS. The AWS signature and the topic are
 * verified before anything is queued or any URL is visited.
 */
class CrmSesNotificationController extends Controller
{
    private const TYPE_SUBSCRIPTION_CONFIRMATION = 'SubscriptionConfirmation';
    private const TYPE_NOTIFICATION = 'Notification';

    /** The signed SubscribeURL must still point at SNS itself. */
    private const SNS_HOST_PATTERN = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    private const SUBSCRIBE_TIMEOUT_SECONDS = 10;

    public function __invoke(Request $request, MessageValidator $validator): Response
    {
        try {
            $message = Message::fromJsonString($request->getContent());
        } catch (RuntimeException|InvalidArgumentException) {
            Log::warning('Rejected malformed SES notification.', ['event' => 'crm.ses.rejected', 'reason' => 'malformed']);
            abort(400);
        }

        $this->assertFromConfiguredTopic($message, $validator);

        match ($message['Type']) {
            self::TYPE_SUBSCRIPTION_CONFIRMATION => $this->confirmSubscription((string) $message['SubscribeURL']),
            self::TYPE_NOTIFICATION => ProcessSesNotification::dispatch(json_decode((string) $message['Message'], true) ?: []),
            default => null,
        };

        return response()->noContent();
    }

    private function assertFromConfiguredTopic(Message $message, MessageValidator $validator): void
    {
        $expectedTopicArn = (string) config('crm.ses.sns_topic_arn');

        if ($expectedTopicArn === '' || $message['TopicArn'] !== $expectedTopicArn || ! $validator->isValid($message)) {
            Log::warning('Rejected SES notification.', ['event' => 'crm.ses.rejected', 'reason' => 'signature_or_topic', 'sns_type' => $message['Type']]);
            abort(403);
        }
    }

    private function confirmSubscription(string $subscribeUrl): void
    {
        $parsedUrl = parse_url($subscribeUrl);

        if (($parsedUrl['scheme'] ?? null) !== 'https' || ! preg_match(self::SNS_HOST_PATTERN, $parsedUrl['host'] ?? '')) {
            Log::warning('Rejected SNS subscribe URL outside SNS.', ['event' => 'crm.ses.rejected', 'reason' => 'subscribe_url']);
            abort(403);
        }

        Http::timeout(self::SUBSCRIBE_TIMEOUT_SECONDS)->get($subscribeUrl)->throw();

        Log::info('SNS subscription confirmed.', ['event' => 'crm.ses.subscription_confirmed']);
    }
}
```

- [ ] **Step 8: Add the route**

In `routes/web.php`, add `use App\Http\Controllers\CrmSesNotificationController;` to the imports and append:

```php
// Amazon SNS posts SES bounce and complaint events here; the AWS signature replaces CSRF.
Route::post('/crm/ses/notifications', CrmSesNotificationController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->middleware('throttle:120,1')
    ->name('crm.ses.notifications');
```

- [ ] **Step 9: Run the test to verify it passes**

Run: `php artisan test tests/Feature/CrmSesNotificationTest.php`
Expected: PASS (13 tests).

- [ ] **Step 10: Commit**

```bash
git add composer.json composer.lock app/Http/Controllers/CrmSesNotificationController.php app/Jobs/ProcessSesNotification.php app/Services/CrmSesNotificationHandler.php tests/Support/SignsSnsMessages.php routes/web.php tests/Feature/CrmSesNotificationTest.php
git commit -m "Turn SES bounces and complaints into CRM suppressions

Addresses that bounce permanently or mark CRM email as spam must never
be emailed again, and high rates must stop sending before AWS reviews
the account. SNS messages are accepted only with a valid AWS signature
from the configured topic."
```

---

### Task 11: Deployment notes, CRM notes and full verification

**Files:**
- Modify: `infrastructure/README.md`
- Modify: `docs/crm/IMPLEMENTATION_NOTES.md`
- Modify: `docs/crm/implementation_plan.md`

- [ ] **Step 1: Add the deployment section**

Append to `infrastructure/README.md`:

```markdown
## CRM campaigns through Amazon SES

CRM campaigns send through Amazon SES with the `crm_ses` mailer. Receipts, password resets and other transactional mail keep `MAIL_MAILER`.

### One-time AWS setup (console)

1. Verify the sending domain in SES with Easy DKIM.
2. Set a custom MAIL FROM domain (SPF alignment).
3. Publish a DMARC record for the domain, starting with `p=none`.
4. Create the configuration set `wivor-crm`.
5. Create the SNS topic `wivor-crm-ses-events`. On the configuration set, add an event destination for `Bounce` and `Complaint` events to that topic.
6. Add an HTTPS subscription on the topic to `https://<site>/crm/ses/notifications`. The endpoint confirms it automatically; check that the subscription shows "Confirmed".
7. Create the IAM user `wivor-crm-ses` with only `ses:SendRawEmail` (optionally limited to the configuration set). Put its keys in `CRM_SES_KEY` and `CRM_SES_SECRET`.

### Deploy

1. `composer install --no-dev`. This installs `aws/aws-php-sns-message-validator`.
2. `php artisan migrate`.
3. Set the `CRM_*` values from `.env.example` in production. Set `CRM_SES_SNS_TOPIC_ARN` to the topic ARN. Then run `php artisan config:cache`.
4. Confirm `QUEUE_CONNECTION=database`. With `sync`, sends would run inside the scheduler.
5. Run the worker on both queues and restart it: `php artisan queue:work --queue=default,crm --timeout=180`.
6. Confirm the scheduler runs every minute. `php artisan schedule:list` must show `crm:dispatch-campaigns`.
7. Send a test campaign to a small directory list of internal addresses. Then send to `bounce@simulator.amazonses.com` and `complaint@simulator.amazonses.com`, and confirm both become suppressions.

### Limits

Defaults are 1 email per second and 2,000 per rolling 24 hours. Check SES › Account dashboard, then raise `CRM_SEND_RATE_PER_SECOND` and `CRM_DAILY_LIMIT` to about 80% of the real quota.

### Manual concurrency check (PostgreSQL)

The SQLite test suite cannot prove the `lockForUpdate()` claim. On a PostgreSQL copy with one sending campaign of a few hundred recipients, run two `php artisan crm:dispatch-campaigns` processes at the same time. Confirm that no recipient id appears in two `jobs` rows and that the number of queued recipients is no more than one minute's budget.

### Rollback

1. Pause sending from the CRM dashboard. If the dashboard is unavailable, set `CRM_SEND_RATE_PER_SECOND=0` and run `php artisan config:cache`.
2. Deploy the previous release. It has no `crm:dispatch-campaigns` schedule entry.
3. Run `php artisan migrate:rollback --step=1`. This removes the recipient delivery columns and the `crm_delivery_state` table. Delivery history (sent times, SES message ids, errors) is lost; suppressions stay.

Emails already sent cannot be recalled.
```

- [ ] **Step 2: Update the CRM notes**

In `docs/crm/IMPLEMENTATION_NOTES.md`:

(a) Replace the line `- Scheduled campaigns are not sent until Phase 4 adds the dispatcher; recipients stay `pending`.` with:

```markdown
- Phase 4 (2026-12): `crm:dispatch-campaigns` runs every minute. It starts due campaigns and queues at most one minute of `SendCrmCampaignEmail` jobs on the `crm` queue, within `CRM_SEND_RATE_PER_SECOND` and the rolling `CRM_DAILY_LIMIT`. Campaigns send through Amazon SES (`crm_ses` mailer); transactional mail is unchanged. Each email has a signed unsubscribe link and RFC 8058 one-click headers. SES bounces and complaints arrive through SNS at `/crm/ses/notifications` and become `all`-category suppressions. High bounce or complaint rates pause all CRM sending until an administrator resumes it. Deployment steps: `infrastructure/README.md`.
```

(b) Under `## 7. Open risks`, replace the two bullets that start with `Running CRM sends through the same SMTP account` and `SMTP acceptance is the only delivery signal` with:

```markdown
- "Sent" means accepted by Amazon SES, not delivered to the inbox. Only bounces and complaints come back.
- Photographers (future audience) and event participants share the `operational` category: "Stop emails like this" from one stops both.
- CAN-SPAM needs a postal address in promotional and newsletter emails; the owner must decide before sending those categories (see the Phase 4 spec, section 10).
- Two queue workers could run the same stale job twice in rare cases. Production runs one worker; keep it that way or add a claim token.
```

(c) In section `## 8. Task checklist`, change `- [ ] Phase 4: delivery policy, dispatcher, unsubscribe` to `- [x] Phase 4: delivery policy, dispatcher, unsubscribe (Amazon SES, see spec 2026-12-01)`.

- [ ] **Step 3: Tick the Phase 4 checklist**

In `docs/crm/implementation_plan.md`, under `Phase 4 — SMTP-safe dispatch`, change the six `- [ ]` items to `- [x]`. Append ` (SES; concurrency check is manual, see infrastructure/README.md)` to the item that starts `Verify no campaign can exceed global quotas`.

- [ ] **Step 4: Run the full suite**

Run: `php artisan test`
Expected: all tests pass. Compare with the Task 0 baseline. The only new failures allowed are none.

- [ ] **Step 5: Check routes and schedule**

Run: `php artisan route:list --path=crm`
Expected: these routes are listed: `crm/unsubscribe/{recipient}` (GET and POST), `crm/ses/notifications` (POST), `admin/crm/campaigns/{campaign}/pause`, `admin/crm/campaigns/{campaign}/resume`, `admin/crm/delivery/resume`.

Run: `php artisan schedule:list`
Expected: `crm:dispatch-campaigns` every minute.

- [ ] **Step 6: Check the working tree**

Run: `git status && git diff --stat main...HEAD`
Expected: only files listed in this plan. No `.env`.

- [ ] **Step 7: Commit**

```bash
git add infrastructure/README.md docs/crm/IMPLEMENTATION_NOTES.md docs/crm/implementation_plan.md
git commit -m "Document CRM sending through Amazon SES and mark Phase 4 done

Production needs the SES, SNS and IAM setup, the crm queue on the
worker, and a rollback path before the first real campaign."
```

---

## Not Verified By This Plan

- The `lockForUpdate()` claim under two concurrent dispatchers. This is a manual PostgreSQL check, described in Task 11.
- Real SES and SNS behaviour: error codes in production, the `X-SES-CONFIGURATION-SET` header being honoured by `SendRawEmail`, and SNS subscription confirmation. The deploy step 7 uses the SES mailbox simulator for this.
- Rendering of the unsubscribe page and the admin banner in a browser. The tests check the text only.
