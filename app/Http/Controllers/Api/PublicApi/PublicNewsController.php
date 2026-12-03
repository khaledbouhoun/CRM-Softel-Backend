<?php

namespace App\Http\Controllers\Api\PublicApi;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicNewsResource;
use App\Http\Responses\ApiResponse;
use App\Models\NewsPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public news feed (GET /api/public/v1/news[/{slug}]). No authentication, read-only: only live posts
 * (published and not scheduled for later) are exposed, pinned first then newest. Short cache so a
 * maintenance notice reaches the website quickly.
 */
class PublicNewsController extends Controller
{
    private const CACHE = 'public, max-age=60';

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 12), 50));
        $paginator = NewsPost::query()->live()->feedOrder()->paginate($perPage);

        return ApiResponse::paginated($paginator, PublicNewsResource::class, 'News retrieved successfully.')
            ->header('Cache-Control', self::CACHE);
    }

    public function show(string $slug): JsonResponse
    {
        $post = NewsPost::query()->live()->where('slug', $slug)->first();

        if (! $post) {
            return ApiResponse::error('News post not found.', 404, 'NOT_FOUND');
        }

        return ApiResponse::success(new PublicNewsResource($post), 'News post retrieved successfully.')
            ->header('Cache-Control', self::CACHE);
    }
}
