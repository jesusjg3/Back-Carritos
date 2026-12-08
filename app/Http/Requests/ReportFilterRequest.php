<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer',
        ];
    }

    public function messages(): array
    {
        return [
            'start_date.date' => 'La fecha de inicio no es válida.',
            'end_date.date' => 'La fecha de fin no es válida.',
            'end_date.after_or_equal' => 'La fecha de fin debe ser igual o posterior a la fecha de inicio.',
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'per_page.integer' => 'La cantidad por página debe ser un número entero.',
        ];
    }
}
