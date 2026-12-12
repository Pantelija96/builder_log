<?php

namespace App\Http\Controllers;

use App\Http\Requests\Financial\GetSiteManagerFinancialStatementsRequest;
use App\Services\FinancialSummaryService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class SiteManagerFinancialStatementController extends ApiController
{
    /**
     * List site manager financial statements and transactions.
     *
     * Administrators see their company; site managers see their own statement.
     * Date bounds are inclusive. Site, type and pagination affect transactions only.
     */
    #[Response(
        status: 200,
        description: 'Statements, administrator totals, and paginated source transactions.',
        type: 'array{success: bool, message: null, data: array{
            site_managers: list<array{site_manager_id: int, first_name: string, last_name: string,
                opening_balance: string, funding_in_period: string, expenses_in_period: string,
                closing_balance: string, current_balance: string, worker_advances_in_period: string}>,
            summary: array{funding_in_period: string, expenses_in_period: string, positive_current_balance: string,
                current_overspend: string, net_current_balance: string},
            transactions: array{total: int, offset: int, limit: int, funding: string, expenses: string,
                items: list<array{key: string, id: int, type: "funding"|"expense", site_manager_id: int, date: string,
                    amount: string, construction_site_id: int|null, construction_site_name: string|null,
                    title: string|null, description: string|null, creator: array{id: int, first_name: string, last_name: string}|null}>}
        }}',
    )]
    #[Response(status: 403, description: 'Role is not permitted or a manager requested another manager.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'Manager or construction site was not found in the company.', type: 'array{message: string}')]
    public function index(GetSiteManagerFinancialStatementsRequest $request, FinancialSummaryService $service): JsonResponse
    {
        return $this->success(DB::transaction(fn () => $service->statements($request->user(), $request->validated())));
    }
}
