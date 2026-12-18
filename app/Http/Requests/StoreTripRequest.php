<?php

namespace App\Http\Requests;

use App\Helpers\GeoHelper;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTripRequest extends FormRequest
{
    private const OUTSIDE_SERVICE_AREA_ORIGIN = 'Estás fuera de la zona de servicio permitida para pedir carritos.';
    private const OUTSIDE_SERVICE_AREA_DESTINATION = 'El destino está fuera de la zona de servicio permitida.';
    private const UNAVAILABLE_DESTINATION = 'Ese destino ya no está disponible, elige otro.';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'origin_lat' => 'required|numeric|between:-90,90',
            'origin_lng' => 'required|numeric|between:-180,180',
            'origin_address' => 'required|string|max:255',
            'destination_lat' => 'required|numeric|between:-90,90',
            'destination_lng' => 'required|numeric|between:-180,180',
            'destination_address' => 'required|string|max:255',
            // Ignored: the server computes it. Kept optional so older app builds that still send it keep working.
            'distance' => 'nullable|numeric|min:0',
            'passengers_count' => 'required|integer|min:1|max:5',
            // Only list destinations send an id; a map double-tap destination is custom and only geofenced.
            'destination_id' => [
                'nullable',
                'integer',
                Rule::exists('destinations', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'origin_lat.required' => 'La latitud de origen es obligatoria.',
            'origin_lat.numeric' => 'La latitud de origen debe ser un número.',
            'origin_lat.between' => 'La latitud de origen debe estar entre -90 y 90.',
            'origin_lng.required' => 'La longitud de origen es obligatoria.',
            'origin_lng.numeric' => 'La longitud de origen debe ser un número.',
            'origin_lng.between' => 'La longitud de origen debe estar entre -180 y 180.',
            'destination_lat.required' => 'La latitud de destino es obligatoria.',
            'destination_lat.numeric' => 'La latitud de destino debe ser un número.',
            'destination_lat.between' => 'La latitud de destino debe estar entre -90 y 90.',
            'destination_lng.required' => 'La longitud de destino es obligatoria.',
            'destination_lng.numeric' => 'La longitud de destino debe ser un número.',
            'destination_lng.between' => 'La longitud de destino debe estar entre -180 y 180.',
            'distance.numeric' => 'La distancia debe ser un número.',
            'distance.min' => 'La distancia debe ser mayor o igual a 0.',
            'passengers_count.required' => 'El número de pasajeros es obligatorio.',
            'passengers_count.integer' => 'El número de pasajeros debe ser un número entero.',
            'passengers_count.min' => 'Debe haber al menos 1 pasajero.',
            'passengers_count.max' => 'El máximo de pasajeros es 5.',
            'destination_id.integer' => self::UNAVAILABLE_DESTINATION,
            'destination_id.exists' => self::UNAVAILABLE_DESTINATION,
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validatorInstance) {
            if (!config('services.campus.geofence_enabled', true)) {
                return;
            }

            if ($this->isOutsideServiceArea('origin_lat', 'origin_lng')) {
                $validatorInstance->errors()->add('origin_lat', self::OUTSIDE_SERVICE_AREA_ORIGIN);
            }

            if ($this->isOutsideServiceArea('destination_lat', 'destination_lng')) {
                $validatorInstance->errors()->add('destination_lat', self::OUTSIDE_SERVICE_AREA_DESTINATION);
            }
        });
    }

    private function isOutsideServiceArea(string $latitudeField, string $longitudeField): bool
    {
        $latitude = $this->input($latitudeField);
        $longitude = $this->input($longitudeField);

        // Malformed coordinates are already reported by the field rules; skip them here.
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return false;
        }

        $distanceFromCenter = GeoHelper::calculateDistanceKm(
            (float) $latitude,
            (float) $longitude,
            (float) config('services.campus.latitude'),
            (float) config('services.campus.longitude')
        );

        return $distanceFromCenter > (float) config('services.campus.radius_km');
    }
}
