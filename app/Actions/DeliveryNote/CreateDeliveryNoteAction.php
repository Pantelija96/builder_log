<?php

namespace App\Actions\DeliveryNote;

use App\Actions\Attachment\UploadAttachmentsAction;
use App\Actions\BaseAction;
use App\Actions\DailyLog\CreateDailyLogAction;
use App\DTO\DeliveryNote\CreateDeliveryNoteData;
use App\Enums\LogEvent;
use App\Models\DailyLog;
use App\Models\DeliveryNote;
use App\Models\Supplier;
use App\Models\Worker;
use App\Services\Logging\LoggingService;
use App\Services\SiteTransactionNotificationService;
use App\Traits\EnsuresDailyLogIsEditable;
use App\Traits\EnsuresWorkerCanManageDailyLog;
use Carbon\CarbonInterface;
use Closure;

class CreateDeliveryNoteAction extends BaseAction
{
    use EnsuresDailyLogIsEditable;
    use EnsuresWorkerCanManageDailyLog;

    public function __construct(
        private readonly LoggingService $logging,
        private readonly SiteTransactionNotificationService $siteNotifications,
        private readonly UploadAttachmentsAction $uploadAttachmentsAction,
        private readonly CreateDailyLogAction $createDailyLog,
        private readonly DeliveryNoteAttachmentTransaction $attachmentTransaction,
    ) {}

    public function execute(
        DailyLog $dailyLog,
        CreateDeliveryNoteData $data,
        Worker $currentWorker,
    ): DeliveryNote {

        $this->ensureCanModify($dailyLog, $currentWorker);
        $this->ensureEditable($dailyLog);
        $this->ensureManagerAttribution($currentWorker);
        Supplier::query()->where('company_id', $dailyLog->company_id)->findOrFail($data->supplierId);

        return $this->transaction(fn () => $this->create($dailyLog, $data, $currentWorker, $currentWorker->id));
    }

    public function executeForDriver(Worker $driver, int $siteId, CarbonInterface $date, CreateDeliveryNoteData $data): DeliveryNote
    {
        abort_unless(config('delivery_notes.driver_enabled') && $driver->isDriver() && $driver->is_active, 403);

        return $this->attachmentTransaction->execute(function (Closure $onStored) use ($driver, $siteId, $date, $data) {
            Supplier::query()->where('company_id', $driver->company_id)->findOrFail($data->supplierId);
            $dailyLog = $this->createDailyLog->resolveForDriver($driver, $siteId, $date);

            return $this->create($dailyLog, $data, $driver, null, $onStored)
                ->load('supplier', 'creator', 'siteManager', 'constructionSite', 'dailyLog.siteManagers', 'attachments');
        });
    }

    private function create(DailyLog $dailyLog, CreateDeliveryNoteData $data, Worker $currentWorker, ?int $managerId, ?Closure $onStored = null): DeliveryNote
    {
        $deliveryNote = DeliveryNote::create([
            'company_id' => $dailyLog->company_id,
            'daily_log_id' => $dailyLog->id,
            'construction_site_id' => $dailyLog->construction_site_id,
            'site_manager_id' => $managerId,
            'supplier_id' => $data->supplierId,
            'name' => $data->name,
            'description' => $data->description,
            'date' => $dailyLog->date,
            'created_by' => $currentWorker->id,
        ])->refresh();

        if (! empty($data->attachments)) {

            $this->uploadAttachmentsAction->execute(
                attachable: $deliveryNote,
                files: $data->attachments,
                worker: $currentWorker,
                onStored: $onStored,
            );

        }

        $this->logging->activity(
            actor: $currentWorker,
            subject: $deliveryNote,
            event: LogEvent::DELIVERY_NOTE_CREATED,
        );

        $this->siteNotifications->record($deliveryNote, $currentWorker, 'created');

        return $deliveryNote;
    }
}
