<?php

namespace App\Services;

use App\DTO\ConstructionSite\GetConstructionSiteFinancialSummaryData;
use App\Models\ConstructionSite;
use App\Models\Expense;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use Illuminate\Support\Facades\Gate;

class ConstructionSiteFinancialSummaryService
{
    public function get(
        ConstructionSite $constructionSite,
        GetConstructionSiteFinancialSummaryData $data,
        Worker $worker,
    ): array {

        abort_unless($constructionSite->company_id === $worker->company_id, 404);
        Gate::forUser($worker)->authorize('view-site-finances', $constructionSite);

        $expenses = Expense::query()
            ->where('construction_site_id', $constructionSite->id)
            ->where('company_id', $worker->company_id)
            ->whereBetween(
                'date',
                [
                    $data->dateFrom,
                    $data->dateTo,
                ]
            )
            ->with([
                'creator',
                'siteManager',
                'constructionSite',
                'dailyLog.siteManagers',
                'attachments',
            ])
            ->orderBy('date')
            ->get();

        $cashAdvances = WorkerAttendance::query()
            ->where('company_id', $worker->company_id)
            ->where(
                'construction_site_id',
                $constructionSite->id,
            )
            ->whereBetween(
                'date',
                [
                    $data->dateFrom,
                    $data->dateTo,
                ]
            )
            ->where('advance_payment', '>', 0)
            ->with([
                'worker',
            ])
            ->orderBy('date')
            ->get();

        return [
            'expenses' => $expenses,
            'cash_advances' => $cashAdvances,
        ];
    }
}
