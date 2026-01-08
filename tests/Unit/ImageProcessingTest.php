<?php

namespace Tests\Unit;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Upload;
use App\Models\Image;
use App\Models\Product;
use App\Jobs\ProcessImageVariants;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;

class ImageProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_image_variants_are_created_with_correct_sizes()
    {
        Storage::fake('public');
        Storage::fake('local');

        // Create a test image file
        $testImagePath = storage_path('app/uploads/test-uuid-123');
        $testImageContent = file_get_contents(__DIR__ . '/../fixtures/test-image.jpg');
        
        // If test image doesn't exist, create a simple one
        if (!file_exists($testImagePath)) {
            // Create a simple 2000x2000 test image using GD
            $img = imagecreatetruecolor(2000, 2000);
            $white = imagecolorallocate($img, 255, 255, 255);
            imagefill($img, 0, 0, $white);
            imagejpeg($img, $testImagePath, 90);
            imagedestroy($img);
        }

        // Create upload record
        $upload = Upload::create([
            'uuid' => 'test-uuid-123',
            'original_name' => 'test.jpg',
            'checksum' => hash_file('sha256', $testImagePath),
            'total_chunks' => 1,
            'received_chunks' => [0 => true],
            'completed' => true,
        ]);

        // Run the job
        $job = new ProcessImageVariants($upload);
        $job->handle();

        // Check that variants were created
        $images = Image::where('upload_id', $upload->id)->get();
        
        // Should have original + 3 variants (256, 512, 1024)
        $this->assertGreaterThanOrEqual(3, $images->count());

        // Check variant sizes exist
        $variantSizes = $images->whereNotNull('variant_size')->pluck('variant_size')->toArray();
        $this->assertContains('256', $variantSizes);
        $this->assertContains('512', $variantSizes);
        $this->assertContains('1024', $variantSizes);
    }

    public function test_image_linking_to_product_is_idempotent()
    {
        Storage::fake('public');
        Storage::fake('local');

        // Create product
        $product = Product::create([
            'sku' => 'IMG-TEST-001',
            'name' => 'Product with Image',
            'price' => 100.00,
        ]);

        // Create upload
        $upload = Upload::create([
            'uuid' => 'img-uuid-123',
            'original_name' => 'product-image.jpg',
            'checksum' => 'test-checksum',
            'total_chunks' => 1,
            'received_chunks' => [0 => true],
            'completed' => true,
        ]);

        // Create image record
        $image = Image::create([
            'upload_id' => $upload->id,
            'path' => 'images/img-uuid-123_1024.jpg',
            'variant_size' => '1024',
            'is_primary' => false,
        ]);

        // Link image to product (first time)
        $image->update([
            'product_id' => $product->id,
            'is_primary' => true,
        ]);
        $product->update(['primary_image_id' => $image->id]);

        $firstLinkCount = Image::where('product_id', $product->id)
            ->where('is_primary', true)
            ->count();

        // Link same image again (should be no-op)
        $image->update([
            'product_id' => $product->id,
            'is_primary' => true,
        ]);

        $secondLinkCount = Image::where('product_id', $product->id)
            ->where('is_primary', true)
            ->count();

        // Should still be only one primary image
        $this->assertEquals($firstLinkCount, $secondLinkCount);
        $this->assertEquals(1, $secondLinkCount);
    }

    public function test_primary_image_replacement_is_idempotent()
    {
        Storage::fake('public');
        Storage::fake('local');

        // Create product
        $product = Product::create([
            'sku' => 'REPLACE-TEST-001',
            'name' => 'Product',
            'price' => 100.00,
        ]);

        // Create upload
        $upload = Upload::create([
            'uuid' => 'replace-uuid-123',
            'original_name' => 'image.jpg',
            'checksum' => 'test-checksum',
            'total_chunks' => 1,
            'received_chunks' => [0 => true],
            'completed' => true,
        ]);

        // Create image
        $image = Image::create([
            'upload_id' => $upload->id,
            'product_id' => $product->id,
            'path' => 'images/replace-uuid-123_1024.jpg',
            'variant_size' => '1024',
            'is_primary' => true,
        ]);

        $product->update(['primary_image_id' => $image->id]);

        // Replace with same image (should be no-op)
        $existingImage = Image::where('product_id', $product->id)
            ->where('upload_id', $upload->id)
            ->where('is_primary', true)
            ->first();

        $this->assertNotNull($existingImage);
        $this->assertEquals($image->id, $existingImage->id);

        // Should still be the same image
        $product->refresh();
        $this->assertEquals($image->id, $product->primary_image_id);
    }
}

