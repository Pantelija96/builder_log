<?php

namespace Tests\Feature;

use App\Enums\LogEvent;
use App\Enums\WorkerRole;
use App\Models\AuditLog;
use App\Models\DailyLog;
use App\Models\Machine;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Models\WorkerPayment;
use App\Services\WorkerPushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkerAdvancesTest extends TestCase
{
    use RefreshDatabase;

    private const PAYMENTS = '/api/v1/worker-payments';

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

    public function test_manual_payments_at_zero_and_negative_balances_have_server_snapshots_without_attendance(): void
    {
        $this->postJson(self::PAYMENTS, $this->payment(1))->assertUnauthorized();
        Sanctum::actingAs($this->admin);
        $this->worker->update(['hourly_rate' => null]);
        $foreign = Worker::factory()->create();
        $this->postJson(self::PAYMENTS, $this->payment(5000) + [
            'company_id' => $foreign->company_id, 'created_by' => $foreign->id, 'balance_before' => 99,
        ])->assertCreated()->assertJsonPath('data.balance_before', '0.00')
            ->assertJsonPath('data.balance_after', '-5000.00')->assertJsonPath('data.overpayment_amount', '5000.00')
            ->assertJsonPath('data.creator.id', $this->admin->id)
            ->assertJsonPath('data.company_id', $this->admin->company_id);
        $this->postJson(self::PAYMENTS, $this->payment('3000.01'))->assertCreated()
            ->assertJsonPath('data.balance_before', '-5000.00')->assertJsonPath('data.balance_after', '-8000.01')
            ->assertJsonPath('data.overpayment_amount', '3000.01');
        foreach ([0, -1] as $bad) {
            $this->postJson(self::PAYMENTS, $this->payment($bad))->assertUnprocessable();
        }
        foreach (['0.001', '10000000000.00'] as $bad) {
            $this->postJson(self::PAYMENTS, $this->payment($bad))->assertServerError();
        }
        $this->postJson(self::PAYMENTS, array_replace($this->payment(1), ['date' => 'invalid']))->assertUnprocessable();
        $this->postJson(self::PAYMENTS, array_replace($this->payment(1), ['worker_id' => $foreign->id]))
            ->assertServerError()->assertJsonPath('message', 'Worker not found.');
        $this->getJson('/api/v1/worker-advances')->assertNotFound();
        $this->postJson('/api/v1/worker-advances', $this->payment(1))->assertNotFound();
        $this->assertDatabaseCount('worker_payments', 2);
        $this->assertDatabaseCount('worker_advances', 0);
        $this->assertDatabaseCount('worker_attendances', 0);
    }

    public function test_signed_balance_carries_forward_and_payout_only_settles_positive_claim(): void
    {
        Sanctum::actingAs($this->admin);
        $payment = $this->postJson(self::PAYMENTS, $this->payment(8000, '2026-09-12'))->assertCreated()
            ->assertJsonPath('data.overpayment_amount', '8000.00')->json('data.id');
        $this->getJson($this->payoutUrl())->assertServerError();

        $this->attendance('2026-10-12', '14:00', 0);
        $this->attendance('2026-11-12', '15:00', 0);
        Sanctum::actingAs($this->admin);
        $this->getJson($this->salaryUrl().'?date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonPath('data.opening_balance', '-8000.00')->assertJsonPath('data.earned_in_period', '6000.00')
            ->assertJsonPath('data.outstanding', '6000.00')->assertJsonPath('data.closing_balance', '-2000.00')
            ->assertJsonPath('data.balance', '5000.00')->assertJsonPath('data.current_outstanding', '5000.00')
            ->assertJsonPath('data.current_overpayment_amount', '0.00')
            ->assertJsonPath('data.historical_payment_overpayment_amount', '8000.00');
        $this->getJson('/api/v1/admin/worker-salaries?date_from=2026-09-01&date_to=2026-09-30')->assertOk()
            ->assertJsonPath('data.workers.0.worker_id', $this->worker->id)
            ->assertJsonPath('data.workers.0.closing_balance', '-8000.00');
        $this->getJson($this->payoutUrl())->assertCreated()->assertJsonPath('data.amount', '5000.00')
            ->assertJsonPath('data.balance_before', '5000.00')->assertJsonPath('data.balance_after', '0.00')
            ->assertJsonPath('data.overpayment_amount', '0.00');
        $this->getJson($this->payoutUrl())->assertServerError();
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '0.00')->assertJsonPath('data.can_pay', false);
        $this->getJson(self::PAYMENTS.'/'.$payment)->assertOk()->assertJsonPath('data.overpayment_amount', '8000.00');
        $this->assertDatabaseCount('worker_payments', 2);
    }

    public function test_administrator_may_exceed_claim_and_missing_rate_does_not_expand_other_roles(): void
    {
        [$log] = $this->attendance('2026-12-12', '18:00', 0);
        $manager = $log->siteManagers()->sole();
        $this->postJson(self::PAYMENTS, $this->payment(10001))->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->postJson(self::PAYMENTS, $this->payment(5000))->assertCreated()
            ->assertJsonPath('data.balance_before', '10000.00')->assertJsonPath('data.balance_after', '5000.00')
            ->assertJsonPath('data.overpayment_amount', '0.00');
        $this->postJson(self::PAYMENTS, $this->payment(5000))->assertCreated()->assertJsonPath('data.balance_after', '0.00');

        $this->attendance('2026-12-10', '18:00', 0);
        Sanctum::actingAs($this->admin);
        $this->postJson(self::PAYMENTS, $this->payment(15000))->assertCreated()
            ->assertJsonPath('data.amount', '15000.00')->assertJsonPath('data.balance_before', '10000.00')
            ->assertJsonPath('data.balance_after', '-5000.00')->assertJsonPath('data.overpayment_amount', '5000.00');

        $this->worker->attendances()->whereDate('date', '2026-12-12')->update(['hourly_rate' => null]);
        $this->attendance('2026-12-09', '18:00', 0);
        Sanctum::actingAs($manager);
        $this->postJson(self::PAYMENTS, $this->payment(1))->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->getJson($this->payoutUrl())->assertServerError();
        $this->postJson(self::PAYMENTS, $this->payment(1))->assertCreated()->assertJsonPath('data.balance_after', '-5001.00');
    }

    public function test_legacy_direct_advance_is_preserved_in_balance_with_historical_payment_nulls(): void
    {
        $values = [
            'company_id' => $this->admin->company_id, 'worker_id' => $this->worker->id,
            'date' => '2026-12-12', 'created_by' => $this->admin->id,
        ];
        WorkerAdvance::create($values + ['amount' => 1000, 'balance_before' => 0, 'balance_after' => -1000, 'overpayment_amount' => 1000]);
        $old = WorkerPayment::create($values + ['amount' => 250]);

        Sanctum::actingAs($this->admin);
        $this->getJson(self::PAYMENTS.'/'.$old->id)->assertOk()->assertJsonPath('data.balance_before', null)
            ->assertJsonPath('data.balance_after', null)->assertJsonPath('data.overpayment_amount', null);
        $this->postJson(self::PAYMENTS, $this->payment(500))->assertCreated()
            ->assertJsonPath('data.balance_before', '-1250.00')->assertJsonPath('data.balance_after', '-1750.00');
        $this->getJson($this->salaryUrl())->assertOk()->assertJsonPath('data.balance', '-1750.00')
            ->assertJsonPath('data.admin_advances_in_period', '1000.00')->assertJsonPath('data.payments_in_period', '750.00')
            ->assertJsonPath('data.historical_payment_overpayment_amount', '500.00');
        $this->assertDatabaseCount('worker_advances', 1);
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

    public function test_company_reports_full_payment_and_separates_worker_obligations(): void
    {
        [$log] = $this->attendance('2026-12-12', '10:00', 0);
        $other = Worker::factory()->for($this->admin->company)->create();
        Sanctum::actingAs($this->admin);
        $this->postJson(self::PAYMENTS, array_replace($this->payment(2500), ['worker_id' => $other->id]))->assertCreated();
        $range = '?date_from=2026-12-11&date_to=2026-12-13';
        $this->getJson('/api/v1/admin/construction-financial-summary'.$range)->assertOk()
            ->assertJsonPath('data.summary.worker_advances.amount', 0)
            ->assertJsonPath('data.summary.worker_payments.amount', 2500)
            ->assertJsonPath('data.summary.worker_payments.overpayment_amount', '2500.00')
            ->assertJsonPath('data.summary.worker_balances.balance', '-500.00')
            ->assertJsonPath('data.summary.worker_balances.outstanding', '2000.00')
            ->assertJsonPath('data.summary.worker_balances.overpayment_amount', '2500.00')
            ->assertJsonPath('data.by_date.0.worker_payments.amount', 2500)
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

    private function payment(int|string $amount, string $date = '2026-12-12'): array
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
