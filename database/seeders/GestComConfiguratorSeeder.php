<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Services\ProductConfiguratorSchemaService;
use Illuminate\Database\Seeder;

/**
 * Seeds the GestCom configurator (Basic / Standard A|B / Full + modules + add-ons) purely as data: the same
 * tables describe any other product. Idempotent (upsert by code). Run: php artisan db:seed --class=GestComConfiguratorSeeder
 */
class GestComConfiguratorSeeder extends Seeder
{
    public function run(): void
    {
        $product = Product::query()->firstOrCreate(
            ['name' => 'GestCom'],
            ['slug' => 'gestcom', 'description' => 'Commerce management software (purchases, sales, treasury, stock).', 'is_active' => true],
        );

        app(ProductConfiguratorSchemaService::class)->sync($product, self::schema());

        // Real add-on / extension products linked to GestCom (can also be shown independently in the catalog).
        $addons = [
            ['name' => 'GestCom — Stock High', 'slug' => 'gestcom-stock-high', 'parent_product_id' => $product->id, 'required_parent_plans' => ['standard', 'full'], 'exclusive_group' => null, 'inherit_parent_variant' => false],
            ['name' => 'GestCom — Trésorerie High', 'slug' => 'gestcom-tresorerie-high', 'parent_product_id' => $product->id, 'required_parent_plans' => ['standard', 'full'], 'exclusive_group' => null, 'inherit_parent_variant' => false],
            ['name' => 'GestCom — Importation', 'slug' => 'gestcom-importation', 'parent_product_id' => $product->id, 'required_parent_plans' => ['standard', 'full'], 'exclusive_group' => null, 'inherit_parent_variant' => true],
            ['name' => 'GestCom — Production KIT', 'slug' => 'gestcom-production-kit', 'parent_product_id' => $product->id, 'required_parent_plans' => ['standard', 'full'], 'exclusive_group' => 'production', 'inherit_parent_variant' => false],
            ['name' => 'GestCom — Production EN', 'slug' => 'gestcom-production-en', 'parent_product_id' => $product->id, 'required_parent_plans' => ['standard', 'full'], 'exclusive_group' => 'production', 'inherit_parent_variant' => false],
            ['name' => 'Paye', 'slug' => 'paye', 'parent_product_id' => null, 'required_parent_plans' => null, 'exclusive_group' => null, 'inherit_parent_variant' => false],
        ];

        foreach ($addons as $data) {
            Product::query()->updateOrCreate(['slug' => $data['slug']], $data + ['is_active' => true]);
        }
    }

    /** @return array{modules: list<array<string, mixed>>, plans: list<array<string, mixed>>} */
    public static function schema(): array
    {
        $levels = ['low', 'standard', 'high'];
        $ab = ['A', 'B'];
        $core = fn (string $code, string $fr, string $ar) => [
            'code' => $code, 'name' => ucfirst($code), 'name_i18n' => ['en' => ucfirst($code), 'fr' => $fr, 'ar' => $ar],
            'is_addon' => false, 'supported_levels' => $levels, 'supported_variants' => $ab,
        ];

        $modules = [
            $core('achat', 'Achat', 'المشتريات'),
            $core('vente', 'Vente', 'المبيعات'),
            $core('tresorerie', 'Trésorerie', 'الخزينة'),
            $core('stock', 'Stock', 'المخزون'),
            ['code' => 'paye', 'name' => 'Paye', 'name_i18n' => ['en' => 'Payroll', 'fr' => 'Paye', 'ar' => 'الأجور'], 'is_addon' => true],
            ['code' => 'production_kit', 'name' => 'Production KIT', 'name_i18n' => ['en' => 'Production KIT', 'fr' => 'Production KIT', 'ar' => 'الإنتاج KIT'], 'is_addon' => true, 'exclusive_group' => 'production'],
            ['code' => 'production_en', 'name' => 'Production EN', 'name_i18n' => ['en' => 'Production EN', 'fr' => 'Production EN', 'ar' => 'الإنتاج EN'], 'is_addon' => true, 'exclusive_group' => 'production'],
            ['code' => 'importation', 'name' => 'Importation', 'name_i18n' => ['en' => 'Import', 'fr' => 'Importation', 'ar' => 'الاستيراد'], 'is_addon' => true, 'supported_variants' => $ab, 'inherit_plan_variant' => true],
        ];

        $addons = fn () => array_map(fn ($c) => ['module_code' => $c, 'is_optional' => true], ['paye', 'production_kit', 'production_en', 'importation']);
        $required = fn (array $codes, string $level) => array_map(
            fn ($c) => ['module_code' => $c, 'is_required' => true, 'allowed_levels' => [$level], 'default_level' => $level], $codes,
        );
        $optional = fn (array $codes, string $level) => array_map(
            fn ($c) => ['module_code' => $c, 'is_optional' => true, 'allowed_levels' => [$level], 'default_level' => $level], $codes,
        );

        return [
            'modules' => $modules,
            'plans' => [
                [
                    'code' => 'basic', 'name' => 'Basic', 'variant_mode' => 'none', 'allow_addons' => false,
                    'name_i18n' => ['en' => 'Basic', 'fr' => 'Basic', 'ar' => 'الأساسية'],
                    'rules' => $required(['achat', 'vente', 'tresorerie', 'stock'], 'low'),
                ],
                [
                    'code' => 'standard', 'name' => 'Standard', 'variant_mode' => 'single', 'allowed_variants' => $ab, 'allow_addons' => true,
                    'name_i18n' => ['en' => 'Standard', 'fr' => 'Standard', 'ar' => 'القياسية'],
                    'rules' => [...$required(['achat', 'vente'], 'standard'), ...$optional(['stock', 'tresorerie'], 'high'), ...$addons()],
                ],
                [
                    'code' => 'full', 'name' => 'Full', 'variant_mode' => 'all', 'allowed_variants' => $ab, 'allow_addons' => true,
                    'enforce_exclusive_groups' => false,
                    'name_i18n' => ['en' => 'Full', 'fr' => 'Full', 'ar' => 'الكاملة'],
                    'rules' => [...$required(['achat', 'vente', 'tresorerie', 'stock'], 'high'), ...$addons()],
                ],
            ],
        ];
    }
}
