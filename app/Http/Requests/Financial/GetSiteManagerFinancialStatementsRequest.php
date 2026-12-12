<?php

namespace App\Http\Requests\Financial;

use App\Models\Worker;
use Illuminate\Foundation\Http\FormRequest;

class GetSiteManagerFinancialStatementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof Worker && ($actor->isAdmin() || $actor->isSiteManager());
    }

    public function rules(): array
    {
        return [
            'site_manager_id' => ['sometimes', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'construction_site_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'in:funding,expense'],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort' => ['sometimes', 'in:date,amount,id'],
            'direction' => ['sometimes', 'in:asc,desc'],
        ];
    }
}
