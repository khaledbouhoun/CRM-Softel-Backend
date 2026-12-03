<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Employee;
use App\Models\Intervention;
use App\Models\InterventionType;
use App\Models\Prospect;
use Database\Seeders\PortalDefaultsSeeder;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Ownership (created_by_id / assigned_to_id), the employee filter on lists
 * and statistics, and the permission checks behind them. Everything here is
 * enforced by the API, whatever the desktop app shows.
 */
class RecordOwnershipTest extends TestCase
{
    private Employee $ahmed;

    private Employee $sara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createPipeline();
        $this->ahmed = Employee::factory()->create(['name' => 'Ahmed']);
        $this->sara = Employee::factory()->create(['name' => 'Sara']);
    }

    private function prospectOf(Employee $employee, string $name): Prospect
    {
        Sanctum::actingAs($employee);

        return Prospect::query()->findOrFail($this->postJson(self::API.'/prospects', ['name' => $name])->assertCreated()->json('data.id'));
    }

    private function names(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    }

    public function test_new_records_belong_to_the_signed_in_employee_whatever_the_client_sends(): void
    {
        Sanctum::actingAs($this->ahmed);

        $id = $this->postJson(self::API.'/prospects', [
            'name' => 'Atlas', 'created_by_id' => $this->sara->id, 'created_by' => 'Sara',
        ])->assertCreated()->json('data.id');

        $prospect = Prospect::query()->findOrFail($id);
        $this->assertSame($this->ahmed->id, $prospect->created_by_id);
        $this->assertSame($this->ahmed->id, $prospect->assigned_to_id, 'The creator is the default assignee.');

        $activity = $this->postJson(self::API."/prospects/{$id}/activities", ['type' => 'call', 'description' => 'First call', 'created_by' => 'Sara'])
            ->assertCreated()->json('data.id');
        $this->assertSame($this->ahmed->id, Activity::query()->findOrFail($activity)->created_by_id);
        $this->assertSame('Ahmed', Activity::query()->findOrFail($activity)->created_by, 'The legacy name column comes from the token too.');
    }

    public function test_reassignment_keeps_the_original_creator(): void
    {
        $prospect = $this->prospectOf($this->ahmed, 'Atlas');
        $this->signInAs(Employee::MANAGER, 'Manager');

        $this->patchJson(self::API."/prospects/{$prospect->id}", ['assigned_to_id' => $this->sara->id, 'created_by_id' => $this->sara->id])->assertOk();

        $prospect->refresh();
        $this->assertSame($this->sara->id, $prospect->assigned_to_id);
        $this->assertSame($this->ahmed->id, $prospect->created_by_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'record.reassigned', 'subject_type' => 'Prospect', 'subject_id' => $prospect->id]);
    }

    public function test_lists_default_to_my_records(): void
    {
        $this->prospectOf($this->ahmed, 'Ahmed lead');
        $this->prospectOf($this->sara, 'Sara lead');

        Sanctum::actingAs($this->ahmed);
        $this->assertSame(['Ahmed lead'], $this->names(self::API.'/prospects'));
        $this->assertSame(['Ahmed lead'], $this->names(self::API.'/prospects?owner=me'));
    }

    public function test_assigned_records_count_as_mine(): void
    {
        $prospect = $this->prospectOf($this->sara, 'Handed over');
        $this->signInAs(Employee::MANAGER, 'Manager');
        $this->patchJson(self::API."/prospects/{$prospect->id}", ['assigned_to_id' => $this->ahmed->id])->assertOk();

        Sanctum::actingAs($this->ahmed);
        $this->assertSame(['Handed over'], $this->names(self::API.'/prospects'));
    }

    public function test_all_and_specific_employee_filters(): void
    {
        $this->prospectOf($this->ahmed, 'Ahmed lead');
        $this->prospectOf($this->sara, 'Sara lead');
        Prospect::factory()->create(['name' => 'Website lead']); // no signed-in employee... created as test admin
        Prospect::query()->where('name', 'Website lead')->update(['created_by_id' => null, 'assigned_to_id' => null]);

        $this->signInAs(Employee::MANAGER, 'Manager');
        $this->assertSame(['Ahmed lead', 'Sara lead', 'Website lead'], $this->names(self::API.'/prospects?owner=all'));
        $this->assertSame(['Sara lead'], $this->names(self::API.'/prospects?owner='.$this->sara->id));
        $this->assertSame(['Website lead'], $this->names(self::API.'/prospects?owner=unassigned'));
    }

    public function test_employees_may_view_everyone_by_default_but_the_right_can_be_withdrawn(): void
    {
        $this->prospectOf($this->sara, 'Sara lead');

        Sanctum::actingAs($this->ahmed);
        $this->assertSame(['Sara lead'], $this->names(self::API.'/prospects?owner='.$this->sara->id));

        $this->ahmed->forceFill(['can_view_all_records' => false])->save();
        Sanctum::actingAs($this->ahmed->fresh());

        foreach (['all', 'unassigned', (string) $this->sara->id] as $owner) {
            $this->getJson(self::API.'/prospects?owner='.$owner)->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson(self::API.'/interventions?owner='.$owner)->assertForbidden();
            $this->getJson(self::API.'/dashboard?owner='.$owner)->assertForbidden();
            $this->getJson(self::API.'/calendar?from=2026-12-01&to=2026-12-31&owner='.$owner)->assertForbidden();
        }
        $this->getJson(self::API.'/prospects?owner=me')->assertOk();
        $this->getJson(self::API.'/prospects?owner='.$this->ahmed->id)->assertOk();
    }

    public function test_invalid_owner_values_are_rejected(): void
    {
        $this->getJson(self::API.'/prospects?owner=everyone')->assertUnprocessable();
        $this->getJson(self::API.'/prospects?owner=99999')->assertUnprocessable();
    }

    public function test_employees_cannot_change_or_delete_colleagues_records(): void
    {
        $prospect = $this->prospectOf($this->sara, 'Sara lead');

        Sanctum::actingAs($this->ahmed);
        $this->patchJson(self::API."/prospects/{$prospect->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->postJson(self::API."/prospects/{$prospect->id}/activities", ['type' => 'call', 'description' => 'x'])->assertForbidden();
        $this->deleteJson(self::API."/prospects/{$prospect->id}")->assertForbidden();
        $this->assertSame('Sara lead', $prospect->fresh()->name);

        // Reading is still allowed (view all, edit own).
        $this->getJson(self::API."/prospects/{$prospect->id}")->assertOk();
    }

    public function test_employees_edit_and_delete_their_own_records(): void
    {
        $prospect = $this->prospectOf($this->ahmed, 'Mine');

        $this->patchJson(self::API."/prospects/{$prospect->id}", ['name' => 'Still mine'])->assertOk();
        $this->deleteJson(self::API."/prospects/{$prospect->id}")->assertSuccessful();
        $this->assertDatabaseHas('audit_logs', ['action' => 'record.deleted', 'subject_id' => $prospect->id]);
    }

    public function test_unowned_records_stay_a_shared_queue(): void
    {
        $prospect = Prospect::factory()->create(['name' => 'From the website']);
        $prospect->forceFill(['created_by_id' => null, 'assigned_to_id' => null])->saveQuietly();

        Sanctum::actingAs($this->ahmed);
        $this->patchJson(self::API."/prospects/{$prospect->id}", ['assigned_to_id' => $this->ahmed->id])->assertOk();
        $this->assertSame($this->ahmed->id, $prospect->fresh()->assigned_to_id);
        $this->assertNull($prospect->fresh()->created_by_id, 'Taking a record does not make you its creator.');
    }

    public function test_only_managers_assign_records_to_someone_else(): void
    {
        Sanctum::actingAs($this->ahmed);
        $this->postJson(self::API.'/prospects', ['name' => 'For Sara', 'assigned_to_id' => $this->sara->id])->assertForbidden();
        $this->postJson(self::API.'/prospects', ['name' => 'For me', 'assigned_to_id' => $this->ahmed->id])->assertCreated();

        $this->signInAs(Employee::MANAGER, 'Manager');
        $id = $this->postJson(self::API.'/prospects', ['name' => 'For Sara', 'assigned_to_id' => $this->sara->id])->assertCreated()->json('data.id');
        $this->assertSame($this->sara->id, Prospect::query()->findOrFail($id)->assigned_to_id);
    }

    public function test_managers_can_change_any_record(): void
    {
        $prospect = $this->prospectOf($this->sara, 'Sara lead');
        $this->signInAs(Employee::MANAGER, 'Manager');

        $this->patchJson(self::API."/prospects/{$prospect->id}", ['name' => 'Updated by manager'])->assertOk();
    }

    public function test_dashboard_counts_follow_the_filter(): void
    {
        $this->prospectOf($this->ahmed, 'A1');
        $this->prospectOf($this->ahmed, 'A2');
        $this->prospectOf($this->sara, 'S1');

        Sanctum::actingAs($this->ahmed);
        $this->getJson(self::API.'/dashboard')->assertOk()->assertJsonPath('data.prospects.total', 2);
        $this->getJson(self::API.'/dashboard?owner=all')->assertOk()->assertJsonPath('data.prospects.total', 3);
        $this->getJson(self::API.'/dashboard?owner='.$this->sara->id)->assertOk()->assertJsonPath('data.prospects.total', 1);
        $this->getJson(self::API.'/analytics?owner='.$this->sara->id)->assertOk();
    }

    public function test_employees_cannot_use_administrative_operations(): void
    {
        Sanctum::actingAs($this->ahmed);

        $this->postJson(self::API.'/employees', ['name' => 'Eve', 'email' => 'eve@softel.dz', 'role' => 'admin'])->assertForbidden();
        $this->patchJson(self::API."/employees/{$this->ahmed->id}", ['role' => 'admin'])->assertForbidden();
        $this->getJson(self::API.'/audit-logs')->assertForbidden();
        $this->postJson(self::API.'/sales-stages', ['name' => 'Hack', 'stage_type' => 'open'])->assertForbidden();
        $this->postJson(self::API.'/products', ['name' => 'Hack'])->assertForbidden();
        $this->postJson(self::API.'/config/holidays', ['name' => 'x', 'date' => '2026-12-25'])->assertForbidden();

        // Reading configuration stays open.
        $this->getJson(self::API.'/sales-stages')->assertOk();
        $this->getJson(self::API.'/products')->assertOk();
        $sara = collect($this->getJson(self::API.'/employees')->assertOk()->json('data'))->firstWhere('id', $this->sara->id);
        $this->assertArrayNotHasKey('email', $sara, 'Colleagues only see a short card.');
    }

    public function test_admins_manage_accounts_and_deactivation_signs_people_out(): void
    {
        $created = $this->postJson(self::API.'/employees', ['name' => 'Nadia', 'email' => 'Nadia@Softel.dz', 'role' => 'manager'])
            ->assertCreated()->assertJsonPath('data.email', 'nadia@softel.dz')->json('data.id');

        $nadia = Employee::query()->findOrFail($created);
        $nadia->createToken('PC');
        $this->postJson(self::API."/employees/{$created}/deactivate")->assertOk();
        $this->assertSame(0, $nadia->tokens()->count());
        $this->assertFalse($nadia->fresh()->is_active);

        $this->postJson(self::API."/employees/{$this->staff->id}/deactivate")->assertUnprocessable();
        $this->patchJson(self::API."/employees/{$this->staff->id}", ['role' => 'employee'])->assertUnprocessable()->assertJsonPath('error_code', 'LAST_ADMIN');
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.deactivated', 'subject_id' => $created]);
    }

    public function test_intervention_assignee_name_and_id_stay_in_sync(): void
    {
        $this->seed(PortalDefaultsSeeder::class);
        $type = InterventionType::query()->where('is_active', true)->value('id');

        Sanctum::actingAs($this->ahmed);
        $id = $this->postJson(self::API.'/interventions', ['intervention_type_id' => $type, 'title' => 'Printer', 'description' => 'Jam'])
            ->assertCreated()->json('data.id');
        $intervention = Intervention::query()->findOrFail($id);
        $this->assertSame($this->ahmed->id, $intervention->assigned_to_id);
        $this->assertSame('Ahmed', $intervention->assigned_employee);

        $this->patchJson(self::API."/interventions/{$id}", ['assigned_employee' => 'Sara'])->assertForbidden();

        $this->signInAs(Employee::MANAGER, 'Manager');
        $this->patchJson(self::API."/interventions/{$id}", ['assigned_to_id' => $this->sara->id])->assertOk();
        $this->assertSame('Sara', $intervention->fresh()->assigned_employee);
        $this->assertSame($this->ahmed->id, $intervention->fresh()->created_by_id);
    }
}
