<?php

namespace App\Services;

use App\Models\ExcavatorLog;
use App\Models\MachineAssignment;
use App\Models\WorkerAttendance;

class WorkHoursCalculationService
{
    public function confirmedAttendanceHours(WorkerAttendance $attendance): ?float
    {
        if ($attendance->started_at === null || $attendance->finished_at === null) {
            return null;
        }

        if ($attendance->machine_assignment_id !== null) {
            $confirmed = $attendance->manager_finish_confirmed;
            if ($confirmed === null) {
                // The legacy scheduler filled excavator times only. Truck attendance ends came from authorized writes.
                $confirmed = $attendance->machineAssignment?->truckLog !== null;
            }

            if (! $confirmed) {
                return null;
            }
        }

        return max(0, $attendance->started_at->diffInMinutes($attendance->finished_at)) / 60;
    }

    public function hasConfirmedExcavatorReadings(ExcavatorLog $log): bool
    {
        return $log->manager_finish_confirmed
            && $log->site_manager_started_at !== null
            && $log->site_manager_finished_at !== null
            && $log->start_work_hours !== null
            && $log->finish_work_hours !== null
            && (float) $log->finish_work_hours >= (float) $log->start_work_hours;
    }

    public function excavatorHours(ExcavatorLog $log): float
    {
        return $this->hasConfirmedExcavatorReadings($log)
            ? round((float) $log->finish_work_hours - (float) $log->start_work_hours, 2)
            : 0.0;
    }

    /** Store a physical counter reading, using the most recent confirmed log for this machine. */
    public function recordExcavatorReading(ExcavatorLog $log, MachineAssignment $assignment): void
    {
        if (! $this->hasConfirmedExcavatorReadings($log)) {
            return;
        }

        $hasNewerReading = ExcavatorLog::query()
            ->whereHas('machineAssignment', fn ($query) => $query
                ->where('company_id', $assignment->company_id)
                ->where('machine_id', $assignment->machine_id))
            ->where('manager_finish_confirmed', true)
            ->whereNotNull('site_manager_started_at')
            ->whereNotNull('start_work_hours')
            ->whereColumn('finish_work_hours', '>=', 'start_work_hours')
            ->where(fn ($query) => $query
                ->where('site_manager_finished_at', '>', $log->site_manager_finished_at)
                ->orWhere(fn ($query) => $query
                    ->where('site_manager_finished_at', $log->site_manager_finished_at)
                    ->where('id', '>', $log->id)))
            ->exists();

        if (! $hasNewerReading) {
            $assignment->machine->excavator?->update(['total_work_hours' => $log->finish_work_hours]);
        }
    }
}
