<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A functional module (achat, stock...) or an add-on/extension (paye, production_kit...) of a product. */
class ProductModule extends Model
{
    protected $fillable = [
        'product_id', 'code', 'name', 'name_i18n', 'is_addon', 'supported_levels', 'supported_variants',
        'exclusive_group', 'inherit_plan_variant', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'name_i18n' => 'array',
            'is_addon' => 'boolean',
            'supported_levels' => 'array',
            'supported_variants' => 'array',
            'inherit_plan_variant' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(PlanModuleRule::class, 'module_id');
    }
}
