<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ProspectProduct extends Pivot
{
    protected $table = 'prospect_products';

    public $incrementing = true;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['configuration' => 'array'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ProductPlan::class, 'plan_id');
    }
}
