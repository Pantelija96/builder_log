<?php

namespace Tests\Feature;

use App\Enums\WorkerRole;
use App\Models\CashAdvance;
use App\Models\ConstructionSite;
use App\Models\DailyLog;
use App\Models\Expense;
use App\Models\Worker;
use App\Models\WorkerAttendance;
use App\Models\WorkerPayment;
use App\Services\WorkerPushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FinancialAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const RANGE = '?date_from=2026-12-10&date_to=2026-12-13';

    public function test_all_five_financial_writes_require_an_active_administrator(): void
    {
        $admin = Worker::factory()->admin()->create();
        $manager = Worker::factory()->for($admin->company)->siteManager()->create();
        $recipient = Worker::factory()->for($admin->company)->create();
        $foreign = Worker::factory()->admin()->create();
        $inactive = Worker::factory()->for($admin->company)->admin()->create(['is_active' => false]);
        $cash = $this->fund($admin, $manager);
        $log = DailyLog::factory()->for($admin->company)->withManager($manager)->create(['date' => '2026-12-12']);
        $this->attendance($log, $manager, $recipient);
        $payment = ['worker_id' => $recipient->id, 'amount' => '10.50', 'date' => '2026-12-12'];
        $funding = ['site_manager_id' => $manager->id, 'amount' => '12.50', 'date' => '2026-12-12', 'reason' => 'QA'];
        $writes = [
            ['POST', '/api/v1/worker-payments', $payment],
            ['GET', "/api/v1/worker-payments/$recipient->id/pay-outstanding", []],
            ['POST', '/api/v1/cash-advances', $funding],
            ['PATCH', "/api/v1/cash-advances/$cash->id", $funding],
            ['DELETE', "/api/v1/cash-advances/$cash->id", $funding],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $this->json($method, $url, $body)->assertUnauthorized();
        }
        foreach ([$manager, $recipient, $inactive, ...array_map(
            fn ($role) => Worker::factory()->for($admin->company)->create(['role' => $role]),
            [WorkerRole::DRIVER, WorkerRole::OPERATOR],
        )] as $actor) {
            Sanctum::actingAs($actor);
            foreach ($writes as [$method, $url, $body]) {
                $this->json($method, $url, $body)->assertForbidden();
            }
        }
        Sanctum::actingAs($foreign);
        foreach (array_slice($writes, 2) as [$method, $url, $body]) {
            $this->json($method, $url, $body)->assertNotFound();
        }
        $this->postJson('/api/v1/worker-payments', $payment)->assertServerError();
        $this->getJson("/api/v1/worker-payments/$recipient->id/pay-outstanding")->assertServerError();
        $this->assertDatabaseCount('worker_payments', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseHas('cash_advances', ['id' => $cash->id, 'amount' => 30, 'deleted_at' => null]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/worker-payments', $payment)->assertCreated()->assertJsonPath('data.amount', '10.50');
        $this->getJson("/api/v1/worker-payments/$recipient->id/pay-outstanding")->assertCreated()
            ->assertJsonPath('data.balance_before', '79.50')->assertJsonPath('data.balance_after', '0.00');
        $this->postJson('/api/v1/cash-advances', $funding)->assertOk();
        $this->patchJson("/api/v1/cash-advances/$cash->id", $funding)->assertOk();
        $this->deleteJson("/api/v1/cash-advances/$cash->id", $funding)->assertOk();
    }

    public function test_workers_have_own_only_finance_reads_and_reports_reject_other_roles(): void
    {
        $this->mock(WorkerPushNotificationService::class)->shouldNotReceive('send');
        $admin = Worker::factory()->admin()->create();
        $manager = Worker::factory()->for($admin->company)->siteManager()->create();
        $peer = Worker::factory()->for($admin->company)->create(['hourly_rate' => 100]);
        $foreign = Worker::factory()->create();
        $site = ConstructionSite::factory()->for($admin->company)->create();
        $log = DailyLog::factory()->for($admin->company)->withManager($manager)->create([
            'date' => '2026-12-12', 'construction_site_id' => $site->id,
        ]);
        $this->attendance($log, $manager, $peer);
        $peerPayment = $this->payment($admin, $peer);
        $foreignPayment = $this->payment($foreign, $foreign);
        $payments = '/api/v1/worker-payments';
        $reports = ['/api/v1/cash-advances', '/api/v1/financial-summary', '/api/v1/site-manager-financial-statements',
            '/api/v1/admin/worker-salaries'.self::RANGE, '/api/v1/admin/construction-financial-summary'.self::RANGE,
            "/api/v1/construction-sites/$site->id/financial-summary".self::RANGE, "/api/v1/construction-sites/$site->id/statistics".self::RANGE,
            "/api/v1/site-managers/$manager->id/overall", '/api/v1/expenses', "/api/v1/daily-logs/$log->id/expenses",
            "/api/v1/daily-logs/$log->id/expenses/history"];
        foreach ([$payments, "$payments/$peerPayment->id", "/api/v1/workers/$peer->id/salary", ...$reports] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        foreach ([WorkerRole::WORKER, WorkerRole::DRIVER, WorkerRole::OPERATOR] as $role) {
            $actor = Worker::factory()->for($admin->company)->create(['role' => $role]);
            $own = $this->payment($admin, $actor);
            Sanctum::actingAs($actor);
            $this->getJson($payments.'?limit=1&offset=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
            $this->getJson($payments."?worker_id=$peer->id")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("$payments/$own->id")->assertOk();
            $this->getJson("$payments/$peerPayment->id")->assertNotFound();
            $this->getJson("$payments/$foreignPayment->id")->assertNotFound();
            $this->getJson("/api/v1/workers/$actor->id/salary?worker_id=$peer->id")->assertOk()->assertJsonPath('data.worker_id', $actor->id);
            $this->getJson("/api/v1/workers/$peer->id/salary")->assertForbidden();
            $this->getJson("/api/v1/workers/$peer->id/work-history")->assertForbidden();
            $this->getJson("/api/v1/workers/$foreign->id/salary")->assertNotFound();
            $this->getJson("/api/v1/daily-logs/$log->id/worker-attendances")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("/api/v1/worker-attendances?worker_id=$peer->id")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("/api/v1/workers/$peer->id")->assertOk()->assertJsonPath('data.hourly_rate', null);
            foreach ($reports as $url) {
                $this->getJson($url)->assertForbidden();
            }
        }
        foreach ([$admin, $manager] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson("$payments?worker_id=$peer->id")->assertOk()->assertJsonPath('data.0.id', $peerPayment->id);
            $this->getJson("$payments/$peerPayment->id")->assertOk();
            $this->getJson("/api/v1/workers/$peer->id/salary")->assertOk();
            $this->getJson("$payments/$foreignPayment->id")->assertNotFound();
        }
    }

    public function test_manager_own_funding_and_assigned_site_complete_financial_report(): void
    {
        $admin = Worker::factory()->admin()->create();
        [$manager, $other] = Worker::factory()->for($admin->company)->siteManager()->count(2)->create();
        $ownCash = $this->fund($admin, $manager);
        $this->fund($admin, $other);
        $log = DailyLog::factory()->for($admin->company)->withManager($other)->create(['date' => '2026-12-12']);
        $recipient = Worker::factory()->for($admin->company)->create();
        $this->attendance($log, $other, $recipient);
        $manager->constructionSites()->attach($log->construction_site_id);
        $expense = Expense::create([
            'company_id' => $other->company_id, 'daily_log_id' => $log->id, 'construction_site_id' => $log->construction_site_id,
            'site_manager_id' => $other->id, 'created_by' => $other->id, 'title' => 'Račun', 'amount' => 40, 'date' => '2026-12-12',
        ]);
        $unassigned = ConstructionSite::factory()->for($admin->company)->create();
        $foreign = ConstructionSite::factory()->create();

        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/cash-advances')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ownCash->id);
        $this->getJson("/api/v1/cash-advances?site_manager_id=$other->id")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/financial-summary?site_manager_id='.$other->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_manager.id', $manager->id);
        $this->getJson('/api/v1/site-manager-financial-statements?site_manager_id='.$other->id)->assertForbidden();
        $this->getJson("/api/v1/site-managers/$other->id/overall")->assertForbidden();
        $this->getJson("/api/v1/site-managers/$manager->id/overall")->assertOk();
        $this->getJson('/api/v1/admin/worker-salaries'.self::RANGE)->assertForbidden();
        $this->getJson('/api/v1/admin/construction-financial-summary'.self::RANGE)->assertForbidden();
        $this->getJson("/api/v1/construction-sites/$log->construction_site_id/financial-summary".self::RANGE)
            ->assertOk()->assertJsonPath('data.expenses.0.id', $expense->id)->assertJsonCount(1, 'data.cash_advances');
        $this->getJson("/api/v1/construction-sites/$unassigned->id/financial-summary".self::RANGE)->assertForbidden();
        $this->getJson("/api/v1/construction-sites/$foreign->id/financial-summary".self::RANGE)->assertNotFound();
        $this->mock(WorkerPushNotificationService::class)->shouldNotReceive('send');
        $this->patchJson("/api/v1/daily-logs/$log->id/expenses/$expense->id", ['title' => 'Drugi', 'amount' => 20])->assertForbidden();
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'amount' => 40]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/cash-advances')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/financial-summary')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/construction-financial-summary'.self::RANGE)->assertOk();
        $this->getJson("/api/v1/construction-sites/$unassigned->id/financial-summary".self::RANGE)->assertOk();
    }

    private function fund(Worker $admin, Worker $manager): CashAdvance
    {
        return CashAdvance::create(['company_id' => $admin->company_id, 'site_manager_id' => $manager->id,
            'created_by' => $admin->id, 'amount' => 30, 'date' => '2026-12-12']);
    }

    private function payment(Worker $creator, Worker $worker): WorkerPayment
    {
        return WorkerPayment::create(['company_id' => $worker->company_id, 'worker_id' => $worker->id,
            'created_by' => $creator->id, 'amount' => 20, 'date' => '2026-12-12']);
    }

    private function attendance(DailyLog $log, Worker $manager, Worker $worker): void
    {
        WorkerAttendance::create(['company_id' => $worker->company_id, 'worker_id' => $worker->id,
            'daily_log_id' => $log->id, 'construction_site_id' => $log->construction_site_id,
            'site_manager_id' => $manager->id, 'created_by' => $manager->id, 'date' => '2026-12-12',
            'started_at' => '2026-12-12 08:00', 'finished_at' => '2026-12-12 09:00', 'hourly_rate' => 100, 'advance_payment' => 10]);
    }
}
