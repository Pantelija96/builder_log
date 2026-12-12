<?php

namespace App\Models;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Model;

/** Historical BL-04 advances retained for accounting and audit references. */
class WorkerAdvance extends Model
{
    use Loggable;

    protected $fillable = [
        'company_id', 'worker_id', 'created_by', 'amount', 'date', 'note',
        'balance_before', 'balance_after', 'overpayment_amount',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'balance_before' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'overpayment_amount' => 'decimal:2',
        ];
    }
}
