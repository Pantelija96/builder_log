<?php

namespace App\Http\Requests\WorkerPayment;

use Illuminate\Foundation\Http\FormRequest;

class GetWorkerAdvancesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'worker_id' => ['sometimes', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'sort' => ['sometimes', 'in:date,id,amount,created_at'],
            'direction' => ['sometimes', 'in:asc,desc'],
        ];
    }
}
