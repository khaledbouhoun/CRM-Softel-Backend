<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Appointment;
use App\Models\CustomerEvent;
use App\Models\Intervention;
use App\Models\Prospect;
use App\Models\ProspectStageHistory;
use App\Models\Trial;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One chronological feed of everything that happened for a client: the persistent register
 * (customer_events) plus stage changes, activities, interventions, appointments and trials.
 * Every item has the same shape: id, source, category, event_type, title, description, metadata,
 * actor_name, occurred_at, related_id, related_route_hint.
 */
class CustomerTimelineService
{
    /** Per-source cap: keeps the feed bounded for very old customers. */
    private const SOURCE_LIMIT = 500;

    /** @return Collection<int, array<string, mixed>> sorted occurred_at DESC, id DESC */
    public function feed(Prospect $prospect, ?string $category = null): Collection
    {
        $wants = fn (string ...$categories) => $category === null || in_array($category, $categories, true);
        $items = collect();

        $items = $items->concat(CustomerEvent::query()->where('prospect_id', $prospect->id)
            ->when($category, fn ($q, $c) => $q->where('category', $c))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::SOURCE_LIMIT)->get()
            ->map(fn (CustomerEvent $e) => $this->item('event', $e->id, $e->category, $e->event_type, $e->title, $e->description, $e->metadata ?? [],
                $e->actor_name, $e->occurred_at, $e->related_id, $this->routeHint($e->category, $e->related_type, $e->related_id, $prospect->id))));

        if ($wants('stage_change')) {
            $items = $items->concat(ProspectStageHistory::query()->with(['fromStage', 'toStage', 'lossReason'])->where('prospect_id', $prospect->id)
                ->orderByDesc('changed_at')->limit(self::SOURCE_LIMIT)->get()
                ->map(fn (ProspectStageHistory $h) => $this->item('stage_history', $h->id, 'stage_change', 'stage_changed',
                    trim(($h->fromStage?->name ? $h->fromStage->name.' → ' : '').($h->toStage?->name ?? '')), $h->loss_note,
                    array_filter(['from_stage' => $h->fromStage?->name, 'to_stage' => $h->toStage?->name, 'loss_reason' => $h->lossReason?->name]),
                    null, $h->changed_at, $h->id, null)));
        }

        if ($wants('activity')) {
            $items = $items->concat(Activity::query()->where('prospect_id', $prospect->id)
                ->orderByDesc('activity_at')->limit(self::SOURCE_LIMIT)->get()
                ->map(fn (Activity $a) => $this->item('activity', $a->id, 'activity', 'activity_'.($a->type?->value ?? 'note'),
                    $a->title ?: ucfirst((string) ($a->type?->value ?? 'activity')), $a->description,
                    array_filter(['type' => $a->type?->value, 'outcome' => $a->outcome]), null, $a->activity_at, $a->id, null)));
        }

        if ($wants('intervention')) {
            $interventions = Intervention::query()->with(['type', 'status'])
                ->where(fn ($q) => $q->where('prospect_id', $prospect->id)->orWhereHas('customers', fn ($c) => $c->where('prospects.id', $prospect->id)))
                ->orderByDesc('id')->limit(self::SOURCE_LIMIT)->get();
            foreach ($interventions as $i) {
                $meta = array_filter(['reference' => $i->reference, 'type' => $i->type?->name, 'type_color' => $i->type?->color, 'status' => $i->status?->name]);
                $items->push($this->item('intervention', $i->id, 'intervention', 'intervention_created', $i->title, $i->description, $meta,
                    $i->assigned_employee, $i->created_at, $i->id, "/after-sales/{$i->id}"));
                if ($i->closed_at) {
                    $items->push($this->item('intervention_closed', $i->id, 'intervention', 'intervention_closed', $i->title, $i->consultation_note, $meta,
                        $i->assigned_employee, $i->closed_at, $i->id, "/after-sales/{$i->id}"));
                }
            }
        }

        if ($wants('appointment')) {
            $items = $items->concat(Appointment::query()->with('type')->where('prospect_id', $prospect->id)
                ->orderByDesc('starts_at')->limit(self::SOURCE_LIMIT)->get()
                ->map(fn (Appointment $a) => $this->item('appointment', $a->id, 'appointment', 'appointment_'.$a->status,
                    $a->title ?: ($a->type?->name ?? 'Appointment'), $a->outcome,
                    array_filter(['type' => $a->type?->name, 'group' => $a->type?->group, 'status' => $a->status, 'ends_at' => $a->ends_at?->toIso8601String()]),
                    $a->assigned_employee, $a->starts_at, $a->id, '/calendar')));
        }

        if ($wants('trial')) {
            foreach (Trial::query()->with('product')->where('prospect_id', $prospect->id)->orderByDesc('starts_at')->limit(self::SOURCE_LIMIT)->get() as $t) {
                $meta = array_filter(['product' => $t->product?->name, 'ends_at' => $t->ends_at?->toIso8601String()]);
                $items->push($this->item('trial', $t->id, 'trial', 'trial_activated', 'Demo: '.($t->product?->name ?? ''), $t->internal_notes, $meta, $t->created_by, $t->starts_at, $t->id, null));
                if ($t->revoked_at) {
                    $items->push($this->item('trial_revoked', $t->id, 'trial', 'trial_revoked', 'Demo revoked: '.($t->product?->name ?? ''), null, $meta, null, $t->revoked_at, $t->id, null));
                }
            }
        }

        return $items->sort(function (array $a, array $b) {
            return [$b['occurred_at'] ?? '', $b['id']] <=> [$a['occurred_at'] ?? '', $a['id']];
        })->values();
    }

    /** @param array<string, mixed> $metadata */
    private function item(string $source, int $id, string $category, string $eventType, string $title, ?string $description, array $metadata, ?string $actor, ?Carbon $at, ?int $relatedId, ?string $route): array
    {
        return [
            'id' => "{$source}:{$id}", 'source' => $source, 'category' => $category, 'event_type' => $eventType,
            'title' => $title, 'description' => $description, 'metadata' => (object) $metadata, 'actor_name' => $actor,
            'occurred_at' => $at?->copy()->setTimezone(config('app.timezone'))->toIso8601String(),
            'related_id' => $relatedId, 'related_route_hint' => $route,
        ];
    }

    private function routeHint(string $category, ?string $relatedType, ?int $relatedId, int $prospectId): ?string
    {
        return match (true) {
            $category === 'billing' => "/billing/{$prospectId}",
            $relatedType === 'intervention' && $relatedId !== null => "/after-sales/{$relatedId}",
            default => null,
        };
    }
}
