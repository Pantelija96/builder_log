<?php

namespace App\Services;

use App\DTO\WorkerAttendance\GetWorkerAttendancesData;
use App\Models\Company;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Models\WorkerAttendance;
use App\Models\WorkerPayment;
use App\QueryFilters\WorkerAttendanceFilter;

class WorkerSalaryService
{
    public function __construct(private readonly WorkHoursCalculationService $workHours) {}

    public function getBalance(
        Worker $worker,
        Worker $currentWorker,
        ?GetWorkerAttendancesData $data = null,
    ): array {
        $this->ensureSameCompany(
            worker: $worker,
            currentWorker: $currentWorker,
        );

        /*
         * The route worker is authoritative.
         *
         * We intentionally do NOT use WorkerAttendanceFilter here,
         * because /workers/{worker}/salary must always calculate
         * salary for the worker from the route.
         *
         * Only date_from / date_to are applied from query parameters.
         */
        $attendanceQuery = WorkerAttendance::query()
            ->where(
                'company_id',
                $currentWorker->company_id
            )
            ->where(
                'worker_id',
                $worker->id
            );

        if ($data?->dateFrom !== null) {
            $attendanceQuery->whereDate(
                'date',
                '>=',
                $data->dateFrom->toDateString(),
            );
        }

        if ($data?->dateTo !== null) {
            $attendanceQuery->whereDate(
                'date',
                '<=',
                $data->dateTo->toDateString(),
            );
        }

        $attendances = $attendanceQuery
            ->with([
                'worker',
                'creator',
                'constructionSite',
                'machineAssignment.machine',
                'machineAssignment.truckLog',
            ])
            ->orderBy('date')
            ->orderBy('started_at')
            ->get();

        /*
         * Calculate attendance-based salary data.
         *
         * This calculates:
         * - earned
         * - advances
         * - worked hours
         * - estimated attendances
         * - missing hourly rates
         *
         * It also sets calculated runtime attributes
         * on each attendance.
         */
        $calculated = $this->calculateAttendances(
            $attendances
        );

        $window = $this->financialWindow($worker, $data?->dateFrom?->toDateString(), $data?->dateTo?->toDateString());
        $current = $window['current'];
        $period = $window['period'];
        $outstanding = max(0, $period['balance']);

        return [
            'worker_id' => $worker->id,

            'worker' => $worker,

            'earned' => $calculated['earned'],

            'advances' => $period['advances'] / 100,
            'payments' => $period['payments'] / 100,
            'outstanding' => $outstanding / 100,
            'financial' => $this->presentWindow($window),

            'has_estimated_hours' =>
                $calculated[
                'has_estimated_hours'
                ],

            'estimated_attendances' =>
                $calculated[
                'estimated_attendances'
                ],

            'has_missing_hourly_rates' =>
                $calculated[
                'has_missing_hourly_rates'
                ],

            'missing_hourly_rate_attendances' =>
                $calculated[
                'missing_hourly_rate_attendances'
                ],

            'can_pay' => ! $current['missing_rate'] && $current['balance'] > 0,

            'attendances' => $attendances,
        ];
    }

    public function lockFinancialWorker(Worker $actor, int $workerId): ?Worker
    {
        // Existing attendance writers take an exclusive company lock before the worker.
        // Use a shared company lock so unrelated direct financial writes can run in parallel.
        Company::query()->sharedLock()->findOrFail($actor->company_id);

        return Worker::query()->where('company_id', $actor->company_id)->lockForUpdate()->find($workerId);
    }

    /** Read under an existing worker lock. Machine writes may already have opened an older MySQL snapshot. */
    public function lockedTotals(Worker $worker, bool $freshRows = false): array
    {
        return $this->financialWindow($worker, lock: $freshRows)['current'];
    }

    public function balanceSnapshot(int $before, int $after): array
    {
        return [
            'balance_before' => WorkerMoney::decimal($before),
            'balance_after' => WorkerMoney::decimal($after),
            'overpayment_amount' => WorkerMoney::decimal(max(0, max(0, -$after) - max(0, -$before))),
        ];
    }

