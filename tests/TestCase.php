<?php

namespace Tests;

use App\Models\Employee;
use App\Models\LossReason;
use App\Models\SalesStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected const API = '/api/v1';

    /** Signed-in employee for staff API calls (an administrator unless a test switches). */
    protected Employee $staff;

    protected SalesStage $newStage;

    protected SalesStage $demoStage;

    protected SalesStage $wonStage;

    protected SalesStage $lostStage;

    protected LossReason $priceReason;

    protected LossReason $otherReason;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = Employee::factory()->admin()->create(['name' => 'Test Admin']);
        Sanctum::actingAs($this->staff);
    }

    /** Act as another employee (Sanctum token user) for the following requests. */
    protected function actingAsEmployee(Employee $employee): Employee
    {
        Sanctum::actingAs($employee);

        return $employee;
    }

    /** Sign in as a fresh employee of the given role and name. */
    protected function signInAs(string $role = Employee::EMPLOYEE, string $name = 'Ahmed'): Employee
    {
        return $this->actingAsEmployee(Employee::factory()->create(['role' => $role, 'name' => $name]));
    }

    /**
     * Sign in as the administrator with this name (created on first use) for
     * the next requests. Replaces the old X-Employee-Name header: the actor
     * name now always comes from the token. Returns no extra headers.
     *
     * @return array<string, string>
     */
    protected function staffHeaders(string $name): array
    {
        $this->actingAsEmployee(Employee::query()->where('name', $name)->first()
            ?? Employee::factory()->admin()->create(['name' => $name]));

        return [];
    }

    /**
     * Test pipeline: two open stages, one won, one lost; one plain loss reason
     * and one that requires a note.
     */
    protected function createPipeline(): void
    {
        $this->newStage = SalesStage::factory()->open()->create(['name' => 'New', 'sort_order' => 1]);
        $this->demoStage = SalesStage::factory()->open()->create(['name' => 'Demo', 'sort_order' => 2]);
        $this->wonStage = SalesStage::factory()->won()->create(['name' => 'Won', 'sort_order' => 3]);
        $this->lostStage = SalesStage::factory()->lost()->create(['name' => 'Lost', 'sort_order' => 4]);

        $this->priceReason = LossReason::factory()->create(['name' => 'Too expensive', 'sort_order' => 1]);
        $this->otherReason = LossReason::factory()->requiresNote()->create(['name' => 'Other', 'sort_order' => 2]);
    }

    /** Freeze the clock at a local business time (application timezone). */
    protected function freezeAt(string $localDateTime): Carbon
    {
        $now = Carbon::parse($localDateTime, config('app.timezone'));
        $this->travelTo($now);

        return $now;
    }
}
