<?php

namespace App\Actions\DeliveryNote;

use App\Actions\Attachment\SynchronizeAttachmentsAction;
use App\Actions\BaseAction;
use App\DTO\DeliveryNote\UpdateDeliveryNoteData;
use App\Enums\LogEvent;
use App\Models\DailyLog;
use App\Models\DeliveryNote;
use App\Models\Supplier;
use App\Models\Worker;
use App\Services\Logging\LoggingService;
use App\Services\SiteTransactionNotificationService;
use App\Traits\EnsuresDailyLogIsEditable;
use App\Traits\EnsuresWorkerCanManageDailyLog;
use Closure;

class UpdateDeliveryNoteAction extends BaseAction
{
    use EnsuresDailyLogIsEditable;
    use EnsuresWorkerCanManageDailyLog;

    public function __construct(
        private readonly LoggingService $logging,
        private readonly SiteTransactionNotificationService $siteNotifications,
        private readonly SynchronizeAttachmentsAction $synchronizeAttachmentsAction,
        private readonly DeliveryNoteAttachmentTransaction $attachmentTransaction,
    ) {}

    public function execute(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        UpdateDeliveryNoteData $data,
        Worker $currentWorker,
        ?string $reason,
    ): DeliveryNote {

        if ($currentWorker->isDriver()) {
            $this->ensureCanRead($dailyLog, $currentWorker);
            $this->ensureDailyLogChild($dailyLog, $deliveryNote);
            abort_unless(config('delivery_notes.driver_enabled') && $currentWorker->is_active && $deliveryNote->created_by === $currentWorker->id, 403);

            return $this->attachmentTransaction->execute(function (Closure $onStored) use ($dailyLog, $deliveryNote, $data, $currentWorker, $reason) {
                $lockedLog = DailyLog::query()->lockForUpdate()->findOrFail($dailyLog->id);
                abort_if($lockedLog->isLocked(), 409, 'Daily log is locked.');

                $note = DeliveryNote::query()->lockForUpdate()->findOrFail($deliveryNote->id);
                $this->ensureDailyLogChild($lockedLog, $note);
                Supplier::query()->where('company_id', $lockedLog->company_id)->findOrFail($data->supplierId);

                return $this->update($note, $data, $currentWorker, $reason, $onStored);
            });
        }

        $this->ensureCanModify($dailyLog, $currentWorker);
        $this->ensureDailyLogChild($dailyLog, $deliveryNote);
        $this->ensureEditable($dailyLog);
        Supplier::query()->where('company_id', $dailyLog->company_id)->findOrFail($data->supplierId);

        return $this->transaction(fn () => $this->update($deliveryNote, $data, $currentWorker, $reason));
    }

    private function update(DeliveryNote $deliveryNote, UpdateDeliveryNoteData $data, Worker $currentWorker, ?string $reason, ?Closure $onStored = null): DeliveryNote
    {
        $oldValues = $deliveryNote->getRawOriginal();

        $deliveryNote->update([
            'supplier_id' => $data->supplierId,
            'name' => $data->name,
            'description' => $data->description,
        ]);

        $this->synchronizeAttachmentsAction->execute(
            attachable: $deliveryNote,
            uploadedFiles: $data->attachments,
            deleteAttachmentIds: $data->deleteAttachments,
            worker: $currentWorker,
            reason: $reason,
            onStored: $onStored,
            deferFileDeletion: $onStored !== null,
        );

        $this->logging->audit(
            actor: $currentWorker,
            subject: $deliveryNote,
            event: LogEvent::DELIVERY_NOTE_UPDATED,
            oldValues: $oldValues,
            newValues: $deliveryNote->fresh()->getAttributes(),
            reason: $reason,
        );

        $this->siteNotifications->record($deliveryNote, $currentWorker, 'updated');

        return $deliveryNote->fresh([
            'supplier',
            'creator',
            'siteManager',
            'attachments',
        ]);
    }
}
