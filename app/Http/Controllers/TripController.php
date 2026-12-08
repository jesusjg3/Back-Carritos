<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Http\Requests\StoreTripRequest;
use App\Services\TripService;
use App\Support\PaginationLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TripController extends Controller
{
    private const HISTORY_MAX_PER_PAGE = 50;

    public function __construct(protected TripService $tripService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $trips = $this->tripService->getAllAdminTrips(
            PaginationLimit::fromRequest($request),
            $request->query('search'),
            $request->query('state_name')
        );

        return response()->json($trips);
    }

    public function request(StoreTripRequest $request): JsonResponse
    {
        return response()->json($this->tripService->requestTrip($request->validated(), Auth::user()), 201);
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        // passenger_id is optional: only shared trips accept one passenger at a time.
        return response()->json($this->tripService->acceptTripById($id, Auth::user(), $request->input('passenger_id')));
    }

    public function acceptPassenger(Request $request, int $id): JsonResponse
    {
        $passengerId = $request->input('passenger_id');
        if (!$passengerId) {
            throw new DomainException('Se requiere el ID del pasajero.');
        }

        return response()->json($this->tripService->acceptPassengerInTrip($id, Auth::user(), $passengerId));
    }

    public function start(int $id): JsonResponse
    {
        return response()->json($this->tripService->startTrip($id, Auth::user()));
    }

    public function boardPassenger(int $tripId, int $passengerId): JsonResponse
    {
        return response()->json($this->tripService->boardPassenger($tripId, $passengerId, Auth::user()));
    }

    public function dropOffPassenger(int $tripId, int $passengerId): JsonResponse
    {
        return response()->json($this->tripService->dropOffPassenger($tripId, $passengerId, Auth::user()));
    }

    public function cancelPassenger(int $tripId, int $passengerId): JsonResponse
    {
        return response()->json($this->tripService->cancelPassenger($tripId, $passengerId, Auth::user()));
    }

    public function rejectPassenger(int $tripId, int $passengerId): JsonResponse
    {
        return response()->json($this->tripService->rejectPassenger($tripId, $passengerId, Auth::user()));
    }

    public function finish(int $id): JsonResponse
    {
        return response()->json($this->tripService->finishTrip($id, Auth::user()));
    }

    public function current(): JsonResponse
    {
        return response()->json(['trip' => $this->tripService->getCurrentActiveTrip(Auth::user())]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $reason = $request->validate([
            'reason' => 'nullable|string|max:255',
        ])['reason'] ?? null;

        return response()->json($this->tripService->cancelTrip($id, Auth::user(), $reason));
    }

    public function history(Request $request): JsonResponse
    {
        $perPage = PaginationLimit::fromRequest($request, 15, self::HISTORY_MAX_PER_PAGE);

        return response()->json($this->tripService->getTripHistory(Auth::user(), $perPage));
    }
}
