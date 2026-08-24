<?php

namespace Database\Factories;

use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * Hashed once and reused.
     *
     * `Hash::make()` is deliberately slow, and a suite that creates a few
     * hundred users pays that cost every time otherwise. `BCRYPT_ROUNDS=4` in
     * phpunit.xml is the other half of the same trick.
     */
    protected static ?string $password;

    /** The plaintext every factory user has. Tests log in with this. */
    public const PASSWORD = 'password';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->firstName();
        $last = fake()->lastName();

        return [
            'first_name' => $first,
            'last_name' => $last,
            // `username` is indexed and the app derives it from the email on
            // registration. Unique here so a suite creating many users does not
            // trip over a collision that has nothing to do with what it tests.
            'username' => Str::lower($first).fake()->unique()->numberBetween(1, 999999),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make(self::PASSWORD),
            'remember_token' => Str::random(10),

            // FinTrack columns. Left at defaults these are fine, but naming them
            // means a test can override one without knowing the schema.
            'status' => UserStatus::ACTIVE,
            'currency_code' => 'INR',
            'timezone' => 'Asia/Kolkata',
            'locale' => 'en',
            'is_suspended' => false,
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => [
            'is_suspended' => true,
            'suspended_reason' => 'testing',
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['status' => UserStatus::INACTIVE]);
    }

    /** A user whose trial is still running — the default state after signup. */
    public function trialing(): static
    {
        return $this->state(fn (): array => ['trial_ends_at' => now()->addDays(30)]);
    }

    public function trialExpired(): static
    {
        return $this->state(fn (): array => ['trial_ends_at' => now()->subDay()]);
    }

    public function withPin(string $pin = '4271'): static
    {
        return $this->state(fn (): array => [
            'app_pin_hash' => Hash::make($pin),
            'pin_enabled' => true,
        ]);
    }
}
