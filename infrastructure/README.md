# Private media bucket setup

The disk selected by `WIVOR_MEDIA_DISK` must point to a private S3 bucket with Block Public Access and default server-side encryption enabled. The application issues short-lived, exact-key upload and delivery URLs; originals do not have public URLs.

Apply `s3-media-cors.json` to permit production browsers to use the signed `PUT` URLs. Add local development origins only in non-production buckets. Apply `s3-media-lifecycle.json` to abort incomplete multipart uploads after one day and remove abandoned objects under `temporary-uploads/` after two days. Merge these rules with any existing bucket lifecycle configuration rather than replacing unrelated rules.

The queue worker must be running for validation and derivative generation (`php artisan queue:work --timeout=180`), and Laravel's scheduler must run every minute so the scheduled daily `media:enforce-retention` command can send warnings and delete eligible media.

## CRM campaigns through Amazon SES

CRM campaigns send through Amazon SES with the `crm_ses` mailer. Receipts, password resets and other transactional mail keep `MAIL_MAILER`.

### One-time AWS setup (console)

1. Verify the sending domain in SES with Easy DKIM.
2. Set a custom MAIL FROM domain (SPF alignment).
3. Publish a DMARC record for the domain, starting with `p=none`.
4. Create the configuration set `wivor-crm`.
5. Create the SNS topic `wivor-crm-ses-events` and set its `SignatureVersion` attribute to `2` (SHA-256; some OpenSSL builds refuse the SHA-1 signatures of the default version 1, which would reject every notification). On the configuration set, add an event destination for `Bounce` and `Complaint` events to that topic.
6. Add an HTTPS subscription on the topic to `https://<site>/crm/ses/notifications`. The endpoint confirms it automatically; check that the subscription shows "Confirmed".
7. Create the IAM user `wivor-crm-ses` with only `ses:SendRawEmail` (optionally limited to the configuration set). Put its keys in `CRM_SES_KEY` and `CRM_SES_SECRET`.

### Deploy

1. `composer install --no-dev`. This installs `aws/aws-php-sns-message-validator`.
2. `php artisan migrate`.
3. Set the `CRM_*` values from `.env.example` in production. Set `CRM_SES_SNS_TOPIC_ARN` to the topic ARN. Then run `php artisan config:cache`.
4. Confirm `QUEUE_CONNECTION=database`. With `sync`, sends would run inside the scheduler.
5. Run the worker on both queues and restart it: `php artisan queue:work --queue=default,crm --timeout=180`.
6. Confirm the scheduler runs every minute, with a 10-minute overlap lock. `php artisan schedule:list` must show `crm:dispatch-campaigns`. `crm:dispatch-campaigns` uses `onOneServer()`, which needs a cache store with atomic locks (`database`, `redis` or `memcached`; `file` works only on a single server), so confirm `CACHE_DRIVER` / `CACHE_STORE` in production.
7. Send a test campaign to a small directory list of internal addresses. Then send to `bounce@simulator.amazonses.com` and `complaint@simulator.amazonses.com`, and confirm both become suppressions.

### Limits

Defaults are 1 email per second and 2,000 per rolling 24 hours. Check SES › Account dashboard, then raise `CRM_SEND_RATE_PER_SECOND` and `CRM_DAILY_LIMIT` to about 80% of the real quota. If `CRM_SEND_RATE_PER_SECOND` is raised a lot, also raise the `throttle:120,1` limit on `/crm/ses/notifications` (routes/web.php), because SNS may drop notifications it cannot deliver.

### Manual concurrency check (PostgreSQL)

The SQLite test suite cannot prove the `lockForUpdate()` claim. On a PostgreSQL copy with one sending campaign of a few hundred recipients, run two `php artisan crm:dispatch-campaigns` processes at the same time. Confirm that no recipient id appears in two `jobs` rows and that the number of queued recipients is no more than one minute's budget.

### Rollback

1. Pause sending from the CRM dashboard. If the dashboard is unavailable, set `CRM_SEND_RATE_PER_SECOND=0` and run `php artisan config:cache`.
2. Run `php artisan migrate:rollback --step=1` while the current release is still deployed (the previous release no longer has the migration file, so rolling back afterwards would skip it). This removes the recipient delivery columns and the `crm_delivery_state` table. Delivery history (sent times, SES message ids, errors) is lost; suppressions stay.
3. Deploy the previous release. It has no `crm:dispatch-campaigns` schedule entry.

Emails already sent cannot be recalled.
