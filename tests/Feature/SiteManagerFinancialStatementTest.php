<?php

namespace Tests\Feature;

use App\Enums\WorkerRole;
use App\Models\CashAdvance;
use App\Models\ConstructionSite;
use App\Models\DailyLog;
use App\Models\Expense;
use App\Models\Worker;
use App\Models\WorkerAdvance;
use App\Models\WorkerAttendance;
use App\Services\WorkerPushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteManagerFinancialStatementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/site-manager-financial-statements';

    public function test_global_balances_carry_forward_with_inclusive_business_dates_and_legacy_formula(): void
    {
        $admin = Worker::factory()->admin()->create();
        $manager = Worker::factory()->for($admin->company)->siteManager()->create(['first_name' => 'Ana']);
        $negative = Worker::factory()->for($admin->company)->siteManager()->create(['first_name' => 'Bojan']);
        $zero = Worker::factory()->for($admin->company)->siteManager()->create(['first_name' => 'Ceca']);
        $empty = Worker::factory()->for($admin->company)->siteManager()->create(['first_name' => 'Dejan']);
        $site = ConstructionSite::factory()->for($admin->company)->create();
        $otherSite = ConstructionSite::factory()->for($admin->company)->create();

        $this->fund($manager, $admin, '2026-09-30', '30000.15');
        $this->expense($manager, $site, '2026-09-30', '20000.10');
        $this->fund($manager, $admin, '2026-10-01', '70000.25');
        $this->expense($manager, $site, '2026-10-01', '15000.10');
        $this->expense($manager, $otherSite, '2026-10-31', '30000.15');
        $this->expense($manager, $site, '2026-11-01', '5000.05');
        $this->expense($negative, $site, '2026-10-03', '20000.00');
        $this->fund($zero, $admin, '2026-10-04', '700.00');
        $this->expense($zero, $site, '2026-10-04', '700.00');

        $day = DailyLog::factory()->for($admin->company)->withManager($manager)->create([
            'date' => '2026-10-31', 'construction_site_id' => $site->id,
        ]);
        $worker = Worker::factory()->for($admin->company)->create();
        WorkerAttendance::create([
            'company_id' => $admin->company_id, 'daily_log_id' => $day->id, 'construction_site_id' => $site->id,
            'site_manager_id' => $manager->id, 'worker_id' => $worker->id, 'created_by' => $manager->id,
            'date' => '2026-10-31', 'started_at' => '2026-10-31 08:00:00', 'advance_payment' => '8000.10',
        ]);
        WorkerAdvance::create([
            'company_id' => $admin->company_id, 'worker_id' => $worker->id, 'created_by' => $admin->id,
            'amount' => 1000, 'date' => '2026-10-31', 'balance_before' => 0, 'balance_after' => -1000, 'overpayment_amount' => 1000,
        ]);

        Sanctum::actingAs($admin);
        $october = $this->getJson(self::URL.'?date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonCount(4, 'data.site_managers')
            ->assertJsonPath('data.site_managers.0.opening_balance', '10000.05')
            ->assertJsonPath('data.site_managers.0.funding_in_period', '70000.25')
            ->assertJsonPath('data.site_managers.0.expenses_in_period', '45000.25')
            ->assertJsonPath('data.site_managers.0.closing_balance', '35000.05')
            ->assertJsonPath('data.site_managers.0.current_balance', '30000.00')
            ->assertJsonPath('data.site_managers.0.worker_advances_in_period', '8000.10')
            ->assertJsonPath('data.site_managers.1.current_balance', '-20000.00')
            ->assertJsonPath('data.site_managers.2.current_balance', '0.00')
            ->assertJsonPath('data.site_managers.3.current_balance', '0.00')
            ->assertJsonPath('data.summary.funding_in_period', '70700.25')
            ->assertJsonPath('data.summary.expenses_in_period', '65700.25')
            ->assertJsonPath('data.summary.positive_current_balance', '30000.00')
            ->assertJsonPath('data.summary.current_overspend', '20000.00')
            ->assertJsonPath('data.summary.net_current_balance', '10000.00')
            ->json('data.site_managers');

        $legacy = collect($this->getJson('/api/v1/financial-summary')->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing(
            collect($october)->pluck('current_balance')->map(fn ($amount) => (float) $amount)->all(),
            $legacy->pluck('remaining')->map(fn ($amount) => (float) $amount)->all(),
        );
        $this->getJson(self::URL."?site_manager_id=$manager->id&date_from=2026-11-01&date_to=2026-11-01")
            ->assertOk()->assertJsonPath('data.site_managers.0.opening_balance', '35000.05')
            ->assertJsonPath('data.site_managers.0.closing_balance', '30000.00')
            ->assertJsonPath('data.transactions.total', 1);
        $this->assertDatabaseHas('workers', ['id' => $empty->id]);
    }

    public function test_transactions_are_scoped_sorted_paginated_and_attributed_to_original_manager(): void
    {
        $admin = Worker::factory()->admin()->create();
        $manager = Worker::factory()->for($admin->company)->siteManager()->create();
        $day = DailyLog::factory()->for($admin->company)->withManager($manager)->create(['date' => '2026-10-05']);
        $site = $day->constructionSite;
        $otherSite = ConstructionSite::factory()->for($admin->company)->create();
        $funding = $this->fund($manager, $admin, '2026-10-05', '100.25');
        $expense = $this->expense($manager, $site, '2026-10-05', '10.00', $day);
        $otherExpense = $this->expense($manager, $otherSite, '2026-10-05', '20.00');
        $this->expense($manager, $site, '2026-10-05', '123.00')->delete();
        $this->fund($manager, $admin, '2026-10-05', '200.00')->delete();
        $this->expense($manager, $site, '2026-10-05', '1000.00')->update(['site_manager_id' => null, 'created_by' => $admin->id]);

        config(['notifications.site_transactions_enabled' => false]);
        $this->mock(WorkerPushNotificationService::class)->shouldNotReceive('send');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/daily-logs/$day->id/expenses/$expense->id", [
            'title' => 'Ispravljeno', 'amount' => '30.50', 'reason' => 'Korekcija računa',
        ])->assertOk();

        $url = self::URL."?site_manager_id=$manager->id";
        $this->getJson($url.'&limit=1&sort=amount&direction=asc')->assertOk()
            ->assertJsonPath('data.transactions.total', 3)->assertJsonCount(1, 'data.transactions.items')
            ->assertJsonPath('data.transactions.items.0.key', "expense:$otherExpense->id")
            ->assertJsonPath('data.transactions.funding', '100.25')->assertJsonPath('data.transactions.expenses', '50.50');
        $this->getJson($url.'&limit=1&offset=1&sort=amount&direction=asc')->assertOk()
            ->assertJsonPath('data.transactions.items.0.key', "expense:$expense->id")
            ->assertJsonPath('data.transactions.items.0.creator.id', $manager->id)
            ->assertJsonPath('data.transactions.items.0.site_manager_id', $manager->id)
            ->assertJsonPath('data.transactions.items.0.title', 'Ispravljeno')
            ->assertJsonPath('data.transactions.items.0.construction_site_name', $site->name);
        $this->getJson($url.'&type=funding')->assertOk()
            ->assertJsonPath('data.transactions.total', 1)
            ->assertJsonPath('data.transactions.items.0.key', "funding:$funding->id")
            ->assertJsonPath('data.transactions.items.0.creator.id', $admin->id)
            ->assertJsonPath('data.transactions.items.0.construction_site_id', null);
        $this->getJson($url."&construction_site_id=$site->id")->assertOk()
            ->assertJsonPath('data.site_managers.0.current_balance', '49.75')
            ->assertJsonPath('data.transactions.total', 1)
            ->assertJsonPath('data.transactions.funding', '0.00')->assertJsonPath('data.transactions.expenses', '30.50');
        $this->getJson($url."&construction_site_id=$site->id&type=funding")->assertOk()
            ->assertJsonPath('data.transactions.total', 0);
        $this->getJson($url.'&type=expense')->assertOk()->assertJsonPath('data.transactions.total', 2)
            ->assertJsonPath('data.transactions.items.0.id', $otherExpense->id);
    }

    public function test_role_and_tenant_scopes_cannot_be_bypassed_by_filters(): void
    {
        $admin = Worker::factory()->admin()->create();
        [$own, $peer] = Worker::factory()->for($admin->company)->siteManager()->count(2)->create();
        $foreign = Worker::factory()->siteManager()->create();
        $foreignSite = ConstructionSite::factory()->for($foreign->company)->create();
        $this->fund($peer, $admin, '2026-10-05', '1.00');
        $this->fund($foreign, $foreign, '2026-10-05', '1000.00');
        $this->getJson(self::URL)->assertUnauthorized();

        Sanctum::actingAs($admin);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(2, 'data.site_managers')
            ->assertJsonPath('data.transactions.total', 1);
        $this->getJson(self::URL."?site_manager_id=$foreign->id")->assertNotFound();
        $this->getJson(self::URL."?construction_site_id=$foreignSite->id")->assertNotFound();
        $this->getJson(self::URL."?site_manager_id=$admin->id")->assertNotFound();

        Sanctum::actingAs($own);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data.site_managers')
            ->assertJsonPath('data.site_managers.0.site_manager_id', $own->id)
            ->assertJsonPath('data.transactions.total', 0);
        $this->getJson(self::URL."?site_manager_id=$peer->id")->assertForbidden();
        $this->getJson(self::URL."?site_manager_id=$foreign->id")->assertForbidden();
        $this->getJson(self::URL.'?date_from=2026-10-31&date_to=2026-10-01')->assertUnprocessable();
        $this->getJson(self::URL.'?sort=bogus&limit=101')->assertUnprocessable();

        foreach ([WorkerRole::WORKER, WorkerRole::DRIVER, WorkerRole::OPERATOR] as $role) {
            Sanctum::actingAs(Worker::factory()->for($admin->company)->create(['role' => $role]));
            $this->getJson(self::URL)->assertForbidden();
        }
    }

    private function fund(Worker $manager, Worker $creator, string $date, string $amount): CashAdvance
    {
        return CashAdvance::create([
            'company_id' => $manager->company_id, 'site_manager_id' => $manager->id,
            'created_by' => $creator->id, 'date' => $date, 'amount' => $amount,
        ]);
    }

    private function expense(Worker $manager, ConstructionSite $site, string $date, string $amount, ?DailyLog $log = null): Expense
    {
        return Expense::create([
            'company_id' => $manager->company_id, 'site_manager_id' => $manager->id, 'created_by' => $manager->id,
            'construction_site_id' => $site->id, 'daily_log_id' => $log?->id,
            'date' => $date, 'amount' => $amount, 'title' => 'Račun',
        ]);
    }
}
