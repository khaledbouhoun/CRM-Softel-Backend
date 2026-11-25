<?php

namespace App\Services;

use App\Models\PlanModuleRule;
use App\Models\Product;
use App\Models\ProductPlan;
use App\Models\Prospect;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalises the exact selection ("configuration") of a customer for a configurable product,
 * purely from the plan / module / rule rows of the database (nothing is hardcoded per product).
 *
 * Input shape:
 *   { plan: "standard", variants: ["A"],
 *     modules: [{code, level?, variants?}], addons: [{code, level?, variants?}] }
 *
 * Normalisation: required modules are added with their default level, variants that a module must inherit
 * (or that are implied by the plan) are filled in, and the lists are ordered by module sort order.
 */
class ProductConfigurationService
{
    /**
     * @param  array<string, mixed>  $config
     * @return array{configuration: array<string, mixed>|null, plan: ProductPlan|null, errors: array<string, list<string>>}
     */
    public function check(Product $product, array $config): array
    {
        $errors = [];
        $add = function (string $key, string $message) use (&$errors): void {
            $errors[$key][] = $message;
        };

        $planCode = is_string($config['plan'] ?? null) ? trim($config['plan']) : '';
        $plan = $product->plans()->where('is_active', true)->where('code', $planCode)->with('rules.module')->first();

        if (! $plan) {
            $add('plan', $planCode === '' ? 'A plan is required.' : "The plan \"{$planCode}\" is not available for \"{$product->name}\".");

            return ['configuration' => null, 'plan' => null, 'errors' => $errors];
        }

        $variants = $this->planVariants($plan, $config['variants'] ?? [], $add);
        $rules = $plan->rules->keyBy(fn (PlanModuleRule $r) => $r->module->code);

        $submitted = [];
        foreach (['modules' => false, 'addons' => true] as $list => $isAddon) {
            foreach ((array) ($config[$list] ?? []) as $i => $entry) {
                $code = is_array($entry) ? ($entry['code'] ?? null) : (is_string($entry) ? $entry : null);
                $entry = is_array($entry) ? $entry : ['code' => $code];

                if (! is_string($code) || $code === '') {
                    $add("{$list}.{$i}", 'Each entry needs a module code.');

                    continue;
                }

                $rule = $rules->get($code);
                if (! $rule) {
                    $add("{$list}.{$i}", "\"{$code}\" is not available in the \"{$plan->name}\" plan.");

                    continue;
                }
                if ($rule->module->is_addon !== $isAddon) {
                    $add("{$list}.{$i}", $isAddon ? "\"{$code}\" is a module, not an add-on." : "\"{$code}\" is an add-on and must be sent in \"addons\".");

                    continue;
                }
                if (isset($submitted[$code])) {
                    $add("{$list}.{$i}", "\"{$code}\" is selected twice.");

                    continue;
                }
                $submitted[$code] = $entry;
            }
        }

        // Required modules are always part of the configuration.
        foreach ($rules as $code => $rule) {
            if ($rule->is_required && ! isset($submitted[$code])) {
                $submitted[$code] = ['code' => $code];
            }
        }

        if (! $plan->allow_addons) {
            foreach ($submitted as $code => $_) {
                if ($rules[$code]->module->is_addon) {
                    $add('addons', "The \"{$plan->name}\" plan does not allow add-ons (\"{$code}\").");
                }
            }
        }

        $selected = [];
        foreach ($submitted as $code => $entry) {
            $rule = $rules[$code];
            $module = $rule->module;
            $key = ($module->is_addon ? 'addons' : 'modules').'.'.$code;

            $selected[$code] = [
                'code' => $code,
                'level' => $this->level($rule, $entry['level'] ?? null, $key, $add),
                'variants' => $this->moduleVariants($plan, $rule, $variants, $entry['variants'] ?? null, $key, $add),
                'sort' => $module->sort_order,
                'addon' => $module->is_addon,
            ];
        }

        if ($plan->enforce_exclusive_groups) {
            $groups = [];
            foreach ($selected as $code => $_) {
                if ($group = $rules[$code]->module->exclusive_group) {
                    $groups[$group][] = $code;
                }
            }
            foreach ($groups as $group => $codes) {
                if (count($codes) > 1) {
                    $add('addons', "Only one of ".implode(', ', $codes)." can be selected (group \"{$group}\").");
                }
            }
        }

        if ($errors) {
            return ['configuration' => null, 'plan' => $plan, 'errors' => $errors];
        }

        uasort($selected, fn ($a, $b) => [$a['sort'], $a['code']] <=> [$b['sort'], $b['code']]);
        $strip = fn (array $e) => ['code' => $e['code'], 'level' => $e['level'], 'variants' => $e['variants']];

        return [
            'configuration' => [
                'plan' => $plan->code,
                'variants' => $variants,
                'modules' => array_values(array_map($strip, array_filter($selected, fn ($e) => ! $e['addon']))),
                'addons' => array_values(array_map($strip, array_filter($selected, fn ($e) => $e['addon']))),
            ],
            'plan' => $plan,
            'errors' => [],
        ];
    }

