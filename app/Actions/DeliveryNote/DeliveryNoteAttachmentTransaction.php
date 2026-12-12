<?php

namespace App\Actions\DeliveryNote;

use App\Models\Attachment;
use App\Models\DeliveryNote;
use App\Services\Storage\AttachmentStorageService;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliveryNoteAttachmentTransaction
{
    public function __construct(private readonly AttachmentStorageService $storage) {}

    public function execute(Closure $callback): DeliveryNote
    {
        $paths = [];

        try {
            $onStored = function (string $path) use (&$paths): void {
                $paths[] = $path;
            };

            return DB::transaction(fn () => $callback($onStored));
        } catch (Throwable $exception) {
            foreach ($paths as $path) {
                try {
                    // A callback may fail after commit. Keep files that belong to persisted rows.
                    if (! Attachment::withTrashed()->where('path', $path)->exists()) {
                        $this->storage->deletePath($path);
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            throw $exception;
        }
    }
}
