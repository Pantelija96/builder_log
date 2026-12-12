<?php

namespace App\Services;

use App\DTO\Financial\FinancialSummaryData;
use App\Models\CashAdvance;
use App\Models\ConstructionSite;
use App\Models\Expense;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class FinancialSummaryService
{
    public function summaryForSiteManager(
        Worker $siteManager,
    ): FinancialSummaryData {

        return $this->calculateSummary(
            $siteManager
        );
    }

    public function summariesVisibleTo(Worker $actor): Collection
    {
        Gate::forUser($actor)->authorize('view-management-finances');

        return Worker::query()
            ->where('company_id', $actor->company_id)
            ->siteManagers()
            ->when($actor->isSiteManager(), fn ($query) => $query->whereKey($actor->id))
            ->get()
            ->map(fn (Worker $worker) => $this->calculateSummary(
                $worker
            )

            );
    }

    private function calculateSummary(
        Worker $siteManager,
    ): FinancialSummaryData {

        $advanced = $siteManager
            ->cashAdvances()
            ->where('company_id', $siteManager->company_id)
            ->sum('amount');

        $spent = $siteManager
            ->expenses()
            ->where('company_id', $siteManager->company_id)
            ->sum('amount');

        $remaining = $advanced - $spent;

        $utilization = $advanced == 0
            ? 0
            : round(
                ($spent / $advanced) * 100,
                2,
            );

        return new FinancialSummaryData(
            siteManager: $siteManager,
            advanced: $advanced,
            spent: $spent,
            remaining: $remaining,
            utilization: $utilization,
        );
    }

    public function statements(Worker $actor, array $filters): array
    {
        abort_unless($actor->isAdmin() || $actor->isSiteManager(), 403);
        $managerId = isset($filters['site_manager_id']) ? (int) $filters['site_manager_id'] : null;
        abort_if($actor->isSiteManager() && $managerId !== null && $managerId !== $actor->id, 403);

        $siteId = $filters['construction_site_id'] ?? null;
        $companyId = $actor->company_id;
        if ($siteId !== null) {
            ConstructionSite::withTrashed()->where('company_id', $companyId)->findOrFail($siteId);
        }

        $managers = Worker::query()->siteManagers()->where('company_id', $companyId)
            ->when($actor->isSiteManager(), fn ($query) => $query->whereKey($actor->id))
            ->when($managerId !== null, fn ($query) => $query->whereKey($managerId))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get(['id', 'first_name', 'last_name']);
        abort_if($managerId !== null && $managers->isEmpty(), 404);

        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? null;
        $ids = $managers->modelKeys();
        $funding = CashAdvance::query()->where('company_id', $companyId)->whereIn('site_manager_id', $ids);
        $expenses = Expense::query()->where('company_id', $companyId)->whereIn('site_manager_id', $ids);
        $fundingTotals = $this->statementTotals(clone $funding, $from, $to);
        $expenseTotals = $this->statementTotals(clone $expenses, $from, $to);
        $workerAdvances = $this->businessPeriod(
            WorkerAttendance::query()->where('company_id', $companyId)->whereIn('site_manager_id', $ids),
            $from,
            $to,
        )->selectRaw('site_manager_id, SUM(advance_payment) AS amount')
            ->groupBy('site_manager_id')->pluck('amount', 'site_manager_id');

        $totals = ['funding_in_period' => 0, 'expenses_in_period' => 0, 'positive_current_balance' => 0,
            'current_overspend' => 0, 'net_current_balance' => 0];
        $cards = [];
        foreach ($managers as $manager) {
            $managerFunding = $fundingTotals->get($manager->id);
            $managerExpenses = $expenseTotals->get($manager->id);
            $opening = WorkerMoney::cents($managerFunding?->opening) - WorkerMoney::cents($managerExpenses?->opening);
            $periodFunding = WorkerMoney::cents($managerFunding?->period_amount);
            $periodExpenses = WorkerMoney::cents($managerExpenses?->period_amount);
            $current = WorkerMoney::cents($managerFunding?->current_amount) - WorkerMoney::cents($managerExpenses?->current_amount);
            $cards[] = [
                'site_manager_id' => $manager->id,
                'first_name' => $manager->first_name,
                'last_name' => $manager->last_name,
                'opening_balance' => WorkerMoney::decimal($opening),
                'funding_in_period' => WorkerMoney::decimal($periodFunding),
                'expenses_in_period' => WorkerMoney::decimal($periodExpenses),
                'closing_balance' => WorkerMoney::decimal($opening + $periodFunding - $periodExpenses),
                'current_balance' => WorkerMoney::decimal($current),
                'worker_advances_in_period' => WorkerMoney::decimal(WorkerMoney::cents($workerAdvances->get($manager->id))),
            ];
            $totals['funding_in_period'] += $periodFunding;
            $totals['expenses_in_period'] += $periodExpenses;
            $totals['positive_current_balance'] += max(0, $current);
            $totals['current_overspend'] += max(0, -$current);
            $totals['net_current_balance'] += $current;
        }

        return [
            'site_managers' => $cards,
            'summary' => array_map(WorkerMoney::decimal(...), $totals),
            'transactions' => $this->statementTransactions(
                $this->businessPeriod($funding, $from, $to),
                $this->businessPeriod($expenses, $from, $to),
                $companyId,
                $filters,
            ),
        ];
    }

    private function businessPeriod(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from !== null, fn ($query) => $query->whereDate('date', '>=', $from))
            ->when($to !== null, fn ($query) => $query->whereDate('date', '<=', $to));
    }

    private function statementTotals(Builder $query, ?string $from, ?string $to): Collection
    {
        $period = ['1 = 1'];
        $dates = [];
        if ($from !== null) {
            $period[] = 'DATE(date) >= ?';
            $dates[] = $from;
        }
        if ($to !== null) {
            $period[] = 'DATE(date) <= ?';
            $dates[] = $to;
        }
        $where = implode(' AND ', $period);

        $query->selectRaw('site_manager_id, SUM(amount) AS current_amount')
            ->selectRaw("SUM(CASE WHEN $where THEN amount ELSE 0 END) AS period_amount", $dates);

        if ($from === null) {
            $query->selectRaw('0 AS opening');
        } else {
            $query->selectRaw('SUM(CASE WHEN DATE(date) < ? THEN amount ELSE 0 END) AS opening', [$from]);
        }

        return $query->groupBy('site_manager_id')->get()->keyBy('site_manager_id');
    }

    private function statementTransactions(Builder $funding, Builder $expenses, int $companyId, array $filters): array
    {
        $siteId = $filters['construction_site_id'] ?? null;
        $type = $filters['type'] ?? null;
        if ($siteId !== null || $type === 'expense') {
            $funding->whereRaw('1 = 0');
        }
        if ($type === 'funding') {
            $expenses->whereRaw('1 = 0');
        }
        $expenses->when($siteId !== null, fn ($query) => $query->where('construction_site_id', $siteId));

        $fundingRows = $funding->selectRaw("id, 'funding' AS type, site_manager_id, DATE(date) AS date, amount,
            NULL AS construction_site_id, NULL AS title, NULL AS description, created_by")->toBase();
        $expenseRows = $expenses->selectRaw("id, 'expense' AS type, site_manager_id, DATE(date) AS date, amount,
            construction_site_id, title, description, created_by")->toBase();

        $query = DB::query()->fromSub($fundingRows->unionAll($expenseRows), 'entries');
        $totals = (clone $query)->selectRaw("COUNT(*) AS total,
            SUM(CASE WHEN type = 'funding' THEN amount ELSE 0 END) AS funding,
            SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) AS expenses")->first();
        $offset = (int) ($filters['offset'] ?? 0);
        $limit = (int) ($filters['limit'] ?? 50);

        $items = $query
            ->leftJoin('construction_sites AS sites', fn ($join) => $join
                ->on('sites.id', '=', 'entries.construction_site_id')->where('sites.company_id', $companyId))
            ->leftJoin('workers AS authors', fn ($join) => $join
                ->on('authors.id', '=', 'entries.created_by')->where('authors.company_id', $companyId))
            ->select('entries.*', 'sites.id AS visible_site_id', 'sites.name AS site_name',
                'authors.id AS author_id', 'authors.first_name AS author_first_name', 'authors.last_name AS author_last_name')
            ->orderBy('entries.'.($filters['sort'] ?? 'date'), $filters['direction'] ?? 'desc')
            ->orderBy('entries.type')
            ->orderByDesc('entries.id')
            ->offset($offset)->limit($limit)->get()
            ->map(fn ($row) => [
                'key' => $row->type.':'.$row->id,
                'id' => (int) $row->id,
                'type' => $row->type,
                'site_manager_id' => (int) $row->site_manager_id,
                'date' => $row->date,
                'amount' => WorkerMoney::decimal(WorkerMoney::cents($row->amount)),
                'construction_site_id' => $row->visible_site_id === null ? null : (int) $row->visible_site_id,
                'construction_site_name' => $row->site_name,
                'title' => $row->title,
                'description' => $row->description,
                'creator' => $row->author_id === null ? null : [
                    'id' => (int) $row->author_id,
                    'first_name' => $row->author_first_name,
                    'last_name' => $row->author_last_name,
                ],
            ])->all();

        return [
            'items' => $items,
            'total' => (int) $totals->total,
            'offset' => $offset,
            'limit' => $limit,
            'funding' => WorkerMoney::decimal(WorkerMoney::cents($totals->funding)),
            'expenses' => WorkerMoney::decimal(WorkerMoney::cents($totals->expenses)),
        ];
    }

    public function cashAdvancesForSiteManager(
        Worker $siteManager,
    ): Collection {
        return $siteManager
            ->cashAdvances()
            ->where('company_id', $siteManager->company_id)
            ->with('creator')
            ->latest('date')
            ->get();
    }
}
