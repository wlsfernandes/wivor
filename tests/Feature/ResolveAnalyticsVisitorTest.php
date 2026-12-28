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
