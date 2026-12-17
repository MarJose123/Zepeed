<?php

namespace Tests\Feature\Web;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaintenanceWindowControllerTest extends TestCase
{
    use RefreshDatabase;

    public function testMaintenanceRouteRendersTheSchedulesPageWithRequiredProps(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/speedtest/settings/maintenance');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('settings/Schedules')
            ->has('providers')
            ->has('windows')
            ->has('stats')
            ->has('globalPause'));
    }
}
