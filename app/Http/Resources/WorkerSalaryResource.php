<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkerSalaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'opening_balance' => (string) $this->resource['financial']['opening_balance'],
            'earned_in_period' => (string) $this->resource['financial']['earned_in_period'],
            'attendance_advances_in_period' => (string) $this->resource['financial']['attendance_advances_in_period'],
            'admin_advances_in_period' => (string) $this->resource['financial']['admin_advances_in_period'],
            'payments_in_period' => (string) $this->resource['financial']['payments_in_period'],
            'closing_balance' => (string) $this->resource['financial']['closing_balance'],
            'balance' => (string) $this->resource['financial']['balance'],
            'current_balance' => (string) $this->resource['financial']['current_balance'],
            'current_outstanding' => (string) $this->resource['financial']['current_outstanding'],
            'current_overpayment_amount' => (string) $this->resource['financial']['current_overpayment_amount'],
            'historical_payment_overpayment_amount' => (string) $this->resource['financial']['historical_payment_overpayment_amount'],

            'worker_id' => $this->resource['worker_id'],
            'worker' => WorkerResource::make($this->resource['worker']),
            'earned' => number_format($this->resource['earned'], 2, '.', ''),
            'advances' => number_format($this->resource['advances'], 2, '.', ''),
            'payments' => number_format($this->resource['payments'], 2, '.', ''),
            'outstanding' => number_format($this->resource['outstanding'], 2, '.', ''),
            'has_estimated_hours' => $this->resource['has_estimated_hours'],
            'estimated_attendances' => $this->resource['estimated_attendances'],
            'has_missing_hourly_rates' => $this->resource['has_missing_hourly_rates'],
            'missing_hourly_rate_attendances' => $this->resource['missing_hourly_rate_attendances'],
            'attendances' => WorkerAttendanceResource::collection($this->resource['attendances']),
            'can_pay' => $this->resource['can_pay'],
        ];
    }
}
