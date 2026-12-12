<?php

namespace Tests\Feature;

use App\Enums\LogEvent;
use App\Enums\WorkerRole;
use App\Models\AuditLog;
use App\Models\DailyLog;
use App\Models\Machine;
use App\Models\Worker;
use App\Services\WorkerPushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkerAdvancesTest extends TestCase
{
    use RefreshDatabase;

    private const ADVANCES = '/api/v1/worker-advances';

    private Worker $admin;

    private Worker $worker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-12 18:00', 'Europe/Belgrade'));
        $this->admin = Worker::factory()->admin()->create();
        $this->worker = Worker::factory()->for($this->admin->company)->create(['hourly_rate' => 1000]);
        $this->mock(WorkerPushNotificationService::class)->shouldReceive('send')->zeroOrMoreTimes();
    }

    public function test_advance_has_server_attribution_and_is_visible_only_within_authorized_scope(): void
    {
        $this->postJson(self::ADVANCES, $this->advance(0))->assertUnauthorized();
        Sanctum::actingAs($this->admin);
        $this->worker->update(['hourly_rate' => null]);
        $foreign = Worker::factory()->create();
        $this->postJson(self::ADVANCES, $this->advance(100) + ['note' => 'Akontacija'])
            ->assertCreated()->assertJsonPath('data.balance_before', '0.00')
            ->assertJsonPath('data.balance_after', '-100.00')
            ->assertJsonPath('data.overpayment_amount', '100.00');
        $this->postJson(self::ADVANCES, $this->advance('0.01') + [
            'company_id' => $foreign->company_id, 'created_by' => $foreign->id, 'balance_before' => 99,
        ])->assertCreated()->assertJsonPath('data.balance_before', '-100.00')
            ->assertJsonPath('data.balance_after', '-100.01')->assertJsonPath('data.overpayment_amount', '0.01')
            ->assertJsonPath('data.created_by', $this->admin->id)->assertJsonPath('data.company_id', $this->admin->company_id);
        $this->assertDatabaseCount('worker_attendances', 0);
        $this->assertDatabaseCount('worker_payments', 0);
        $this->assertDatabaseCount('cash_advances', 0);
        $this->assertDatabaseHas('audit_logs', ['event' => LogEvent::WORKER_ADVANCE_CREATED->value, 'auditable_type' => 'worker_advance']);
        $this->assertDatabaseHas('activity_logs', ['event' => LogEvent::WORKER_ADVANCE_CREATED->value, 'subject_type' => 'worker_advance']);
        foreach ([0, -1, '0.001'] as $bad) {
            $this->postJson(self::ADVANCES, $this->advance($bad))->assertUnprocessable();
        }
        $this->postJson(self::ADVANCES, array_replace($this->advance(1), ['date' => 'invalid']))->assertUnprocessable();
        $this->postJson(self::ADVANCES, array_replace($this->advance(1), ['worker_id' => $foreign->id]))->assertNotFound();

        $this->getJson(self::ADVANCES.'?limit=1&offset=1&sort=amount&direction=asc')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', '100.00');
        Sanctum::actingAs($this->worker);
        $this->postJson(self::ADVANCES, $this->advance(1))->assertForbidden();
        $this->getJson(self::ADVANCES)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::ADVANCES.'?worker_id='.$foreign->id)->assertForbidden();
        Sanctum::actingAs($foreign);
        $this->getJson(self::ADVANCES)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs(Worker::factory()->for($this->admin->company)->admin()->create(['is_active' => false]));
        $this->postJson(self::ADVANCES, $this->advance(1))->assertForbidden();
    }

    public function test_negative_balance_carries_forward_and_payments_are_limited_to_current_positive_outstanding(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson(self::ADVANCES, $this->advance(8000, '2026-09-12'))->assertCreated()
            ->assertJsonPath('data.overpayment_amount', '8000.00');
        $this->postJson('/api/v1/worker-payments', $this->advance(1))->assertServerError();
        $this->getJson($this->payoutUrl())->assertServerError();

        $this->attendance('2026-10-12', '14:00', 0);
        $this->attendance('2026-11-12', '15:00', 0);
        Sanctum::actingAs($this->admin);
        $this->getJson($this->salaryUrl().'?date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonPath('data.opening_balance', '-8000.00')->assertJsonPath('data.earned_in_period', '6000.00')
            ->assertJsonPath('data.outstanding', '6000.00')->assertJsonPath('data.closing_balance', '-2000.00')
            ->assertJsonPath('data.balance', '5000.00')->assertJsonPath('data.current_outstanding', '5000.00');
        $this->getJson('/api/v1/admin/worker-salaries?date_from=2026-09-01&date_to=2026-09-30')->assertOk()
            ->assertJsonPath('data.workers.0.worker_id', $this->worker->id)
            ->assertJsonPath('data.workers.0.closing_balance', '-8000.00');
        $this->postJson('/api/v1/worker-payments', $this->advance('5000.01'))->assertServerError();
        $this->postJson('/api/v1/worker-payments', $this->advance('1000.01'))->assertSuccessful();
        $this->getJson($this->payoutUrl())->assertSuccessful()->assertJsonPath('data.amount', '3999.99');
        $this->getJson($this->payoutUrl())->assertServerError();
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '0.00')->assertJsonPath('data.can_pay', false);
        $this->getJson(self::ADVANCES)->assertOk()->assertJsonPath('data.0.overpayment_amount', '8000.00');
        $this->assertDatabaseCount('worker_payments', 2);
    }

    public function test_advance_can_reduce_positive_salary_or_exceed_it_and_missing_rates_still_block_payment(): void
    {
        $this->attendance('2026-12-12', '18:00', 0);
        Sanctum::actingAs($this->admin);
        $this->postJson(self::ADVANCES, $this->advance(5000))->assertCreated()
            ->assertJsonPath('data.balance_before', '10000.00')->assertJsonPath('data.balance_after', '5000.00')
            ->assertJsonPath('data.overpayment_amount', '0.00');
        $this->postJson(self::ADVANCES, $this->advance(10000))->assertCreated()
            ->assertJsonPath('data.balance_before', '5000.00')->assertJsonPath('data.balance_after', '-5000.00')
            ->assertJsonPath('data.overpayment_amount', '5000.00');

        $this->attendance('2026-12-10', '18:00', 0);
        $this->worker->attendances()->whereDate('date', '2026-12-12')->update(['hourly_rate' => null]);
        $this->attendance('2026-12-09', '18:00', 0);
        Sanctum::actingAs($this->admin);
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '5000.00')
            ->assertJsonPath('data.can_pay', false);
        $this->postJson('/api/v1/worker-payments', $this->advance(1))->assertServerError()
            ->assertJsonPath('message', 'Payment cannot be created because one or more worker attendances are missing an hourly rate.');
    }

    public function test_attendance_corrections_snapshot_only_new_cash_after_applying_earnings(): void
    {
        [$log, $id] = $this->attendance('2026-12-12', '12:00', 3000);
        $url = "/api/v1/daily-logs/$log->id/worker-attendances/$id";
        $this->assertDatabaseHas('worker_attendances', ['id' => $id, 'balance_before' => 4000, 'balance_after' => 1000, 'overpayment_amount' => 0]);
        $this->patchJson($url, ['finished_at' => '2026-12-12 10:00', 'advance_payment' => 5000])->assertOk();
        $this->assertDatabaseHas('worker_attendances', ['id' => $id, 'balance_before' => -1000, 'balance_after' => -3000, 'overpayment_amount' => 2000]);
        $this->patchJson($url, ['advance_payment' => 4000])->assertOk();
        $this->patchJson($url, ['advance_payment' => 4000])->assertOk();
        $history = AuditLog::query()->where('event', LogEvent::ATTENDANCE_ADVANCE_CHANGED)->orderBy('id')->get();
        $this->assertCount(3, $history);
        $this->assertEquals(2000, $history[2]->old_values['overpayment_amount']);
        $this->assertEquals(0, $history[2]->new_values['overpayment_amount']);
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '-2000.00');
        $this->deleteJson($url, ['reason' => 'Korekcija'])->assertOk();
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '0.00');
        $this->assertDatabaseCount('audit_logs', 4);
    }

    public static function machineRoles(): array
    {
        return [['truck', WorkerRole::DRIVER], ['excavator', WorkerRole::OPERATOR]];
    }

    #[DataProvider('machineRoles')]
    public function test_machine_advance_is_counted_once_and_noop_sync_keeps_history(string $type, WorkerRole $role): void
    {
        $this->worker->update(['role' => $role]);
        $dailyLog = DailyLog::factory()->for($this->admin->company)->create(['date' => '2026-12-12']);
        $machine = Machine::factory()->for($dailyLog->company)->create(['type' => $type, 'owner_type' => 'company', 'owner_id' => $dailyLog->company_id]);
        Sanctum::actingAs($dailyLog->siteManagers()->sole());
        $url = "/api/v1/{$type}-logs";
        $id = $this->postJson("$url/daily-logs/$dailyLog->id", [
            'machine_id' => $machine->id, 'worker_id' => $this->worker->id,
            'site_manager_started_at' => '2026-12-12 08:00', 'advance_payment' => 30,
        ])->assertOk()->json('data.id');
        $this->patchJson("$url/$id", ['advance_payment' => 30])->assertOk();
        $this->assertSame(1, AuditLog::query()->where('event', LogEvent::ATTENDANCE_ADVANCE_CHANGED)->count());
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '-30.00');
        $this->patchJson("$url/$id", ['site_manager_finished_at' => '2026-12-12 10:00', 'advance_payment' => 2005])->assertOk();
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '-5.00');
        $this->assertDatabaseHas('worker_attendances', ['advance_payment' => 2005, 'overpayment_amount' => 5]);
        $this->deleteJson("$url/$id", ['reason' => 'Korekcija'])->assertOk();
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '0.00');
    }

    public function test_company_reports_separate_worker_obligations_and_do_not_allocate_direct_advances_to_a_site(): void
    {
        [$log] = $this->attendance('2026-12-12', '10:00', 0);
        $other = Worker::factory()->for($this->admin->company)->create();
        Sanctum::actingAs($this->admin);
        $this->postJson(self::ADVANCES, array_replace($this->advance(2500), ['worker_id' => $other->id]))->assertCreated();
        $range = '?date_from=2026-12-11&date_to=2026-12-13';
        $this->getJson('/api/v1/admin/construction-financial-summary'.$range)->assertOk()
            ->assertJsonPath('data.summary.worker_advances.amount', 2500)
            ->assertJsonPath('data.summary.worker_balances.balance', '-500.00')
            ->assertJsonPath('data.summary.worker_balances.outstanding', '2000.00')
            ->assertJsonPath('data.summary.worker_balances.overpayment_amount', '2500.00')
            ->assertJsonPath('data.by_date.0.worker_advances.admin_amount', 2500)
            ->assertJsonPath('data.by_construction_site.0.worker_advances.amount', 0)
            ->assertJsonPath('data.by_site_manager.0.worker_advances.amount', 0);
        $this->getJson("/api/v1/construction-sites/$log->construction_site_id/financial-summary".$range)->assertOk()
            ->assertJsonCount(0, 'data.cash_advances');
        $this->getJson('/api/v1/admin/worker-salaries'.$range)->assertOk()
            ->assertJsonPath('data.summary.total.outstanding', '2000.00')
            ->assertJsonPath('data.summary.total.current_overpayment_amount', '2500.00');
    }

    private function attendance(string $day, ?string $finish, int $advance): array
    {
        $log = DailyLog::factory()->for($this->admin->company)->create(['date' => $day]);
        Sanctum::actingAs($log->siteManagers()->sole());
        $id = $this->postJson("/api/v1/daily-logs/$log->id/worker-attendances", [
            'worker_id' => $this->worker->id, 'started_at' => "$day 08:00",
            'finished_at' => $finish === null ? null : "$day $finish", 'advance_payment' => $advance,
        ])->assertOk()->json('data.id');

        return [$log, $id];
    }

    private function advance(int|string $amount, string $date = '2026-12-12'): array
    {
        return ['worker_id' => $this->worker->id, 'amount' => $amount, 'date' => $date];
    }

    private function salaryUrl(): string
    {
        return "/api/v1/workers/{$this->worker->id}/salary";
    }

    private function payoutUrl(): string
    {
        return "/api/v1/worker-payments/{$this->worker->id}/pay-outstanding";
    }
}
