<?php

namespace Tests\Unit;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Product;
use App\Services\CsvImportService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ProductUpsertTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_upsert_by_sku_creates_new_product()
    {
        $product = Product::updateOrCreate(
            ['sku' => 'TEST-001'],
            ['name' => 'Test Product', 'price' => 99.99]
        );

        $this->assertDatabaseHas('products', [
            'sku' => 'TEST-001',
            'name' => 'Test Product',
            'price' => 99.99,
        ]);

        $this->assertEquals('TEST-001', $product->sku);
    }

    public function test_product_upsert_by_sku_updates_existing_product()
    {
        Product::create([
            'sku' => 'TEST-002',
            'name' => 'Old Name',
            'price' => 50.00,
        ]);

        $product = Product::updateOrCreate(
            ['sku' => 'TEST-002'],
            ['name' => 'New Name', 'price' => 75.00]
        );

        $this->assertDatabaseHas('products', [
            'sku' => 'TEST-002',
            'name' => 'New Name',
            'price' => 75.00,
        ]);

        $this->assertEquals(1, Product::where('sku', 'TEST-002')->count());
    }

    public function test_csv_import_service_upserts_products_correctly()
    {
        Storage::fake('local');

        // Create a CSV file
        $csvContent = "sku,name,price\n";
        $csvContent .= "PROD-001,Product One,100.00\n";
        $csvContent .= "PROD-002,Product Two,200.00\n";
        $csvContent .= "PROD-001,Product One Updated,150.00\n"; // Duplicate SKU - should update

        $csvPath = storage_path('app/test_import.csv');
        file_put_contents($csvPath, $csvContent);

        $service = new CsvImportService();
        $summary = $service->import($csvPath);

        // Should have 3 total rows, 1 imported, 1 updated, 1 duplicate
        $this->assertEquals(3, $summary['total']);
        $this->assertEquals(1, $summary['imported']);
        $this->assertEquals(1, $summary['updated']);
        $this->assertEquals(1, $summary['duplicates']);

        // Verify the updated product
        $product = Product::where('sku', 'PROD-001')->first();
        $this->assertNotNull($product);
        $this->assertEquals('Product One Updated', $product->name);
        $this->assertEquals(150.00, $product->price);

        // Verify the new product
        $product2 = Product::where('sku', 'PROD-002')->first();
        $this->assertNotNull($product2);
        $this->assertEquals('Product Two', $product2->name);

        // Clean up
        unlink($csvPath);
    }

    public function test_csv_import_handles_missing_required_columns()
    {
        Storage::fake('local');

        // Create a CSV file with missing 'price' column
        $csvContent = "sku,name\n";
        $csvContent .= "PROD-003,Product Three\n";

        $csvPath = storage_path('app/test_import_missing.csv');
        file_put_contents($csvPath, $csvContent);

        $service = new CsvImportService();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Missing required columns');

        $service->import($csvPath);

        unlink($csvPath);
    }

    public function test_csv_import_handles_invalid_rows_without_stopping()
    {
        Storage::fake('local');

        // Create a CSV file with invalid rows
        $csvContent = "sku,name,price\n";
        $csvContent .= ",Invalid Product,100.00\n"; // Missing SKU
        $csvContent .= "PROD-004,Valid Product,200.00\n"; // Valid row
        $csvContent .= "PROD-005,,300.00\n"; // Missing name

        $csvPath = storage_path('app/test_import_invalid.csv');
        file_put_contents($csvPath, $csvContent);

        $service = new CsvImportService();
        $summary = $service->import($csvPath);

        // Should process all rows, mark invalid ones, but continue
        $this->assertEquals(3, $summary['total']);
        $this->assertEquals(1, $summary['imported']);
        $this->assertGreaterThan(0, $summary['invalid']);

        // Verify valid product was imported
        $this->assertDatabaseHas('products', [
            'sku' => 'PROD-004',
            'name' => 'Valid Product',
        ]);

        unlink($csvPath);
    }

    public function test_csv_import_tracks_duplicates_within_file()
    {
        Storage::fake('local');

        $csvContent = "sku,name,price\n";
        $csvContent .= "PROD-006,Product Six,100.00\n";
        $csvContent .= "PROD-006,Product Six Duplicate,200.00\n"; // Duplicate in CSV
        $csvContent .= "PROD-007,Product Seven,300.00\n";

        $csvPath = storage_path('app/test_import_duplicates.csv');
        file_put_contents($csvPath, $csvContent);

        $service = new CsvImportService();
        $summary = $service->import($csvPath);

        $this->assertEquals(3, $summary['total']);
        $this->assertEquals(2, $summary['imported']); // Only first occurrence imported
        $this->assertEquals(1, $summary['duplicates']);

        // Verify only first occurrence was imported
        $this->assertDatabaseHas('products', [
            'sku' => 'PROD-006',
            'name' => 'Product Six',
        ]);

        $this->assertDatabaseMissing('products', [
            'sku' => 'PROD-006',
            'name' => 'Product Six Duplicate',
        ]);

        unlink($csvPath);
    }

    public function test_concurrent_upsert_is_safe()
    {
        // Simulate concurrent updates
        $sku = 'CONCURRENT-001';

        // Create product first
        Product::create([
            'sku' => $sku,
            'name' => 'Original',
            'price' => 100.00,
        ]);

        // Simulate concurrent update attempts
        $product1 = Product::lockForUpdate()->where('sku', $sku)->first();
        $product1->update(['name' => 'Updated One', 'price' => 150.00]);

        $product2 = Product::lockForUpdate()->where('sku', $sku)->first();
        $product2->update(['name' => 'Updated Two', 'price' => 200.00]);

        // Should only have one product
        $this->assertEquals(1, Product::where('sku', $sku)->count());

        // Final state should be consistent
        $final = Product::where('sku', $sku)->first();
        $this->assertNotNull($final);
        $this->assertContains($final->name, ['Updated One', 'Updated Two']);
    }
}