    public function financialWindow(Worker $worker, ?string $from = null, ?string $to = null, bool $lock = false): array
    {
        $empty = ['balance' => 0, 'earned' => 0, 'advances' => 0, 'attendance_advances' => 0,
            'admin_advances' => 0, 'payments' => 0, 'payment_overpayments' => 0, 'missing_rate' => false];
        $window = ['current' => $empty, 'period' => $empty, 'opening' => $empty];
        // Historical standalone advances remain a separate debit until a verified transfer is approved.
        foreach ([WorkerAttendance::class, WorkerAdvance::class, WorkerPayment::class] as $model) {
            $query = $model::query()->where('company_id', $worker->company_id)->where('worker_id', $worker->id);
            if ($lock) {
                $query->lockForUpdate();
            }
            if ($model === WorkerAttendance::class) {
                $query->with('machineAssignment.truckLog');
            }

            foreach ($query->get() as $row) {
                $date = $row->date->toDateString();
                $parts = ['current'];
                if ($from !== null && $date < $from) {
                    $parts[] = 'opening';
                } elseif ($to === null || $date <= $to) {
                    $parts[] = 'period';
                }

                $earned = $row instanceof WorkerAttendance ? $this->attendanceEarnings($row) : null;
                $attendanceAdvance = $row instanceof WorkerAttendance ? WorkerMoney::cents($row->advance_payment) : 0;
                $adminAdvance = $row instanceof WorkerAdvance ? WorkerMoney::cents($row->amount) : 0;
                $payment = $row instanceof WorkerPayment ? WorkerMoney::cents($row->amount) : 0;
                $paymentOverpayment = $row instanceof WorkerPayment ? WorkerMoney::cents($row->overpayment_amount) : 0;
                foreach ($parts as $part) {
                    $window[$part]['earned'] += $earned ?? 0;
                    $window[$part]['attendance_advances'] += $attendanceAdvance;
                    $window[$part]['admin_advances'] += $adminAdvance;
                    $window[$part]['advances'] += $attendanceAdvance + $adminAdvance;
                    $window[$part]['payments'] += $payment;
                    $window[$part]['payment_overpayments'] += $paymentOverpayment;
                    $window[$part]['balance'] += ($earned ?? 0) - $attendanceAdvance - $adminAdvance - $payment;
                    $window[$part]['missing_rate'] = $window[$part]['missing_rate'] || ($row instanceof WorkerAttendance && $row->hourly_rate === null);
                }
            }
        }

        return $window;
    }

    public function companyBalancesAt(int $companyId, string $date): array
    {
        $balance = $outstanding = $overpayment = 0;
        $workers = Worker::withTrashed()->where('company_id', $companyId)->lazyById();

        foreach ($workers as $worker) {
            $workerBalance = $this->financialWindow($worker, to: $date)['period']['balance'];
            $balance += $workerBalance;
            $outstanding += max(0, $workerBalance);
            $overpayment += max(0, -$workerBalance);
        }

        return [
            'balance' => WorkerMoney::decimal($balance),
            'outstanding' => WorkerMoney::decimal($outstanding),
            'overpayment_amount' => WorkerMoney::decimal($overpayment),
        ];
    }

    private function presentWindow(array $window): array
    {
        $opening = $window['opening']['balance'];
        $period = $window['period'];
        $current = $window['current']['balance'];

        return [
            'opening_balance' => WorkerMoney::decimal($opening),
            'earned_in_period' => WorkerMoney::decimal($period['earned']),
            'attendance_advances_in_period' => WorkerMoney::decimal($period['attendance_advances']),
            'admin_advances_in_period' => WorkerMoney::decimal($period['admin_advances']),
            'payments_in_period' => WorkerMoney::decimal($period['payments']),
            'closing_balance' => WorkerMoney::decimal($opening + $period['balance']),
            'balance' => WorkerMoney::decimal($current),
            'current_balance' => WorkerMoney::decimal($current),
            'current_outstanding' => WorkerMoney::decimal(max(0, $current)),
            'current_overpayment_amount' => WorkerMoney::decimal(max(0, -$current)),
            'historical_payment_overpayment_amount' => WorkerMoney::decimal($window['current']['payment_overpayments']),
        ];
    }

    private function attendanceEarnings(WorkerAttendance $attendance, ?float $confirmedHours = null): ?int
    {
        if ($attendance->hourly_rate === null) {
            return null;
        }

        $confirmedHours ??= $this->workHours->confirmedAttendanceHours($attendance);

        return WorkerMoney::earned((int) round(($confirmedHours ?? 0) * 3600), $attendance->hourly_rate);
    }

    public function getOutstanding(
        Worker $worker,
        Worker $currentWorker,
    ): float {
        /*
         * IMPORTANT:
         *
         * No date filter is passed here.
         *
         * Actual outstanding balance used by the payment
         * workflow remains ALL-TIME.
         */
        $balance = $this->getBalance(
            worker: $worker,
            currentWorker: $currentWorker,
        );

        return (float) $balance['outstanding'];
    }

