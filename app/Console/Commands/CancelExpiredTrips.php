<?php

namespace App\Console\Commands;

use App\Events\TripExpired;
use App\Events\TripRequestRetried;
use App\Jobs\SendPushNotificationJob;
use App\Models\State;
use App\Models\Trip;
use App\Repositories\TripRepository;
use App\Services\TripService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CancelExpiredTrips extends Command
{
    /** Minutes a request waits for a driver before each retry; the whole chain lasts this times MAX_REQUEST_ATTEMPTS. */
    private const DEFAULT_TIMEOUT_MINUTES = 1;

    protected $signature = 'trips:cancel-expired {--timeout=' . self::DEFAULT_TIMEOUT_MINUTES . '}';

    protected $description = 'Reintenta las solicitudes pendientes más del tiempo especificado (en minutos) y, agotados los intentos, las marca como expiradas';

    private const PUSH_TITLE = 'Solicitud expirada';

    private int $timeoutMinutes = 0;

    public function __construct(
        protected TripService $tripService,
        protected TripRepository $tripRepository
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->timeoutMinutes = (int) $this->option('timeout');
        $timeoutMinutes = $this->timeoutMinutes;

        try {
            $expiredTripIds = Trip::where('state_id', State::REQUESTED)
                ->where('created_at', '<=', now()->subMinutes($timeoutMinutes))
                ->pluck('id');

            foreach ($expiredTripIds as $expiredTripId) {
                $this->expireTrip($expiredTripId);
            }

            $this->info("Solicitudes expiradas procesadas: {$expiredTripIds->count()}");
            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $this->error("Error en el comando: {$throwable->getMessage()}");
            Log::error('Cancel expired trips command error', ['error' => $throwable->getMessage()]);
            return Command::FAILURE;
        }
    }

    /**
     * Supersede and expire in one transaction: a failure while recreating must not leave the passenger
     * with a cancelled trip and no replacement request. Notifications go out after the commit so a
     * rolled-back expiry never tells the passenger something that did not happen.
     */
    private function expireTrip(int $expiredTripId): void
    {
        try {
            $outcome = DB::transaction(fn () => $this->supersedeOrExpire($expiredTripId));
        } catch (Throwable $throwable) {
            $this->error("Error al procesar solicitud #{$expiredTripId}: {$throwable->getMessage()}");
            Log::error('Trip timeout error', [
                'trip_id' => $expiredTripId,
                'error' => $throwable->getMessage(),
            ]);
            return;
        }

        foreach ($outcome['expired'] as $passengerId) {
            $this->notifyExpiredPassenger($expiredTripId, $passengerId);
        }
        foreach ($outcome['retried'] as $retry) {
            $this->notifyRetriedPassenger($retry['tripId'], $retry['passengerId'], $retry['attemptNumber']);
        }
    }

    /**
     * @return array{expired: int[], retried: array<int, array{tripId: int, passengerId: int, attemptNumber: int}>}
     *         passengers whose request definitively expired, and passengers whose request was re-sent
     */
    private function supersedeOrExpire(int $expiredTripId): array
    {
        $trip = $this->tripRepository->findLocked($expiredTripId);

        // A driver may have accepted it between the query and the lock.
        if ($trip->state_id !== State::REQUESTED) {
            return ['expired' => [], 'retried' => []];
        }

        $passengers = $trip->passengers()->get();

        // Passengers are released first so "does this passenger have another active trip" cannot see this very request.
        $this->tripRepository->cancelAllPassengers($trip->id);
        $hasRetriesLeft = $this->isRetryAllowed($trip, $passengers);

        $this->tripRepository->update($trip, ['state_id' => $hasRetriesLeft ? State::CANCELLED : State::EXPIRED]);

        if (!$hasRetriesLeft) {
            Log::info('Trip request expired', ['trip_id' => $trip->id, 'attempts' => $trip->request_attempt + 1]);
            return ['expired' => $passengers->pluck('id')->all(), 'retried' => []];
        }

        $retried = [];
        foreach ($passengers as $passenger) {
            $retried[] = $this->recreateRequest($trip, $passenger);
        }

        return ['expired' => [], 'retried' => $retried];
    }

    /**
     * A request is retried only while it is part of a live retry chain. Three cases end it instead:
     * - attempts used up;
     * - it sat unattended longer than the whole chain could last (scheduler off, old seeded data): recreating
     *   it would resurrect a request the passenger forgot long ago;
     * - the passenger already has another active trip: recreating would fail on "already has an active trip"
     *   and roll back, so the request would be retried (and fail) every minute forever.
     */
    private function isRetryAllowed(Trip $trip, $passengers): bool
    {
        // --timeout=0 is the "treat everything as overdue" testing shortcut, so no age limit applies then.
        $maxChainMinutes = $this->timeoutMinutes * State::MAX_REQUEST_ATTEMPTS;
        $isStale = $maxChainMinutes > 0 && $trip->created_at->lte(now()->subMinutes($maxChainMinutes));

        return $trip->request_attempt + 1 < State::MAX_REQUEST_ATTEMPTS
            && !$isStale
            && $passengers->every(fn ($passenger) => !$this->tripRepository->getCurrentActiveTripForUser($passenger->id));
    }

    private function notifyExpiredPassenger(int $tripId, int $passengerId): void
    {
        try {
            broadcast(new TripExpired($tripId, $passengerId));
        } catch (Throwable $throwable) {
            Log::error('Error broadcasting TripExpired', [
                'trip_id' => $tripId,
                'passenger_id' => $passengerId,
                'error' => $throwable->getMessage(),
            ]);
        }

        SendPushNotificationJob::dispatch($passengerId, self::PUSH_TITLE, TripExpired::MESSAGE, ['trip_id' => $tripId]);
    }

    /**
     * @return array{tripId: int, passengerId: int, attemptNumber: int} attemptNumber is 1-based, as the passenger counts it
     */
    private function recreateRequest(Trip $expiredTrip, $passenger): array
    {
        $newAttempt = $expiredTrip->request_attempt + 1;

        $newTrip = $this->tripService->requestTrip([
            'origin_lat' => $expiredTrip->origin_lat,
            'origin_lng' => $expiredTrip->origin_lng,
            'origin_address' => $expiredTrip->origin_address,
            'destination_lat' => $expiredTrip->destination_lat,
            'destination_lng' => $expiredTrip->destination_lng,
            'destination_address' => $expiredTrip->destination_address,
            'distance' => $expiredTrip->distance,
            'passengers_count' => $expiredTrip->passengers_count,
            'request_attempt' => $newAttempt,
        ], $passenger);

        Log::info('Trip timeout cancelled', [
            'original_trip_id' => $expiredTrip->id,
            'new_trip_id' => $newTrip['id'],
            'passenger_id' => $passenger->id,
            'attempt' => $newAttempt,
        ]);

        return ['tripId' => $newTrip['id'], 'passengerId' => $passenger->id, 'attemptNumber' => $newAttempt + 1];
    }

    private function notifyRetriedPassenger(int $tripId, int $passengerId, int $attemptNumber): void
    {
        try {
            broadcast(new TripRequestRetried($tripId, $passengerId, $attemptNumber));
        } catch (Throwable $throwable) {
            Log::error('Error broadcasting TripRequestRetried', [
                'trip_id' => $tripId,
                'passenger_id' => $passengerId,
                'error' => $throwable->getMessage(),
            ]);
        }
    }
}
