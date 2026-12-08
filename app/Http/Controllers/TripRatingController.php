<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTripRatingRequest;
use App\Services\TripRatingService;
use App\Support\PaginationLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TripRatingController extends Controller
{
    private const RATINGS_MAX_PER_PAGE = 30;

    public function __construct(protected TripRatingService $ratingService)
    {
    }

    public function store(StoreTripRatingRequest $request, int $tripId): JsonResponse
    {
        $rating = $this->ratingService->rate(
            $tripId,
            Auth::user(),
            $request->input('score'),
            $request->input('comment'),
            $request->input('receiver_id')
        );

        return response()->json($rating, 201);
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = PaginationLimit::fromRequest($request, 12, self::RATINGS_MAX_PER_PAGE);

        return response()->json($this->ratingService->getRatingsReceived(Auth::user(), $perPage));
    }
}