    public function hasMissingHourlyRates(
        Worker $worker,
        Worker $currentWorker,
    ): bool {
        /*
         * No date filter here either.
         *
         * Existing payment business logic remains unchanged.
         */
        $balance = $this->getBalance(
            worker: $worker,
            currentWorker: $currentWorker,
        );

        return $balance[
        'has_missing_hourly_rates'
        ];
    }

    private function ensureSameCompany(
        Worker $worker,
        Worker $currentWorker,
    ): void {
        abort_unless(
            $worker->company_id ===
            $currentWorker->company_id,
            404
        );
    }

    public function getAllBalances(
        GetWorkerAttendancesData $data,
        Worker $currentWorker,
    ): array {
        abort_unless(
            $currentWorker->isAdmin(),
            403,
            'Only administrators can view worker salaries.'
        );

        $periodQuery = WorkerAttendance::query()
            ->where(
                'company_id',
                $currentWorker->company_id
            );

        $periodQuery =
            (new WorkerAttendanceFilter($data))
                ->apply($periodQuery);

        $periodAttendances = $periodQuery
            ->with([
                'worker',
                'creator',
                'constructionSite',
                'machineAssignment.machine',
                'machineAssignment.truckLog',
            ])
            ->get();

        $workers = Worker::query()
            ->where('company_id', $currentWorker->company_id)
            ->when($data->workerId, fn ($query, $id) => $query->whereKey($id))
            ->when($data->role, fn ($query, $role) => $query->where('role', $role))
            ->when($data->list->search, fn ($query, $search) => $query->where(fn ($names) => $names
                ->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%")))
            ->where(function ($query) use ($data, $periodAttendances, $currentWorker) {
                $query->whereIn('id', $periodAttendances->pluck('worker_id')->unique());
                if (! $data->constructionSiteId && ! $data->dateCreatedFrom && ! $data->dateCreatedTo) {
                    foreach ([WorkerAdvance::class, WorkerPayment::class, WorkerAttendance::class] as $model) {
                        $query->orWhereIn('id', $model::query()->where('company_id', $currentWorker->company_id)->select('worker_id'));
                    }
                }
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $result = [];

        $periodSummary = [
            'earned' => 0.0,
            'advances' => 0.0,
            'worked_hours' => 0.0,
        ];

        $totalSummary = [
            'earned' => 0.0,
            'advances' => 0.0,
            'payments' => 0.0,
            'outstanding' => 0.0,
            'balance' => 0,
            'current_overpayment_amount' => 0,
        ];

        foreach ($workers as $worker) {
            $workerPeriodAttendances =
                $periodAttendances
                    ->where(
                        'worker_id',
                        $worker->id
                    )
                    ->values();

            $period =
                $this->calculateAttendances(
                    $workerPeriodAttendances
                );

            /*
             * This remains ALL-TIME.
             *
             * getAllBalances already separates:
             * - period
             * - total
             */
            $total = $this->getBalance(
                worker: $worker,
                currentWorker: $currentWorker,
            );

            $day = $data->date?->toDateString();
            $financial = $this->presentWindow($this->financialWindow(
                $worker,
                $data->dateFrom?->toDateString() ?? $day,
                $data->dateTo?->toDateString() ?? $day,
            ));

            $result[] = [
                'financial' => $financial,
                'worker_id' =>
                    $worker->id,

                'first_name' =>
                    $worker->first_name,

                'last_name' =>
                    $worker->last_name,

                'period' => [
                    'earned' =>
                        $period['earned'],

                    'advances' =>
                        $period['advances'],

                    'worked_hours' =>
                        $period['worked_hours'],

                    'has_estimated_hours' =>
                        $period[
                        'has_estimated_hours'
                        ],

                    'estimated_attendances' =>
                        $period[
                        'estimated_attendances'
                        ],

                    'has_missing_hourly_rates' =>
                        $period[
                        'has_missing_hourly_rates'
                        ],

                    'missing_hourly_rate_attendances' =>
                        $period[
                        'missing_hourly_rate_attendances'
                        ],
                ],

                'total' => [
                    'earned' =>
                        $total['earned'],

                    'advances' =>
                        $total['advances'],

                    'payments' =>
                        $total['payments'],

                    'outstanding' =>
                        $total['outstanding'],

                    'has_estimated_hours' =>
                        $total[
                        'has_estimated_hours'
                        ],

                    'estimated_attendances' =>
                        $total[
                        'estimated_attendances'
                        ],

                    'has_missing_hourly_rates' =>
                        $total[
                        'has_missing_hourly_rates'
                        ],

                    'missing_hourly_rate_attendances' =>
                        $total[
                        'missing_hourly_rate_attendances'
                        ],

                    'can_pay' =>
                        $total['can_pay'],
                ],
            ];

            $periodSummary['earned'] +=
                $period['earned'];

            $periodSummary['advances'] +=
                $period['advances'];

            $periodSummary['worked_hours'] +=
                $period['worked_hours'];

            $totalSummary['earned'] +=
                $total['earned'];

            $totalSummary['advances'] +=
                $total['advances'];

            $totalSummary['payments'] +=
                $total['payments'];

            $totalSummary['outstanding'] += WorkerMoney::cents($financial['current_outstanding']);
            $totalSummary['balance'] += WorkerMoney::cents($financial['balance']);
            $totalSummary['current_overpayment_amount'] += WorkerMoney::cents($financial['current_overpayment_amount']);
        }

        return [
            'workers' => $result,

            'summary' => [
                'period' => [
                    'earned' => round(
                        $periodSummary['earned'],
                        2
                    ),

                    'advances' => round(
                        $periodSummary['advances'],
                        2
                    ),

                    'worked_hours' => round(
                        $periodSummary['worked_hours'],
                        2
                    ),
                ],

                'total' => [
                    'earned' => round(
                        $totalSummary['earned'],
                        2
                    ),

                    'advances' => round(
                        $totalSummary['advances'],
                        2
                    ),

                    'payments' => round(
                        $totalSummary['payments'],
                        2
                    ),

                    'outstanding' => $totalSummary['outstanding'] / 100,
                    'balance' => WorkerMoney::decimal($totalSummary['balance']),
                    'current_overpayment_amount' => WorkerMoney::decimal($totalSummary['current_overpayment_amount']),
                ],
            ],
        ];
    }

    public function calculateAttendances(
        iterable $attendances,
    ): array {
        $earned = 0;
        $advances = 0;
        $workedHoursTotal = 0.0;
        $estimatedAttendances = 0;
        $missingHourlyRateAttendances = 0;

        foreach ($attendances as $attendance) {
            $advance =
                WorkerMoney::cents($attendance->advance_payment);

            $advances += $advance;

            $confirmedHours = $this->workHours->confirmedAttendanceHours($attendance);
            $isEstimated = $confirmedHours === null;
            $workedHours = $confirmedHours ?? 0.0;

            if ($isEstimated) {
                $estimatedAttendances++;
            }

            $workedHoursTotal +=
                $workedHours;

            $hasHourlyRate =
                $attendance->hourly_rate !== null;

            if (! $hasHourlyRate) {
                $missingHourlyRateAttendances++;
            }

            $attendanceEarned = null;
            $balanceEffect = null;

            if ($hasHourlyRate) {
                $earnedCents = $this->attendanceEarnings($attendance, $workedHours);
                $attendanceEarned = $earnedCents / 100;
                $balanceEffect = ($earnedCents - $advance) / 100;
                $earned += $earnedCents;
            }

            $attendance->setAttribute(
                'calculated_worked_hours',
                round(
                    $workedHours,
                    2
                )
            );

            $attendance->setAttribute(
                'is_estimated',
                $isEstimated
            );

            $attendance->setAttribute(
                'has_hourly_rate',
                $hasHourlyRate
            );

            $attendance->setAttribute(
                'calculated_earned',
                $attendanceEarned !== null
                    ? round(
                    $attendanceEarned,
                    2
                )
                    : null
            );

            $attendance->setAttribute(
                'calculated_balance_effect',
                $balanceEffect !== null
                    ? round(
                    $balanceEffect,
                    2
                )
                    : null
            );
        }

        return [
            'earned' => $earned / 100,
            'advances' => $advances / 100,

            'worked_hours' => round(
                $workedHoursTotal,
                2
            ),

            'has_estimated_hours' =>
                $estimatedAttendances > 0,

            'estimated_attendances' =>
                $estimatedAttendances,

            'has_missing_hourly_rates' =>
                $missingHourlyRateAttendances > 0,

            'missing_hourly_rate_attendances' =>
                $missingHourlyRateAttendances,
        ];
    }
}
