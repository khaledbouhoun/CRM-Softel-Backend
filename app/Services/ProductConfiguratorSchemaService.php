<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProductModule;
use App\Models\ProductPlan;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Replaces a product's modules / plans / rules in one transaction (upsert by code; removals refused when in use). */
class ProductConfiguratorSchemaService
{
    /** @param  array{modules: list<array<string, mixed>>, plans: list<array<string, mixed>>}  $data */
    public function sync(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $moduleCodes = array_column($data['modules'], 'code');
            $planCodes = array_column($data['plans'], 'code');

            $this->assertRemovable($product, $moduleCodes, $planCodes);

            ProductModule::query()->where('product_id', $product->id)->whereNotIn('code', $moduleCodes)->delete();
            ProductPlan::query()->where('product_id', $product->id)->whereNotIn('code', $planCodes)->delete();

            $modules = [];
            foreach (array_values($data['modules']) as $i => $m) {
                $modules[$m['code']] = ProductModule::query()->updateOrCreate(
                    ['product_id' => $product->id, 'code' => $m['code']],
                    [
                        'name' => $m['name'], 'name_i18n' => $m['name_i18n'] ?? null,
                        'is_addon' => (bool) ($m['is_addon'] ?? false),
                        'supported_levels' => $this->listOrNull($m['supported_levels'] ?? null),
                        'supported_variants' => $this->listOrNull($m['supported_variants'] ?? null),
                        'exclusive_group' => $m['exclusive_group'] ?? null,
                        'inherit_plan_variant' => (bool) ($m['inherit_plan_variant'] ?? false),
                        // A product cannot be its own add-on.
                        'linked_product_id' => ! empty($m['linked_product_id']) && (int) $m['linked_product_id'] !== $product->id ? (int) $m['linked_product_id'] : null,
                        'sort_order' => $m['sort_order'] ?? $i,
                    ],
                );
            }

            foreach (array_values($data['plans']) as $i => $p) {
                $plan = ProductPlan::query()->updateOrCreate(
                    ['product_id' => $product->id, 'code' => $p['code']],
                    [
                        'name' => $p['name'], 'name_i18n' => $p['name_i18n'] ?? null, 'description' => $p['description'] ?? null,
                        'variant_mode' => $p['variant_mode'],
                        'allowed_variants' => $this->listOrNull($p['allowed_variants'] ?? null),
                        'allow_addons' => (bool) ($p['allow_addons'] ?? true),
                        'enforce_exclusive_groups' => (bool) ($p['enforce_exclusive_groups'] ?? true),
                        'is_active' => (bool) ($p['is_active'] ?? true),
                        'sort_order' => $p['sort_order'] ?? $i,
                    ],
                );

                $keep = [];
                foreach ($p['rules'] ?? [] as $r) {
                    $module = $modules[$r['module_code']];
                    $required = (bool) ($r['is_required'] ?? false);
                    $plan->rules()->updateOrCreate(['module_id' => $module->id], [
                        'is_required' => $required,
                        'is_optional' => $required ? false : (bool) ($r['is_optional'] ?? true),
                        'allowed_levels' => $this->listOrNull($r['allowed_levels'] ?? null),
                        'default_level' => $r['default_level'] ?? null,
                    ]);
                    $keep[] = $module->id;
                }
                $plan->rules()->whereNotIn('module_id', $keep)->delete();
            }

            return $product->unsetRelations()->load(['plans.rules.module', 'modules']);
        });
    }

    /**
     * @param  list<string>  $moduleCodes
     * @param  list<string>  $planCodes
     */
    private function assertRemovable(Product $product, array $moduleCodes, array $planCodes): void
    {
        $configs = DB::table('prospect_products')->where('product_id', $product->id)->whereNotNull('configuration')->get(['plan_id', 'configuration']);

        $removedPlans = $product->plans()->whereNotIn('code', $planCodes)->pluck('id')->all();
        if ($removedPlans && $configs->whereIn('plan_id', $removedPlans)->isNotEmpty()) {
            throw BusinessRuleException::resourceInUse('A plan used by a customer configuration cannot be removed. Deactivate it instead (is_active=false).');
        }

        $removedModules = $product->modules()->whereNotIn('code', $moduleCodes)->pluck('code')->all();
        if ($removedModules) {
            foreach ($configs as $row) {
                $c = json_decode((string) $row->configuration, true) ?: [];
                $used = array_column(array_merge($c['modules'] ?? [], $c['addons'] ?? []), 'code');
                if (array_intersect($used, $removedModules)) {
                    throw BusinessRuleException::resourceInUse('A module used by a customer configuration cannot be removed.');
                }
            }
        }
    }

    /** @return list<string>|null */
    private function listOrNull(mixed $value): ?array
    {
        $list = array_values(array_filter(Arr::wrap($value), fn ($v) => $v !== null && $v !== ''));

        return $list === [] ? null : array_map('strval', $list);
    }
}
