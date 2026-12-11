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

class UpdateDeliveryNoteAction extends BaseAction
{
    use EnsuresDailyLogIsEditable;
    use EnsuresWorkerCanManageDailyLog;

    public function __construct(
        private readonly LoggingService $logging,
        private readonly SiteTransactionNotificationService $siteNotifications,
        private readonly SynchronizeAttachmentsAction $synchronizeAttachmentsAction,
    ) {
    }

    public function execute(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        UpdateDeliveryNoteData $data,
        Worker $currentWorker,
        ?string $reason,
    ): DeliveryNote {

        $this->ensureCanModify($dailyLog, $currentWorker);
        $this->ensureDailyLogChild($dailyLog, $deliveryNote);
        $this->ensureEditable($dailyLog);
        Supplier::query()->where('company_id', $dailyLog->company_id)->findOrFail($data->supplierId);

        return $this->transaction(function () use (
            $deliveryNote,
            $data,
            $currentWorker,
            $reason
        ) {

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
        });
    }
}
