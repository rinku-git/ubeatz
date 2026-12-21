<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AdminSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_an_active_administrator(): void
    {
        config()->set('ubeatz.admin', [
            'name' => 'Admin Test',
            'email' => 'admin@test.com',
            'password' => 'secret',
        ]);

        $this->seed();

        $admin = User::query()->where('email', 'admin@test.com')->first();

        $this->assertNotNull($admin);
        $this->assertTrue($admin->is_admin);
        $this->assertTrue($admin->active);
        $this->assertNull($admin->expires_at);
        $this->assertTrue(Hash::check('secret', $admin->password));
    }

    public function test_the_seeder_requires_a_password(): void
    {
        config()->set('ubeatz.admin', [
            'name' => 'Admin Test',
            'email' => 'admin@test.com',
            'password' => null,
        ]);

        $this->expectException(RuntimeException::class);

        $this->seed();
    }
}