    /**
     * Returns the normalised configuration or throws a 422 ValidationException (errors keyed under $attribute).
     *
     * @param  array<string, mixed>  $config
     * @return array{configuration: array<string, mixed>, plan: ProductPlan}
     */
    public function validated(Product $product, array $config, string $attribute = 'configuration'): array
    {
        $result = $this->check($product, $config);

        if ($result['errors']) {
            $messages = [];
            foreach ($result['errors'] as $key => $list) {
                $messages["{$attribute}.{$key}"] = $list;
            }

            throw ValidationException::withMessages($messages);
        }

        return ['configuration' => $result['configuration'], 'plan' => $result['plan']];
    }

    /**
     * Stores the normalised configuration (and its plan) on the prospect's product link. The product must be linked.
     *
     * @param  list<array{product_id: int|string, configuration: array<string, mixed>}>  $configurations
     */
    public function applyTo(Prospect $prospect, array $configurations): void
    {
        foreach (array_values($configurations) as $i => $item) {
            $product = Product::query()->findOrFail((int) $item['product_id']);

            if (! $prospect->products()->where('products.id', $product->id)->exists()) {
                throw ValidationException::withMessages(["product_configurations.{$i}.product_id" => ['The configured product is not linked to this prospect.']]);
            }

            $result = $this->validated($product, (array) $item['configuration'], "product_configurations.{$i}.configuration");
            $prospect->products()->updateExistingPivot($product->id, [
                'plan_id' => $result['plan']->id,
                'configuration' => $result['configuration'],
            ]);
        }
    }

