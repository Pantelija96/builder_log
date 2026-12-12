<?php

namespace App\Http\Resources;

use App\Models\WorkerPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkerPayment
 */
class WorkerPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'company_id' => $this->company_id,
            'worker_id' => $this->worker_id,

            'amount' => $this->amount,
            'balance_before' => $this->balance_before,
            'balance_after' => $this->balance_after,
            'overpayment_amount' => $this->overpayment_amount,

            'date' => $this->date?->toDateString(),

            'note' => $this->note,

            'worker' => WorkerResource::make(
                $this->whenLoaded('worker')
            ),

            'creator' => WorkerResource::make(
                $this->whenLoaded('creator')
            ),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
