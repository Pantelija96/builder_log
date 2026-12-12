<?php

namespace App\Http\Requests\DeliveryNote;

use App\Models\Worker;

class CreateDriverDeliveryNoteRequest extends CreateDeliveryNoteRequest
{
    public function authorize(): bool
    {
        $worker = $this->user();

        return config('delivery_notes.driver_enabled')
            && $worker instanceof Worker
            && $worker->isDriver()
            && $worker->is_active;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'construction_site_id' => ['required', 'integer', 'min:1'],
            ...parent::rules(),
        ];
    }
}
