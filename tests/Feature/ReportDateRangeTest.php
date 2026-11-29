<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\State;
use Tests\DatabaseTestCase;

class ReportDateRangeTest extends DatabaseTestCase
{
    private function adminWithReportAccess()
    {
        $admin = $this->createUserWithRole('admin');
        $admin->permissions()->attach(Permission::where('name', 'view_driver_reports')->value('id'));

        return $admin;
    }

    public function test_date_range_keeps_drivers_without_trips_in_the_range(): void
    {
        $busyDriver = $this->createUserWithRole('conductor');
        $idleDriver = $this->createUserWithRole('conductor');
        $passenger = $this->createUserWithRole('pasajero');
        $this->createTripWithPassenger($passenger, State::FINISHED, ['driver_id' => $busyDriver->id]);

        $today = now()->toDateString();
        $response = $this->actingAs($this->adminWithReportAccess(), 'api')
            ->getJson("/api/reports/drivers-summary?start_date={$today}&end_date={$today}");

        $response->assertOk();
        $rowsById = collect($response->json())->keyBy('id');
        $this->assertSame(1, (int) $rowsById[$busyDriver->id]['completed_trips']);
        $this->assertTrue($rowsById->has($idleDriver->id));
        $this->assertSame(0, (int) $rowsById[$idleDriver->id]['completed_trips']);
    }

    public function test_end_date_before_start_date_is_rejected(): void
    {
        $response = $this->actingAs($this->adminWithReportAccess(), 'api')
            ->getJson('/api/reports/drivers-summary?start_date=2026-02-10&end_date=2026-02-01');

        $response->assertStatus(422)->assertJsonValidationErrors(['end_date']);
    }
}
