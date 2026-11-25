<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\NewsPostImageRequest;
use App\Http\Requests\Api\V1\NewsPostIndexRequest;
use App\Http\Requests\Api\V1\NewsPostRequest;
use App\Http\Resources\Api\V1\NewsPostResource;
use App\Http\Responses\ApiResponse;
use App\Models\NewsPost;
use App\Services\NewsPostService;
use Illuminate\Http\JsonResponse;

/** Staff management of website news / announcements (GET|POST /api/v1/news ...). */
class NewsPostController extends Controller
{
    public function __construct(private readonly NewsPostService $news) {}

    /** Filters: search (title, content, badge), is_published, is_pinned, badge. Pinned first, then newest. */
    public function index(NewsPostIndexRequest $request): JsonResponse
    {
        $paginator = NewsPost::query()
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.addcslashes((string) $request->query('search'), '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('content', 'like', $term)->orWhere('badge_text', 'like', $term));
            })
            ->when($request->has('is_published'), fn ($q) => $q->where('is_published', $request->boolean('is_published')))
            ->when($request->has('is_pinned'), fn ($q) => $q->where('is_pinned', $request->boolean('is_pinned')))
            ->when($request->filled('badge'), fn ($q) => $q->where('badge_text', $request->query('badge')))
            ->feedOrder()
            ->paginate(min((int) $request->query('per_page', config('crm.pagination.default_per_page')), config('crm.pagination.max_per_page')));

        return ApiResponse::paginated($paginator, NewsPostResource::class, 'News retrieved successfully.');
    }

    public function show(NewsPost $newsPost): JsonResponse
    {
        return ApiResponse::success(new NewsPostResource($newsPost), 'News post retrieved successfully.');
    }

    public function store(NewsPostRequest $request): JsonResponse
    {
        $post = $this->news->create($request->validated(), $request->file('image'), $this->actor($request));

        return ApiResponse::created(new NewsPostResource($post), 'News post created successfully.');
    }

    public function update(NewsPostRequest $request, NewsPost $newsPost): JsonResponse
    {
        return ApiResponse::success(new NewsPostResource($this->news->update($newsPost, $request->validated())), 'News post updated successfully.');
    }

    public function destroy(NewsPost $newsPost): JsonResponse
    {
        $this->news->delete($newsPost);

        return ApiResponse::success(null, 'News post deleted successfully.');
    }

    public function uploadImage(NewsPostImageRequest $request, NewsPost $newsPost): JsonResponse
    {
        return ApiResponse::success(new NewsPostResource($this->news->attachImage($newsPost, $request->file('image'))), 'Image uploaded.');
    }

    public function removeImage(NewsPost $newsPost): JsonResponse
    {
        return ApiResponse::success(new NewsPostResource($this->news->removeImage($newsPost)), 'Image removed.');
    }
}
