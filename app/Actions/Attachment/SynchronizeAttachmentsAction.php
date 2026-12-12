<?php

namespace App\Actions\Attachment;

use App\Contracts\HasAttachments;
use App\Exceptions\BusinessException;
use App\Models\Worker;
use Closure;
use Illuminate\Database\Eloquent\Model;

class SynchronizeAttachmentsAction
{
    public function __construct(
        private readonly UploadAttachmentsAction $uploadAttachmentsAction,
        private readonly DeleteAttachmentAction $deleteAttachmentAction,
    ) {}

    public function execute(
        HasAttachments&Model $attachable,
        array $uploadedFiles,
        array $deleteAttachmentIds,
        Worker $worker,
        ?string $reason = null,
        ?Closure $onStored = null,
        bool $deferFileDeletion = false,
    ): void {

        if (! empty($deleteAttachmentIds)) {

            $attachments = $attachable
                ->attachments()
                ->where('company_id', $attachable->attachmentCompanyId())
                ->where('daily_log_id', $attachable->attachmentDailyLogId())
                ->whereKey($deleteAttachmentIds)
                ->get();

            if ($attachments->count() !== count($deleteAttachmentIds)) {
                throw new BusinessException(
                    __('One or more attachments do not belong to this record.')
                );
            }

            foreach ($attachments as $attachment) {

                $this->deleteAttachmentAction->execute(
                    attachment: $attachment,
                    worker: $worker,
                    reason: $reason ?? __('Updated parent entity'),
                    deferFileDeletion: $deferFileDeletion,
                );

            }
        }

        if (! empty($uploadedFiles)) {

            $this->uploadAttachmentsAction->execute(
                attachable: $attachable,
                files: $uploadedFiles,
                worker: $worker,
                onStored: $onStored,
            );

        }
    }
}
