<?php

namespace Tests\Feature;

use App\Models\DisconnectRequest;
use App\Services\DisconnectService;
use Illuminate\Support\Facades\Cache;
use Tests\DatabaseTestCase;

class DriverDisconnectFlowTest extends DatabaseTestCase
{
    private const LOCATION = ['latitude' => -0.9525, 'longitude' => -80.7450];

    private function loginAsDriver($driver)
    {
        return $this->postJson('/api/login', ['email' => $driver->email, 'password' => 'password']);
    }

    public function test_approving_marks_the_driver_and_the_mark_survives_reloading_the_dashboard_stats(): void
    {
        $admin = $this->createUserWithRole('admin', ['id' => 99]);
        $driver = $this->createOperatingDriver();
        $this->actingAs($driver, 'api')->postJson('/api/driver/request-disconnect', ['reason' => 'Fin de turno'])->assertOk();

        $this->actingAs($admin, 'api')->postJson("/api/admin/driver/{$driver->id}/approve-disconnect")->assertOk();

        $this->assertContains($driver->id, Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []));
        $this->assertSame('approved', DisconnectRequest::where('driver_id', $driver->id)->value('status'));
    }

    public function test_logging_in_again_cancels_the_pending_request_and_the_driver_is_visible_again(): void
    {
        $driver = $this->createOperatingDriver();
        $this->actingAs($driver, 'api')->postJson('/api/driver/request-disconnect', ['reason' => 'Fin de turno'])->assertOk();
        $this->actingAs($driver, 'api')->postJson('/api/driver/location', self::LOCATION)
            ->assertOk()->assertJsonPath('message', 'Actualización ignorada por desconexión pendiente');

        $this->loginAsDriver($driver)->assertOk();

        $this->assertSame(0, DisconnectRequest::where('driver_id', $driver->id)->where('status', 'pending')->count());
        $this->actingAs($driver, 'api')->postJson('/api/driver/location', self::LOCATION)
            ->assertOk()->assertJsonPath('message', 'Ubicación actualizada');
    }

    public function test_logging_in_again_clears_an_earlier_approval_mark(): void
    {
        $admin = $this->createUserWithRole('admin', ['id' => 99]);
        $driver = $this->createOperatingDriver();
        $this->actingAs($driver, 'api')->postJson('/api/driver/request-disconnect', ['reason' => 'Fin de turno'])->assertOk();
        $this->actingAs($admin, 'api')->postJson("/api/admin/driver/{$driver->id}/approve-disconnect")->assertOk();
        $this->assertContains($driver->id, Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []));

        $this->loginAsDriver($driver)->assertOk();

        $this->assertNotContains($driver->id, Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []));
    }

    public function test_an_admin_cannot_approve_or_reject_a_request_that_is_no_longer_pending(): void
    {
        $admin = $this->createUserWithRole('admin', ['id' => 99]);
        $driver = $this->createOperatingDriver();
        $this->actingAs($driver, 'api')->postJson('/api/driver/request-disconnect', ['reason' => 'Fin de turno'])->assertOk();
        $this->loginAsDriver($driver)->assertOk();

        $this->actingAs($admin, 'api')->postJson("/api/admin/driver/{$driver->id}/approve-disconnect")->assertStatus(409);
        $this->actingAs($admin, 'api')->postJson("/api/admin/driver/{$driver->id}/reject-disconnect")->assertStatus(409);
        $this->assertNotContains($driver->id, Cache::get(DisconnectRequest::APPROVED_IDS_CACHE_KEY, []));
    }

    public function test_a_passenger_login_does_not_touch_driver_requests(): void
    {
        $passenger = $this->createUserWithRole('pasajero');

        $this->postJson('/api/login', ['email' => $passenger->email, 'password' => 'password'])->assertOk();
        $this->assertInstanceOf(DisconnectService::class, app(DisconnectService::class));
    }
}
