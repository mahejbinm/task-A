<?php

namespace App\Jobs;

use App\Models\Upload;
use App\Models\Image;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use Exception;

class ProcessImageVariants implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const VARIANT_SIZES = [256, 512, 1024];

    public function __construct(public Upload $upload) {}

    public function handle(): void
    {
        $sourcePath = Storage::disk('local')->path('uploads/' . $this->upload->uuid);

        if (!file_exists($sourcePath)) {
            throw new Exception("Source file not found: {$sourcePath}");
        }

        try {
            $manager = new ImageManager(new Driver());
            $image = $manager->read($sourcePath);

            // Get original dimensions
            $originalWidth = $image->width();
            $originalHeight = $image->height();
            $aspectRatio = $originalWidth / $originalHeight;

            // Store original image record
            $originalImage = Image::create([
                'upload_id' => $this->upload->id,
                'path' => 'uploads/' . $this->upload->uuid,
                'variant_size' => null,
                'is_primary' => false,
            ]);

            // Generate variants
            foreach (self::VARIANT_SIZES as $size) {
                // Read fresh image for each variant to avoid modifying the original
                $variantImage = $manager->read($sourcePath);
                
                // Calculate dimensions preserving aspect ratio
                if ($originalWidth >= $originalHeight) {
                    // Landscape or square - scale by width
                    $width = $size;
                    $height = (int) round($size / $aspectRatio);
                } else {
                    // Portrait - scale by height
                    $height = $size;
                    $width = (int) round($size * $aspectRatio);
                }

                // Resize image maintaining aspect ratio
                $variantImage->scale($width, $height);

                // Save variant
                $variantPath = 'images/' . $this->upload->uuid . '_' . $size . '.jpg';
                $variantData = (string) $variantImage->toJpeg(90); // 90% quality
                Storage::disk('public')->put($variantPath, $variantData);

                // Create image record for variant
                Image::create([
                    'upload_id' => $this->upload->id,
                    'path' => $variantPath,
                    'variant_size' => (string) $size,
                    'is_primary' => false,
                ]);
                
                
            }
        } catch (Exception $e) {
            \Log::error("Failed to process image variants for upload {$this->upload->uuid}: " . $e->getMessage());
            throw $e;
        }
    }
}
