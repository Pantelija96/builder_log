<?php

namespace App\Actions\WorkerPayment;

use App\Actions\BaseAction;
use App\DTO\WorkerPayment\CreateWorkerPaymentData;
use App\Exceptions\BusinessException;
use App\Models\Worker;
use App\Models\WorkerPayment;
use App\Services\WorkerMoney;
use App\Services\WorkerSalaryService;
use Brick\Math\BigDecimal;

class CreateWorkerPaymentAction extends BaseAction
{
    public function __construct(
        private readonly WorkerSalaryService $workerSalaryService,
    ) {}

    public function execute(CreateWorkerPaymentData $data, Worker $currentWorker): WorkerPayment
    {
        return $this->transaction(function () use ($data, $currentWorker) {
            $worker = $this->workerSalaryService->lockFinancialWorker($currentWorker, $data->workerId);

            if (! $worker) {
                throw new BusinessException(
                    'Worker not found.'
                );
            }

            $balance = $this->workerSalaryService->lockedTotals($worker);

            $before = $balance['balance'];
            $requested = BigDecimal::of((string) $data->amount);
            if ($requested->isGreaterThan('9999999999.99') || ($amount = WorkerMoney::cents($data->amount)) <= 0) {
                throw new BusinessException('Payment amount is outside the supported currency range.');
            }

            return WorkerPayment::create([
                'company_id' => $currentWorker->company_id,
                'worker_id' => $worker->id,
                'amount' => WorkerMoney::decimal($amount),
                'date' => $data->date,
                'note' => $data->note,
                'created_by' => $currentWorker->id,
            ] + $this->workerSalaryService->balanceSnapshot($before, $before - $amount));
        });
    }
}
