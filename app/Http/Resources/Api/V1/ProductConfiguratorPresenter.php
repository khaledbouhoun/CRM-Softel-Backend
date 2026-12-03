<?php

namespace App\Http\Resources\Api\V1;

use App\Models\PlanModuleRule;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProductPlan;

/** Serialises the configurator schema of a product (plans, modules, rules) and a customer's saved configuration. */
final class ProductConfiguratorPresenter
{
    private const LOCALES = ['ar', 'fr', 'en'];

    /**
     * @return array{has_plans: bool, modules: list<array<string, mixed>>, plans: list<array<string, mixed>>}
     */
    public static function schema(Product $product, bool $activeOnly = false): array
    {
        $product->loadMissing(['plans.rules.module', 'modules.linkedProduct']);

        $plans = $product->plans->when($activeOnly, fn ($c) => $c->where('is_active', true))->values();

        return [
            'has_plans' => $plans->where('is_active', true)->isNotEmpty(),
            'modules' => $product->modules->map(fn (ProductModule $m) => self::module($m))->values()->all(),
            'plans' => $plans->map(fn (ProductPlan $p) => self::plan($p))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function module(ProductModule $m): array
    {
        return [
            'id' => $m->id, 'code' => $m->code, 'name' => $m->name, 'name_i18n' => self::names($m->name_i18n, $m->name),
            'is_addon' => $m->is_addon, 'supported_levels' => $m->supported_levels ?? [], 'supported_variants' => $m->supported_variants,
            'exclusive_group' => $m->exclusive_group, 'inherit_plan_variant' => $m->inherit_plan_variant, 'sort_order' => $m->sort_order,
            'linked_product_id' => $m->linked_product_id,
            'linked_product' => $m->linked_product_id && $m->linkedProduct
                ? ['id' => $m->linkedProduct->id, 'name' => $m->linkedProduct->name, 'slug' => $m->linkedProduct->slug, 'is_active' => (bool) $m->linkedProduct->is_active]
                : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function plan(ProductPlan $p): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'name_i18n' => self::names($p->name_i18n, $p->name),
            'description' => $p->description, 'variant_mode' => $p->variant_mode, 'allowed_variants' => $p->allowed_variants ?? [],
            'allow_addons' => $p->allow_addons, 'enforce_exclusive_groups' => $p->enforce_exclusive_groups,
            'is_active' => $p->is_active, 'sort_order' => $p->sort_order,
            'rules' => $p->rules->sortBy(fn (PlanModuleRule $r) => $r->module->sort_order)->map(fn (PlanModuleRule $r) => [
                'module_code' => $r->module->code, 'module_id' => $r->module_id,
                'is_required' => $r->is_required, 'is_optional' => $r->is_optional,
                'allowed_levels' => $r->allowed_levels ?? $r->module->supported_levels ?? [], 'default_level' => $r->default_level,
            ])->values()->all(),
        ];
    }

    /**
     * Saved configuration enriched with display names (all locales) for the website / portal / staff app.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    public static function configuration(Product $product, ?array $config): ?array
    {
        if ($config === null) {
            return null;
        }

        $product->loadMissing(['plans', 'modules']);
        $plan = $product->plans->firstWhere('code', $config['plan'] ?? null);
        $modules = $product->modules->keyBy('code');
        $decorate = fn (array $e) => $e + [
            'name' => $modules[$e['code']]->name ?? $e['code'],
            'name_i18n' => self::names($modules[$e['code']]->name_i18n ?? null, $modules[$e['code']]->name ?? $e['code']),
        ];

        return [
            'plan' => $config['plan'] ?? null,
            'plan_name' => $plan?->name ?? ($config['plan'] ?? null),
            'plan_name_i18n' => self::names($plan?->name_i18n, $plan?->name ?? (string) ($config['plan'] ?? '')),
            'variants' => array_values($config['variants'] ?? []),
            'modules' => array_map($decorate, array_values($config['modules'] ?? [])),
            'addons' => array_map($decorate, array_values($config['addons'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $raw
     * @return array<string, string>
     */
    private static function names(?array $raw, string $fallback): array
    {
        $out = [];
        foreach (self::LOCALES as $l) {
            $out[$l] = trim((string) ($raw[$l] ?? '')) !== '' ? (string) $raw[$l] : ((string) ($raw['en'] ?? '') !== '' ? (string) $raw['en'] : $fallback);
        }

        return $out;
    }
}
