<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeoHelper
{
    /**
     * Calcula la distancia en kilómetros entre dos coordenadas geográficas
     * utilizando la fórmula trigonométrica de Haversine.
     * Centralizado aquí para evitar duplicación de lógica matemática en controladores, servicios y requests.
     */
    public static function calculateDistanceKm(
        float $originLatitude,
        float $originLongitude,
        float $destinationLatitude,
        float $destinationLongitude
    ): float {
        $earthRadiusKilometers = 6371.0;

        $deltaLatitude = deg2rad($destinationLatitude - $originLatitude);
        $deltaLongitude = deg2rad($destinationLongitude - $originLongitude);

        $haversineValue = sin($deltaLatitude / 2) ** 2
            + cos(deg2rad($originLatitude)) * cos(deg2rad($destinationLatitude)) * sin($deltaLongitude / 2) ** 2;

        return 2 * $earthRadiusKilometers * asin(min(1.0, sqrt($haversineValue)));
    }

    /**
     * Verifica si el desvío es válido para Carpooling consultando al servicio de enrutamiento OSRM.
     * Un desvío es válido si no incrementa el tiempo y la distancia excesivamente para el conductor.
     * Se aplican umbrales estrictos calibrados para la escala de un campus universitario.
     */
    public static function isDetourValid(
        $driverLatitude,
        $driverLongitude,
        $pickupLatitude,
        $pickupLongitude,
        $destinationLatitude,
        $destinationLongitude
    ): bool {
        try {
            $osrmUrl = config('services.osrm.url', 'http://router.project-osrm.org/route/v1/driving/');

            // 1. Ruta Directa (Conductor -> Destino Final)
            $directUrl = $osrmUrl . "{$driverLongitude},{$driverLatitude};{$destinationLongitude},{$destinationLatitude}?overview=false";
            $directResponse = Http::timeout(3)->get($directUrl);

            // 2. Ruta con Desvío (Conductor -> Pasajero adicional -> Destino Final)
            $detourUrl = $osrmUrl . "{$driverLongitude},{$driverLatitude};{$pickupLongitude},{$pickupLatitude};{$destinationLongitude},{$destinationLatitude}?overview=false";
            $detourResponse = Http::timeout(3)->get($detourUrl);

            if (!$directResponse->successful() || !$detourResponse->successful()) {
                Log::warning('OSRM API Falló o no respondió a tiempo. Rechazando agrupación por precaución.');
                return false;
            }

            $directData = $directResponse->json();
            $detourData = $detourResponse->json();

            if (!isset($directData['routes'][0]) || !isset($detourData['routes'][0])) {
                return false;
            }

            $directRoute = $directData['routes'][0];
            $detourRoute = $detourData['routes'][0];

            $directDistance = $directRoute['distance']; // Metros
            $directDuration = $directRoute['duration']; // Segundos

            $detourDistance = $detourRoute['distance'];
            $detourDuration = $detourRoute['duration'];

            $extraDistance = $detourDistance - $directDistance;
            $extraDuration = $detourDuration - $directDuration;

            // Restricciones específicas de desvío máximo para el campus universitario (600 metros y 4 minutos)
            $maxExtraDistanceMeters = 600;
            $maxExtraDurationSeconds = 240;

            if ($extraDistance > $maxExtraDistanceMeters || $extraDuration > $maxExtraDurationSeconds) {
                Log::info("Carpooling Rechazado por desvío excesivo: {$extraDistance}m, {$extraDuration}s");
                return false;
            }

            return true;

        } catch (Throwable $exceptionInstance) {
            Log::error('Error validando desvío geoespacial con OSRM: ' . $exceptionInstance->getMessage());
            return false;
        }
    }
}
