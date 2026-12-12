<?php

namespace App\Services;

use App\Enums\LogEvent;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use App\Services\Logging\LoggingService;

class AttendanceAdvanceHistory
{
    public function __construct(
        private readonly WorkerSalaryService $salary,
        private readonly LoggingService $logging,
    ) {}

    /** Record only the cash change, after applying any simultaneous change in earnings, under the worker lock. */
    public function record(WorkerAttendance $attendance, Worker $worker, ?Worker $actor, array $oldValues = []): void
    {
        $delta = WorkerMoney::cents($attendance->advance_payment) - WorkerMoney::cents($oldValues['advance_payment'] ?? null);
        if ($delta === 0) {
            return;
        }

        $after = $this->salary->lockedTotals($worker, freshRows: true)['balance'];
        $snapshot = $this->salary->advanceSnapshot($after + $delta, $after);
        $attendance->forceFill($snapshot)->save();
        $this->logging->audit($actor, $attendance, LogEvent::ATTENDANCE_ADVANCE_CHANGED, $oldValues);
    }
}
