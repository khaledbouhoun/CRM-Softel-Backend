<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ProductConfiguratorRequest;
use App\Http\Resources\Api\V1\ProductConfiguratorPresenter;
use App\Http\Responses\ApiResponse;
use App\Models\Product;
use App\Services\ProductConfiguratorSchemaService;
use App\Services\ProductConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plans, modules, add-ons and rules of a product (admin catalogue) + a dry-run validation of a configuration. */
class ProductConfiguratorController extends Controller
{
    public function __construct(private readonly ProductConfiguratorSchemaService $schema, private readonly ProductConfigurationService $configurator) {}

    public function show(Product $product): JsonResponse
    {
        return ApiResponse::success(ProductConfiguratorPresenter::schema($product), 'Configurator retrieved successfully.');
    }

    public function update(ProductConfiguratorRequest $request, Product $product): JsonResponse
    {
        return ApiResponse::success(
            ProductConfiguratorPresenter::schema($this->schema->sync($product, $request->validated())),
            'Configurator updated successfully.',
        );
    }

    /** Normalises a configuration (adds required modules, inherited variants) without saving it; 422 when invalid. */
    public function validateConfiguration(Request $request, Product $product): JsonResponse
    {
        $request->validate(['configuration' => ['required', 'array']]);
        $result = $this->configurator->validated($product, (array) $request->input('configuration'));

        return ApiResponse::success(
            ProductConfiguratorPresenter::configuration($product, $result['configuration']),
            'Configuration is valid.',
        );
    }
}
