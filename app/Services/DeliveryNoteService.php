<?php

namespace App\Services;

use App\Actions\DeliveryNote\CreateDeliveryNoteAction;
use App\Actions\DeliveryNote\DeleteDeliveryNoteAction;
use App\Actions\DeliveryNote\UpdateDeliveryNoteAction;
use App\DTO\DeliveryNote\CreateDeliveryNoteData;
use App\DTO\DeliveryNote\GetDeliveryNotesData;
use App\DTO\DeliveryNote\UpdateDeliveryNoteData;
use App\Models\DailyLog;
use App\Models\DeliveryNote;
use App\Models\Worker;
use App\QueryFilters\DeliveryNoteFilter;
use App\Traits\EnsuresWorkerCanManageDailyLog;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

class DeliveryNoteService
{
    use EnsuresWorkerCanManageDailyLog;

    public function __construct(
        private readonly CreateDeliveryNoteAction $createAction,
        private readonly UpdateDeliveryNoteAction $updateDeliveryNoteAction,
        private readonly DeleteDeliveryNoteAction $deleteDeliveryNoteAction,
    ) {}

    private function queryAll(Worker $worker)
    {
        return DeliveryNote::query()
            ->where('delivery_notes.company_id', $worker->company_id)
            ->when($worker->isDriver(), fn ($query) => $query->where('delivery_notes.created_by', $worker->id))
            ->when($worker->isSiteManager(), fn ($query) => $query->whereHas('dailyLog', fn ($logs) => $logs->visibleTo($worker)))
            ->with([
                'supplier',
                'creator',
                'siteManager',
                'constructionSite',
                'dailyLog.siteManagers',
                'attachments',
            ]);
    }

    public function getAllAdmin(
        GetDeliveryNotesData $data,
        Worker $worker,
    ): Collection {
        return (new DeliveryNoteFilter($data))
            ->apply($this->queryAll($worker))
            ->offset($data->list->offset)
            ->limit($data->list->limit)
            ->get();
    }

    public function getAll(DailyLog $dailyLog, GetDeliveryNotesData $data, Worker $worker): Collection
    {
        $this->ensureCanRead($dailyLog, $worker);
        $query = DeliveryNote::query()
            ->whereBelongsTo($dailyLog)
            ->where('company_id', $dailyLog->company_id)
            ->when($worker->isDriver(), fn ($query) => $query->where('created_by', $worker->id))
            ->with([
                'supplier',
                'attachments',
            ]);

        $query = (new DeliveryNoteFilter($data))
            ->apply($query);

        return $query
            ->offset($data->list->offset)
            ->limit($data->list->limit)
            ->get();
    }

    public function create(DailyLog $dailyLog, CreateDeliveryNoteData $data, Worker $worker): DeliveryNote
    {
        return $this->createAction->execute(
            $dailyLog,
            $data,
            $worker,
        );
    }

    public function createForDriver(Worker $worker, int $siteId, CarbonInterface $date, CreateDeliveryNoteData $data): DeliveryNote
    {
        return $this->createAction->executeForDriver($worker, $siteId, $date, $data);
    }

    public function update(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        UpdateDeliveryNoteData $data,
        Worker $worker,
        ?string $reason,
    ): DeliveryNote {

        return $this->updateDeliveryNoteAction->execute(
            $dailyLog,
            $deliveryNote,
            $data,
            $worker,
            $reason,
        );
    }

    public function delete(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        Worker $worker,
        string $reason,
    ): void {

        $this->deleteDeliveryNoteAction->execute(
            $dailyLog,
            $deliveryNote,
            $worker,
            $reason,
        );
    }
}
