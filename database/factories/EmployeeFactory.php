<?php

namespace Database\Factories;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Employee> */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->name(),
            'email' => fake()->unique()->safeEmail(),
            'role' => Employee::EMPLOYEE,
            'is_active' => true,
        ];
    }

    public function admin(): static
    {
        return $this->state(['role' => Employee::ADMIN]);
    }

    public function manager(): static
    {
        return $this->state(['role' => Employee::MANAGER]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function withPassword(string $password = 'Secret-pass-123'): static
    {
        return $this->afterMaking(fn (Employee $e) => $e->forceFill(['password' => $password]));
    }
}
