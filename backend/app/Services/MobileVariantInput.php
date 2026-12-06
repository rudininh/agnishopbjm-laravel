<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;

class MobileVariantInput
{
    public function normalize(array $input): array
    {
        $decimalId = ['string', 'max:64', 'regex:/^[0-9]+$/D'];
        $measurement = ['numeric', 'gt:0', 'regex:/^(?=.{1,20}$)[0-9]+(?:\.[0-9]+)?$/D'];
        $integer = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
                $fail('Nilai harus berupa bilangan bulat.');
            }
        };

        $input = Validator::make($this->canonicalize($input), [
            'request_key' => ['required', 'uuid'],
            'operation' => ['required', 'in:add,edit'],
            'source_product_id' => ['required', ...$decimalId],
            'source_variant_id' => ['required_if:operation,edit', 'missing_if:operation,add', ...$decimalId],
            'seller_sku' => ['required', 'string', 'max:100'],
            'variation_values' => ['required', 'array', 'list', 'min:1', 'max:2'],
            'variation_values.*' => ['required', 'array:name,value'],
            'variation_values.*.name' => ['required', 'string'],
            'variation_values.*.value' => ['required', 'string'],
            'prices' => ['required', 'array:agni,gita,tiktok'],
            'prices.agni' => ['required', $integer, 'integer', 'min:1'],
            'prices.gita' => ['sometimes', 'required', $integer, 'integer', 'min:1'],
            'prices.tiktok' => ['sometimes', 'required', $integer, 'integer', 'min:1'],
            'initial_stock' => ['required_if:operation,add', 'missing_if:operation,edit', $integer, 'integer', 'min:0'],
            'images' => ['sometimes', 'array:agni,gita,tiktok'],
            'images.*' => ['nullable', 'uuid'],
            'sku_weight' => ['sometimes', 'required', 'array:value,unit', 'required_array_keys:value,unit'],
            'sku_weight.value' => ['required_with:sku_weight', ...$measurement],
            'sku_weight.unit' => ['required_with:sku_weight', 'in:GRAM,KILOGRAM'],
            'sku_dimensions' => ['sometimes', 'required', 'array:length,width,height,unit', 'required_array_keys:length,width,height,unit'],
            'sku_dimensions.length' => ['required_with:sku_dimensions', ...$measurement],
            'sku_dimensions.width' => ['required_with:sku_dimensions', ...$measurement],
            'sku_dimensions.height' => ['required_with:sku_dimensions', ...$measurement],
            'sku_dimensions.unit' => ['required_with:sku_dimensions', 'in:CENTIMETER,INCH'],
            'account_key' => ['missing'],
            'source_account' => ['missing'],
            'target_account' => ['missing'],
            'target_product_id' => ['missing'],
            'shop_id' => ['missing'],
        ])->validate();

        $input['request_key'] = strtolower($input['request_key']);
        $input['source_product_id'] = self::canonicalDecimalId($input['source_product_id']);
        if (isset($input['source_variant_id'])) {
            $input['source_variant_id'] = self::canonicalDecimalId($input['source_variant_id']);
        }

        $input['prices'] += array_fill_keys(['gita', 'tiktok'], $input['prices']['agni']);
        $input['prices'] = array_map(static fn (int|string $price): int => (int) $price, $input['prices']);
        if (isset($input['initial_stock'])) {
            $input['initial_stock'] = (int) $input['initial_stock'];
        }
        if (isset($input['images'])) {
            if (array_key_exists('agni', $input['images'])) {
                $input['images'] += array_fill_keys(['gita', 'tiktok'], $input['images']['agni']);
            }
            $input['images'] = array_map(
                static fn (?string $assetId): ?string => $assetId === null ? null : strtolower($assetId),
                $input['images'],
            );
        }

        return $this->canonicalize($input);
    }

    public static function canonicalDecimalId(string $id): string
    {
        return ltrim($id, '0') ?: '0';
    }

    private function canonicalize(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values, SORT_STRING);
        }

        foreach ($values as &$value) {
            if (is_array($value)) {
                $value = $this->canonicalize($value);
            } elseif (is_string($value)) {
                $value = trim($value);
            }
        }

        return $values;
    }
}
