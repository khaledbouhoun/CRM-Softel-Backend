<?php

namespace App\Rules;

use App\Models\Product;
use App\Services\ProductConfigurationService;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Applied to `product_configurations`: a list of { product_id, configuration } items. Each configuration is checked
 * against the plan / module / rule rows of its product (required modules, optional modules, exclusive groups,
 * variant inheritance, multi-variant plans...). Supersedes the "one product per pack" approach for configurable
 * products; OneProductPerPack stays for legacy pack-based catalogues.
 */
class ValidateProductConfiguration implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly ?ProductConfigurationService $configurator = null) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        $configurator = $this->configurator ?? app(ProductConfigurationService::class);
        $linked = isset($this->data['product_ids']) && is_array($this->data['product_ids'])
            ? array_map('intval', $this->data['product_ids'])
            : null;
        $seen = [];

        foreach ($value as $i => $item) {
            $id = is_array($item) ? ($item['product_id'] ?? null) : null;
            $config = is_array($item) ? ($item['configuration'] ?? null) : null;

            if (! is_numeric($id) || ! is_array($config)) {
                $fail("{$attribute}.{$i} needs a product_id and a configuration object.");

                continue;
            }
            if (isset($seen[(int) $id])) {
                $fail("{$attribute}.{$i}: the product is configured twice.");

                continue;
            }
            $seen[(int) $id] = true;

            if ($linked !== null && ! in_array((int) $id, $linked, true)) {
                $fail("{$attribute}.{$i}: the configured product must be part of product_ids.");

                continue;
            }

            $product = Product::query()->find((int) $id);
            if (! $product) {
                $fail("{$attribute}.{$i}: the product does not exist.");

                continue;
            }

            foreach ($configurator->check($product, $config)['errors'] as $key => $messages) {
                foreach ($messages as $message) {
                    $fail("{$attribute}.{$i}.{$key}: {$message}");
                }
            }
        }
    }
}
