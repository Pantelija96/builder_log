<?php

namespace App\Http\Requests\WorkerPayment;

use App\Models\Worker;
use Illuminate\Foundation\Http\FormRequest;

class CreateWorkerAdvanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof Worker && $actor->isAdmin() && $actor->is_active;
    }

    public function rules(): array
    {
        return [
            'worker_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
