<?php

namespace App\Actions\Worker;

use App\DTO\Worker\GetWorkerWorkHistoryData;
use App\DTO\Worker\WorkerWorkHistoryData;
use App\Enums\WorkerRole;
use App\Exceptions\BusinessException;
use App\Models\ExcavatorLog;
use App\Models\TruckLog;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

class GetWorkerWorkHistoryAction
{
    public function execute(Worker $worker, GetWorkerWorkHistoryData $data, Worker $currentWorker): WorkerWorkHistoryData
    {
        abort_unless($worker->company_id === $currentWorker->company_id, 404);
        Gate::forUser($currentWorker)->authorize('view-worker-finances', $worker->id);

        [$type, $history] = match ($worker->role) {

            WorkerRole::WORKER => [
                'attendance',
                $this->getAttendance($worker, $data, $currentWorker),
            ],

            WorkerRole::OPERATOR => [
                'excavator_log',
                $this->getExcavatorLogs($worker, $data, $currentWorker),
            ],

            WorkerRole::DRIVER => [
                'truck_log',
                $this->getTruckLogs($worker, $data, $currentWorker),
            ],

            default => throw new BusinessException(
                __('This worker role does not have work history.')
            ),
        };

        return new WorkerWorkHistoryData(
            worker: $worker,
            type: $type,
            history: $history,
        );
    }

    private function getAttendance(Worker $worker, GetWorkerWorkHistoryData $data, Worker $currentWorker): Collection
    {
        return WorkerAttendance::query()
            ->where('company_id', $currentWorker->company_id)
            ->when($currentWorker->isSiteManager(), fn ($query) => $query->whereHas('dailyLog', fn ($logs) => $logs->visibleTo($currentWorker)))
            ->where('worker_id', $worker->id)
            ->when(
                $data->dateFrom,
                fn ($query, $date) => $query->whereDate('date', '>=', $date)
            )
            ->when(
                $data->dateTo,
                fn ($query, $date) => $query->whereDate('date', '<=', $date)
            )
            ->with([
                'worker',
                'creator',
                'constructionSite',
            ])
            ->orderBy('date')
            ->get();
    }

    private function getExcavatorLogs(Worker $worker, GetWorkerWorkHistoryData $data, Worker $currentWorker): Collection
    {
        return ExcavatorLog::query()
            ->where('worker_id', $worker->id)
            ->whereHas(
                'machineAssignment',
                function ($query) use ($data, $currentWorker) {
                    $query->visibleTo($currentWorker)
                        ->when(
                            $data->dateFrom,
                            fn ($query, $date) => $query->whereDate('date', '>=', $date)
                        )
                        ->when(
                            $data->dateTo,
                            fn ($query, $date) => $query->whereDate('date', '<=', $date)
                        );
                }
            )
            ->with([
                'machineAssignment.machine',
                'machineAssignment.constructionSite',
                'machineAssignment.siteManager',
                'worker',
                'creator',
            ])
            ->orderByDesc('id')
            ->get();
    }

    private function getTruckLogs(Worker $worker, GetWorkerWorkHistoryData $data, Worker $currentWorker): Collection
    {
        return TruckLog::query()
            ->where('worker_id', $worker->id)
            ->whereHas(
                'machineAssignment',
                function ($query) use ($data, $currentWorker) {
                    $query->visibleTo($currentWorker)
                        ->when(
                            $data->dateFrom,
                            fn ($query, $date) => $query->whereDate('date', '>=', $date)
                        )
                        ->when(
                            $data->dateTo,
                            fn ($query, $date) => $query->whereDate('date', '<=', $date)
                        );
                }
            )
            ->with([
                'machineAssignment.machine',
                'machineAssignment.constructionSite',
                'machineAssignment.siteManager',
                'worker',
                'creator',
            ])
            ->orderByDesc('id')
            ->get();
    }
}
