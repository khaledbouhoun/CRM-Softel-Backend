<?php

namespace App\Models;

use App\Enums\ProductRelation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'is_active',
        'pack_id',
        'slug',
        'image_path',
        'gallery',
        'full_description',
        'features',
        'specifications',
        'is_active_on_web',
        'demo_url',
        'title_i18n',
        'summary_i18n',
        'description_i18n',
        'tech_stack_i18n',
        'sort_order',
        'parent_product_id',
        'required_parent_plans',
        'exclusive_group',
        'inherit_parent_variant',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_active_on_web' => 'boolean',
            'gallery' => 'array',
            'features' => 'array',
            'specifications' => 'array',
            'title_i18n' => 'array',
            'summary_i18n' => 'array',
            'description_i18n' => 'array',
            'tech_stack_i18n' => 'array',
            'sort_order' => 'integer',
            'required_parent_plans' => 'array',
            'inherit_parent_variant' => 'boolean',
        ];
    }

    public function prospects(): BelongsToMany
    {
        return $this->belongsToMany(Prospect::class, 'prospect_products')
            ->using(ProspectProduct::class)
            ->withTimestamps();
    }

    public function plans(): HasMany
    {
        return $this->hasMany(ProductPlan::class)->orderBy('sort_order')->orderBy('id');
    }

    public function modules(): HasMany
    {
        return $this->hasMany(ProductModule::class)->orderBy('sort_order')->orderBy('id');
    }

    /** True when the product is sold through configurable plans (see ProductConfigurationService). */
    public function hasPlans(): bool
    {
        return $this->plans()->where('is_active', true)->exists();
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(Pack::class);
    }

    public function parentProduct(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_product_id');
    }

    public function addonProducts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_product_id')->orderBy('sort_order')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Products linked to a prospect/customer (interest and/or ownership, see ProductRelation). */
    public function scopeForProspect(Builder $query, int $prospectId, ProductRelation|string $relation = ProductRelation::Linked): Builder
    {
        $relation = ProductRelation::from($relation instanceof ProductRelation ? $relation->value : $relation);

        return $query->whereHas('prospects', function (Builder $q) use ($prospectId, $relation) {
            $q->where('prospects.id', $prospectId);

            match ($relation) {
                ProductRelation::Owned => $q->whereNotNull('prospect_products.purchased_at'),
                ProductRelation::Interested => $q->whereNull('prospect_products.purchased_at'),
                ProductRelation::Linked => null,
            };
        });
    }

    public function scopeOnWeb(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_active_on_web', true);
    }

    /** Products a demo can be generated for: a fixed demo link is configured. */
    public function scopeWithDemo(Builder $query): Builder
    {
        return $query->whereNotNull('demo_url')->where('demo_url', '!=', '');
    }

    /** Linked to any prospect, soft-deleted prospects included. */
    public function isInUse(): bool
    {
        return ProspectProduct::query()->where('product_id', $this->id)->exists();
    }
}
