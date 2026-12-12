<?php

namespace App\Http\Controllers;

use App\DTO\DeliveryNote\CreateDeliveryNoteData;
use App\DTO\DeliveryNote\GetDeliveryNotesData;
use App\DTO\DeliveryNote\UpdateDeliveryNoteData;
use App\Http\Requests\DeliveryNote\CreateDeliveryNoteRequest;
use App\Http\Requests\DeliveryNote\CreateDriverDeliveryNoteRequest;
use App\Http\Requests\DeliveryNote\DeleteDeliveryNoteRequest;
use App\Http\Requests\DeliveryNote\GetDeliveryNotesRequest;
use App\Http\Requests\DeliveryNote\UpdateDeliveryNoteRequest;
use App\Http\Resources\DeliveryNoteAdmin;
use App\Http\Resources\DeliveryNoteResource;
use App\Models\DailyLog;
use App\Models\DeliveryNote;
use App\Models\Worker;
use App\Services\DeliveryNoteService;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

class DeliveryNoteController extends ApiController
{
    public function __construct(
        private readonly DeliveryNoteService $service,
    ) {}

    public function getAll(GetDeliveryNotesRequest $request): JsonResponse
    {
        return $this->success(
            DeliveryNoteAdmin::collection(
                $this->service->getAllAdmin(
                    GetDeliveryNotesData::fromRequest($request),
                    $request->user(),
                )
            )
        );
    }

    /**
     * Create a delivery note as a driver.
     *
     * Requires an active driver, an active site and a supplier in the driver's company.
     * Dates are interpreted in Europe/Belgrade. An open shared daily log is reused, and
     * only today's log can be created automatically. Send JSON without files, or
     * multipart form data with attachments[]. The response has null manager attribution.
     */
    #[Response(status: 403, description: 'Driver writes are disabled, the driver is inactive, the role is not driver, or the construction site is inactive.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'Construction site, company supplier, or earlier daily log was not found.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The shared daily log is locked or deleted.', type: 'array{message: string}')]
    #[Response(status: 422, description: 'Invalid fields or future business date.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function storeForDriver(CreateDriverDeliveryNoteRequest $request): JsonResponse
    {
        /** @var Worker $worker */
        $worker = $request->user();

        return $this->success(new DeliveryNoteAdmin(
            $this->service->createForDriver(
                $worker,
                $request->integer('construction_site_id'),
                CarbonImmutable::parse($request->validated('date'), config('app.timezone')),
                CreateDeliveryNoteData::fromRequest($request),
            )
        ));
    }

    #[Response(status: 403, description: 'The caller is not authorized for this daily log or attachment owner.', type: 'array{message: string}')]
    public function index(DailyLog $dailyLog, GetDeliveryNotesRequest $request): JsonResponse
    {
        $data = GetDeliveryNotesData::fromRequest($request);

        $deliveryNotes = $this->service->getAll(
            $dailyLog,
            $data,
            $request->user(),
        );

        return $this->success(
            DeliveryNoteResource::collection($deliveryNotes)
        );
    }

    #[Response(status: 403, description: 'The caller is not authorized for this daily log or attachment owner.', type: 'array{message: string}')]
    #[Response(status: 422, description: 'Invalid request or no manager attribution available for an administrator.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    #[Response(status: 500, description: 'The daily log is locked.', type: 'array{message: string}')]
    public function store(DailyLog $dailyLog, CreateDeliveryNoteRequest $request): JsonResponse
    {
        /** @var Worker $worker */
        $worker = $request->user();

        $deliveryNote = $this->service->create(
            $dailyLog,
            CreateDeliveryNoteData::fromRequest($request),
            $worker
        );

        return $this->success(
            new DeliveryNoteResource($deliveryNote)
        );
    }

    #[Response(status: 403, description: 'The caller is not authorized for this daily log or attachment owner.', type: 'array{message: string}')]
    #[Response(status: 500, description: 'The daily log is locked.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The daily log is locked for a driver update.', type: 'array{message: string}')]
    public function update(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        UpdateDeliveryNoteRequest $request,
    ): JsonResponse {

        /** @var Worker $worker */
        $worker = auth()->user();

        return $this->success(
            DeliveryNoteResource::make(
                $this->service->update(
                    dailyLog: $dailyLog,
                    deliveryNote: $deliveryNote,
                    data: UpdateDeliveryNoteData::fromRequest($request),
                    worker: $worker,
                    reason: $request->string('reason')->toString(),
                )
            ),
            'Delivery note updated successfully.'
        );
    }

    #[Response(status: 403, description: 'The caller is not authorized for this daily log or attachment owner.', type: 'array{message: string}')]
    #[Response(status: 500, description: 'The daily log is locked.', type: 'array{message: string}')]
    public function destroy(
        DailyLog $dailyLog,
        DeliveryNote $deliveryNote,
        DeleteDeliveryNoteRequest $request,
    ): JsonResponse {

        /** @var Worker $worker */
        $worker = auth()->user();

        $this->service->delete(
            dailyLog: $dailyLog,
            deliveryNote: $deliveryNote,
            worker: $worker,
            reason: $request->string('reason')->toString(),
        );

        return $this->success(
            message: 'Delivery note deleted successfully.'
        );
    }
}
