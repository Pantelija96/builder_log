<?php

namespace Tests\Feature;

use App\Enums\WorkerRole;
use App\Models\ConstructionSite;
use App\Models\DailyLog;
use App\Models\DeliveryNote;
use App\Models\Notification;
use App\Models\Supplier;
use App\Models\Worker;
use App\Services\WorkerPushNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class DriverDeliveryNotesTest extends TestCase
{
    private const URL = '/api/v1/delivery-notes';

    private Worker $driver;

    private ConstructionSite $site;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires an isolated SQLite in-memory database.');
        }

        $this->artisan('migrate')->assertSuccessful();
        config(['notifications.site_transactions_enabled' => false]);
        Storage::fake(config('filesystems.attachments.disk'));
        $this->mock(WorkerPushNotificationService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('send'));
        $this->travelTo(CarbonImmutable::parse('2026-12-12T00:05:00+01:00'));
        $this->driver = Worker::factory()->create(['role' => WorkerRole::DRIVER]);
        $this->site = ConstructionSite::factory()->for($this->driver->company)->create();
        $this->supplier = Supplier::create(['company_id' => $this->driver->company_id, 'name' => 'Dobavljač']);
    }

    public function test_flag_defaults_off_and_driver_can_create_without_membership_or_assignment(): void
    {
        $this->postJson(self::URL, $this->payload())->assertUnauthorized();
        Sanctum::actingAs($this->driver);
        $this->assertFalse(config('delivery_notes.driver_enabled'));
        $this->postJson(self::URL, $this->payload())->assertForbidden();

        config(['delivery_notes.driver_enabled' => true]);
        $first = $this->postJson(self::URL, $this->payload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', null)
            ->assertJsonPath('data.creator.id', $this->driver->id)
            ->assertJsonPath('data.site_manager_id', null)
            ->assertJsonPath('data.site_manager', null)
            ->assertJsonPath('data.date', '2026-12-12')
            ->assertJsonPath('data.daily_log.is_locked', false);
        $logId = $first->json('data.daily_log_id');
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.daily_log_id', $logId);
        $otherSite = ConstructionSite::factory()->for($this->driver->company)->create();
        $this->postJson(self::URL, $this->payload(['construction_site_id' => $otherSite->id]))->assertOk();
        $this->assertDatabaseCount('daily_logs', 2);
        $this->assertDatabaseCount('delivery_notes', 3);
        $this->assertDatabaseCount('daily_log_site_managers', 0);
        $this->assertDatabaseCount('notifications', 0);

        config(['delivery_notes.driver_enabled' => false]);
        foreach ([$this->manager(), $this->manager()] as $manager) {
            Sanctum::actingAs($manager);
            $select = "/api/v1/construction-sites/{$this->site->id}/select";
            $this->postJson($select)->assertOk()->assertJsonPath('data.id', $logId);
            $this->postJson($select)->assertOk()->assertJsonPath('data.id', $logId);
        }
        $this->assertDatabaseCount('daily_log_site_managers', 2);
        $this->assertDatabaseCount('daily_logs', 2);
        $this->assertNull(DeliveryNote::findOrFail($first->json('data.id'))->site_manager_id);
        $this->postJson("/api/v1/daily-logs/$logId/delivery-notes", $this->payload())
            ->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('delivery_notes', ['site_manager_id' => $manager->id, 'created_by' => $manager->id]);
        $this->getJson(self::URL.'?site_manager_id='.$manager->id)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_role_company_supplier_site_and_date_validation(): void
    {
        config(['delivery_notes.driver_enabled' => true]);
        $foreignSite = ConstructionSite::factory()->create();
        $pausedSite = ConstructionSite::factory()->for($this->driver->company)->paused()->create();
        $foreignSupplier = Supplier::create(['company_id' => $foreignSite->company_id, 'name' => 'Drugi dobavljač']);
        foreach ([$this->manager(), Worker::factory()->create(['role' => WorkerRole::DRIVER, 'is_active' => false])] as $worker) {
            Sanctum::actingAs($worker);
            $this->postJson(self::URL, $this->payload())->assertForbidden();
        }

        Sanctum::actingAs($this->driver);
        $this->postJson(self::URL, $this->payload(['construction_site_id' => $foreignSite->id]))->assertNotFound();
        $this->postJson(self::URL, $this->payload(['construction_site_id' => $pausedSite->id]))->assertForbidden();
        $this->postJson(self::URL, $this->payload(['supplier_id' => $foreignSupplier->id]))->assertNotFound();
        $this->postJson(self::URL, $this->payload(['supplier_id' => 99999]))->assertUnprocessable();
        $this->postJson(self::URL, $this->payload(['date' => '2026-12-13']))->assertUnprocessable();
        $this->postJson(self::URL, $this->payload(['date' => '2026-12-12T00:00:00']))->assertUnprocessable();
        $this->postJson(self::URL, $this->payload(['date' => '2026-12-11']))->assertNotFound();
        $this->assertDatabaseCount('daily_logs', 0);

        $previous = $this->log('2026-12-11');
        $this->postJson(self::URL, $this->payload(['date' => '2026-12-11']))
            ->assertOk()->assertJsonPath('data.daily_log_id', $previous->id);
        $previous->update(['is_locked' => true]);
        $this->postJson(self::URL, $this->payload(['date' => '2026-12-11']))->assertConflict();
        $today = $this->log('2026-12-12');
        $today->update(['is_locked' => true]);
        $this->postJson(self::URL, $this->payload())->assertConflict();
        $today->delete();
        $this->postJson(self::URL, $this->payload())->assertConflict();
        $this->assertDatabaseCount('daily_logs', 2);
        $this->assertDatabaseCount('delivery_notes', 1);
    }

    public function test_ownership_in_lists_updates_and_attachment_downloads_survives_lock_and_disabled_flag(): void
    {
        config(['delivery_notes.driver_enabled' => true]);
        Sanctum::actingAs($this->driver);
        $pdf = UploadedFile::fake()->create('racun.pdf', 10, 'application/pdf');
        $note = $this->post(self::URL, $this->payload(['attachments' => [$pdf]]), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonCount(1, 'data.attachments')->json('data');
        $nested = '/api/v1/daily-logs/'.$note['daily_log_id'].'/delivery-notes';
        $ownUrl = $nested.'/'.$note['id'];
        $attachmentUrl = '/api/v1/attachments/'.$note['attachments'][0]['id'];

        $other = Worker::factory()->for($this->driver->company)->create(['role' => WorkerRole::DRIVER]);
        Sanctum::actingAs($other);
        $otherNote = $this->postJson(self::URL, $this->payload(['name' => 'Tuđa otpremnica']))->assertOk()->json('data.id');
        $this->getJson($attachmentUrl)->assertForbidden();

        $manager = $this->manager();
        DailyLog::findOrFail($note['daily_log_id'])->siteManagers()->attach($manager);
        Sanctum::actingAs($manager);
        $managerNote = $this->postJson($nested, $this->payload())->assertOk()->json('data.id');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(3, 'data');

        $admin = Worker::factory()->for($this->driver->company)->admin()->create();
        Sanctum::actingAs($admin);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(3, 'data');
        $this->patchJson("$nested/$managerNote", $this->payload(['reason' => 'Ispravka']))->assertOk();
        $this->deleteJson("$nested/$managerNote", ['reason' => 'Storno'])->assertOk();

        $foreign = Worker::factory()->create(['role' => WorkerRole::DRIVER]);
        Sanctum::actingAs($foreign);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($nested)->assertNotFound();
        $this->getJson($attachmentUrl)->assertNotFound();
        $this->patchJson($ownUrl, $this->payload(['reason' => 'Ispravka']))->assertNotFound();

        Sanctum::actingAs($this->driver);
        $this->getJson(self::URL.'?search=Tu%C4%91a&limit=20')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::URL.'?offset=1&limit=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($nested)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $note['id']);
        $this->patchJson("$nested/$otherNote", $this->payload(['reason' => 'Ispravka']))->assertForbidden();
        $this->patchJson($ownUrl, $this->payload([
            'name' => 'Ispravljeno', 'reason' => 'Ispravka', 'created_by' => $other->id,
            'site_manager_id' => $manager->id, 'daily_log_id' => 999, 'construction_site_id' => 999,
        ]))->assertOk()->assertJsonPath('data.name', 'Ispravljeno');
        $this->assertDatabaseHas('delivery_notes', [
            'id' => $note['id'], 'created_by' => $this->driver->id, 'site_manager_id' => null,
            'daily_log_id' => $note['daily_log_id'], 'construction_site_id' => $this->site->id,
        ]);

        $this->deleteJson($ownUrl, ['reason' => 'Storno'])->assertForbidden();
        $this->deleteJson("$nested/$otherNote", ['reason' => 'Storno'])->assertForbidden();
        $this->deleteJson($attachmentUrl, ['reason' => 'Storno'])->assertForbidden();
        DailyLog::findOrFail($note['daily_log_id'])->update(['is_locked' => true]);
        $this->patchJson($ownUrl, $this->payload(['reason' => 'Ispravka']))->assertConflict();
        config(['delivery_notes.driver_enabled' => false]);
        $this->patchJson($ownUrl, $this->payload(['reason' => 'Ispravka']))->assertForbidden();
        $this->getJson($attachmentUrl)->assertOk()->assertDownload('racun.pdf');
        $this->getJson($nested)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_notifications_are_sent_once_per_recipient_after_commit_for_create_and_update(): void
    {
        config(['delivery_notes.driver_enabled' => true, 'notifications.site_transactions_enabled' => true]);
        $manager = $this->manager();
        $admin = Worker::factory()->for($this->driver->company)->admin()->create();
        Worker::factory()->admin()->create();
        Worker::factory()->for($this->driver->company)->siteManager()->create();
        $this->mock(WorkerPushNotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('send')->times(4)->andReturnUsing(function () {
                $this->assertSame(0, DB::transactionLevel());
            });
        });

        Sanctum::actingAs($this->driver);
        $note = $this->postJson(self::URL, $this->payload())->assertOk()->json('data');
        $this->assertDatabaseCount('daily_log_site_managers', 0);
        $this->patchJson('/api/v1/daily-logs/'.$note['daily_log_id'].'/delivery-notes/'.$note['id'],
            $this->payload(['reason' => 'Ispravka']))->assertOk();

        $notices = Notification::query()->orderBy('id')->get();
        $this->assertSame(['created', 'created', 'updated', 'updated'], $notices->map(fn (Notification $notice) => $notice->payload['action'])->all());
        foreach ($notices->groupBy('worker_id') as $recipientNotices) {
            $this->assertCount(2, $recipientNotices);
        }
        $this->assertEqualsCanonicalizing([$manager->id, $admin->id], $notices->pluck('worker_id')->unique()->values()->all());
    }

    public function test_failure_after_upload_rolls_back_log_note_notifications_and_file(): void
    {
        config(['delivery_notes.driver_enabled' => true, 'notifications.site_transactions_enabled' => true]);
        Worker::factory()->for($this->driver->company)->admin()->create();
        DailyLog::retrieved(function () {
            // Response relation loading happens after attachment and notification creation.
            if (Notification::query()->exists()) {
                throw new RuntimeException('Simulated failure');
            }
        });
        $this->mock(WorkerPushNotificationService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        Sanctum::actingAs($this->driver);
        $this->post(self::URL, $this->payload([
            'attachments' => [UploadedFile::fake()->create('racun.pdf', 10, 'application/pdf')],
        ]), ['Accept' => 'application/json'])->assertServerError();
        $this->assertDatabaseCount('daily_logs', 0);
        $this->assertDatabaseCount('delivery_notes', 0);
        $this->assertDatabaseCount('attachments', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], Storage::disk(config('filesystems.attachments.disk'))->allFiles());
    }

    public function test_driver_attachment_replacement_keeps_old_file_on_rollback(): void
    {
        config(['delivery_notes.driver_enabled' => true]);
        Sanctum::actingAs($this->driver);
        $note = $this->post(self::URL, $this->payload([
            'attachments' => [UploadedFile::fake()->create('old.pdf', 10, 'application/pdf')],
        ]), ['Accept' => 'application/json'])->assertOk()->json('data');
        $attachmentId = $note['attachments'][0]['id'];
        $disk = Storage::disk(config('filesystems.attachments.disk'));
        $originalFiles = $disk->allFiles();
        $url = '/api/v1/daily-logs/'.$note['daily_log_id'].'/delivery-notes/'.$note['id'];

        config(['notifications.site_transactions_enabled' => true]);
        Worker::factory()->for($this->driver->company)->admin()->create();
        $fail = true;
        DeliveryNote::retrieved(function () use (&$fail) {
            if ($fail && Notification::query()->exists()) {
                throw new RuntimeException('Simulated failure after attachment replacement');
            }
        });
        $replace = fn () => $this->call('PATCH', $url,
            $this->payload(['reason' => 'Ispravka', 'delete_attachments' => [$attachmentId]]),
            [], ['attachments' => [UploadedFile::fake()->create('new.pdf', 10, 'application/pdf')]],
            ['HTTP_ACCEPT' => 'application/json']);

        $replace()->assertServerError();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('attachments', 1);
        $this->assertSame($originalFiles, $disk->allFiles());
        $this->getJson('/api/v1/attachments/'.$attachmentId)->assertOk()->assertDownload('old.pdf');

        $fail = false;
        config(['notifications.site_transactions_enabled' => false]);
        $replace()->assertOk()->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.attachments.0.name', 'new.pdf');
        $disk->assertMissing($originalFiles[0]);
        $this->assertCount(1, $disk->allFiles());
    }

    public function test_migration_preserves_foreign_key_and_rejects_unsafe_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_12_000000_make_delivery_note_site_manager_nullable.php');
        $migration->down();
        $manager = $this->manager();
        $log = $this->log('2026-12-12');
        $log->siteManagers()->attach($manager);

        Sanctum::actingAs($manager);
        $id = $this->postJson("/api/v1/daily-logs/$log->id/delivery-notes", $this->payload())->assertOk()->json('data.id');
        $migration->up();
        $this->assertDatabaseHas('delivery_notes', ['id' => $id, 'site_manager_id' => $manager->id]);
        try {
            DB::table('delivery_notes')->where('id', $id)->update(['site_manager_id' => 999999]);
            $this->fail('The delivery note foreign key accepted a missing worker.');
        } catch (QueryException) {
            $this->assertDatabaseHas('delivery_notes', ['id' => $id, 'site_manager_id' => $manager->id]);
        }

        config(['delivery_notes.driver_enabled' => true]);
        Sanctum::actingAs($this->driver);
        $this->postJson(self::URL, $this->payload())->assertOk();
        $this->expectExceptionMessage('while unattributed delivery notes exist');
        $migration->down();
    }

    private function manager(): Worker
    {
        $manager = Worker::factory()->for($this->driver->company)->siteManager()->create();
        $manager->constructionSites()->attach($this->site);

        return $manager;
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'date' => '2026-12-12',
            'construction_site_id' => $this->site->id,
            'supplier_id' => $this->supplier->id,
            'name' => 'Materijal',
        ], $overrides);
    }

    private function log(string $date): DailyLog
    {
        return DailyLog::create([
            'company_id' => $this->driver->company_id,
            'construction_site_id' => $this->site->id,
            'date' => $date,
        ]);
    }
}
