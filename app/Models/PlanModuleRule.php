<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How a module behaves inside one plan: required (auto-included) or optional, and its allowed levels. */
class PlanModuleRule extends Model
{
    protected $fillable = ['plan_id', 'module_id', 'is_required', 'is_optional', 'allowed_levels', 'default_level'];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_optional' => 'boolean',
            'allowed_levels' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductPlan::class, 'plan_id');
    }

    public function module(): BelongsTo
    {
        return $this->belongsTo(ProductModule::class, 'module_id');
    }
}
