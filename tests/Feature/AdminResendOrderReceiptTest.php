<?php

namespace Tests\Feature;

use App\Mail\OrderReceiptMail;
use App\Models\Event;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AdminResendOrderReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_admin_resends_the_receipt_email_with_the_download_link_to_the_customer(): void
    {
        $order = $this->order();

        $this->actingAs($this->admin())
            ->from(route('payments.index'))
            ->post(route('payments.resend-receipt', $order))
            ->assertRedirect(route('payments.index'))
            ->assertSessionHas('success', "Receipt email for order {$order->order_number} sent again to buyer@example.com.");

        Mail::assertSent(OrderReceiptMail::class, fn (OrderReceiptMail $mail): bool => $mail->hasTo('buyer@example.com')
            && $mail->order->is($order)
            && $mail->attachments === []);
    }

    public function test_unpaid_order_receipt_is_not_resent(): void
    {
        $order = $this->order(['payment_status' => Order::PAYMENT_PENDING]);

        $this->actingAs($this->admin())->post(route('payments.resend-receipt', $order))->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_order_without_a_customer_email_is_not_resent(): void
    {
        $order = $this->order(['customer_email' => null]);

        $this->actingAs($this->admin())->post(route('payments.resend-receipt', $order))->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_failed_delivery_returns_the_admin_to_the_page_with_an_error(): void
    {
        Mail::shouldReceive('to')->andThrow(new TransportException('SMTP connection refused'));
        $order = $this->order();

        $this->actingAs($this->admin())
            ->from(route('payments.index'))
            ->post(route('payments.resend-receipt', $order))
            ->assertRedirect(route('payments.index'))
            ->assertSessionHasErrors(['receipt' => "Receipt email for order {$order->order_number} could not be sent. Try again later."]);
    }

    public function test_payments_page_offers_resend_only_for_paid_orders_with_a_customer_email(): void
    {
        $paidOrder = $this->order();
        $pendingOrder = $this->order(['payment_status' => Order::PAYMENT_PENDING]);

        $this->actingAs($this->admin())
            ->get(route('payments.index'))
            ->assertOk()
            ->assertSee(route('payments.resend-receipt', $paidOrder), false)
            ->assertSee('Resend receipt email for order '.$paidOrder->order_number)
            ->assertDontSee(route('payments.resend-receipt', $pendingOrder), false);
    }

    public function test_guest_cannot_resend_a_receipt(): void
    {
        $this->post(route('payments.resend-receipt', $this->order()))->assertRedirect(route('login'));

        Mail::assertNothingSent();
    }

    public function test_non_admin_cannot_resend_a_receipt(): void
    {
        $this->actingAs(User::factory()->create())->post(route('payments.resend-receipt', $this->order()))->assertForbidden();

        Mail::assertNothingSent();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin']));

        return $admin;
    }

    /** @param array<string, mixed> $overrides */
    private function order(array $overrides = []): Order
    {
        $event = Event::firstOrCreate(['slug' => 'city-run'], [
            'title' => 'City Run', 'content' => 'A city road race.', 'status' => Event::STATUS_PUBLISHED,
            'published' => true, 'price_cents' => 1000, 'timezone' => 'America/New_York', 'country_code' => 'US',
        ]);

        return Order::create(array_merge([
            'event_id' => $event->id, 'customer_email' => 'buyer@example.com', 'currency' => 'usd',
            'photo_count' => 1, 'unit_price_cents' => 1000, 'subtotal_cents' => 1000, 'commission_percentage' => 20,
            'total_cents' => 1000, 'payment_status' => Order::PAYMENT_PAID, 'fulfillment_status' => Order::FULFILLMENT_READY,
        ], $overrides));
    }
}
