<?php

namespace App\Http\Controllers;

use App\Enums\LogEvent;
use App\Http\Requests\WorkerPayment\CreateWorkerAdvanceRequest;
use App\Http\Requests\WorkerPayment\GetWorkerAdvancesRequest;
use App\Http\Resources\WorkerAdvanceTransactionResource;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Services\Logging\LoggingService;
use App\Services\WorkerMoney;
use App\Services\WorkerSalaryService;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class WorkerAdvanceController extends ApiController
{
    /** List company advances as an administrator, or your own advances as a worker. */
    #[Response(status: 403, description: 'Inactive account or another worker was requested.', type: 'array{message: string}')]
    public function index(GetWorkerAdvancesRequest $request): JsonResponse
    {
        /** @var Worker $actor */
        $actor = $request->user();
        $filters = $request->validated();
        $workerId = $filters['worker_id'] ?? null;
        abort_unless($actor->is_active, 403);
        abort_if(! $actor->isAdmin() && $workerId !== null && (int) $workerId !== $actor->id, 403);

        $advances = WorkerAdvance::query()->where('company_id', $actor->company_id)
            ->when(! $actor->isAdmin(), fn ($query) => $query->where('worker_id', $actor->id))
            ->when($workerId !== null, fn ($query) => $query->where('worker_id', $workerId))
            ->when(isset($filters['date_from']), fn ($query) => $query->where('date', '>=', Carbon::parse($filters['date_from'])->toDateString()))
            ->when(isset($filters['date_to']), fn ($query) => $query->where('date', '<=', Carbon::parse($filters['date_to'])->toDateString()))
            ->orderBy($filters['sort'] ?? 'date', $filters['direction'] ?? 'desc')
            ->orderByDesc('id')
            ->offset($filters['offset'] ?? 0)
            ->limit($filters['limit'] ?? 50)
            ->get();

        return $this->success(WorkerAdvanceTransactionResource::collection($advances));
    }

    /** Record a direct worker advance as an active company administrator. */
    #[Response(status: 403, description: 'An active administrator account is required.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'The worker was not found in the administrator company.', type: 'array{message: string}')]
    public function store(CreateWorkerAdvanceRequest $request, WorkerSalaryService $salary, LoggingService $logging): JsonResponse
    {
        /** @var Worker $actor */
        $actor = $request->user();
        abort_unless($actor->isAdmin() && $actor->is_active, 403);
        $input = $request->validated();

        $advance = DB::transaction(function () use ($actor, $input, $salary, $logging) {
            $worker = $salary->lockFinancialWorker($actor, (int) $input['worker_id']);
            abort_if($worker === null, 404);
            $before = $salary->lockedTotals($worker)['balance'];
            $amount = WorkerMoney::cents($input['amount']);

            $advance = WorkerAdvance::create([
                'company_id' => $actor->company_id,
                'worker_id' => $worker->id,
                'created_by' => $actor->id,
                'amount' => WorkerMoney::decimal($amount),
                'date' => Carbon::parse($input['date'])->toDateString(),
                'note' => $input['note'] ?? null,
            ] + $salary->advanceSnapshot($before, $before - $amount));

            $logging->activity($actor, $advance, LogEvent::WORKER_ADVANCE_CREATED);
            $logging->audit($actor, $advance, LogEvent::WORKER_ADVANCE_CREATED);

            return $advance;
        }, attempts: 3);

        return $this->created(WorkerAdvanceTransactionResource::make($advance));
    }
}
