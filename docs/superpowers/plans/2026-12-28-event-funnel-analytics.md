# Event Funnel Analytics Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let photographers (their own events) and admins (every event) see, per event, how many visitors accessed it, used face search (and found matches), added photos to the cart, and purchased — so they can spot where the funnel loses people.

**Architecture:** Three new append-only log tables (`event_page_views`, `face_search_attempts`, `cart_additions`) plus a new `orders.visitor_id` column capture one row per funnel occurrence for a visitor who accepted the existing analytics-cookie consent banner. A new global middleware resolves/clears a persistent anonymous visitor-id cookie based on that consent. A thin `FunnelTrackingService` records view/search/cart occurrences from four existing controllers. A new `EventAnalyticsController` + view aggregates distinct-visitor counts per event into one dashboard page, reusing the existing `EventController::index` authorization/scoping pattern.

**Tech Stack:** Laravel 13, PHP 8.3, PHPUnit (not Pest) feature/unit tests, SQLite in-memory test DB, Bootstrap-class Blade views.

**Spec:** `docs/superpowers/specs/2026-12-28-event-funnel-analytics-design.md`

## Global Constraints

- Tracking only happens when `wivor_cookie_consent` cookie equals exactly `accepted` (not `rejected`, not unset).
- Visitor identity cookie name is `wivor_visitor_id`; it is a normal (encrypted) Laravel cookie, unlike `wivor_cookie_consent` which is exempted from encryption.
- No row is ever written to `event_page_views`, `face_search_attempts`, or `cart_additions` without a visitor id — `visitor_id` is `NOT NULL` on all three.
- `orders.visitor_id` is nullable — historical orders and orders from non-consenting visitors legitimately have none, and must not break or inflate the "Purchased" count.
- No date-range filtering on the analytics dashboard in this iteration (out of scope — all-time counts only).
- No backfill of `visitor_id` on existing orders.
- The analytics dashboard is its own page/route, not additional columns on the existing "Manage events" page.
- Percentages on the dashboard are relative to **Accessed** for every column except "Purchased," which also shows a percentage of "Added to cart" (cart-abandonment view). A `0` denominator must render as no percentage, never a division-by-zero error.
- Reuse `EventPolicy::viewAny` (via `Gate::authorize('viewAny', Event::class)`) and the exact scoping already used in `EventController::index`: `$isAdmin ? Event::query() : $user->photographer->events()`.

## Review Focus

- A visitor who previously accepted consent and later rejects it must have their `wivor_visitor_id` cookie actively cleared, not just left un-renewed — otherwise a "rejected" visitor keeps being tracked via their old cookie. (Task 2)
- The same visitor viewing an event's page twice (or paginating the gallery) must count once in "Accessed," not once per request — the dashboard counts distinct visitors, not raw hits. (Task 8)
- An order with `visitor_id = null` (no consent, or placed before this shipped) must not inflate, undercount-with-an-error, or crash the "Purchased" aggregate query. (Task 8)
- A newly published event with zero recorded views must render `0` and no percentage (not a division-by-zero error) in every percentage column. (Task 8)
- A logged-in user who is neither an admin nor an approved photographer must be refused (403) the analytics page — this is an authorization boundary, not just an empty-state UI concern. (Task 8)

---

## Task 1: Funnel data model

**Files:**
- Create: `database/migrations/2026_12_28_000000_create_event_funnel_analytics_tables.php`
- Create: `app/Models/EventPageView.php`
- Create: `app/Models/FaceSearchAttempt.php`
- Create: `app/Models/CartAddition.php`
- Modify: `app/Models/Order.php:14` (the `$fillable` array)
- Test: `tests/Unit/EventFunnelModelsTest.php`

