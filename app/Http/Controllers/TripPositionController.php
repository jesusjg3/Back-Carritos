<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTripPositionRequest;
use App\Services\TripPositionService;
use Illuminate\Http\JsonResponse;

class TripPositionController extends Controller
{
    public function __construct(protected TripPositionService $positionService)
    {
    }

    public function store(StoreTripPositionRequest $request, int $tripId): JsonResponse
    {
        $position = $this->positionService->storePosition(
            $tripId,
            auth('api')->user(),
            $request->input('lat'),
            $request->input('lng'),
            $request->input('type')
        );

        return response()->json($position, 201);
    }
}
