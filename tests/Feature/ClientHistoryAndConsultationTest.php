<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\CustomerEvent;
use App\Models\InterventionDetail;
use App\Models\InterventionStatus;
use App\Models\InterventionType;
use App\Models\Product;
use App\Models\Prospect;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Client quotas (Postes / Dossiers), unified client timeline, intervention types and consultation details. */
class ClientHistoryAndConsultationTest extends TestCase
{
    use CreatesPortalFixtures;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->product = Product::factory()->create(['name' => 'GestCom']);
    }

    private function convert(int $workstations = 3, int $dossiers = 2): Prospect
    {
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();
        $this->postJson(self::API."/prospects/{$prospect->id}/convert", [
            'product_ids' => [$this->product->id], 'workstations_count' => $workstations, 'dossiers_count' => $dossiers,
        ], [...$this->staffHeaders('Samir')])->assertOk()
            ->assertJsonPath('data.workstations_count', $workstations)
            ->assertJsonPath('data.dossiers_count', $dossiers);

        return $prospect->refresh();
    }

    private function statusId(string $code): int
    {
        return (int) InterventionStatus::where('code', $code)->value('id');
    }

    // ---- Pillar 1: quotas

    public function test_conversion_requires_and_stores_postes_and_dossiers_and_records_history(): void
    {
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();
        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['product_ids' => []])->assertStatus(422)
            ->assertJsonValidationErrors(['workstations_count', 'dossiers_count']);
        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 0, 'dossiers_count' => 10000])->assertStatus(422)
            ->assertJsonValidationErrors(['workstations_count', 'dossiers_count']);

        $customer = $this->convert(3, 2);
        $this->assertSame(3, $customer->workstations_count);
        $this->assertSame(2, $customer->dossiers_count);
        $this->assertDatabaseHas('customer_events', ['prospect_id' => $customer->id, 'category' => 'conversion', 'event_type' => 'converted', 'actor_name' => 'Samir']);
        $this->assertDatabaseHas('customer_events', ['prospect_id' => $customer->id, 'category' => 'quota_change', 'event_type' => 'quota_initialized']);

        $this->getJson(self::API."/customers/{$customer->id}")->assertOk()->assertJsonPath('data.prospect.workstations_count', 3);
        $this->getJson(self::API."/billing/customers/{$customer->id}")->assertOk()
            ->assertJsonPath('data.customer.workstations_count', 3)->assertJsonPath('data.customer.dossiers_count', 2);
    }

    public function test_staff_add_postes_and_dossiers_with_before_added_after_history(): void
    {
        $customer = $this->convert(1, 2);

        $this->postJson(self::API."/customers/{$customer->id}/quotas", ['kind' => 'dossier', 'quantity' => 2, 'note' => 'New branch'], [...$this->staffHeaders('Amina')])
            ->assertOk()
            ->assertJsonPath('data.dossiers_count', 4)
            ->assertJsonPath('data.workstations_count', 1)
            ->assertJsonPath('data.event.before', 2)
            ->assertJsonPath('data.event.after', 4);
        $this->postJson(self::API."/customers/{$customer->id}/quotas", ['kind' => 'workstation', 'quantity' => 3])->assertOk()->assertJsonPath('data.workstations_count', 4);

        $event = CustomerEvent::query()->where('prospect_id', $customer->id)->where('event_type', 'dossier_added')->firstOrFail();
        $this->assertSame(['kind' => 'dossier', 'before' => 2, 'added' => 2, 'after' => 4], $event->metadata);
        $this->assertSame('New branch', $event->description);
        $this->assertSame('Amina', $event->actor_name);

        $this->postJson(self::API."/customers/{$customer->id}/quotas", ['kind' => 'license', 'quantity' => 0])->assertStatus(422)->assertJsonValidationErrors(['kind', 'quantity']);

        $prospect = Prospect::factory()->inStage($this->demoStage)->create();
        $this->postJson(self::API."/customers/{$prospect->id}/quotas", ['kind' => 'dossier', 'quantity' => 1])->assertStatus(422)->assertJsonPath('error_code', 'NOT_CUSTOMER');
    }

    public function test_portal_renewal_request_no_longer_carries_quotas(): void
    {
        [$prospect, , $h] = $this->customerWith($this->product);

        $this->postJson(self::PORTAL.'/billing/renew', ['years' => 1, 'workstations_count' => 9, 'dossiers_count' => 9], $h)->assertCreated()
            ->assertJsonMissingPath('data.workstations_count')->assertJsonMissingPath('data.dossiers_count');
        $this->assertDatabaseHas('customer_events', ['prospect_id' => $prospect->id, 'category' => 'billing', 'event_type' => 'renewal_requested']);
    }

    // ---- Pillar 2: unified timeline

    public function test_timeline_aggregates_all_sources_newest_first_and_filters_by_category(): void
    {
        $customer = $this->convert();
        $this->travel(1)->hours();
        Activity::query()->create(['prospect_id' => $customer->id, 'type' => 'call', 'description' => 'Called about training', 'activity_at' => now()]);
        $this->travel(1)->hours();
        $this->postJson(self::API.'/interventions', [
            'intervention_type_id' => InterventionType::where('code', 'assistance_technique')->value('id'), 'product_id' => $this->product->id,
            'title' => 'EMS help', 'description' => 'x', 'customer_ids' => [$customer->id],
        ])->assertCreated();
        $this->travel(1)->hours();
        $this->postJson(self::API."/customers/{$customer->id}/quotas", ['kind' => 'workstation', 'quantity' => 1])->assertOk();

        $feed = $this->getJson(self::API."/customers/{$customer->id}/timeline")->assertOk()->json('data');
        $this->assertSame('workstation_added', $feed[0]['event_type']);
        $this->assertSame('intervention', $feed[1]['category']);
        $this->assertStringStartsWith('/after-sales/', $feed[1]['related_route_hint']);
        $this->assertSame('activity', $feed[2]['category']);
        $categories = array_column($feed, 'category');
        foreach (['conversion', 'quota_change', 'stage_change', 'activity', 'intervention'] as $c) {
            $this->assertContains($c, $categories);
        }
        foreach (['id', 'source', 'category', 'event_type', 'title', 'description', 'metadata', 'actor_name', 'occurred_at', 'related_id', 'related_route_hint'] as $key) {
            $this->assertArrayHasKey($key, $feed[0]);
        }

        $quotas = $this->getJson(self::API."/customers/{$customer->id}/timeline?category=quota_change")->assertOk()->json('data');
        $this->assertCount(2, $quotas);
        $this->assertSame(['quota_change'], array_values(array_unique(array_column($quotas, 'category'))));

        $this->getJson(self::API."/customers/{$customer->id}/timeline?per_page=2&page=1")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.per_page', 2);
        $this->getJson(self::API."/customers/{$customer->id}/timeline?category=unknown")->assertStatus(422);
    }

    // ---- Pillar 3: intervention types

    public function test_official_intervention_types_are_seeded_with_descriptions_and_legacy_ones_are_inactive(): void
    {
        $this->assertSame(15, InterventionType::query()->where('is_active', true)->count());
        $this->assertSame('Les remarques clients', InterventionType::where('code', 'remarque_developpee')->value('description'));
        foreach (InterventionType::LEGACY_CODES as $code) {
            $this->assertFalse((bool) InterventionType::where('code', $code)->value('is_active'));
        }

        $id = InterventionType::where('code', 'bug')->value('id');
        $this->patchJson(self::API."/config/intervention-types/{$id}", ['description' => 'Erreurs logicielles'])->assertOk()->assertJsonPath('data.description', 'Erreurs logicielles');
        $this->getJson(self::API.'/lookups')->assertOk()->assertJsonPath('data.intervention_types.0.description', 'Erreurs logicielles');
    }

    // ---- Pillar 4: consultation details

    public function test_details_quick_create_is_case_insensitive_and_searchable(): void
    {
        $created = $this->postJson(self::API.'/intervention-details', ['name' => 'Licence  expirée'])->assertCreated()->json('data');
        $this->assertSame('Licence expirée', $created['name']);
        $this->postJson(self::API.'/intervention-details', ['name' => 'licence expirée'])->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->postJson(self::API.'/intervention-details', ['name' => 'EMS'])->assertOk();   // seeded
        $this->assertSame(1, InterventionDetail::query()->whereRaw('LOWER(name) = ?', ['ems'])->count());

        $typeId = InterventionType::where('code', 'bug')->value('id');
        $scoped = $this->postJson(self::API.'/intervention-details', ['name' => 'Erreur TVA', 'intervention_type_id' => $typeId])->assertCreated()->json('data.id');
        $results = $this->getJson(self::API."/intervention-details?search=erreur&intervention_type_id={$typeId}")->assertOk()->json('data');
        $this->assertSame($scoped, $results[0]['id']);   // type-specific first, then global ones
        $this->assertContains('Erreur calcul', array_column($results, 'name'));

        $this->getJson(self::API.'/lookups')->assertOk()->assertJsonPath('data.intervention_details.0.name', 'Erreur calcul');
        $this->getJson(self::API.'/config/intervention-details')->assertOk();
    }

    public function test_consultation_note_and_details_are_optional_on_close_and_counted_in_analytics(): void
    {
        [$customer] = $this->customerWith($this->product);
        $ems = InterventionDetail::where('name', 'EMS')->value('id');
        $cobian = InterventionDetail::where('name', 'Cobian')->value('id');
        $typeId = InterventionType::where('code', 'assistance_technique')->value('id');

        $create = fn (string $title) => $this->postJson(self::API.'/interventions', [
            'intervention_type_id' => $typeId, 'product_id' => $this->product->id, 'title' => $title, 'description' => 'x', 'customer_ids' => [$customer->id],
        ])->assertCreated()->json('data.id');

        $first = $create('One');
        $this->patchJson(self::API."/interventions/{$first}", ['consultation_note' => 'Explained EMS backup settings.', 'detail_ids' => [$ems, $cobian]])->assertOk()
            ->assertJsonPath('data.consultation_note', 'Explained EMS backup settings.')
            ->assertJsonCount(2, 'data.details');

        // Transition without consultation data is fine (optional) ...
        $second = $create('Two');
        $this->postJson(self::API."/interventions/{$second}/transition", ['status_id' => $this->statusId('under_review')])->assertOk()->assertJsonCount(0, 'data.details');
        // ... and delivering can attach the note + details at the same time.
        $this->postJson(self::API."/interventions/{$second}/transition", [
            'status_id' => $this->statusId('delivered'), 'consultation_note' => 'EMS reconfigured.', 'detail_ids' => [$ems],
        ])->assertOk()->assertJsonPath('data.consultation_note', 'EMS reconfigured.')->assertJsonPath('data.details.0.name', 'EMS');

        $this->postJson(self::API."/interventions/{$second}/transition", ['status_id' => $this->statusId('closed'), 'detail_ids' => [999999]])->assertStatus(422);

        $support = $this->getJson(self::API.'/analytics?range=month')->assertOk()->json('data.support.by_detail');
        $this->assertSame(['id' => $ems, 'name' => 'EMS', 'intervention_type_id' => null, 'count' => 2], $support[0]);
        $this->assertSame('Cobian', $support[1]['name']);
        $this->assertSame(1, $support[1]['count']);

        $other = InterventionType::where('code', 'bug')->value('id');
        $this->getJson(self::API."/analytics?range=month&intervention_type_id={$other}")->assertOk()->assertJsonCount(0, 'data.support.by_detail');
    }
}