**Interfaces:**
- Produces: `EventPageView::create(['event_id' => int, 'visitor_id' => string])`, `FaceSearchAttempt::create(['event_id' => int, 'visitor_id' => string, 'outcome' => string])`, `CartAddition::create(['event_id' => int, 'visitor_id' => string])` — every later task that records a funnel occurrence uses these three.
- Produces: `Order::create([..., 'visitor_id' => ?string])` now accepts `visitor_id` as mass-assignable.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_page_view_can_be_created_without_updated_at(): void
    {
        $event = $this->event();

        $view = EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $this->assertNotNull($view->created_at);
        $this->assertArrayNotHasKey('updated_at', $view->getAttributes());
        $this->assertDatabaseCount('event_page_views', 1);
    }

    public function test_face_search_attempt_stores_the_outcome(): void
    {
        $event = $this->event();

        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1', 'outcome' => 'matches']);

        $this->assertDatabaseHas('face_search_attempts', [
            'event_id' => $event->id,
            'visitor_id' => 'visitor-1',
            'outcome' => 'matches',
        ]);
    }

    public function test_cart_addition_can_be_created(): void
    {
        $event = $this->event();

        CartAddition::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $this->assertDatabaseCount('cart_additions', 1);
    }

    public function test_deleting_an_event_cascades_to_its_funnel_rows(): void
    {
        $event = $this->event();
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1', 'outcome' => 'no_face']);
        CartAddition::create(['event_id' => $event->id, 'visitor_id' => 'visitor-1']);

        $event->forceDelete();

        $this->assertDatabaseCount('event_page_views', 0);
        $this->assertDatabaseCount('face_search_attempts', 0);
        $this->assertDatabaseCount('cart_additions', 0);
    }

    public function test_order_accepts_a_mass_assigned_visitor_id(): void
    {
        $event = $this->event();

        $order = Order::create([
            'event_id' => $event->id,
            'currency' => 'usd',
            'photo_count' => 1,
            'unit_price_cents' => 1000,
            'subtotal_cents' => 1000,
            'commission_percentage' => 20,
            'total_cents' => 1000,
            'payment_status' => Order::PAYMENT_PENDING,
            'fulfillment_status' => Order::FULFILLMENT_PENDING,
            'visitor_id' => 'visitor-1',
        ]);

        $this->assertSame('visitor-1', $order->fresh()->visitor_id);
    }

    private function event(): Event
    {
        return Event::create([
            'title' => 'Funnel Models Event '.uniqid(),
            'slug' => 'funnel-models-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventFunnelModelsTest`
Expected: FAIL — tables/models/column do not exist yet.

- [ ] **Step 3: Write the migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create the event-funnel log tables and the orders.visitor_id column they join against. */
    public function up(): void
    {
        Schema::create('event_page_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
        });

        Schema::create('face_search_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->string('outcome', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
            $table->index(['event_id', 'outcome']);
        });

        Schema::create('cart_additions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('visitor_id', 36)->nullable()->after('event_id')->index();
        });
    }

    /** Drop the event-funnel log tables and the orders.visitor_id column. */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('visitor_id');
        });
        Schema::dropIfExists('cart_additions');
        Schema::dropIfExists('face_search_attempts');
        Schema::dropIfExists('event_page_views');
    }
};
```

- [ ] **Step 4: Write the three new models**

`app/Models/EventPageView.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per occurrence of a consenting visitor loading a published event's page. */
class EventPageView extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id'];
}
```

`app/Models/FaceSearchAttempt.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per face-search submission by a consenting visitor, with its outcome. */
class FaceSearchAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id', 'outcome'];
}
```

`app/Models/CartAddition.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per photo a consenting visitor adds to their cart. */
class CartAddition extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'visitor_id'];
}
```

- [ ] **Step 5: Add `visitor_id` to `Order::$fillable`**

In `app/Models/Order.php`, change:

```php
    protected $fillable = [
        'order_number', 'access_token', 'event_id', 'customer_email',
```

to:

```php
    protected $fillable = [
        'order_number', 'access_token', 'event_id', 'visitor_id', 'customer_email',
```

- [ ] **Step 6: Run migrations and the test**

Run: `php artisan test --filter=EventFunnelModelsTest`
Expected: PASS (migrations run automatically under `RefreshDatabase`).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_12_28_000000_create_event_funnel_analytics_tables.php \
        app/Models/EventPageView.php app/Models/FaceSearchAttempt.php app/Models/CartAddition.php \
        app/Models/Order.php tests/Unit/EventFunnelModelsTest.php
git commit -m "Add funnel analytics tables and orders.visitor_id column"
```

---

## Task 2: Anonymous visitor cookie, gated on consent

**Files:**
- Create: `app/Http/Middleware/ResolveAnalyticsVisitor.php`
- Modify: `app/Http/Kernel.php` (the `'web'` middleware group)
- Test: `tests/Feature/ResolveAnalyticsVisitorTest.php`
- Test: `tests/Unit/ResolveAnalyticsVisitorIdTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: `App\Http\Middleware\ResolveAnalyticsVisitor::resolvedId(Illuminate\Http\Request $request): ?string` — every controller task (4, 5, 6, 7) calls this to get the visitor id to pass into the funnel service / order.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/ResolveAnalyticsVisitorTest.php` (exercises the middleware through an ordinary page load, since it runs globally on the `web` group):

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;

class ResolveAnalyticsVisitorTest extends TestCase
{
    public function test_visitor_id_cookie_is_set_when_consent_was_accepted(): void
    {
        $response = $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')->get('/');

        $response->assertCookie('wivor_visitor_id');
    }

    public function test_visitor_id_cookie_is_not_set_without_consent(): void
    {
        $response = $this->get('/');

        $response->assertCookieMissing('wivor_visitor_id');
    }

    public function test_visitor_id_cookie_is_not_set_when_consent_was_rejected(): void
    {
        $response = $this->withUnencryptedCookie('wivor_cookie_consent', 'rejected')->get('/');

        $response->assertCookieMissing('wivor_visitor_id');
    }

    public function test_an_existing_visitor_id_is_reused_not_replaced(): void
    {
        $response = $this
            ->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'existing-visitor-id')
            ->get('/');

        $response->assertCookie('wivor_visitor_id', 'existing-visitor-id');
    }

    public function test_a_stale_visitor_id_cookie_is_forgotten_once_consent_is_rejected(): void
    {
        $response = $this
            ->withUnencryptedCookie('wivor_cookie_consent', 'rejected')
            ->withCookie('wivor_visitor_id', 'existing-visitor-id')
            ->get('/');

        $response->assertCookieExpired('wivor_visitor_id');
    }
}
```

`tests/Unit/ResolveAnalyticsVisitorIdTest.php` (exercises `resolvedId()` directly against a request's attribute bag):

```php
<?php

namespace Tests\Unit;

use App\Http\Middleware\ResolveAnalyticsVisitor;
use Illuminate\Http\Request;
use Tests\TestCase;

class ResolveAnalyticsVisitorIdTest extends TestCase
{
    public function test_returns_null_when_no_visitor_was_resolved(): void
    {
        $this->assertNull(ResolveAnalyticsVisitor::resolvedId(Request::create('/')));
    }

    public function test_returns_the_id_the_middleware_attached_to_the_request(): void
    {
        $request = Request::create('/');
        $request->attributes->set('analytics_visitor_id', 'visitor-123');

        $this->assertSame('visitor-123', ResolveAnalyticsVisitor::resolvedId($request));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=ResolveAnalyticsVisitor`
Expected: FAIL — class `App\Http\Middleware\ResolveAnalyticsVisitor` does not exist.

- [ ] **Step 3: Write the middleware**

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the anonymous funnel-analytics visitor id from the existing cookie-consent
 * choice: issues/renews it while consent is accepted, clears it the moment it is not.
 */
class ResolveAnalyticsVisitor
{
    private const CONSENT_COOKIE = 'wivor_cookie_consent';
    private const VISITOR_COOKIE = 'wivor_visitor_id';
    private const REQUEST_ATTRIBUTE = 'analytics_visitor_id';
    private const ONE_YEAR_MINUTES = 60 * 24 * 365;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->cookie(self::CONSENT_COOKIE) === 'accepted') {
            $visitorId = $request->cookie(self::VISITOR_COOKIE) ?: (string) Str::uuid();
            $request->attributes->set(self::REQUEST_ATTRIBUTE, $visitorId);
            Cookie::queue(self::VISITOR_COOKIE, $visitorId, self::ONE_YEAR_MINUTES);
        } elseif ($request->cookie(self::VISITOR_COOKIE)) {
            Cookie::queue(Cookie::forget(self::VISITOR_COOKIE));
        }

        return $next($request);
    }

    /** Return the visitor id this middleware resolved for the request, or null when the visitor has not consented. */
    public static function resolvedId(Request $request): ?string
    {
        return $request->attributes->get(self::REQUEST_ATTRIBUTE);
    }
}
```

- [ ] **Step 4: Register it in the `web` middleware group**

In `app/Http/Kernel.php`, change:

```php
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\PreventRequestForgery::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\Localization::class,
            \App\Http\Middleware\SetLocale::class,
        ],
```

to:

```php
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\PreventRequestForgery::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\Localization::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\ResolveAnalyticsVisitor::class,
        ],
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `php artisan test --filter=ResolveAnalyticsVisitor`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add app/Http/Middleware/ResolveAnalyticsVisitor.php app/Http/Kernel.php \
        tests/Feature/ResolveAnalyticsVisitorTest.php tests/Unit/ResolveAnalyticsVisitorIdTest.php
git commit -m "Resolve an anonymous funnel-analytics visitor id from cookie consent"
```

---

## Task 3: FunnelTrackingService

**Files:**
- Create: `app/Services/FunnelTrackingService.php`
- Test: `tests/Unit/FunnelTrackingServiceTest.php`

**Interfaces:**
- Consumes: `App\Models\EventPageView`, `App\Models\FaceSearchAttempt`, `App\Models\CartAddition` (Task 1).
- Produces: `FunnelTrackingService::recordPageView(Event $event, ?string $visitorId): void`, `::recordFaceSearch(Event $event, ?string $visitorId, string $outcome): void`, `::recordCartAddition(Event $event, ?string $visitorId): void` — Tasks 4, 5, 6 call these.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Services\FunnelTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FunnelTrackingServiceTest extends TestCase
{
    use RefreshDatabase;

    private FunnelTrackingService $funnel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->funnel = new FunnelTrackingService();
    }

    public function test_records_a_page_view_when_a_visitor_id_is_given(): void
    {
        $event = $this->event();

        $this->funnel->recordPageView($event, 'visitor-1');

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
    }

    public function test_does_not_record_a_page_view_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordPageView($event, null);

        $this->assertSame(0, EventPageView::count());
    }

    public function test_records_a_face_search_with_its_outcome(): void
    {
        $event = $this->event();

        $this->funnel->recordFaceSearch($event, 'visitor-1', 'matches');

        $this->assertDatabaseHas('face_search_attempts', [
            'event_id' => $event->id,
            'visitor_id' => 'visitor-1',
            'outcome' => 'matches',
        ]);
    }

    public function test_does_not_record_a_face_search_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordFaceSearch($event, null, 'no_face');

        $this->assertSame(0, FaceSearchAttempt::count());
    }

    public function test_records_a_cart_addition_when_a_visitor_id_is_given(): void
    {
        $event = $this->event();

        $this->funnel->recordCartAddition($event, 'visitor-1');

        $this->assertDatabaseHas('cart_additions', ['event_id' => $event->id, 'visitor_id' => 'visitor-1']);
    }

    public function test_does_not_record_a_cart_addition_without_a_visitor_id(): void
    {
        $event = $this->event();

        $this->funnel->recordCartAddition($event, null);

        $this->assertSame(0, CartAddition::count());
    }

    private function event(): Event
    {
        return Event::create([
            'title' => 'Funnel Tracking Event '.uniqid(),
            'slug' => 'funnel-tracking-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=FunnelTrackingServiceTest`
Expected: FAIL — class `App\Services\FunnelTrackingService` does not exist.

- [ ] **Step 3: Write the service**

```php
<?php

namespace App\Services;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;

/** Records funnel occurrences (page view, face search, cart add) for a consenting visitor; a no-op without one. */
class FunnelTrackingService
{
    public function recordPageView(Event $event, ?string $visitorId): void
    {
        if ($visitorId === null) {
            return;
        }

        EventPageView::create(['event_id' => $event->id, 'visitor_id' => $visitorId]);
    }

    public function recordFaceSearch(Event $event, ?string $visitorId, string $outcome): void
    {
        if ($visitorId === null) {
            return;
        }

        FaceSearchAttempt::create(['event_id' => $event->id, 'visitor_id' => $visitorId, 'outcome' => $outcome]);
    }

    public function recordCartAddition(Event $event, ?string $visitorId): void
    {
        if ($visitorId === null) {
            return;
        }

        CartAddition::create(['event_id' => $event->id, 'visitor_id' => $visitorId]);
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=FunnelTrackingServiceTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Services/FunnelTrackingService.php tests/Unit/FunnelTrackingServiceTest.php
git commit -m "Add FunnelTrackingService to record funnel occurrences"
```

---

## Task 4: Record "Accessed" on the event page and gallery

**Files:**
- Modify: `app/Http/Controllers/EventController.php` (constructor, `show()`, `gallery()`)
- Test: `tests/Feature/EventFunnelPageViewTest.php`

**Interfaces:**
- Consumes: `FunnelTrackingService::recordPageView()` (Task 3), `ResolveAnalyticsVisitor::resolvedId()` (Task 2).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelPageViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_viewing_a_published_event_records_a_page_view_when_consenting(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->get(route('events.show', $event))
            ->assertOk();

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id]);
    }

    public function test_viewing_a_published_event_records_nothing_without_consent(): void
    {
        $event = $this->publishedEvent();

        $this->get(route('events.show', $event))->assertOk();

        $this->assertDatabaseCount('event_page_views', 0);
    }

    public function test_viewing_the_gallery_also_records_a_page_view(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->get(route('events.photos.index', $event))
            ->assertOk();

        $this->assertDatabaseHas('event_page_views', ['event_id' => $event->id]);
    }

    public function test_the_same_visitor_viewing_twice_is_recorded_as_two_rows_not_deduplicated_at_write_time(): void
    {
        $event = $this->publishedEvent();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'same-visitor')
            ->get(route('events.show', $event));
        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'same-visitor')
            ->get(route('events.show', $event));

        // One row per occurrence, not deduplicated at write time — Task 8's dashboard
        // query is what collapses repeat visits into a single distinct-visitor count.
        $this->assertDatabaseCount('event_page_views', 2);
    }

    private function publishedEvent(): Event
    {
        return Event::create([
            'title' => 'Funnel Page View Event '.uniqid(),
            'slug' => 'funnel-page-view-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventFunnelPageViewTest`
Expected: FAIL — no rows are recorded yet.

- [ ] **Step 3: Wire the service into `EventController`**

In `app/Http/Controllers/EventController.php`, change the constructor:

```php
    public function __construct(
        private readonly CartService $cart,
        private readonly EventPriceTierService $priceTiers,
    ) {
    }
```

to:

```php
    public function __construct(
        private readonly CartService $cart,
        private readonly EventPriceTierService $priceTiers,
        private readonly \App\Services\FunnelTrackingService $funnel,
    ) {
    }
```

Add the import near the top:

```php
use App\Services\CartService;
use App\Services\EventPriceTierService;
use App\Services\FunnelTrackingService;
use App\Services\PhotoPricingService;
```

and use the plain `FunnelTrackingService` type in the constructor instead of the fully-qualified name.

In `show(Event $event): View`, change the signature and add the recording call right after the existing guard:

```php
    public function show(Event $event): View
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED, 404);
```

becomes:

```php
    public function show(Request $request, Event $event): View
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED, 404);

        $this->funnel->recordPageView($event, \App\Http\Middleware\ResolveAnalyticsVisitor::resolvedId($request));
```

In `gallery(Request $request, Event $event): View|RedirectResponse`, add the same call right after its existing guard:

```php
    public function gallery(Request $request, Event $event): View|RedirectResponse
    {
        abort_unless($event->status === Event::STATUS_PUBLISHED, 404);

        $this->funnel->recordPageView($event, \App\Http\Middleware\ResolveAnalyticsVisitor::resolvedId($request));

        $validated = $request->validate([
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=EventFunnelPageViewTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/EventController.php tests/Feature/EventFunnelPageViewTest.php
git commit -m "Record event page views for consenting visitors"
```

---

## Task 5: Record "Used face search" and its outcome

**Files:**
- Modify: `app/Http/Controllers/EventFaceSearchController.php`
- Test: `tests/Feature/EventFunnelFaceSearchTest.php`

**Interfaces:**
- Consumes: `FunnelTrackingService::recordFaceSearch()` (Task 3), `ResolveAnalyticsVisitor::resolvedId()` (Task 2).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\FaceRecognitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class EventFunnelFaceSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['face_recognition.enabled' => true]);
    }

    public function test_a_successful_match_is_recorded_with_outcome_matches(): void
    {
        $event = $this->sellableEvent();
        $photo = $this->publishedPhoto($event);
        $this->mockResult($event, true, [['photo_uuid' => $photo->uuid, 'similarity' => 98.0]]);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')->postFaceSearch($event);

        $this->assertDatabaseHas('face_search_attempts', ['event_id' => $event->id, 'outcome' => 'matches']);
    }

    public function test_no_face_detected_is_recorded_with_outcome_no_face(): void
    {
        $event = $this->sellableEvent();
        $this->mockResult($event, false, []);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')->postFaceSearch($event);

        $this->assertDatabaseHas('face_search_attempts', ['event_id' => $event->id, 'outcome' => 'no_face']);
    }

    public function test_nothing_is_recorded_without_consent(): void
    {
        $event = $this->sellableEvent();
        $this->mockResult($event, true, []);

        $this->postFaceSearch($event);

        $this->assertDatabaseCount('face_search_attempts', 0);
    }

    private function mockResult(Event $event, bool $faceDetected, array $matches): void
    {
        $service = $this->createMock(FaceRecognitionService::class);
        $service->method('searchEventByImage')->willReturn([
            'collection_id' => 'wivor-event-'.$event->uuid,
            'face_detected' => $faceDetected,
            'matches' => $matches,
        ]);
        $this->app->instance(FaceRecognitionService::class, $service);
    }

    private function postFaceSearch(Event $event)
    {
        return $this->post(route('events.face-search', $event), [
            'selfie' => UploadedFile::fake()->image('selfie.png', 20, 20),
            'face_search_consent' => '1',
        ]);
    }

    private function sellableEvent(): Event
    {
        return Event::create([
            'title' => 'Funnel Face Search Event '.uniqid(),
            'slug' => 'funnel-face-search-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addDay(),
        ]);
    }

    private function publishedPhoto(Event $event): Photo
    {
        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Face', 'last_name' => 'Search']);
        $assignment = EventAssignment::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'status' => 'approved']);
        $batch = UploadBatch::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id, 'selected_count' => 1]);

        return Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'face-result.jpg',
            'original_key' => 'events/test/face-result/original-'.uniqid().'.jpg',
            'preview_key' => 'events/test/face-result/preview-'.uniqid().'.jpg',
            'thumbnail_key' => 'events/test/face-result/thumbnail-'.uniqid().'.jpg',
            'status' => Photo::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventFunnelFaceSearchTest`
Expected: FAIL — no rows recorded yet.

- [ ] **Step 3: Wire the service into `EventFaceSearchController`**

Change the constructor:

```php
    public function __construct(
        private readonly FaceRecognitionService $faceRecognition,
        private readonly CartService $cart,
    ) {
    }
