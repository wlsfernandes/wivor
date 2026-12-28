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
