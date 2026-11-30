<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\OrderReceiptMail;
use App\Models\MediaActivityLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photo;
use App\Services\OrderOriginalsArchive;
use App\Services\PhotoStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/** Displays the administrator's Stripe order reconciliation list. */
class PaymentController extends Controller
{
    /** Display recent photo orders with the photos sold and their local and Stripe identifiers. */
    public function index(PhotoStorage $storage): View
    {
        $orders = Order::query()
            ->with(['event', 'items.photo'])
            ->latest()
            ->paginate(30)
            ->through(fn (Order $order): object => (object) [
                'orderNumber' => $order->order_number,
                'soldPhotos' => $order->items->map(fn (OrderItem $item): object => $this->soldPhoto($item, $storage)),
                'eventTitle' => $order->event->title,
                'customerEmail' => $order->customer_email ?: 'Not captured',
                'photoCount' => $order->photo_count,
                'totalLabel' => '$'.number_format($order->total_cents / 100, 2).' '.strtoupper($order->currency),
                'paymentStatusLabel' => $order->payment_status_label,
                'canResendReceipt' => $this->canResendReceipt($order),
                'stripeSessionId' => $order->stripe_checkout_session_id ?: 'Not created',
                'stripePaymentIntentId' => $order->stripe_payment_intent_id ?: 'Not available',
                'createdAtLabel' => $order->created_at->format('M j, Y g:i A'),
            ]);

        return view('admin.payments.index', ['orders' => $orders]);
    }

    /** Download every original the order sold that still exists, as one zip, and log each photo as downloaded. */
    public function downloadOriginals(Request $request, Order $order, OrderOriginalsArchive $archive): BinaryFileResponse
    {
        $order->load('items.photo');
        $items = $archive->downloadableItems($order);
        abort_if($items->isEmpty(), 404);
        $archivePath = $archive->build($order, $items);
        foreach ($items as $item) {
            MediaActivityLog::create([
                'event_id' => $item->photo->event_id, 'photo_id' => $item->photo->id, 'actor_id' => $request->user()->id,
                'action' => 'admin_original_downloaded', 'details' => ['order_number' => $order->order_number],
            ]);
        }
        Log::info('Admin downloaded order originals zip.', ['order_number' => $order->order_number, 'photo_count' => $items->count(), 'actor_id' => $request->user()->id]);

        return response()->download($archivePath, "{$order->order_number}-originals.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Send the paid customer the same receipt email again, with its secure download link and no attachments. */
    public function resendReceipt(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->canResendReceipt($order), 422, 'Only paid orders with a customer email can be resent.');

        try {
            Mail::to($order->customer_email)->send(new OrderReceiptMail($order->load(['event', 'items'])));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Admin receipt resend failed.', ['order_number' => $order->order_number, 'actor_id' => $request->user()->id, 'error' => $exception->getMessage()]);

            return back()->withErrors(['receipt' => "Receipt email for order {$order->order_number} could not be sent. Try again later."]);
        }
        Log::info('Admin resent order receipt email.', ['order_number' => $order->order_number, 'actor_id' => $request->user()->id]);

        return back()->with('success', "Receipt email for order {$order->order_number} sent again to {$order->customer_email}.");
    }

    /** Only a paid order has a working download link, and only an order with an email has someone to send it to. */
    private function canResendReceipt(Order $order): bool
    {
        return $order->payment_status === Order::PAYMENT_PAID && filled($order->customer_email);
    }

    /** Describe one sold photo by its reference number and, while its files still exist, a thumbnail and original download. */
    private function soldPhoto(OrderItem $item, PhotoStorage $storage): object
    {
        $photo = $item->photo;
        // Removed photos keep their keys after the files are deleted, so they have no files to show or download.
        $hasFiles = $photo !== null && $photo->status !== Photo::STATUS_REMOVED;

        return (object) [
            // The item keeps the photo UUID, so the reference survives even when the photo row is gone.
            'referenceNumber' => $photo?->reference_number ?? Str::upper(substr(str_replace('-', '', $item->photo_uuid), 0, 8)),
            'thumbnailUrl' => $hasFiles && $photo->thumbnail_key ? $storage->deliveryUrl($photo->thumbnail_key) : null,
            // Links to the media download route, which signs the URL only when clicked and logs the download.
            'originalDownloadUrl' => $hasFiles && $photo->original_key ? route('admin.media.original', [$photo->event_id, $photo]) : null,
        ];
    }
}
