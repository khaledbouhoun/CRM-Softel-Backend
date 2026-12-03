<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ConfigEntityResource;
use App\Http\Responses\ApiResponse;
use App\Models\InterventionDetail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Reusable consultation topics: search (autocomplete) and quick "+ Add to list" from an intervention. */
class InterventionDetailController extends Controller
{
    /** Active details; those of the given type first, then the global ones (intervention_type_id null). */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'intervention_type_id' => ['sometimes', 'nullable', 'integer'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $typeId = $v['intervention_type_id'] ?? null;
        $search = trim((string) ($v['search'] ?? ''));

        $rows = InterventionDetail::query()->where('is_active', true)
            ->when($search !== '', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower(addcslashes($search, '%_\\')).'%']))
            ->when($typeId, fn ($q) => $q->where(fn ($w) => $w->whereNull('intervention_type_id')->orWhere('intervention_type_id', $typeId)))
            ->get()
            ->sortBy([
                fn ($a, $b) => (int) ($typeId && $b->intervention_type_id === (int) $typeId) <=> (int) ($typeId && $a->intervention_type_id === (int) $typeId),
                ['sort_order', 'asc'], ['name', 'asc'],
            ])
            ->take((int) ($v['limit'] ?? 50))->values();

        return ApiResponse::collection($rows, ConfigEntityResource::class, 'Intervention details retrieved successfully.');
    }

    /** Creates the detail unless an active one with the same name (case-insensitive) already exists: that one is returned. */
    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'intervention_type_id' => ['sometimes', 'nullable', 'integer', 'exists:intervention_types,id'],
        ]);
        $name = trim(preg_replace('/\s+/u', ' ', $v['name']));

        $existing = InterventionDetail::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->orderByDesc('is_active')->orderByRaw('intervention_type_id is not null')->first();
        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return ApiResponse::success(new ConfigEntityResource($existing), 'Detail already in the list.');
        }

        $detail = InterventionDetail::query()->create([
            'name' => $name, 'intervention_type_id' => $v['intervention_type_id'] ?? null, 'is_active' => true,
            'sort_order' => (int) InterventionDetail::query()->max('sort_order') + 1,
        ]);

        return ApiResponse::created(new ConfigEntityResource($detail), 'Detail added to the list.');
    }
}
