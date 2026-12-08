<?php

namespace App\Http\Requests;

use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEventRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'sometimes|date',
            'end_date' => ['sometimes', 'date', 'after_or_equal:' . $this->earliestEndDate()],
            'is_active' => 'sometimes|boolean',
            'assignment_ids' => 'nullable|array',
            'assignment_ids.*' => 'exists:assignments,id',
        ];
    }

    /**
     * On a partial update the new end date is compared with the start date already stored,
     * otherwise `after_or_equal:start_date` is skipped when only the end date is sent.
     */
    private function earliestEndDate(): string
    {
        if ($this->has('start_date')) {
            return 'start_date';
        }

        $storedStartDate = Event::whereKey($this->route('event'))->value('start_date');

        return $storedStartDate ? Carbon::parse($storedStartDate)->toDateTimeString() : 'start_date';
    }
}
