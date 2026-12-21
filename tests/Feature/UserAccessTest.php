<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_administrators_can_access_the_panel(): void
    {
        $panel = Panel::make();

        $this->assertTrue(User::factory()->admin()->create()->canAccessPanel($panel));
        $this->assertFalse(User::factory()->create()->canAccessPanel($panel));
        $this->assertFalse(User::factory()->admin()->inactive()->create()->canAccessPanel($panel));
        $this->assertFalse(User::factory()->admin()->expired()->create()->canAccessPanel($panel));
    }

    public function test_a_user_is_usable_when_active_and_not_expired(): void
    {
        $this->assertTrue(User::factory()->create()->isUsable());
        $this->assertFalse(User::factory()->inactive()->create()->isUsable());
        $this->assertFalse(User::factory()->expired()->create()->isUsable());
    }

    public function test_a_user_has_expired_only_when_the_expiration_date_is_in_the_past(): void
    {
        $this->assertFalse(User::factory()->create()->hasExpired());
        $this->assertTrue(User::factory()->expired()->create()->hasExpired());
    }

    public function test_active_users_can_use_the_api(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/me')->assertOk();
    }

    public function test_inactive_users_cannot_use_the_api(): void
    {
        Sanctum::actingAs(User::factory()->inactive()->create());

        $this->getJson('/api/v1/me')->assertForbidden();
    }

    public function test_expired_users_cannot_use_the_api(): void
    {
        Sanctum::actingAs(User::factory()->expired()->create());

        $this->getJson('/api/v1/me')->assertForbidden();
    }
}
