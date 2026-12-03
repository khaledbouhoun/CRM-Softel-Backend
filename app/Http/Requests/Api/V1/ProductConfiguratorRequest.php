<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ProductPlan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Full replacement of a product's configurator schema: modules (with add-ons), plans and their module rules. */
class ProductConfiguratorRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $code = ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/'];
        $i18n = ['sometimes', 'nullable', 'array:ar,fr,en'];

        return [
            'modules' => ['required', 'array', 'max:100'],
            'modules.*.code' => [...$code, 'distinct'],
            'modules.*.name' => ['required', 'string', 'max:150'],
            'modules.*.name_i18n' => $i18n,
            'modules.*.name_i18n.*' => ['nullable', 'string', 'max:150'],
            'modules.*.is_addon' => ['sometimes', 'boolean'],
            'modules.*.supported_levels' => ['sometimes', 'nullable', 'array', 'max:10'],
            'modules.*.supported_levels.*' => ['string', 'max:30'],
            'modules.*.supported_variants' => ['sometimes', 'nullable', 'array', 'max:10'],
            'modules.*.supported_variants.*' => ['string', 'max:10'],
            'modules.*.exclusive_group' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:/^[a-z][a-z0-9_]*$/'],
            'modules.*.inherit_plan_variant' => ['sometimes', 'boolean'],
            'modules.*.linked_product_id' => ['sometimes', 'nullable', 'integer', 'exists:products,id'],
            'modules.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],

            'plans' => ['required', 'array', 'max:50'],
            'plans.*.code' => [...$code, 'distinct'],
            'plans.*.name' => ['required', 'string', 'max:150'],
            'plans.*.name_i18n' => $i18n,
            'plans.*.name_i18n.*' => ['nullable', 'string', 'max:150'],
            'plans.*.description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'plans.*.variant_mode' => ['required', Rule::in(ProductPlan::VARIANT_MODES)],
            'plans.*.allowed_variants' => ['sometimes', 'nullable', 'array', 'max:10'],
            'plans.*.allowed_variants.*' => ['string', 'max:10'],
            'plans.*.allow_addons' => ['sometimes', 'boolean'],
            'plans.*.enforce_exclusive_groups' => ['sometimes', 'boolean'],
            'plans.*.is_active' => ['sometimes', 'boolean'],
            'plans.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'plans.*.rules' => ['sometimes', 'array', 'max:100'],
            'plans.*.rules.*.module_code' => ['required', 'string'],
            'plans.*.rules.*.is_required' => ['sometimes', 'boolean'],
            'plans.*.rules.*.is_optional' => ['sometimes', 'boolean'],
            'plans.*.rules.*.allowed_levels' => ['sometimes', 'nullable', 'array', 'max:10'],
            'plans.*.rules.*.allowed_levels.*' => ['string', 'max:30'],
            'plans.*.rules.*.default_level' => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $rawModules = (array) $this->input('modules', []);
            foreach ($rawModules as $mi => $mod) {
                $levels = (array) ($mod['supported_levels'] ?? []);
                if (count($levels) !== count(array_unique($levels))) {
                    $v->errors()->add("modules.{$mi}.supported_levels", 'Supported levels must be unique within a module.');
                }
                $variants = (array) ($mod['supported_variants'] ?? []);
                if (count($variants) !== count(array_unique($variants))) {
                    $v->errors()->add("modules.{$mi}.supported_variants", 'Supported variants must be unique within a module.');
                }
            }

            $modules = collect($rawModules)->keyBy('code');

            foreach ((array) $this->input('plans', []) as $pi => $plan) {
                $allowedVariants = (array) ($plan['allowed_variants'] ?? []);
                if (count($allowedVariants) !== count(array_unique($allowedVariants))) {
                    $v->errors()->add("plans.{$pi}.allowed_variants", 'Allowed variants must be unique within a plan.');
                }

                $mode = $plan['variant_mode'] ?? ProductPlan::VARIANT_NONE;
                if ($mode !== ProductPlan::VARIANT_NONE && empty($plan['allowed_variants'])) {
                    $v->errors()->add("plans.{$pi}.allowed_variants", 'Variants are required when the plan has a variant mode.');
                }

                $seenCodes = [];
                foreach ((array) ($plan['rules'] ?? []) as $ri => $rule) {
                    $ruleCode = $rule['module_code'] ?? null;
                    if (is_string($ruleCode)) {
                        if (isset($seenCodes[$ruleCode])) {
                            $v->errors()->add("plans.{$pi}.rules.{$ri}.module_code", 'Each module can only appear once per plan.');
                        }
                        $seenCodes[$ruleCode] = true;
                    }
                    $module = $modules->get($ruleCode);
                    if (! $module) {
                        $v->errors()->add("plans.{$pi}.rules.{$ri}.module_code", 'Unknown module code.');

                        continue;
                    }
                    if (! empty($rule['is_required']) && ! empty($rule['is_optional'])) {
                        $v->errors()->add("plans.{$pi}.rules.{$ri}.is_required", 'A module cannot be both required and optional.');
                    }
                    $levels = $rule['allowed_levels'] ?? $module['supported_levels'] ?? [];
                    if (! empty($rule['default_level']) && ! in_array($rule['default_level'], (array) $levels, true)) {
                        $v->errors()->add("plans.{$pi}.rules.{$ri}.default_level", 'The default level must be one of the allowed levels.');
                    }
                    if (! empty($module['supported_levels']) && array_diff((array) ($rule['allowed_levels'] ?? []), $module['supported_levels'])) {
                        $v->errors()->add("plans.{$pi}.rules.{$ri}.allowed_levels", 'Levels must be supported by the module.');
                    }
                }
            }
        });
    }
}
