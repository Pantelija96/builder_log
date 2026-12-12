<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkerSalaryOverviewResource extends JsonResource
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
            'first_name' => $this->resource['first_name'],
            'last_name' => $this->resource['last_name'],

            'period' => [
                'earned' => number_format(
                    $this->resource['period']['earned'],
                    2,
                    '.',
                    ''
                ),

                'advances' => number_format(
                    $this->resource['period']['advances'],
                    2,
                    '.',
                    ''
                ),

                'worked_hours' => number_format(
                    $this->resource['period']['worked_hours'],
                    2,
                    '.',
                    ''
                ),

                'has_estimated_hours' =>
                    $this->resource['period']['has_estimated_hours'],

                'estimated_attendances' =>
                    $this->resource['period']['estimated_attendances'],

                'has_missing_hourly_rates' =>
                    $this->resource['period']['has_missing_hourly_rates'],

                'missing_hourly_rate_attendances' =>
                    $this->resource['period']['missing_hourly_rate_attendances'],
            ],

            'total' => [
                'earned' => number_format(
                    $this->resource['total']['earned'],
                    2,
                    '.',
                    ''
                ),

                'advances' => number_format(
                    $this->resource['total']['advances'],
                    2,
                    '.',
                    ''
                ),

                'payments' => number_format(
                    $this->resource['total']['payments'],
                    2,
                    '.',
                    ''
                ),

                'outstanding' => number_format(
                    $this->resource['total']['outstanding'],
                    2,
                    '.',
                    ''
                ),

                'has_estimated_hours' =>
                    $this->resource['total']['has_estimated_hours'],

                'estimated_attendances' =>
                    $this->resource['total']['estimated_attendances'],

                'has_missing_hourly_rates' =>
                    $this->resource['total']['has_missing_hourly_rates'],

                'missing_hourly_rate_attendances' =>
                    $this->resource['total']['missing_hourly_rate_attendances'],

                'can_pay' =>
                    $this->resource['total']['can_pay'],
            ],
        ];
    }
}