```

to:

```php
    public function __construct(
        private readonly FaceRecognitionService $faceRecognition,
        private readonly CartService $cart,
        private readonly FunnelTrackingService $funnel,
    ) {
    }
```

Add the import:

```php
use App\Services\CartService;
use App\Services\FaceRecognitionService;
use App\Services\FunnelTrackingService;
```

Right before the existing `return view('frontend.v1.events.gallery', $this->viewData($event, $matches, $status));` at the end of `__invoke()`, add:

```php
        $this->funnel->recordFaceSearch($event, ResolveAnalyticsVisitor::resolvedId($request), $status);

        return view('frontend.v1.events.gallery', $this->viewData($event, $matches, $status));
```

Add its import too:

```php
use App\Http\Middleware\ResolveAnalyticsVisitor;
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=EventFunnelFaceSearchTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/EventFaceSearchController.php tests/Feature/EventFunnelFaceSearchTest.php
git commit -m "Record face-search attempts and their outcome"
```

---

## Task 6: Record "Added to cart"

**Files:**
- Modify: `app/Http/Controllers/CartController.php`
- Test: `tests/Feature/EventFunnelCartTest.php`

**Interfaces:**
- Consumes: `FunnelTrackingService::recordCartAddition()` (Task 3), `ResolveAnalyticsVisitor::resolvedId()` (Task 2).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventFunnelCartTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_a_photo_to_the_cart_records_a_cart_addition_when_consenting(): void
    {
        [$event, $photo] = $this->publishedPhoto();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid])
            ->assertRedirect();

        $this->assertDatabaseHas('cart_additions', ['event_id' => $event->id]);
    }

    public function test_adding_a_photo_to_the_cart_records_nothing_without_consent(): void
    {
        [, $photo] = $this->publishedPhoto();

        $this->post(route('cart.items.store'), ['photo' => $photo->uuid])->assertRedirect();

        $this->assertDatabaseCount('cart_additions', 0);
    }

    public function test_a_rejected_add_to_cart_records_nothing(): void
    {
        [$event, $photo] = $this->publishedPhoto();
        $event->update(['sales_close_at' => now()->subMinute(), 'price_cents' => 1000]);

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid])
            ->assertSessionHasErrors('photo');

        $this->assertDatabaseCount('cart_additions', 0);
    }

    /** @return array{Event, Photo} */
    private function publishedPhoto(): array
    {
        $event = Event::create([
            'title' => 'Funnel Cart Event '.uniqid(),
            'slug' => 'funnel-cart-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addMonth(),
        ]);

        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Cart', 'last_name' => 'Tester']);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED, 'stripe_account_id' => 'acct_'.uniqid(), 'stripe_onboarding_status' => Photographer::STRIPE_COMPLETE])->save();
        $assignment = EventAssignment::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'status' => 'approved', 'upload_deadline_at' => now()->addDays(3)]);
        $batch = UploadBatch::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id, 'selected_count' => 1, 'status' => 'completed']);

        $photo = Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg',
            'original_key' => 'photos/original-'.uniqid().'.jpg',
            'status' => Photo::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [$event, $photo];
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventFunnelCartTest`
Expected: FAIL — no rows recorded yet.

