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
