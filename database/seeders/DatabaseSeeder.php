<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Seed demo accounts for evaluation and demonstration.
        // Credentials come from environment variables with safe local-only defaults.
        // Existing users are never overwritten (passwords and roles preserved).

        $this->seedUser(
            name: 'Admin Officer',
            email: env('SEED_ADMIN_EMAIL', 'admin@example.com'),
            password: env('SEED_ADMIN_PASSWORD', 'admin-password'),
            role: 'admin',
        );

        $this->seedUser(
            name: 'Service Officer',
            email: env('SEED_OFFICER_EMAIL', 'officer@example.com'),
            password: env('SEED_OFFICER_PASSWORD', 'officer-password'),
            role: 'officer',
        );

        // Seed verified model pricing for cost accounting (idempotent).
        $this->call(ModelPricingSeeder::class);
    }

    /**
     * Create a user only if no account with the same email already exists.
     *
     * This ensures rerunning the seeder never overwrites an existing user's
     * password or role.
     */
    private function seedUser(string $name, string $email, string $password, string $role): void
    {
        User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => $role,
            ]
        );
    }
}
