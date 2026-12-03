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
        $this->removeLegacyAddonProducts();

        // Paye stays a standalone product (sold alone) and is linked as GestCom's "paye" add-on.
        $paye = Product::query()->firstOrCreate(
            ['slug' => 'paye'],
            ['name' => 'Paye', 'description' => 'Payroll software (standalone or as a GestCom add-on).', 'is_active' => true],
        );
        if (! $paye->is_active) {
            $paye->update(['is_active' => true]);
        }

        $product = Product::query()->firstOrCreate(
            ['name' => 'GestCom'], // internal (staff) name
            ['slug' => 'gestcom', 'description' => 'Commerce management software (purchases, sales, treasury, stock).', 'is_active' => true],
        );

        // Public (website) name is separate from the internal name: "GestCom" for staff, "Commercial Solutions" for clients.
        if (blank($product->title_i18n)) {
            $product->update(['title_i18n' => ['en' => 'Commercial Solutions', 'fr' => 'Solutions Commerciales', 'ar' => 'الحلول التجارية']]);
        }

        app(ProductConfiguratorSchemaService::class)->sync($product, self::schema($paye->id));
    }

    /** Standalone add-on rows from earlier iterations; GestCom's modules/extensions replace them. */
    private function removeLegacyAddonProducts(): void
    {
        $legacy = ['gestcom-stock-high', 'gestcom-tresorerie-high', 'gestcom-production-kit', 'gestcom-production-en'];

        Product::query()->whereIn('slug', $legacy)->get()
            ->reject(fn (Product $p) => $p->isInUse()) // never delete a product linked to a prospect
            ->each(fn (Product $p) => $p->delete());
    }

    /** @return array{modules: list<array<string, mixed>>, plans: list<array<string, mixed>>} */
    public static function schema(?int $payeProductId = null): array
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
            ['code' => 'paye', 'name' => 'Paye', 'name_i18n' => ['en' => 'Payroll', 'fr' => 'Paye', 'ar' => 'الأجور'], 'is_addon' => true, 'linked_product_id' => $payeProductId],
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
