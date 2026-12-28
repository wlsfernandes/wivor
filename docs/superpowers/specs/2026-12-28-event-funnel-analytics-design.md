# Event Funnel Analytics — Design Spec

## Goal

Give photographers (their own events) and admins (all events) visibility into
the sales funnel for each event:

1. How many people access the event.
2. How many use face search, and how many of those find matching photos.
3. How many add photos to the cart.
4. How many actually purchase.
5. Where in that funnel potential customers are being lost.

## Context (current codebase)

- Laravel 13 app. Public event flow: `EventController::show` /
  `EventController::gallery` (page views) → `EventFaceSearchController`
  (selfie search, outcome already logged to text logs only, never
  persisted) → `CartController::store` / `CartService` (cart lives only in
  the session, no DB row) → `CheckoutController` → `CheckoutService::
  createPendingOrder` → `orders` row, marked `payment_status = paid` by the
  Stripe webhook.
- No analytics table exists today (confirmed: no hits for "analytic" in
  `app/`, `database/`, or views except the cookie-consent component).
- The site already has a cookie-consent banner
  (`resources/views/frontend/v1/components/cookie-consent.blade.php`,
  `public/assets/js/wivor-cookie-consent.js`): a client-set
  `wivor_cookie_consent` cookie (`accepted` / `rejected`, 1 year,
  `SameSite=Lax`), explicitly framed as gating "analytics cookies." It is
  exempted from cookie encryption in `App\Http\Middleware\EncryptCookies`
  because JS writes it directly.

## Decisions (confirmed with stakeholder)

- **Audience:** photographers see the funnel for their own events; admins
  see it for every event. Same scoping pattern as `EventController::index`
  (`$isAdmin ? Event::query() : $user->photographer->events()`).
- **Consent:** funnel tracking only runs for visitors who accepted the
  existing analytics-cookie banner. No tracking cookie is set, and no
  funnel row is written, for a visitor who rejected or hasn't answered.
- **Scope:** one dashboard page showing a per-event row for every event the
  viewer can see; for an admin that list *is* the sitewide view. No
  separate aggregate-only page.
- **Visitor identity:** a persistent first-party anonymous cookie
  (`wivor_visitor_id`), not the Laravel session id, so the same guest is
  counted once across view → search → cart → purchase even if their
  session expires in between.

## Non-goals / explicit scope cuts

- No date-range filtering on the analytics dashboard in this iteration
  (not requested; all-time counts only). Straightforward to add later.
- No backfill of `visitor_id` on orders placed before this ships — those
  orders simply won't count toward the "purchased" stage.
- No bot/crawler filtering on page views.
- No changes to the existing "Manage events" page — analytics gets its own
  page rather than extra columns bolted onto a page whose job is
  publish/archive/upload management.

## Approach

**Chosen: dedicated, typed tables per funnel stage**, plus one new column
on the existing `orders` table for the purchase stage.

Rejected alternatives:

- *Single generic `analytics_events(type, payload jsonb)` table* — fewer
  migrations, but no typed columns/indexes per event kind, and the
  project's Postgres conventions reserve `jsonb` for genuinely flexible
  structure, not a junk-drawer schema. Also inconsistent with the repo's
  existing pattern of one dedicated table per concern (e.g.
  `photo_removal_requests`, the `crm_campaign_*` tables).
- *Parse the existing `Log::info`/`Log::warning` lines in
  `EventFaceSearchController` for reporting* — unstructured, no query
  guarantees, fragile if log format changes, and doesn't cover the other
  three stages at all.

## Data model

Three new append-only log tables (one row per occurrence — never
deduplicated at write time, so raw traffic totals stay available
alongside distinct-visitor counts), plus one new column on `orders`:

```php
Schema::create('event_page_views', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('event_id')->constrained()->cascadeOnDelete();
    $table->string('visitor_id', 36)->index();
    $table->timestamp('created_at');
});

Schema::create('face_search_attempts', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('event_id')->constrained()->cascadeOnDelete();
    $table->string('visitor_id', 36)->nullable()->index();
    // Reuses the outcome vocabulary EventFaceSearchController already computes.
    $table->string('outcome', 20)->index(); // matches | no_matches | no_face | unavailable
    $table->timestamp('created_at');
});

Schema::create('cart_additions', function (Blueprint $table): void {
    $table->id();
    $table->foreignId('event_id')->constrained()->cascadeOnDelete();
    $table->string('visitor_id', 36)->index();
    $table->timestamp('created_at');
});

Schema::table('orders', function (Blueprint $table): void {
    $table->string('visitor_id', 36)->nullable()->index()->after('event_id');
});
```

All three new tables get a composite index `(event_id, visitor_id)` for the
dashboard's `COUNT(DISTINCT visitor_id) ... GROUP BY event_id` queries.

Corresponding thin Eloquent models: `EventPageView`, `FaceSearchAttempt`,
`CartAddition` — fillable columns only, no extra behavior.

## Visitor identity & consent

