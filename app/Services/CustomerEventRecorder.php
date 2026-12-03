<?php

namespace App\Services;

use App\Models\CustomerEvent;
use Illuminate\Support\Carbon;

/** Writes entries into the client history register (customer_events). */
class CustomerEventRecorder
{
    /** @param array<string, mixed> $metadata */
    public function record(
        int $prospectId, string $category, string $eventType, string $title, ?string $description = null,
        array $metadata = [], ?string $actor = null, ?string $relatedType = null, ?int $relatedId = null, ?Carbon $occurredAt = null,
    ): CustomerEvent {
        return CustomerEvent::query()->create([
            'prospect_id' => $prospectId, 'category' => $category, 'event_type' => $eventType,
            'title' => mb_substr($title, 0, 200), 'description' => $description,
            'metadata' => $metadata === [] ? null : $metadata, 'actor_name' => $actor,
            'related_type' => $relatedType, 'related_id' => $relatedId, 'occurred_at' => $occurredAt ?? now(),
        ]);
    }
}
