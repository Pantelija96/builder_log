<?php

namespace Tests\Feature;

use App\Enums\WorkerRole;
use App\Http\Resources\ExcavatorLogResource;
use App\Models\DailyLog;
use App\Models\ExcavatorLog;
use App\Models\Machine;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use App\Services\WorkerPushNotificationService;
use App\Services\WorkHoursCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkHoursCalculationTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-24';

    public function test_exact_durations_include_fractional_minutes_and_cross_midnight(): void
    {
        $hours = app(WorkHoursCalculationService::class);
        $attendance = new WorkerAttendance([
            'started_at' => self::DAY.' 22:00:00',
            'finished_at' => '2026-11-25 06:00:00',
        ]);
        $this->assertSame(8.0, $hours->confirmedAttendanceHours($attendance));
        $attendance->finished_at = self::DAY.' 22:30:30';
        $this->assertEqualsWithDelta(30.5 / 60, $hours->confirmedAttendanceHours($attendance), 0.000001);

        $attendance->machine_assignment_id = 1;
        $attendance->manager_finish_confirmed = false;
        $this->assertNull($hours->confirmedAttendanceHours($attendance));
        $attendance->manager_finish_confirmed = true;
        $this->assertEqualsWithDelta(30.5 / 60, $hours->confirmedAttendanceHours($attendance), 0.000001);
        $attendance->finished_at = null;
        $this->assertNull($hours->confirmedAttendanceHours($attendance));
    }

    public function test_excavator_confirmation_controls_hours_and_preserves_physical_readings(): void
    {
        [$log, $machine, $operator] = $this->fixture('excavator', WorkerRole::OPERATOR);
        $machine->excavator()->create(['initial_work_hours' => 1250, 'total_work_hours' => 1250]);
        Sanctum::actingAs($operator);
        $id = $this->postJson('/api/v1/excavator-logs/operator', [
            'machine_id' => $machine->id,
            'construction_site_id' => $log->construction_site_id,
            'operator_started_at' => self::DAY.' 08:00:00',
        ])->assertOk()->assertJsonPath('data.work_hours', '0.00')->json('data.id');

        $url = "/api/v1/excavator-logs/$id";
        $readings = ['start_work_hours' => 1250, 'finish_work_hours' => 1257];
        $this->patchJson($url, $readings + [
            'operator_started_at' => self::DAY.' 08:00:00',
            'operator_finished_at' => self::DAY.' 15:00:00',
            'work_hours' => 7,
            'manager_finish_confirmed' => true,
        ])->assertOk()->assertJsonPath('data.work_hours', '0.00')->assertJsonMissingPath('data.manager_finish_confirmed');
        $this->assertDatabaseCount('worker_attendances', 0);
        $this->assertDatabaseHas('excavator_logs', $readings + ['id' => $id, 'manager_finish_confirmed' => false]);
        $this->assertEquals(1250, $machine->excavator()->value('total_work_hours'));

        Sanctum::actingAs($log->siteManagers()->sole());
        $this->postJson("/api/v1/excavator-logs/daily-logs/{$log->id}", [
            'machine_id' => $machine->id, 'worker_id' => $operator->id,
            'site_manager_started_at' => self::DAY.' 08:00:00', 'advance_payment' => 15,
        ])->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.work_hours', '0.00');
        $this->assertSalary($operator, '0.00', '15.00');
        $this->assertStatistics($log, 0, 0);

        $this->patchJson($url, ['site_manager_finished_at' => self::DAY.' 12:30:00'])
            ->assertOk()->assertJsonPath('data.work_hours', '7.00');
        $this->assertSalary($operator, '112.50', '15.00');
        $this->assertStatistics($log, 4.5, 7);
        $this->assertReports($log, $operator, 4.5);
        $this->assertEquals(1257, $machine->excavator()->value('total_work_hours'));

        $correction = ['start_work_hours' => 1250, 'finish_work_hours' => 1256];
        for ($i = 0; $i < 2; $i++) {
            $this->patchJson($url, $correction)->assertOk()->assertJsonPath('data.work_hours', '6.00');
        }
        $this->assertDatabaseCount('worker_attendances', 1);
        $this->assertEquals(1256, $machine->excavator()->value('total_work_hours'));
        $this->assertStatistics($log, 4.5, 6);

        $this->patchJson($url, ['site_manager_finished_at' => null])->assertOk()->assertJsonPath('data.work_hours', '0.00');
        $this->assertSalary($operator, '0.00', '15.00');
        $this->assertDatabaseHas('excavator_logs', $correction + ['id' => $id, 'manager_finish_confirmed' => false]);
    }

    public function test_scheduler_closes_operational_periods_without_confirming_work_and_keeps_confirmed_totals(): void
    {
        [$log, $machine, $operator] = $this->fixture('excavator', WorkerRole::OPERATOR);
        $machine->excavator()->create(['initial_work_hours' => 1250, 'total_work_hours' => 1250]);
        Sanctum::actingAs($log->siteManagers()->sole());
        $base = '/api/v1/excavator-logs';
        $create = fn ($start, $end, $worker) => $this->postJson("$base/daily-logs/{$log->id}", [
            'machine_id' => $machine->id, 'worker_id' => $worker->id,
            'site_manager_started_at' => self::DAY." $start", 'site_manager_finished_at' => $end ? self::DAY." $end" : null,
        ])->assertOk()->json('data.id');
        $confirmed = $create('08:00', '10:00', $operator);
        $this->patchJson("$base/$confirmed", ['start_work_hours' => 1250, 'finish_work_hours' => 1252])->assertOk();
        $open = $create('10:00', null, $operator);
        $this->patchJson("$base/$open", ['start_work_hours' => 1252, 'finish_work_hours' => 1259])->assertOk();

        $this->travelTo(Carbon::parse('2026-11-25 00:01', 'Europe/Belgrade'));
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('daily:close-previous-day')->assertSuccessful();
        }
        $this->assertTrue($log->fresh()->isLocked());
        $closed = ExcavatorLog::findOrFail($open);
        $this->assertSame(self::DAY.' 23:59:59', $closed->site_manager_finished_at->toDateTimeString());
        $this->assertSame(self::DAY.' 23:59:59', $closed->operator_finished_at->toDateTimeString());
        $this->assertFalse($closed->manager_finish_confirmed);
        $this->assertSame('0.00', $closed->work_hours);
        $this->assertEquals(1259, $closed->finish_work_hours);
        $this->assertSame('2.00', ExcavatorLog::findOrFail($confirmed)->work_hours);
        $this->assertEquals(1252, $machine->excavator()->value('total_work_hours'));
        $this->assertSalary($operator, '50.00', '0.00');
        $this->assertStatistics($log, 2, 2);
        $this->getJson("$base/occupied")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_driver_self_reported_finish_is_unpaid_until_authorized_finish_and_mileage_is_preserved(): void
    {
        [$log, $machine, $driver] = $this->fixture('truck', WorkerRole::DRIVER);
        Sanctum::actingAs($driver);
        $id = $this->postJson('/api/v1/truck-logs/driver', [
            'machine_id' => $machine->id, 'construction_site_id' => $log->construction_site_id,
            'operator_started_at' => self::DAY.' 08:00',
        ])->assertOk()->json('data.id');
        $url = "/api/v1/truck-logs/$id";
        $this->patchJson($url, [
            'operator_started_at' => self::DAY.' 08:00', 'operator_finished_at' => self::DAY.' 15:00',
            'start_mileage' => 1000, 'end_mileage' => 1070,
        ])->assertOk();
        $this->assertDatabaseCount('worker_attendances', 0);

        Sanctum::actingAs($log->siteManagers()->sole());
        $this->postJson("/api/v1/truck-logs/daily-logs/{$log->id}", [
            'machine_id' => $machine->id, 'worker_id' => $driver->id, 'site_manager_started_at' => self::DAY.' 08:00',
            'advance_payment' => 12,
        ])->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSalary($driver, '0.00', '12.00');
        $this->patchJson($url, ['site_manager_finished_at' => self::DAY.' 16:00'])->assertOk();
        $this->assertSalary($driver, '200.00', '12.00');
        // Legacy truck finishes came from an authorized attendance write; the scheduler never filled them.
        WorkerAttendance::query()->sole()->update(['manager_finish_confirmed' => null]);
        $this->assertSalary($driver, '200.00', '12.00');
        $this->assertStatistics($log, 8, 0);
        $this->assertDatabaseHas('truck_logs', ['id' => $id, 'start_mileage' => 1000, 'end_mileage' => 1070]);
        $this->assertDatabaseCount('worker_attendances', 1);
    }

    public function test_legacy_excavator_finish_and_stored_fallback_do_not_prove_confirmation(): void
    {
        [$log, $machine, $operator] = $this->fixture('excavator', WorkerRole::OPERATOR);
        Sanctum::actingAs($log->siteManagers()->sole());
        $id = $this->postJson("/api/v1/excavator-logs/daily-logs/{$log->id}", [
            'machine_id' => $machine->id, 'worker_id' => $operator->id,
            'site_manager_started_at' => self::DAY.' 08:00', 'site_manager_finished_at' => self::DAY.' 12:00',
        ])->assertOk()->json('data.id');
        $legacy = ExcavatorLog::findOrFail($id);
        $legacy->update(['manager_finish_confirmed' => false, 'work_hours' => 9]);
        WorkerAttendance::query()->sole()->update(['manager_finish_confirmed' => null]);

        $this->assertSalary($operator, '0.00', '0.00');
        $this->assertStatistics($log, 0, 0);
        $this->assertSame('0.00', (new ExcavatorLogResource($legacy))->toArray(request())['work_hours']);
        $this->assertSame('9.00', $legacy->fresh()->work_hours);
        $this->assertSame(self::DAY.' 12:00:00', $legacy->fresh()->site_manager_finished_at->toDateTimeString());
    }

    private function fixture(string $type, WorkerRole $role): array
    {
        $this->travelTo(Carbon::parse(self::DAY.' 15:00', 'Europe/Belgrade'));
        $this->mock(WorkerPushNotificationService::class)->shouldReceive('send')->zeroOrMoreTimes();
        $log = DailyLog::factory()->create(['date' => self::DAY]);
        $log->siteManagers()->sole()->constructionSites()->attach($log->construction_site_id);
        $machine = Machine::factory()->for($log->company)->create([
            'type' => $type, 'owner_type' => 'company', 'owner_id' => $log->company_id,
        ]);
        $worker = Worker::factory()->for($log->company)->create(['role' => $role, 'hourly_rate' => 25]);

        return [$log, $machine, $worker];
    }

    private function assertSalary(Worker $worker, string $earned, string $advances): void
    {
        $this->getJson("/api/v1/workers/{$worker->id}/salary")->assertOk()
            ->assertJsonPath('data.earned', $earned)->assertJsonPath('data.advances', $advances);
    }

    private function assertStatistics(DailyLog $log, float $workerHours, float $machineHours): void
    {
        $this->getJson("/api/v1/construction-sites/{$log->construction_site_id}/statistics?date_from=".self::DAY.'&date_to='.self::DAY)
            ->assertOk()->assertJsonPath('data.total_worker_hours', fn ($hours) => (float) $hours === $workerHours)
            ->assertJsonPath('data.total_machine_hours', fn ($hours) => (float) $hours === $machineHours);
    }

    private function assertReports(DailyLog $log, Worker $worker, float $hours): void
    {
        $range = '?date_from=2026-11-23&date_to=2026-11-25';
        $this->getJson("/api/v1/construction-sites/{$log->construction_site_id}/financial-summary".$range)
            ->assertOk()->assertJsonCount(1, 'data.cash_advances')
            ->assertJsonPath('data.cash_advances.0.worker.id', $worker->id);

        Sanctum::actingAs(Worker::factory()->for($log->company)->admin()->create());
        $this->getJson('/api/v1/admin/construction-financial-summary'.$range)
            ->assertOk()->assertJsonPath('data.summary.worker_salaries.worked_hours', $hours);
        $this->getJson('/api/v1/admin/worker-salaries'.$range)
            ->assertOk()->assertJsonPath('data.summary.period.worked_hours', number_format($hours, 2, '.', ''));
        Sanctum::actingAs($log->siteManagers()->sole());
    }
}
