<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Photo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/** Packs the original files an order sold into one zip archive for administrators. */
class OrderOriginalsArchive
{
    /**
     * Items whose original file still exists. Removed photos keep their keys after the files are deleted.
     *
     * @return Collection<int, OrderItem>
     */
    public function downloadableItems(Order $order): Collection
    {
        return $order->items->filter(fn (OrderItem $item): bool => $item->photo !== null
            && $item->photo->status !== Photo::STATUS_REMOVED
            && filled($item->photo->original_key))->values();
    }

    /**
     * Write the given items' originals into a new temporary zip file and return its path.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    public function build(Order $order, Collection $items): string
    {
        $archivePath = tempnam(sys_get_temp_dir(), 'order-originals-');
        $copiedOriginalPaths = [];
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Could not create the originals zip for order {$order->order_number}.");
        }

        try {
            foreach ($items as $item) {
                $copiedOriginalPath = $this->copyOriginal($order, $item->photo);
                $copiedOriginalPaths[] = $copiedOriginalPath;
                $entryName = $this->entryName($item->photo);
                $zip->addFile($copiedOriginalPath, $entryName);
                // JPEG files are already compressed, so storing them is as small and much faster.
                $zip->setCompressionName($entryName, ZipArchive::CM_STORE);
            }
            if (! $zip->close()) {
                throw new RuntimeException("Could not finish the originals zip for order {$order->order_number}.");
            }
        } catch (\Throwable $exception) {
            if (is_file($archivePath)) {
                unlink($archivePath);
            }
            throw $exception;
        } finally {
            array_map('unlink', $copiedOriginalPaths);
        }

        return $archivePath;
    }

    /** Copy one original from photo storage to a local temporary file, streaming so large files stay out of memory. */
    private function copyOriginal(Order $order, Photo $photo): string
    {
        $source = Storage::disk(config('photo_uploads.disk'))->readStream($photo->original_key);
        if (! is_resource($source)) {
            throw new RuntimeException("Original {$photo->original_key} of photo {$photo->id} in order {$order->order_number} could not be read from storage.");
        }
        $copiedOriginalPath = tempnam(sys_get_temp_dir(), 'order-original-');
        $target = fopen($copiedOriginalPath, 'wb');
        stream_copy_to_stream($source, $target);
        fclose($target);
        fclose($source);

        return $copiedOriginalPath;
    }

    /** Prefix the reference number so two photos with the same filename never overwrite each other. */
    private function entryName(Photo $photo): string
    {
        $filename = basename(str_replace('\\', '/', $photo->original_filename ?: "photo-{$photo->id}.jpg"));

        return "{$photo->reference_number}-{$filename}";
    }
}
