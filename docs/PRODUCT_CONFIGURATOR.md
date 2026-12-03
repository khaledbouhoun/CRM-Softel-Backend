# Product configurator (plans, modules, add-ons)

A product (e.g. GestCom) is no longer one row per sellable combination. It owns:

| Table | Role |
|---|---|
| `product_plans` | Tiers (`basic`, `standard`, `full`). `variant_mode`: `none` / `single` / `multiple` / `all`; `allowed_variants` (e.g. `["A","B"]`); `allow_addons`; `enforce_exclusive_groups`. |
| `product_modules` | Core modules and add-ons (`is_addon`). `supported_levels`, `supported_variants` (null = no variant), `exclusive_group`, `inherit_plan_variant`. |
| `plan_module_rules` | Per plan + module: `is_required` / `is_optional`, `allowed_levels`, `default_level`. A module without a rule is not part of the plan. |
| `prospect_products.plan_id`, `.configuration` | The exact selection of a prospect/customer (nullable: legacy rows keep working). |

## Configuration shape

```json
{ "plan": "standard", "variants": ["A"],
  "modules": [{"code": "stock", "level": "high"}],
  "addons":  [{"code": "importation"}, {"code": "production_kit"}] }
```

The server normalises it (required modules added with their default level, `variants` filled for variant-aware modules and for add-ons that inherit the plan variant) and returns it enriched with names.

## Rules (all data-driven)

* required rules are added automatically; optional ones must be allowed by the plan;
* add-ons go in `addons`, modules in `modules`; plans with `allow_addons=false` refuse add-ons;
* levels must be in the rule's `allowed_levels` (else the module's `supported_levels`; none = no level);
* variants: `none` -> none, `single` -> exactly one, `multiple` -> non-empty subset, `all` -> every variant; variant-aware modules take the plan variants, `inherit_plan_variant` add-ons (Importation) inherit them and refuse an override;
* members of one `exclusive_group` (KIT / EN) cannot be combined when the plan enforces groups (not in Full).

## API

* `GET /api/v1/products[/{id}]` -> `configurator` {has_plans, modules, plans[rules]}.
* `GET|PUT /api/v1/products/{id}/configurator` -> read / replace the whole schema (plans or modules used by a customer configuration cannot be removed: 409; deactivate the plan instead).
* `POST /api/v1/products/{id}/configurator/validate` -> dry run: normalised configuration or 422.
* `POST|PUT /api/v1/prospects`, `PUT /api/v1/prospects/{id}`, `POST /api/v1/prospects/{id}/convert`: `product_configurations: [{product_id, configuration}]`. At conversion, a product that has plans must be configured.
* `GET /api/public/v1/products[/{slug}]` -> `plans`, `modules`; portal `GET /products` -> `configuration`, `plans`, `modules`.

Seed GestCom: `php artisan db:seed --class=GestComConfiguratorSeeder`.
