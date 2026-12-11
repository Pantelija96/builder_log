<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\DailyLog;
use App\Models\Expense;
use App\Models\Note;
use App\Models\Notification;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\Worker;
use App\Services\NotificationService;
use App\Services\WorkerPushNotificationService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SiteTransactionNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires an isolated in-memory SQLite database.');
        }

        $this->artisan('migrate')->assertSuccessful();
    }

    public function test_all_mutations_notify_only_eligible_recipients_and_keep_existing_contracts(): void
    {
        config(['notifications.site_transactions_enabled' => true]);
        $this->mock(WorkerPushNotificationService::class, fn (MockInterface $mock) => $mock->shouldReceive('send')->times(14));

        $log = DailyLog::factory()->create();
        $actor = $log->siteManagers()->sole();
        $actor->constructionSites()->attach($log->construction_site_id);
        $manager = Worker::factory()->for($log->company)->siteManager()->create();
        $manager->constructionSites()->attach($log->construction_site_id);
        $admin = Worker::factory()->for($log->company)->admin()->create();
        $admin->constructionSites()->attach($log->construction_site_id);
        $unassigned = Worker::factory()->for($log->company)->siteManager()->create();
        Worker::factory()->admin()->create();
        $foreignManager = Worker::factory()->siteManager()->create();
        $foreignManager->constructionSites()->attach($log->construction_site_id);
        Worker::factory()->for($log->company)->admin()->create(['is_active' => false]);
        $supplier = Supplier::create(['company_id' => $log->company_id, 'name' => 'Dobavljač']);
        $daily = "/api/v1/daily-logs/{$log->id}";

        Sanctum::actingAs($unassigned);
        $this->postJson("$daily/expenses", ['title' => 'Odbijen', 'amount' => 10])->assertForbidden();
        $this->assertDatabaseCount('notifications', 0);

        Sanctum::actingAs($actor);
        $note = $this->postJson("$daily/delivery-notes", ['supplier_id' => $supplier->id, 'name' => 'Materijal'])
            ->assertOk()->assertJsonPath('success', true)->json('data.id');
        $this->patchJson("$daily/delivery-notes/$note", ['supplier_id' => $supplier->id, 'name' => 'Cement', 'reason' => 'Ispravka'])
            ->assertOk()->assertJsonPath('data.name', 'Cement');
        $this->deleteJson("$daily/delivery-notes/$note", ['reason' => 'Storno'])->assertOk()->assertJsonPath('data', null);
        $expense = $this->postJson("$daily/expenses", ['title' => 'Prevoz', 'amount' => 10])
            ->assertOk()->json('data.id');

        Sanctum::actingAs($admin);
        $this->patchJson("$daily/expenses/$expense", ['title' => 'Prevoz', 'amount' => 20])->assertOk();
        $this->assertEquals(20, Expense::findOrFail($expense)->amount);
        $this->assertEquals($actor->id, Expense::findOrFail($expense)->site_manager_id);
        $this->getJson('/api/v1/financial-summary')->assertOk()
            ->assertJsonFragment(['spent' => 20]);
        $this->deleteJson("$daily/expenses/$expense", ['reason' => 'Storno'])->assertOk();
        $adminExpense = $this->postJson('/api/v1/expenses', [
            'title' => 'Direktan trošak', 'amount' => 30, 'date' => $log->date->toDateString(),
            'construction_site_id' => $log->construction_site_id,
        ])->assertOk()->json('data.id');

        $notices = Notification::query()->orderBy('id')->get();
        $this->assertCount(14, $notices);
        $this->assertSame(
            ['created', 'updated', 'deleted', 'created', 'updated', 'deleted', 'created'],
            $notices->chunk(2)->map(fn ($pair) => $pair->first()->payload['action'])->all(),
        );
        foreach ($notices as $notice) {
            $this->assertContains($notice->worker_id, [$actor->id, $manager->id, $admin->id]);
            $this->assertNotSame($notice->worker_id, $notice->payload['actor_id']);
            $this->assertSame($log->construction_site_id, $notice->payload['construction_site_id']);
            $this->assertNotNull($notice->read_at);
        }
        $this->assertCount(7, $notices->where('worker_id', $manager->id));
        $this->assertSame($note, $notices[4]->payload['delivery_note_id']);
        $this->assertStringContainsString('Cement', $notices[4]->message);
        $this->assertSame(NotificationType::DELIVERY_NOTE, $notices[4]->type);
        $this->assertSame(NotificationType::EXPENSE, $notices[6]->type);
        $this->assertSame($adminExpense, $notices->last()->payload['expense_id']);
        $this->assertArrayNotHasKey('daily_log_id', $notices->last()->payload);
        $this->assertNull(Expense::findOrFail($adminExpense)->site_manager_id);
        $this->assertNull(Expense::findOrFail($adminExpense)->daily_log_id);

        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(7, 'data');
        $task = Task::factory()->for($log->company)->create(['created_by' => $admin->id]);
        $notice = app(NotificationService::class)->taskAssigned($manager, $task);
        $this->getJson('/api/v1/notifications?type=task')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 1);
        $this->patchJson("/api/v1/notifications/{$notice->id}/read")->assertOk()->assertJsonPath('data.is_read', true);
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 0);

        $noteRecord = (new Note)->forceFill(['id' => 1, 'daily_log_id' => $log->id, 'construction_site_id' => $log->construction_site_id]);
        $noteNotification = app(NotificationService::class)->noteCreated($manager, $noteRecord, $actor);
        $this->assertSame(NotificationType::NOTE, $noteNotification->type);
        $this->assertNotNull($noteNotification->read_at);
        $this->getJson('/api/v1/notifications?type=expense')->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_disabled_feature_preserves_write_without_notifying(): void
    {
        config(['notifications.site_transactions_enabled' => false]);
        $this->mock(WorkerPushNotificationService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('send'));
        $log = DailyLog::factory()->create();
        Worker::factory()->for($log->company)->admin()->create();
        Sanctum::actingAs($log->siteManagers()->sole());

        $this->postJson("/api/v1/daily-logs/{$log->id}/expenses", ['title' => 'Trošak', 'amount' => 10])->assertOk();
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_outer_rollback_drops_notifications_and_push_failure_does_not_change_success(): void
    {
        config(['notifications.site_transactions_enabled' => true]);
        $log = DailyLog::factory()->create();
        $admin = Worker::factory()->for($log->company)->admin()->create();
        Sanctum::actingAs($log->siteManagers()->sole());

        $calls = [];
        $this->mock(WorkerPushNotificationService::class, function (MockInterface $mock) use (&$calls): void {
            $mock->shouldReceive('send')->once()->andReturnUsing(function (Worker $recipient) use (&$calls): void {
                $calls[] = [$recipient->id, DB::transactionLevel(), Expense::query()->count()];
                throw new RuntimeException('Simulated push failure');
            });
        });
        $url = "/api/v1/daily-logs/{$log->id}/expenses";
        $payload = ['title' => 'Trošak', 'amount' => 10];

        DB::beginTransaction();
        try {
            $this->postJson($url, $payload)->assertOk();
            $this->assertDatabaseCount('notifications', 1);
            $this->assertSame([], $calls);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], $calls);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('success', true);
        $this->assertSame([[$admin->id, 0, 1]], $calls);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('notifications', 1);
    }
}
