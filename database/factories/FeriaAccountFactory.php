<?php

namespace Database\Factories;

use App\Models\FeriaAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FeriaAccount> */
class FeriaAccountFactory extends Factory
{
    protected $model = FeriaAccount::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => 'u'.fake()->unique()->numerify('##########'),
            'password' => 'test-password-123',
        ];
    }
}