    /**
     * Enforces cross-product bundle rules (parent plan requirement, exclusive groups, and variant inheritance)
     * across all products currently linked to $prospect.
     */
    public function validateBundle(Prospect $prospect): void
    {
        $products = $prospect->products()->with('parentProduct')->get()->keyBy('id');
        $errors = [];

        foreach ($products as $product) {
            if ($product->parent_product_id === null) {
                continue;
            }

            $parent = $products->get($product->parent_product_id);
            $requiredPlans = array_values(array_filter((array) ($product->required_parent_plans ?? []), 'is_string'));

            if (! $parent) {
                if ($requiredPlans !== [] || $product->inherit_parent_variant) {
                    $parentName = $product->parentProduct?->name ?? '#'.$product->parent_product_id;
                    $errors['product_ids'][] = "\"{$product->name}\" requires \"{$parentName}\" to be selected.";
                }

                continue;
            }

            $parentConfig = (array) ($parent->pivot->configuration ?? []);
            $parentPlan = $parentConfig['plan'] ?? null;

            if ($requiredPlans !== [] && ($parentPlan === null || ! in_array($parentPlan, $requiredPlans, true))) {
                $errors['product_ids'][] = "\"{$product->name}\" requires \"{$parent->name}\" with plan: ".implode(' or ', $requiredPlans).'.';
            }

            if ($product->inherit_parent_variant) {
                $variants = array_values((array) ($parentConfig['variants'] ?? []));
                $existing = (array) ($product->pivot->configuration ?? []);
                $prospect->products()->updateExistingPivot($product->id, [
                    'configuration' => array_merge($existing, ['variants' => $variants]),
                ]);
            }
        }

        $groups = [];
        foreach ($products as $product) {
            if ($product->exclusive_group !== null && $product->exclusive_group !== '') {
                $groups[($product->parent_product_id ?? 0).':'.$product->exclusive_group][] = $product;
            }
        }

        foreach ($groups as $key => $members) {
            if (count($members) <= 1) {
                continue;
            }
            $parentId = $members[0]->parent_product_id;
            $parent = $parentId ? $products->get($parentId) : null;
            $plan = ($parent && $parent->pivot->plan_id) ? ProductPlan::query()->find($parent->pivot->plan_id) : null;

            if ($plan === null || $plan->enforce_exclusive_groups) {
                $group = $members[0]->exclusive_group;
                $names = implode(', ', array_map(fn (Product $p) => $p->name, $members));
                $errors['product_ids'][] = "Only one of {$names} can be selected (group \"{$group}\").";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * A purchased product sold through plans must carry a configuration.
     *
     * @param  list<int>  $productIds
     */
    public function assertPurchasedAreConfigured(Prospect $prospect, array $productIds): void
    {
        $errors = [];
        foreach ($prospect->products()->whereIn('products.id', $productIds)->get() as $product) {
            if ($product->pivot->configuration === null && $product->hasPlans()) {
                $errors["product_configurations.{$product->id}"] = ["\"{$product->name}\" is sold through plans: choose its plan and options before converting."];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return list<string> */
    private function planVariants(ProductPlan $plan, mixed $raw, callable $add): array
    {
        $allowed = array_values(array_map('strval', (array) ($plan->allowed_variants ?? [])));
        $given = array_values(array_unique(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $raw)));
        $given = array_values(array_filter($given, fn ($v) => $v !== ''));

        switch ($plan->variant_mode) {
            case ProductPlan::VARIANT_NONE:
                if ($given !== []) {
                    $add('variants', "The \"{$plan->name}\" plan has no variants.");
                }

                return [];

            case ProductPlan::VARIANT_ALL:
                if ($given === []) {
                    return $allowed;
                }
                if (array_diff($allowed, $given) || array_diff($given, $allowed)) {
                    $add('variants', "The \"{$plan->name}\" plan includes all variants (".implode(', ', $allowed).').');
                }

                return $allowed;

            default: // single | multiple
                if ($given === [] && count($allowed) === 1) {
                    $given = $allowed;
                }
                if ($given === []) {
                    $add('variants', 'A variant is required ('.implode(' or ', $allowed).').');
                } elseif (array_diff($given, $allowed)) {
                    $add('variants', 'Allowed variants: '.implode(', ', $allowed).'.');
                } elseif ($plan->variant_mode === ProductPlan::VARIANT_SINGLE && count($given) > 1) {
                    $add('variants', "The \"{$plan->name}\" plan accepts exactly one variant.");
                }

                return $given;
        }
    }

    private function level(PlanModuleRule $rule, mixed $given, string $key, callable $add): ?string
    {
        $allowed = array_values((array) ($rule->allowed_levels ?? $rule->module->supported_levels ?? []));
        $given = is_string($given) && $given !== '' ? $given : null;

        if ($allowed === []) {
            if ($given !== null) {
                $add($key, "\"{$rule->module->code}\" has no levels.");
            }

            return null;
        }

        $level = $given ?? $rule->default_level ?? (count($allowed) === 1 ? $allowed[0] : null);

        if ($level === null || ! in_array($level, $allowed, true)) {
            $add($key, "\"{$rule->module->code}\" level must be one of: ".implode(', ', $allowed).'.');

            return null;
        }

        return $level;
    }

    /**
     * @param  list<string>  $planVariants
     * @return list<string>
     */
    private function moduleVariants(ProductPlan $plan, PlanModuleRule $rule, array $planVariants, mixed $given, string $key, callable $add): array
    {
        $module = $rule->module;
        $supported = $module->supported_variants;

        // Variant dimension: the plan has variants AND the module is variant-aware (or inherits the plan variant).
        $effective = [];
        if ($planVariants !== []) {
            if ($module->inherit_plan_variant) {
                $effective = $supported === null ? $planVariants : array_values(array_intersect($planVariants, $supported));
            } elseif ($supported !== null) {
                $effective = array_values(array_intersect($planVariants, $supported));
            }
        }

        if ($given !== null && (array) $given !== []) {
            $given = array_values(array_unique(array_map(fn ($v) => strtoupper(trim((string) $v)), (array) $given)));
            sort($given);
            $expected = $effective;
            sort($expected);

            if ($given !== $expected) {
                $add($key, $effective === []
                    ? "\"{$module->code}\" has no variants in this plan."
                    : "\"{$module->code}\" must use the plan variant(s): ".implode(', ', $effective).'.');
            }
        }

        return $effective;
    }
}
