<?php

namespace Database\Factories;

use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SupportTicket>
 */
class SupportTicketFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => 'IQ-'.now()->format('ym').'-'.strtoupper(Str::random(6)),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+9198'.fake()->numerify('########'),
            'category' => 'feedback',
            'subject' => fake()->sentence(5),
            'status' => 'open',
            'priority' => 'normal',
        ];
    }

    public function complaint(): static
    {
        return $this->state(['category' => 'complaint', 'priority' => 'high']);
    }
}
