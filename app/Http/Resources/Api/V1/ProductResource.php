<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Product;
use Illuminate\Http\Request;

/** @mixin Product */
class ProductResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'is_active' => $this->is_active,
            'pack_id' => $this->pack_id,
            'pack' => $this->whenLoaded('pack', fn () => $this->pack ? ['id' => $this->pack->id, 'name' => $this->pack->name, 'code' => $this->pack->code] : null),
            'slug' => $this->slug,
            'image_path' => $this->image_path,
            'gallery' => $this->gallery ?? [],
            'full_description' => $this->full_description,
            'features' => $this->features ?? [],
            'specifications' => $this->specifications ?? [],
            'is_active_on_web' => $this->is_active_on_web,
            'demo_url' => $this->demo_url,
            'title_i18n' => $this->title_i18n,
            'summary_i18n' => $this->summary_i18n,
            'description_i18n' => $this->description_i18n,
            'tech_stack_i18n' => $this->tech_stack_i18n,
            'sort_order' => $this->sort_order,
            'parent_product_id' => $this->parent_product_id,
            'required_parent_plans' => $this->required_parent_plans,
            'exclusive_group' => $this->exclusive_group,
            'inherit_parent_variant' => (bool) $this->inherit_parent_variant,
            'prospects_count' => $this->whenCounted('prospects'),
            'configurator' => $this->when($this->relationLoaded('plans'), fn () => ProductConfiguratorPresenter::schema($this->resource)),
            // Present when the product is read through a prospect: the customer's saved plan/variants/modules/add-ons.
            'plan_id' => $this->whenPivotLoaded('prospect_products', fn () => $this->pivot->plan_id),
            'configuration' => $this->whenPivotLoaded('prospect_products', fn () => ProductConfiguratorPresenter::configuration($this->resource, $this->pivot->configuration)),
            'created_at' => $this->iso($this->created_at),
            'updated_at' => $this->iso($this->updated_at),
        ];
    }
}
