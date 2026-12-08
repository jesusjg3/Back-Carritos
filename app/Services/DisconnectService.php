<?php

namespace App\Services;

use App\Models\DisconnectRequest;
use App\Models\User;
use App\Repositories\DisconnectRequestRepository;
use App\Exceptions\DomainException;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Events\DriverDisconnectRequested;
use App\Events\DriverDisconnectApproved;
use App\Events\DriverDisconnectRejected;

class DisconnectService
{
    private const APPROVED_MARK_TTL_DAYS = 7;
    private const NOT_PENDING_MESSAGE = 'La solicitud ya no está pendiente: el conductor la canceló al volver a iniciar sesión o ya fue resuelta.';

    public function __construct(
        protected DisconnectRequestRepository $disconnectRequestRepository,
        protected LocationService $locationService
    ) {}

    /**
     * Handle a driver's request to disconnect.
     */
    public function requestDisconnect(User $user, string $reason): void
    {
        $this->disconnectRequestRepository->createPendingRequest($user->id, $reason);

        try {
            broadcast(new DriverDisconnectRequested($user, $reason));
        } catch (Exception $e) {
            Log::error("Error broadcasting disconnect request: " . $e->getMessage());
            throw new DomainException("Error al solicitar desconexión.", DomainException::SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Approve a driver's pending disconnect request.
     */
    public function approveDisconnect(int $driverId): void
    {
        // No es posible revocar tokens JWT específicos desde el lado del administrador sin el token exacto
        // o sin una tabla de lista negra, por lo que simplemente lo marcamos offline.
        $this->resolvePendingOrFail($driverId, 'approved');
        $this->markApproved($driverId);

        // Remove from active drivers / location
        $this->locationService->setDriverOffline($driverId);

        try {
            broadcast(new DriverDisconnectApproved($driverId));
        } catch (Exception $e) {
            Log::error("Error broadcasting disconnect approved: " . $e->getMessage());
        }
    }

    /**
     * Reject a driver's pending disconnect request.
     */
    public function rejectDisconnect(int $driverId): void
    {
        $this->resolvePendingOrFail($driverId, 'rejected');

        try {
            broadcast(new DriverDisconnectRejected($driverId));
        } catch (Exception $e) {
            Log::error("Error broadcasting disconnect rejected: " . $e->getMessage());
        }
    }

    /**
     * A new login starts a new session: a request still pending belongs to the old one (otherwise the
     * driver's location updates stay ignored and nobody sees them) and an earlier approval no longer applies.
     */
    public function clearOnLogin(int $driverId): void
    {
        $this->disconnectRequestRepository->deletePendingForDriver($driverId);
        $this->forgetApproved($driverId);
    }

    /**
     * Without this guard an admin acting on a request the driver already cancelled (by logging in again)
     * would still take the driver offline.
     */
    private function resolvePendingOrFail(int $driverId, string $status): void
    {
        if (!$this->disconnectRequestRepository->updateStatus($driverId, $status)) {
            throw new DomainException(self::NOT_PENDING_MESSAGE, DomainException::CONFLICT);
        }
    }

    private function markApproved(int $driverId): void
    {
        $approvedIds = Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []);
        $approvedIds[] = $driverId;
        Cache::put(DisconnectRequest::APPROVED_IDS_CACHE_KEY, array_values(array_unique($approvedIds)), now()->addDays(self::APPROVED_MARK_TTL_DAYS));
    }

    private function forgetApproved(int $driverId): void
    {
        $approvedIds = Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []);
        $remainingIds = array_values(array_diff($approvedIds, [$driverId]));

        if (count($remainingIds) !== count($approvedIds)) {
            Cache::put(DisconnectRequest::APPROVED_IDS_CACHE_KEY, $remainingIds, now()->addDays(self::APPROVED_MARK_TTL_DAYS));
        }
    }

    /**
     * Get paginated disconnect requests.
     */
    public function getPaginatedRequests(int $perPage = 10, ?string $status = null, ?string $search = null)
    {
        return $this->disconnectRequestRepository->getPaginatedRequests($perPage, $status, $search);
    }

    /**
     * Get global stats for disconnect requests.
     */
    public function getGlobalStats(): array
    {
        return $this->disconnectRequestRepository->getGlobalStats();
    }
}
