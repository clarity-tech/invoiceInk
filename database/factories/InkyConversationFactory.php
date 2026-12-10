<?php

namespace Database\Factories;

use App\Models\InkyConversation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InkyConversation>
 */
class InkyConversationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
            'title' => $this->faker->sentence(5),
            'aliases' => null,
        ];
    }
}