New middleware `App\Http\Middleware\ResolveAnalyticsVisitor`, registered
once in the `web` group in `app/Http/Kernel.php` (after
`PreventRequestForgery`/`SetLocale`), so every scattered frontend route
(`routes/web.php`, `routes/frontend.php`) gets it without per-route
wiring:

- Reads `wivor_cookie_consent`.
  - If `accepted`: read `wivor_visitor_id`; if absent, generate
    `Str::uuid()` and `Cookie::queue()` it (`httpOnly`, 1 year,
    `SameSite=Lax`, normally encrypted — no exemption needed, unlike the
    consent cookie). Store the resolved id on the request
    (`$request->attributes->set('analytics_visitor_id', $id)`).
  - Otherwise (rejected or not yet answered): resolve no id. If a stale
    `wivor_visitor_id` cookie exists from an earlier "accepted" state,
    forget it — so revoking consent actually stops the visitor from being
    tracked, not just stops new cookies from being issued.

Controllers read the id via `$request->attributes->get('analytics_visitor_id')`
(nullable) and pass it straight into the tracking service. The service —
not each call site — owns the "no id → do nothing" rule.

## Instrumentation points

New service `App\Services\FunnelTrackingService`, the only class that
writes to the three new tables:

```php
class FunnelTrackingService
{
    public function recordPageView(Event $event, ?string $visitorId): void;
    public function recordFaceSearch(Event $event, ?string $visitorId, string $outcome): void;
    public function recordCartAddition(Event $event, ?string $visitorId): void;
}
```

Each method is a single insert guarded by `if ($visitorId === null) { return; }`.

Call sites:

- `EventController::show` and `EventController::gallery` (both public GET
  routes; instrumenting both covers visitors who land directly on the
  gallery via a shared link, not only the main event page) →
  `recordPageView($event, $visitorId)`.
- `EventFaceSearchController::__invoke`, right next to the existing
  `Log::info('Customer face search completed...')` call → `recordFaceSearch
  ($event, $visitorId, $status)` (`$status` is the same `matches` /
  `no_matches` / `no_face` / `unavailable` value already computed there).
- `CartController::store`, only after `$this->cart->add($photo)` succeeds
  → `recordCartAddition($photo->event, $visitorId)`.
- `App\Services\CheckoutService::createPendingOrder` gains a new
  `?string $visitorId` parameter and stores it on the created `Order`.
  `CheckoutController::store` resolves the id from the request and passes
  it through.

## Dashboard

New route `GET /events/analytics` → new `EventAnalyticsController::index`,
behind `auth` middleware, `Gate::authorize('viewAny', Event::class)` —
identical authorization and scoping to `EventController::index`:

```php
$query = $isAdmin ? Event::query() : $user->photographer->events();
```

Same layout toggle as the rest of the photographer/admin area
(`layouts.master` for admin, `portal.layouts.app-sidebar` for
photographer). Paginated (20/page) like `events.index`.

For the page of events being displayed, four grouped queries (not N+1 per
row):

```sql
SELECT event_id, COUNT(DISTINCT visitor_id) FROM event_page_views   WHERE event_id IN (...) GROUP BY event_id;
SELECT event_id, COUNT(DISTINCT visitor_id) FROM face_search_attempts WHERE event_id IN (...) GROUP BY event_id;
SELECT event_id, COUNT(DISTINCT visitor_id) FROM face_search_attempts WHERE event_id IN (...) AND outcome = 'matches' GROUP BY event_id;
SELECT event_id, COUNT(DISTINCT visitor_id) FROM cart_additions      WHERE event_id IN (...) GROUP BY event_id;
SELECT event_id, COUNT(DISTINCT visitor_id) FROM orders              WHERE event_id IN (...) AND payment_status = 'paid' GROUP BY event_id;
```

Per-event row displayed:

| Column | Shown as |
|---|---|
| Accessed | count |
| Used face search | count, % of Accessed; sub-line "found matches": count, % of "Used face search" |
| Added to cart | count, % of Accessed |
| Purchased | count, % of Accessed, and % of "Added to cart" (cart-abandonment view) |

Percentages are always relative to **Accessed**, not chained step-to-step,
because face search is an optional path (a visitor can browse the gallery
and add to cart without ever searching) — a strict step-over-step chain
would misleadingly show a huge "drop" at face search for buyers who simply
never used it.

## Testing

- Migrations: table/column shape, FK cascade on `event_id`.
- `ResolveAnalyticsVisitor`: sets `wivor_visitor_id` only when consent is
  `accepted`; leaves it unset when rejected/absent; forgets an existing
  cookie when consent is `rejected`; is idempotent across repeat requests
  from the same accepted visitor.
- `FunnelTrackingService`: each `record*` method writes a row when given a
  visitor id, no-ops on `null`.
- Feature tests per instrumentation point (`events.show`, `events.photos.index`,
  face search, cart add, checkout) run once with a consenting session and
  once without, asserting the matching table does/doesn't gain a row.
- `EventAnalyticsController`: photographer sees only their own events;
  admin sees all; counts and percentages match hand-computed fixtures;
  distinct-visitor counting (same visitor hitting a page twice still
  counts once).
