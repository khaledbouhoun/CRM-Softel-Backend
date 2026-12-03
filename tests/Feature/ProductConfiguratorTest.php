<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductModule;
use App\Models\Prospect;
use App\Services\ProductConfigurationService;
use Database\Seeders\GestComConfiguratorSeeder;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class ProductConfiguratorTest extends TestCase
{
    use CreatesPortalFixtures;

    private Product $gestcom;

    private ProductConfigurationService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->seed(GestComConfiguratorSeeder::class);
        $this->gestcom = Product::query()->where('name', 'GestCom')->firstOrFail();
        $this->gestcom->update(['is_active_on_web' => true]);
        $this->svc = app(ProductConfigurationService::class);
    }

    /** @param  array<string, mixed>  $config */
    private function errors(array $config): array
    {
        return $this->svc->check($this->gestcom, $config)['errors'];
    }

    /** @param  array<string, mixed>  $config */
    private function ok(array $config): array
    {
        $r = $this->svc->check($this->gestcom, $config);
        $this->assertSame([], $r['errors'], json_encode($r['errors']));

        return $r['configuration'];
    }

    private function codes(array $entries): array
    {
        return array_column($entries, 'code');
    }

    private function entry(array $c, string $key, string $code): array
    {
        return collect($c[$key])->firstWhere('code', $code);
    }

    // ---- Basic

    public function test_basic_adds_the_four_core_modules_in_low_level(): void
    {
        $c = $this->ok(['plan' => 'basic']);

        $this->assertSame(['achat', 'vente', 'tresorerie', 'stock'], $this->codes($c['modules']));
        $this->assertSame(['low'], array_values(array_unique(array_column($c['modules'], 'level'))));
        $this->assertSame([], $c['variants']);
        $this->assertSame([], $c['addons']);
        foreach ($c['modules'] as $m) {
            $this->assertSame([], $m['variants']);
        }
    }

    public function test_basic_rejects_variants_addons_and_other_levels(): void
    {
        $this->assertArrayHasKey('variants', $this->errors(['plan' => 'basic', 'variants' => ['A']]));
        $this->assertNotEmpty($this->errors(['plan' => 'basic', 'addons' => [['code' => 'paye']]]));
        $this->assertNotEmpty($this->errors(['plan' => 'basic', 'modules' => [['code' => 'stock', 'level' => 'high']]]));
    }

    // ---- Standard A / B

    public function test_standard_requires_exactly_one_known_variant(): void
    {
        $this->assertArrayHasKey('variants', $this->errors(['plan' => 'standard']));
        $this->assertArrayHasKey('variants', $this->errors(['plan' => 'standard', 'variants' => ['A', 'B']]));
        $this->assertArrayHasKey('variants', $this->errors(['plan' => 'standard', 'variants' => ['C']]));
    }

    public static function variants(): array
    {
        return ['A' => ['A'], 'B' => ['B']];
    }

    #[DataProvider('variants')]
    public function test_standard_minimal_has_required_modules_matching_the_variant(string $v): void
    {
        $c = $this->ok(['plan' => 'standard', 'variants' => [$v]]);

        $this->assertSame([$v], $c['variants']);
        $this->assertSame(['achat', 'vente'], $this->codes($c['modules']));
        foreach ($c['modules'] as $m) {
            $this->assertSame([$v], $m['variants']);
            $this->assertSame('standard', $m['level']);
        }
    }

    #[DataProvider('variants')]
    public function test_standard_allows_stock_and_or_tresorerie_in_high_mode(string $v): void
    {
        $both = $this->ok(['plan' => 'standard', 'variants' => [$v], 'modules' => [['code' => 'stock'], ['code' => 'tresorerie']]]);
        $this->assertEqualsCanonicalizing(['achat', 'vente', 'stock', 'tresorerie'], $this->codes($both['modules']));
        $this->assertSame('high', $this->entry($both, 'modules', 'stock')['level']);
        $this->assertSame([$v], $this->entry($both, 'modules', 'tresorerie')['variants']);

        $stock = $this->ok(['plan' => 'standard', 'variants' => [$v], 'modules' => [['code' => 'stock']]]);
        $this->assertSame(['achat', 'vente', 'stock'], $this->codes($stock['modules']));

        $treso = $this->ok(['plan' => 'standard', 'variants' => [$v], 'modules' => [['code' => 'tresorerie', 'level' => 'high']]]);
        $this->assertSame(['achat', 'vente', 'tresorerie'], $this->codes($treso['modules']));
    }

    public function test_standard_optional_modules_only_accept_high_level_and_matching_variant(): void
    {
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'stock', 'level' => 'low']]]));
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'stock', 'variants' => ['B']]]]));
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'unknown']]]));
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'stock'], ['code' => 'stock']]]));
    }

    public function test_standard_addons_paye_production_and_importation_inheritance(): void
    {
        $c = $this->ok(['plan' => 'standard', 'variants' => ['B'], 'addons' => [['code' => 'paye'], ['code' => 'production_kit'], ['code' => 'importation']]]);
        $this->assertSame(['paye', 'production_kit', 'importation'], $this->codes($c['addons']));
        $this->assertSame(['B'], $this->entry($c, 'addons', 'importation')['variants']);
        $this->assertSame([], $this->entry($c, 'addons', 'paye')['variants']);

        $a = $this->ok(['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'production_en'], ['code' => 'importation']]]);
        $this->assertSame(['A'], $this->entry($a, 'addons', 'importation')['variants']);
    }

    public function test_standard_production_kit_and_en_are_mutually_exclusive(): void
    {
        $e = $this->errors(['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'production_kit'], ['code' => 'production_en']]]);
        $this->assertArrayHasKey('addons', $e);
    }

    public function test_importation_cannot_override_the_inherited_variant(): void
    {
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'importation', 'variants' => ['B']]]]));
        $this->assertSame([], $this->errors(['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'importation', 'variants' => ['A']]]]));
    }

    public function test_addons_must_be_sent_in_the_addons_list(): void
    {
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'paye']]]));
        $this->assertNotEmpty($this->errors(['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'stock']]]));
    }

    // ---- Full

    public function test_full_takes_both_variants_all_core_modules_high_and_any_addons(): void
    {
        $c = $this->ok(['plan' => 'full', 'addons' => [['code' => 'production_kit'], ['code' => 'production_en'], ['code' => 'importation'], ['code' => 'paye']]]);

        $this->assertSame(['A', 'B'], $c['variants']);
        $this->assertSame(['achat', 'vente', 'tresorerie', 'stock'], $this->codes($c['modules']));
        foreach ($c['modules'] as $m) {
            $this->assertSame('high', $m['level']);
            $this->assertSame(['A', 'B'], $m['variants']);
        }
        $this->assertSame(['A', 'B'], $this->entry($c, 'addons', 'importation')['variants']);
        $this->assertCount(4, $c['addons']);
    }

    public function test_full_rejects_a_partial_variant_selection(): void
    {
        $this->assertArrayHasKey('variants', $this->errors(['plan' => 'full', 'variants' => ['A']]));
        $this->assertSame([], $this->errors(['plan' => 'full', 'variants' => ['A', 'B']]));
    }

    public function test_unknown_or_missing_plan_is_rejected(): void
    {
        $this->assertArrayHasKey('plan', $this->errors([]));
        $this->assertArrayHasKey('plan', $this->errors(['plan' => 'gold']));
    }

    public function test_validated_throws_a_validation_exception(): void
    {
        $this->expectException(ValidationException::class);
        $this->svc->validated($this->gestcom, ['plan' => 'standard']);
    }

    // ---- API

    public function test_product_endpoints_expose_the_configurator_schema(): void
    {
        $this->getJson(self::API."/products/{$this->gestcom->id}")->assertOk()
            ->assertJsonPath('data.configurator.has_plans', true)
            ->assertJsonPath('data.configurator.plans.0.code', 'basic')
            ->assertJsonPath('data.configurator.plans.1.variant_mode', 'single')
            ->assertJsonCount(8, 'data.configurator.modules');

        $this->getJson(self::API."/products/{$this->gestcom->id}/configurator")->assertOk()->assertJsonCount(3, 'data.plans');
    }

    public function test_validate_endpoint_normalises_a_configuration(): void
    {
        $this->postJson(self::API."/products/{$this->gestcom->id}/configurator/validate", ['configuration' => ['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'importation']]]])
            ->assertOk()->assertJsonPath('data.addons.0.variants.0', 'A')->assertJsonPath('data.plan_name', 'Standard');

        $this->postJson(self::API."/products/{$this->gestcom->id}/configurator/validate", ['configuration' => ['plan' => 'standard']])->assertStatus(422);
    }

    public function test_schema_can_be_edited_and_plans_in_use_are_protected(): void
    {
        $schema = GestComConfiguratorSeeder::schema();
        $schema['plans'][0]['name'] = 'Basic Renamed';
        $this->putJson(self::API."/products/{$this->gestcom->id}/configurator", $schema)->assertOk()->assertJsonPath('data.plans.0.name', 'Basic Renamed');

        $bad = $schema;
        $bad['plans'][0]['rules'][0]['module_code'] = 'nope';
        $this->putJson(self::API."/products/{$this->gestcom->id}/configurator", $bad)->assertStatus(422);

        $prospect = $this->postJson(self::API.'/prospects', [
            'name' => 'Atlas', 'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'basic']]],
        ])->assertCreated()->json('data');
        $this->assertSame('basic', $prospect['products'][0]['configuration']['plan']);

        $without = $schema;
        $without['plans'] = array_slice($schema['plans'], 1);
        $this->putJson(self::API."/products/{$this->gestcom->id}/configurator", $without)->assertStatus(409);
    }

    public function test_prospect_stores_and_returns_its_exact_configuration(): void
    {
        $id = $this->postJson(self::API.'/prospects', [
            'name' => 'Atlas', 'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => [
                'plan' => 'standard', 'variants' => ['A'], 'modules' => [['code' => 'stock']], 'addons' => [['code' => 'importation']],
            ]]],
        ])->assertCreated()->assertJsonPath('data.products.0.configuration.variants.0', 'A')->json('data.id');

        $this->assertNotNull(Prospect::find($id)->products()->first()->pivot->plan_id);

        $this->putJson(self::API."/prospects/{$id}", [
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'full']]],
        ])->assertOk()->assertJsonPath('data.products.0.configuration.plan', 'full');
    }

    public function test_invalid_configurations_are_rejected_with_a_validation_error(): void
    {
        $this->postJson(self::API.'/prospects', [
            'name' => 'Atlas', 'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'production_kit'], ['code' => 'production_en']]]]],
        ])->assertStatus(422)->assertJsonValidationErrors('product_configurations');

        // A configured product must be part of product_ids.
        $this->postJson(self::API.'/prospects', [
            'name' => 'Atlas', 'product_ids' => [],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'basic']]],
        ])->assertStatus(422);
    }

    public function test_conversion_requires_and_stores_the_configuration(): void
    {
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();

        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 1, 'dossiers_count' => 1, 'product_ids' => [$this->gestcom->id]])
            ->assertStatus(422)->assertJsonValidationErrors('product_configurations.'.$this->gestcom->id);

        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 1, 'dossiers_count' => 1,
            'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'standard', 'variants' => ['B'], 'modules' => [['code' => 'tresorerie']]]]],
        ])->assertOk();

        $this->getJson(self::API."/customers/{$prospect->id}")->assertOk()
            ->assertJsonPath('data.products.0.configuration.variants.0', 'B')
            ->assertJsonPath('data.products.0.configuration.modules.2.code', 'tresorerie');
    }

    public function test_staff_can_reconfigure_a_converted_customer_at_any_time(): void
    {
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();
        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 1, 'dossiers_count' => 1,
            'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'basic']]],
        ])->assertOk();

        // The customer upgrades to Full with extensions: same endpoint, no conversion guard.
        $this->putJson(self::API."/prospects/{$prospect->id}", [
            'product_ids' => [$this->gestcom->id],
            'product_configurations' => [['product_id' => $this->gestcom->id, 'configuration' => ['plan' => 'full', 'addons' => [['code' => 'paye'], ['code' => 'importation']]]]],
        ])->assertOk();

        $this->getJson(self::API."/customers/{$prospect->id}")->assertOk()
            ->assertJsonPath('data.products.0.configuration.plan', 'full')
            ->assertJsonPath('data.products.0.configuration.addons.0.code', 'paye')
            ->assertJsonPath('data.products.0.configuration.addons.1.variants.1', 'B');
        $this->assertNotNull($prospect->fresh()->converted_at);
    }

    public function test_product_added_to_a_customer_after_conversion_counts_as_purchased(): void
    {
        $plain = Product::factory()->create();
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();
        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 1, 'dossiers_count' => 1, 'product_ids' => [$plain->id]])->assertOk();

        $this->putJson(self::API."/prospects/{$prospect->id}", ['product_ids' => [$plain->id, $this->gestcom->id]])->assertOk();

        $this->assertNotNull($prospect->products()->where('products.id', $this->gestcom->id)->first()->pivot->purchased_at);
    }

    public function test_gestcom_has_an_internal_name_and_a_different_public_title(): void
    {
        $this->assertSame('GestCom', $this->gestcom->name);
        $this->assertSame('Commercial Solutions', $this->gestcom->title_i18n['en']);
        $this->assertSame('Solutions Commerciales', $this->gestcom->title_i18n['fr']);
        $this->assertSame(0, Product::query()->whereIn('slug', ['gestcom-stock-high', 'gestcom-tresorerie-high', 'gestcom-production-kit', 'gestcom-production-en'])->count());
        // Paye is kept as a standalone product and linked as GestCom's add-on.
        $paye = Product::query()->where('slug', 'paye')->firstOrFail();
        $this->assertTrue((bool) $paye->is_active);
        $this->assertSame($paye->id, ProductModule::query()->where('code', 'paye')->value('linked_product_id'));

        $this->getJson('/api/public/v1/products/gestcom')->assertOk()->assertJsonPath('data.title.en', 'Commercial Solutions');
    }

    public function test_products_without_plans_are_unaffected(): void
    {
        $plain = Product::factory()->create();
        $prospect = Prospect::factory()->inStage($this->demoStage)->create();

        $this->postJson(self::API."/prospects/{$prospect->id}/convert", ['workstations_count' => 1, 'dossiers_count' => 1, 'product_ids' => [$plain->id]])->assertOk();
    }

    // ---- Public + portal

    public function test_public_catalogue_lists_plans_and_modules(): void
    {
        $this->getJson('/api/public/v1/products')->assertOk()
            ->assertJsonPath('data.0.plans.0.code', 'basic')
            ->assertJsonPath('data.0.plans.2.variant_mode', 'all')
            ->assertJsonCount(8, 'data.0.modules');

        $this->getJson('/api/public/v1/products/gestcom')->assertOk()->assertJsonPath('data.plans.1.code', 'standard');
    }

    public function test_portal_shows_the_exact_licence_of_the_customer(): void
    {
        [$prospect, , $headers] = $this->customerWith($this->gestcom);
        app(ProductConfigurationService::class)->applyTo($prospect, [[
            'product_id' => $this->gestcom->id,
            'configuration' => ['plan' => 'standard', 'variants' => ['A'], 'addons' => [['code' => 'importation'], ['code' => 'paye']]],
        ]]);

        $this->getJson(self::PORTAL.'/products', $headers)->assertOk()
            ->assertJsonPath('data.0.configuration.plan', 'standard')
            ->assertJsonPath('data.0.configuration.plan_name', 'Standard')
            ->assertJsonPath('data.0.configuration.variants.0', 'A')
            ->assertJsonPath('data.0.configuration.addons.0.code', 'paye')
            ->assertJsonPath('data.0.configuration.addons.1.variants.0', 'A');
    }
}
