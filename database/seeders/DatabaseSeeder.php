<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $name = (string) config('ubeatz.admin.name');
        $email = (string) config('ubeatz.admin.email');
        $password = (string) config('ubeatz.admin.password');

        if (blank($password)) {
            throw new RuntimeException('ADMIN_PASSWORD is not set. Define it in your .env file.');
        }

        User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'is_admin' => true,
                'active' => true,
                'expires_at' => null,
            ],
        );
    }
}
