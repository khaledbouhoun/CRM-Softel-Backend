<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry of a client's persistent history register (see CustomerEventRecorder / CustomerTimelineService). */
class CustomerEvent extends Model
{
    public const CATEGORIES = ['quota_change', 'conversion', 'billing', 'product_config', 'portal', 'trial', 'appointment', 'intervention', 'stage_change', 'activity', 'note'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'occurred_at' => LocalDateTime::class, 'related_id' => 'integer'];
    }

    public function prospect(): BelongsTo
    {
        return $this->belongsTo(Prospect::class)->withTrashed();
    }
}
