<?php

namespace Tests\Feature;

use App\Models\Intervention;
use App\Models\InterventionType;
use App\Models\Product;
use App\Models\ProductModule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Employee interventions: client visibility, client chat (never for group interventions) and hybrid products. */
class InterventionVisibilityAndChatTest extends TestCase
{
    use CreatesPortalFixtures;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Storage::fake('local');
        $this->product = Product::factory()->create(['name' => 'GestCom']);
    }

    private function create(array $over): TestResponse
    {
        return $this->postJson(self::API.'/interventions', $over + [
            'intervention_type_id' => InterventionType::where('code', 'suivi_technique_interne')->value('id'),
            'product_id' => $this->product->id, 'title' => 'Archivage annuel', 'description' => 'Internal details',
        ]);
    }

    public function test_unpublished_employee_intervention_is_invisible_to_the_customer(): void
    {
        [$mine, , $headers] = $this->customerWith($this->product);
        $id = $this->create(['customer_ids' => [$mine->id]])->assertCreated()
            ->assertJsonPath('data.is_published', false)->assertJsonPath('data.allow_customer_chat', false)->json('data.id');

        $this->getJson(self::PORTAL.'/interventions', $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::PORTAL."/interventions/{$id}", $headers)->assertNotFound();
    }

    public function test_published_without_chat_is_read_only_for_the_customer(): void
    {
        [$mine, , $headers] = $this->customerWith($this->product);
        $id = $this->create(['customer_ids' => [$mine->id], 'is_published' => true, 'customer_resolution' => 'Archive done.'])
            ->assertCreated()->json('data.id');

        $this->getJson(self::PORTAL.'/interventions', $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_reply', false)->assertJsonPath('data.0.resolution', 'Archive done.');
        $this->postJson(self::PORTAL."/interventions/{$id}/messages", ['body' => 'Thanks'], $headers)->assertForbidden();
        $this->post(self::PORTAL."/interventions/{$id}/attachments", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], $headers + ['Accept' => 'application/json'])->assertForbidden();
        $this->getJson(self::PORTAL."/interventions/{$id}/transitions", $headers)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_published_with_chat_lets_the_customer_reply(): void
    {
        [$mine, , $headers] = $this->customerWith($this->product);
        $id = $this->create(['customer_ids' => [$mine->id], 'is_published' => true, 'allow_customer_chat' => true])
            ->assertCreated()->assertJsonPath('data.customer_can_reply', true)->json('data.id');

        $this->getJson(self::PORTAL."/interventions/{$id}", $headers)->assertOk()->assertJsonPath('data.can_reply', true);
        $this->postJson(self::PORTAL."/interventions/{$id}/messages", ['body' => 'Merci, OK'], $headers)->assertOk();
    }

    public function test_group_intervention_reaches_every_linked_customer_but_never_allows_chat(): void
    {
        [$a, , $headersA] = $this->customerWith($this->product, 'a@example.test');
        [$b, , $headersB] = $this->customerWith($this->product, 'b@example.test');

        $this->create(['customer_ids' => [$a->id, $b->id], 'is_published' => true, 'allow_customer_chat' => true])
            ->assertStatus(422)->assertJsonValidationErrors('allow_customer_chat');

        $id = $this->create(['customer_ids' => [$a->id, $b->id], 'is_published' => true])->assertCreated()->json('data.id');
        $this->getJson(self::PORTAL.'/interventions', $headersA)->assertJsonCount(1, 'data');
        $this->getJson(self::PORTAL.'/interventions', $headersB)->assertJsonCount(1, 'data');

        $this->patchJson(self::API."/interventions/{$id}", ['allow_customer_chat' => true])->assertStatus(422);
        $this->assertFalse(Intervention::find($id)->allow_customer_chat);
    }

    public function test_staff_toggle_visibility_chat_and_resolution_with_patch(): void
    {
        [$mine, , $headers] = $this->customerWith($this->product);
        $id = $this->create(['customer_ids' => [$mine->id]])->json('data.id');

        $this->patchJson(self::API."/interventions/{$id}", ['is_published' => true, 'allow_customer_chat' => true, 'customer_resolution' => 'Done'])
            ->assertOk()->assertJsonPath('data.is_published', true)->assertJsonPath('data.allow_customer_chat', true)
            ->assertJsonPath('data.customer_resolution', 'Done');
        $this->assertNotNull(Intervention::find($id)->published_at);
        $this->getJson(self::PORTAL.'/interventions', $headers)->assertJsonCount(1, 'data');

        $this->patchJson(self::API."/interventions/{$id}", ['is_published' => false])->assertOk();
        $this->getJson(self::PORTAL.'/interventions', $headers)->assertJsonCount(0, 'data');
    }

    public function test_customer_raised_interventions_refuse_visibility_switches(): void
    {
        [, , $headers] = $this->customerWith($this->product);
        $id = $this->postJson(self::PORTAL.'/interventions', [
            'intervention_type_id' => InterventionType::where('code', 'bug')->value('id'), 'product_id' => $this->product->id,
            'title' => 'Bug', 'description' => 'x',
        ], $headers)->assertCreated()->json('data.id');

        $this->patchJson(self::API."/interventions/{$id}", ['allow_customer_chat' => false])->assertStatus(422);
        $this->postJson(self::PORTAL."/interventions/{$id}/messages", ['body' => 'Still there'], $headers)->assertOk();
    }

    public function test_a_module_can_link_a_standalone_product(): void
    {
        $paye = Product::factory()->create(['name' => 'Paye', 'slug' => 'paye-standalone']);
        $this->putJson(self::API."/products/{$this->product->id}/configurator", [
            'modules' => [
                ['code' => 'achat', 'name' => 'Achat'],
                ['code' => 'paye', 'name' => 'Paye', 'is_addon' => true, 'linked_product_id' => $paye->id],
            ],
            'plans' => [
                ['code' => 'basic', 'name' => 'Basic', 'variant_mode' => 'none', 'allow_addons' => false, 'rules' => [['module_code' => 'achat', 'is_required' => true]]],
                ['code' => 'standard', 'name' => 'Standard', 'variant_mode' => 'none', 'allow_addons' => true, 'rules' => [['module_code' => 'achat', 'is_required' => true], ['module_code' => 'paye', 'is_optional' => true]]],
            ],
        ])->assertOk();

        $module = ProductModule::query()->where('product_id', $this->product->id)->where('code', 'paye')->firstOrFail();
        $this->assertSame($paye->id, $module->linked_product_id);
        $this->assertTrue((bool) $paye->fresh()->is_active);

        $paye->delete();
        $this->assertNull($module->fresh()->linked_product_id);
    }
}
