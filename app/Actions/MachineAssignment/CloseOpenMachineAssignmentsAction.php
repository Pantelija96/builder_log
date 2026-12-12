<?php

namespace App\Actions\MachineAssignment;

use App\Models\Company;
use App\Models\MachineAssignment;
use App\Services\WorkHoursCalculationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class CloseOpenMachineAssignmentsAction
{
    public function __construct(private readonly WorkHoursCalculationService $workHours) {}

    public function execute(CarbonInterface $date): void
    {
        $endOfDay = $date->copy()->endOfDay();

        MachineAssignment::query()
            ->whereDate('date', $date)
            ->whereHas('excavatorLog')
            ->eachById(function (MachineAssignment $assignment) use ($endOfDay) {
                DB::transaction(function () use ($assignment, $endOfDay) {
                    // Use the same lock as the machine write flows before reading current values.
                    Company::query()->lockForUpdate()->findOrFail($assignment->company_id);
                    $assignment = MachineAssignment::query()->with('excavatorLog')->find($assignment->id);
                    $log = $assignment?->excavatorLog;

                    if ($log === null) {
                        return;
                    }

                    // These timestamps close the operational period without confirming the work.
                    $log->site_manager_finished_at ??= $endOfDay;
                    $log->operator_finished_at ??= $endOfDay;
                    $log->work_hours = $this->workHours->excavatorHours($log);
                    $log->save();

                    $this->workHours->recordExcavatorReading($log, $assignment);
                }, attempts: 3);
            });
    }
}
