<?php

namespace App\Observers;

use App\Models\Trip;
use App\Repositories\TripRepository;
use App\Services\ReportService;
use Illuminate\Support\Facades\Cache;

class TripObserver
{
    private const DASHBOARD_REBUILD_LOCK_KEY = 'dashboard.rebuild.lock';
    private const DASHBOARD_REBUILD_INTERVAL_SECONDS = 3;

    public function __construct(
        protected ReportService $reportService,
        protected TripRepository $tripRepository
    ) {
    }

    public function created(Trip $trip): void
    {
        $this->refreshDerivedData();
    }

    public function updated(Trip $trip): void
    {
        $this->refreshDerivedData();
    }

    public function deleted(Trip $trip): void
    {
        $this->refreshDerivedData();
    }

    private function refreshDerivedData(): void
    {
        $this->tripRepository->forgetBusyDriverIds();

        // shortcut: leading-edge throttle, a burst of changes inside the interval skips the last rebuild;
        // upgrade to a delayed job if the dashboard must always converge.
        if (Cache::add(self::DASHBOARD_REBUILD_LOCK_KEY, true, self::DASHBOARD_REBUILD_INTERVAL_SECONDS)) {
            $this->reportService->broadcastDashboardUpdates();
        }
    }
}
