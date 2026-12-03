<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A tier of a product (Basic / Standard / Full...) with its variant and add-on parameters. */
class ProductPlan extends Model
{
    public const VARIANT_NONE = 'none';

    public const VARIANT_SINGLE = 'single';

    public const VARIANT_MULTIPLE = 'multiple';

    public const VARIANT_ALL = 'all';

    public const VARIANT_MODES = [self::VARIANT_NONE, self::VARIANT_SINGLE, self::VARIANT_MULTIPLE, self::VARIANT_ALL];

    protected $fillable = [
        'product_id', 'code', 'name', 'name_i18n', 'description', 'description_i18n', 'variant_mode',
        'allowed_variants', 'allow_addons', 'enforce_exclusive_groups', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'name_i18n' => 'array',
            'description_i18n' => 'array',
            'allowed_variants' => 'array',
            'allow_addons' => 'boolean',
            'enforce_exclusive_groups' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(PlanModuleRule::class, 'plan_id');
    }
}