- [ ] **Step 3: Wire the service into `CartController`**

Change the constructor:

```php
    public function __construct(private readonly CartService $cart, private readonly PhotoPricingService $pricing)
    {
    }
```

to:

```php
    public function __construct(
        private readonly CartService $cart,
        private readonly PhotoPricingService $pricing,
        private readonly FunnelTrackingService $funnel,
    ) {
    }
```

Add the import:

```php
use App\Services\CartService;
use App\Services\FunnelTrackingService;
use App\Services\PhotoPricingService;
```

Change `store()`:

```php
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'string', 'exists:photos,uuid'],
        ]);

        $photo = Photo::where('uuid', $validated['photo'])->firstOrFail();

        try {
            $this->cart->add($photo);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('success', 'Photo added to your order.');
    }
```

to:

```php
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'string', 'exists:photos,uuid'],
        ]);

        $photo = Photo::where('uuid', $validated['photo'])->firstOrFail();

        try {
            $this->cart->add($photo);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $this->funnel->recordCartAddition($photo->event, ResolveAnalyticsVisitor::resolvedId($request));

        return back()->with('success', 'Photo added to your order.');
    }
```

Add its import:

```php
use App\Http\Middleware\ResolveAnalyticsVisitor;
```

(`$photo->event` is already loaded by `CartService::add()`'s `$photo->loadMissing('event')`, so this adds no extra query.)

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=EventFunnelCartTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/CartController.php tests/Feature/EventFunnelCartTest.php
git commit -m "Record cart additions for consenting visitors"
```

---

## Task 7: Record "Purchased" on the order

**Files:**
- Modify: `app/Services/CheckoutService.php`
- Modify: `app/Http/Controllers/CheckoutController.php`
- Test: `tests/Feature/EventFunnelPurchaseTest.php`

**Interfaces:**
- Consumes: `ResolveAnalyticsVisitor::resolvedId()` (Task 2), `orders.visitor_id` (Task 1).
- Produces: `CheckoutService::createPendingOrder(Event $event, Collection $photos, ?PromoCode $promoCode = null, ?string $visitorId = null): Order` — the new 4th parameter, added at the end so the three existing test call-sites in `tests/Feature/CheckoutTest.php` keep compiling unchanged.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Order;
use App\Models\Photo;
use App\Models\Photographer;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\StripeClient;
use Tests\TestCase;

class EventFunnelPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_stores_the_resolved_visitor_id_on_the_order(): void
    {
        $this->fakeStripe();
        [$event, $photo] = $this->publishedPhoto();

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->post(route('cart.items.store'), ['photo' => $photo->uuid]);
        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->get(route('cart.show'));

        $this->withUnencryptedCookie('wivor_cookie_consent', 'accepted')
            ->withCookie('wivor_visitor_id', 'visitor-checkout-1')
            ->post(route('checkout.store'), ['checkout_token' => (string) session('wivor_checkout_token')]);

        $this->assertSame('visitor-checkout-1', Order::firstOrFail()->visitor_id);
    }

    public function test_checkout_without_consent_leaves_the_order_visitor_id_null(): void
    {
        $this->fakeStripe();
        [, $photo] = $this->publishedPhoto();

        $this->post(route('cart.items.store'), ['photo' => $photo->uuid]);
        $this->get(route('cart.show'));
        $this->post(route('checkout.store'), ['checkout_token' => (string) session('wivor_checkout_token')]);

        $this->assertNull(Order::firstOrFail()->visitor_id);
    }

    private function fakeStripe(): StripeClient
    {
        $stripe = new class extends StripeClient
        {
            public $checkout;

            public function __construct()
            {
                $this->checkout = new class
                {
                    public $sessions;

                    public function __construct()
                    {
                        $this->sessions = new class
                        {
                            public function create(array $params, array $options = []): object
                            {
                                return (object) [
                                    'id' => 'cs_test_funnel',
                                    'url' => 'https://checkout.stripe.com/test-session',
                                ];
                            }
                        };
                    }
                };
            }
        };

        $this->app->instance(StripeClient::class, $stripe);

        return $stripe;
    }

    /** @return array{Event, Photo} */
    private function publishedPhoto(): array
    {
        $event = Event::create([
            'title' => 'Funnel Purchase Event '.uniqid(),
            'slug' => 'funnel-purchase-event-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
            'price_cents' => 1000,
            'sales_close_at' => now()->addMonth(),
        ]);

        $user = User::factory()->create();
        $photographer = Photographer::create(['user_id' => $user->id, 'first_name' => 'Purchase', 'last_name' => 'Tester']);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();
        $assignment = EventAssignment::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'status' => 'approved', 'upload_deadline_at' => now()->addDays(3)]);
        $batch = UploadBatch::create(['event_id' => $event->id, 'photographer_id' => $photographer->id, 'assignment_id' => $assignment->id, 'selected_count' => 1, 'status' => 'completed']);

        $photo = Photo::create([
            'event_id' => $event->id,
            'photographer_id' => $photographer->id,
            'assignment_id' => $assignment->id,
            'upload_batch_id' => $batch->id,
            'original_filename' => 'finish.jpg',
            'original_key' => 'photos/original-'.uniqid().'.jpg',
            'status' => Photo::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [$event, $photo];
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventFunnelPurchaseTest`
Expected: FAIL — `orders.visitor_id` stays null even with consent, because nothing passes it through yet.

- [ ] **Step 3: Thread the visitor id through `CheckoutService` and `CheckoutController`**

In `app/Services/CheckoutService.php`, change:

```php
    public function createPendingOrder(Event $event, Collection $photos, ?PromoCode $promoCode = null): Order
    {
```

to:

```php
    public function createPendingOrder(Event $event, Collection $photos, ?PromoCode $promoCode = null, ?string $visitorId = null): Order
    {
```

and, inside the `DB::transaction` callback, change:

```php
        return DB::transaction(function () use ($event, $photos, $quote): Order {
            $order = Order::create([
                'event_id' => $event->id,
                'currency' => 'usd',
```

to:

```php
        return DB::transaction(function () use ($event, $photos, $quote, $visitorId): Order {
            $order = Order::create([
                'event_id' => $event->id,
                'visitor_id' => $visitorId,
                'currency' => 'usd',
```

In `app/Http/Controllers/CheckoutController.php`, change:

```php
        try {
            $order = $this->checkout->createPendingOrder($event, $photos, $promoCode);
            $session = $this->checkout->createCheckoutSession($order);
```

to:

```php
        try {
            $visitorId = ResolveAnalyticsVisitor::resolvedId($request);
            $order = $this->checkout->createPendingOrder($event, $photos, $promoCode, $visitorId);
            $session = $this->checkout->createCheckoutSession($order);
```

Add its import:

```php
use App\Http\Middleware\ResolveAnalyticsVisitor;
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=EventFunnelPurchaseTest`
Expected: PASS

- [ ] **Step 5: Run the existing checkout tests to confirm nothing broke**

Run: `php artisan test --filter=CheckoutTest`
Expected: PASS (the existing call-sites that omit the 4th argument keep working, since it defaults to `null`).

- [ ] **Step 6: Commit**

```bash
git add app/Services/CheckoutService.php app/Http/Controllers/CheckoutController.php tests/Feature/EventFunnelPurchaseTest.php
git commit -m "Store the resolved visitor id on the order at checkout"
```

---

## Task 8: Event analytics dashboard

**Files:**
- Create: `app/Http/Controllers/EventAnalyticsController.php`
- Create: `resources/views/events/analytics.blade.php`
- Modify: `routes/frontend.php` (add the route inside the existing authenticated `events.*` group)
- Modify: `resources/views/events/index.blade.php` (add a link to the new page)
- Test: `tests/Feature/EventAnalyticsTest.php`

**Interfaces:**
- Consumes: `EventPageView`, `FaceSearchAttempt`, `CartAddition` (Task 1), `Order::PAYMENT_PAID` (existing), `EventPolicy::viewAny` (existing).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use App\Models\Photographer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_every_event_with_its_funnel_counts_and_percentages(): void
    {
        $event = $this->event('Admin Visible Event');
        $this->seedFunnel($event, accessed: 4, searched: 2, matched: 1, addedToCart: 2, purchased: 1);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Admin Visible Event');
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 1, '4'); // accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 2, '2'); // used face search, of 4 accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 3, '1'); // found matches, of 2 searches
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 4, '2'); // added to cart, of 4 accessed
        $this->assertRowHasCellValue($response, 'Admin Visible Event', 5, '1'); // purchased, of 4 accessed
        $response->assertSee('50% of accessed') // searched 2 of 4, and cart 2 of 4
            ->assertSee('50% of searches') // matched 1 of 2
            ->assertSee('25% of accessed') // purchased 1 of 4
            ->assertSee('50% of cart'); // purchased 1 of 2 added-to-cart
    }

    public function test_photographer_sees_only_their_own_events(): void
    {
        [$owner, $ownerPhotographer] = $this->photographerUser();
        $ownEvent = $this->event('My Event');
        $ownEvent->photographers()->attach($ownerPhotographer);
        $otherEvent = $this->event('Someone Elses Event');

        $this->actingAs($owner)
            ->get(route('events.analytics'))
            ->assertOk()
            ->assertSee('My Event')
            ->assertDontSee('Someone Elses Event');
    }

    public function test_a_non_photographer_non_admin_user_is_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('events.analytics'))->assertForbidden();
    }

    public function test_the_same_visitor_viewing_twice_counts_once_in_accessed(): void
    {
        $event = $this->event('Dedup Event');
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'same-visitor']);
        EventPageView::create(['event_id' => $event->id, 'visitor_id' => 'same-visitor']);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Dedup Event');
        $this->assertRowHasCellValue($response, 'Dedup Event', 1, '1');
    }

    public function test_an_order_without_a_visitor_id_does_not_count_toward_purchased(): void
    {
        $event = $this->event('No Consent Purchase Event');
        Order::create([
            'event_id' => $event->id,
            'visitor_id' => null,
            'currency' => 'usd',
            'photo_count' => 1,
            'unit_price_cents' => 1000,
            'subtotal_cents' => 1000,
            'commission_percentage' => 20,
            'total_cents' => 1000,
            'payment_status' => Order::PAYMENT_PAID,
            'fulfillment_status' => Order::FULFILLMENT_PENDING,
        ]);

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('No Consent Purchase Event');
        $this->assertRowHasCellValue($response, 'No Consent Purchase Event', 5, '0');
    }

    public function test_an_event_with_zero_views_shows_no_percentages(): void
    {
        $this->event('Untouched Event');

        $response = $this->actingAs($this->admin())->get(route('events.analytics'));

        $response->assertOk()->assertSee('Untouched Event')->assertDontSee('% of accessed');
        $this->assertRowHasCellValue($response, 'Untouched Event', 1, '0');
    }

    /**
     * Assert that the funnel row whose event title is $eventTitle has $expectedValue in its
     * $columnIndex-th <td> (1 = Accessed, 2 = Used face search, 3 = Found matches,
     * 4 = Added to cart, 5 = Purchased), tolerating the whitespace Blade renders around it.
     */
    private function assertRowHasCellValue($response, string $eventTitle, int $columnIndex, string $expectedValue): void
    {
        // Matches past the Event-title cell's own closing </td>, skips (columnIndex - 1)
        // further <td>...</td> cells, then requires $expectedValue in the next one.
        $pattern = '/'.preg_quote($eventTitle, '/').'.*?<\/td>(?:\s*<td[^>]*>.*?<\/td>){'.($columnIndex - 1).'}\s*<td[^>]*>\s*'.preg_quote($expectedValue, '/').'\s*</s';

        $this->assertMatchesRegularExpression($pattern, $response->getContent());
    }

    private function seedFunnel(Event $event, int $accessed, int $searched, int $matched, int $addedToCart, int $purchased): void
    {
        foreach (range(1, $accessed) as $i) {
            EventPageView::create(['event_id' => $event->id, 'visitor_id' => "visitor-accessed-$i"]);
        }
        foreach (range(1, $searched) as $i) {
            FaceSearchAttempt::create([
                'event_id' => $event->id,
                'visitor_id' => "visitor-accessed-$i",
                'outcome' => $i <= $matched ? 'matches' : 'no_matches',
            ]);
        }
        foreach (range(1, $addedToCart) as $i) {
            CartAddition::create(['event_id' => $event->id, 'visitor_id' => "visitor-accessed-$i"]);
        }
        foreach (range(1, $purchased) as $i) {
            Order::create([
                'event_id' => $event->id,
                'visitor_id' => "visitor-accessed-$i",
                'currency' => 'usd',
                'photo_count' => 1,
                'unit_price_cents' => 1000,
                'subtotal_cents' => 1000,
                'commission_percentage' => 20,
                'total_cents' => 1000,
                'payment_status' => Order::PAYMENT_PAID,
                'fulfillment_status' => Order::FULFILLMENT_PENDING,
            ]);
        }
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title,
            'slug' => \Illuminate\Support\Str::slug($title).'-'.uniqid(),
            'content' => '',
            'status' => Event::STATUS_PUBLISHED,
            'published' => true,
            'published_at' => now(),
            'date_of_event' => now(),
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    /** @return array{User, Photographer} */
    private function photographerUser(): array
    {
        $role = Role::firstOrCreate(['name' => 'photographer']);
        $user = User::factory()->create();
        $user->roles()->attach($role);
        $photographer = Photographer::create([
            'user_id' => $user->id,
            'first_name' => 'Event',
            'last_name' => 'Photographer',
        ]);
        $photographer->forceFill(['status' => Photographer::STATUS_APPROVED])->save();

        return [$user, $photographer];
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=EventAnalyticsTest`
Expected: FAIL — route `events.analytics` does not exist.

- [ ] **Step 3: Write the controller**

```php
<?php

namespace App\Http\Controllers;

use App\Models\CartAddition;
use App\Models\Event;
use App\Models\EventPageView;
use App\Models\FaceSearchAttempt;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Shows, per event, the funnel from "accessed" through "purchased" for its viewer's events. */
class EventAnalyticsController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Event::class);

        $user = $request->user();
        $isAdmin = $user->hasRole('admin');
        $query = $isAdmin ? Event::query() : $user->photographer->events();

        $events = $query->latest('date_of_event')->paginate(20)->withQueryString();
        $eventIds = $events->getCollection()->pluck('id');

        $accessed = $this->distinctVisitorCounts(EventPageView::query(), $eventIds);
        $searched = $this->distinctVisitorCounts(FaceSearchAttempt::query(), $eventIds);
        $matched = $this->distinctVisitorCounts(FaceSearchAttempt::query()->where('outcome', 'matches'), $eventIds);
        $addedToCart = $this->distinctVisitorCounts(CartAddition::query(), $eventIds);
        $purchased = $this->distinctVisitorCounts(
            Order::query()->where('payment_status', Order::PAYMENT_PAID)->whereNotNull('visitor_id'),
            $eventIds,
        );

        $rows = $events->getCollection()->map(function (Event $event) use ($accessed, $searched, $matched, $addedToCart, $purchased) {
            $accessedCount = $accessed->get($event->id, 0);
            $searchedCount = $searched->get($event->id, 0);
            $matchedCount = $matched->get($event->id, 0);
            $cartCount = $addedToCart->get($event->id, 0);
            $purchasedCount = $purchased->get($event->id, 0);

            return [
                'event' => $event,
                'accessed' => $accessedCount,
                'used_face_search' => $searchedCount,
                'used_face_search_percent' => $this->percent($searchedCount, $accessedCount),
                'found_matches' => $matchedCount,
                'found_matches_percent' => $this->percent($matchedCount, $searchedCount),
                'added_to_cart' => $cartCount,
                'added_to_cart_percent' => $this->percent($cartCount, $accessedCount),
                'purchased' => $purchasedCount,
                'purchased_percent_of_accessed' => $this->percent($purchasedCount, $accessedCount),
                'purchased_percent_of_cart' => $this->percent($purchasedCount, $cartCount),
            ];
        });

        return view('events.analytics', [
            'rows' => $rows,
            'events' => $events,
            'layout' => $isAdmin ? 'layouts.master' : 'portal.layouts.app-sidebar',
        ]);
    }

    /** @return Collection<int, int> distinct visitor count keyed by event_id */
    private function distinctVisitorCounts(Builder $query, Collection $eventIds): Collection
    {
        return $query
            ->whereIn('event_id', $eventIds)
            ->selectRaw('event_id, COUNT(DISTINCT visitor_id) as visitor_count')
            ->groupBy('event_id')
            ->pluck('visitor_count', 'event_id');
    }

    private function percent(int $numerator, int $denominator): ?int
    {
        return $denominator > 0 ? (int) round($numerator * 100 / $denominator) : null;
    }
}
```

- [ ] **Step 4: Add the route**

In `routes/frontend.php`, add the import alongside the other controller imports:

```php
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventAnalyticsController;
use App\Http\Controllers\EventFaceSearchController;
```

and add the route inside the existing authenticated group, right after `events.index`:

```php
Route::middleware('auth')->group(function () {
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::get('/events/analytics', [EventAnalyticsController::class, 'index'])->name('events.analytics');
    Route::get('/events/create', [EventController::class, 'create'])->name('events.create');
```

- [ ] **Step 5: Write the view**

`resources/views/events/analytics.blade.php`:

```blade
@extends($layout)

@section('title', 'Event Analytics')
@section('workspace-title', 'Event analytics')

@section('content')
    <div class="container-fluid py-4">
        <div class="mb-4">
            <h1 class="h3 mb-1">Event analytics</h1>
            <p class="text-muted mb-0">See how visitors move from viewing an event to buying photos.</p>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Event</th>
                            <th scope="col" class="text-end">Accessed</th>
                            <th scope="col" class="text-end">Used face search</th>
                            <th scope="col" class="text-end">Found matches</th>
                            <th scope="col" class="text-end">Added to cart</th>
                            <th scope="col" class="text-end">Purchased</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td>
                                    <a href="{{ route('events.show', ['event' => $row['event']->slug]) }}" target="_blank" rel="noopener noreferrer">
                                        {{ $row['event']->title }}
                                    </a>
                                </td>
                                <td class="text-end">{{ $row['accessed'] }}</td>
                                <td class="text-end">
                                    {{ $row['used_face_search'] }}
                                    @if ($row['used_face_search_percent'] !== null)
                                        <br><span class="text-muted small">{{ $row['used_face_search_percent'] }}% of accessed</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    {{ $row['found_matches'] }}
                                    @if ($row['found_matches_percent'] !== null)
                                        <br><span class="text-muted small">{{ $row['found_matches_percent'] }}% of searches</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    {{ $row['added_to_cart'] }}
                                    @if ($row['added_to_cart_percent'] !== null)
                                        <br><span class="text-muted small">{{ $row['added_to_cart_percent'] }}% of accessed</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    {{ $row['purchased'] }}
                                    @if ($row['purchased_percent_of_accessed'] !== null)
                                        <br><span class="text-muted small">{{ $row['purchased_percent_of_accessed'] }}% of accessed</span>
                                    @endif
                                    @if ($row['purchased_percent_of_cart'] !== null)
                                        <br><span class="text-muted small">{{ $row['purchased_percent_of_cart'] }}% of cart</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">No published events yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">
            {{ $events->links() }}
        </div>
    </div>
@endsection
```

- [ ] **Step 6: Link to the new page from "Manage events"**

In `resources/views/events/index.blade.php`, change:

```blade
            <a class="btn btn-primary" href="{{ route('events.create') }}">
                <i class="fas fa-plus" aria-hidden="true"></i> Create event
            </a>
```

to:

```blade
            <div class="d-flex gap-2">
                <a class="btn btn-outline-secondary" href="{{ route('events.analytics') }}">View analytics</a>
                <a class="btn btn-primary" href="{{ route('events.create') }}">
                    <i class="fas fa-plus" aria-hidden="true"></i> Create event
                </a>
            </div>
```

- [ ] **Step 7: Run the test to verify it passes**

Run: `php artisan test --filter=EventAnalyticsTest`
Expected: PASS

- [ ] **Step 8: Run the full suite to confirm nothing else broke**

Run: `php artisan test`
Expected: PASS

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/EventAnalyticsController.php resources/views/events/analytics.blade.php \
        routes/frontend.php resources/views/events/index.blade.php tests/Feature/EventAnalyticsTest.php
git commit -m "Add the per-event funnel analytics dashboard"
```
