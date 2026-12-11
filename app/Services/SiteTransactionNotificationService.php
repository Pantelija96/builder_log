<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\WorkerRole;
use App\Models\DeliveryNote;
use App\Models\Expense;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SiteTransactionNotificationService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly WorkerPushNotificationService $push,
    ) {}

    public function record(DeliveryNote|Expense $record, Worker $actor, string $action): void
    {
        if (! config('notifications.site_transactions_enabled')) {
            return;
        }

        $site = $record->constructionSite;
        if ($site === null || $site->company_id !== $record->company_id || $site->company_id !== $actor->company_id) {
            return;
        }

        $deliveryNote = $record instanceof DeliveryNote;
        $type = $deliveryNote ? NotificationType::DELIVERY_NOTE : NotificationType::EXPENSE;
        $title = match ([$type, $action]) {
            [NotificationType::DELIVERY_NOTE, 'created'] => 'Nova otpremnica',
            [NotificationType::DELIVERY_NOTE, 'updated'] => 'Izmenjena otpremnica',
            [NotificationType::DELIVERY_NOTE, 'deleted'] => 'Obrisana otpremnica',
            [NotificationType::EXPENSE, 'created'] => 'Novi trošak',
            [NotificationType::EXPENSE, 'updated'] => 'Izmenjen trošak',
            [NotificationType::EXPENSE, 'deleted'] => 'Obrisan trošak',
        };
        $name = $deliveryNote ? $record->name : $record->title;
        $message = sprintf('%s: %s — %s (%s).', $title, $name, $site->name, $actor->full_name);
        $payload = [
            'action' => $action,
            ($deliveryNote ? 'delivery_note_id' : 'expense_id') => $record->id,
            'construction_site_id' => $site->id,
            'actor_id' => $actor->id,
        ];
        if ($record->daily_log_id !== null) {
            $payload['daily_log_id'] = $record->daily_log_id;
        }

        $recipients = Worker::query()
            ->where('workers.company_id', $site->company_id)
            ->where('workers.is_active', true)
            ->whereKeyNot($actor->id)
            ->where(fn (Builder $workers) => $workers->where('workers.role', WorkerRole::ADMIN)
                ->orWhere(fn (Builder $managers) => $managers->where('workers.role', WorkerRole::SITE_MANAGER)
                    ->whereHas('constructionSites', fn (Builder $sites) => $sites->whereKey($site->id))))
            ->get();

        foreach ($recipients as $recipient) {
            $notification = $this->notifications->create($recipient, $type, $title, $message, $payload);
            $data = $payload + ['type' => $type->value, 'notification_id' => $notification->id];

            DB::afterCommit(function () use ($recipient, $title, $message, $data): void {
                try {
                    $this->push->send($recipient, $title, $message, $data);
                } catch (Throwable $exception) {
                    Log::error('Site transaction notification push failed.', [
                        'notification_id' => $data['notification_id'],
                        'worker_id' => $recipient->id,
                        'exception_type' => $exception::class,
                    ]);
                }
            });
        }
    }
}
