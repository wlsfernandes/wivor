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
