<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Upload;
use App\Models\Image;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class CsvImportService
{
    private const REQUIRED_COLUMNS = ['sku', 'name', 'price'];
    private const CHUNK_SIZE = 1000;

    public function import(string $path): array
    {
        $handle = fopen($path, 'r');
        if (!$handle) {
            throw new Exception('Cannot open CSV file');
        }

        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            throw new Exception('Empty CSV file');
        }

        // Normalize header (trim and lowercase)
        $header = array_map(function ($col) {
            return trim(strtolower($col));
        }, $header);

        // Check for required columns
        $missingColumns = array_diff(self::REQUIRED_COLUMNS, $header);
        if (!empty($missingColumns)) {
            fclose($handle);
            throw new Exception('Missing required columns: ' . implode(', ', $missingColumns));
        }

        $summary = [
            'total' => 0,
            'imported' => 0,
            'updated' => 0,
            'invalid' => 0,
            'duplicates' => 0,
        ];

        $seenSkus = [];
        $rowNumber = 1; // Start at 1 (header is row 0)

        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;
            $summary['total']++;

            // Skip empty rows
            if (empty(array_filter($row))) {
                continue;
            }

            // Combine header with row data
            $data = [];
            foreach ($header as $index => $column) {
                $data[$column] = $row[$index] ?? null;
            }

            // Validate required fields
            if (empty($data['sku']) || trim($data['sku']) === '') {
                $summary['invalid']++;
                Log::warning("Row {$rowNumber}: Missing SKU");
                continue;
            }

            $sku = trim($data['sku']);

            // Track duplicates within the CSV
            if (isset($seenSkus[$sku])) {
                $summary['duplicates']++;
                Log::warning("Row {$rowNumber}: Duplicate SKU '{$sku}' found in CSV");
                continue;
            }
            $seenSkus[$sku] = true;

            // Check for missing required columns in this row
            $hasMissingRequired = false;
            foreach (self::REQUIRED_COLUMNS as $requiredCol) {
                if (!isset($data[$requiredCol]) || trim($data[$requiredCol]) === '') {
                    $summary['invalid']++;
                    Log::warning("Row {$rowNumber}: Missing required column '{$requiredCol}'");
                    $hasMissingRequired = true;
                    break;
                }
            }

            if ($hasMissingRequired) {
                continue;
            }

            // Process image linking if image_uuid column exists
            $imageUuid = null;
            if (isset($data['image_uuid']) && !empty(trim($data['image_uuid']))) {
                $imageUuid = trim($data['image_uuid']);
            }

            // Upsert product with concurrency safety
            try {
                DB::transaction(function () use ($sku, $data, $imageUuid, &$summary) {
                    // Use lockForUpdate to prevent race conditions
                    $product = Product::lockForUpdate()
                        ->where('sku', $sku)
                        ->first();

                    $productData = [
                        'sku' => $sku,
                        'name' => trim($data['name']),
                        'price' => $this->parsePrice($data['price']),
                    ];

                    if ($product) {
                        $product->update($productData);
                        $summary['updated']++;
                    } else {
                        $product = Product::create($productData);
                        $summary['imported']++;
                    }

                    // Link image if provided (idempotent - re-attaching same upload = no-op)
                    if ($imageUuid) {
                        $this->linkImageToProduct($product, $imageUuid);
                    }
                });
            } catch (Exception $e) {
                $summary['invalid']++;
                Log::error("Row {$rowNumber}: Error processing SKU '{$sku}': " . $e->getMessage());
            }
        }

        fclose($handle);
        return $summary;
    }

    private function parsePrice($price): ?float
    {
        if (empty($price)) {
            return null;
        }

        // Remove currency symbols and whitespace
        $price = preg_replace('/[^\d.,-]/', '', $price);
        $price = str_replace(',', '', $price);

        $parsed = (float) $price;
        return $parsed > 0 ? $parsed : null;
    }

    private function linkImageToProduct(Product $product, string $imageUuid): void
    {
        // Find the upload by UUID
        $upload = Upload::where('uuid', $imageUuid)
            ->where('completed', true)
            ->first();

        if (!$upload) {
            Log::warning("Upload with UUID '{$imageUuid}' not found or not completed");
            return;
        }

        // Check if this upload is already linked to this product as primary (idempotent check)
        $existingImage = Image::where('product_id', $product->id)
            ->where('upload_id', $upload->id)
            ->where('is_primary', true)
            ->first();

        if ($existingImage) {
            // Already linked, no-op
            return;
        }

        // Find the primary image (1024px variant or original)
        $primaryImage = Image::where('upload_id', $upload->id)
            ->where(function ($query) {
                $query->where('variant_size', '1024')
                    ->orWhereNull('variant_size');
            })
            ->orderBy('variant_size', 'desc')
            ->first();

        if (!$primaryImage) {
            Log::warning("No image found for upload UUID '{$imageUuid}'");
            return;
        }

        // Unset previous primary image for this product
        Image::where('product_id', $product->id)
            ->where('is_primary', true)
            ->update(['is_primary' => false]);

        // Set new primary image
        $primaryImage->update([
            'product_id' => $product->id,
            'is_primary' => true,
        ]);

        // Update product's primary_image_id
        $product->update(['primary_image_id' => $primaryImage->id]);
    }
}
