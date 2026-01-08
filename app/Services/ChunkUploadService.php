<?php

namespace App\Services;

use Illuminate\Http\Request;
use App\Models\Upload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Exception;
use App\Jobs\ProcessImageVariants;

class ChunkUploadService
{
    private const CHUNK_DIR = 'chunks';
    private const UPLOAD_DIR = 'uploads';

    public function storeChunk(Request $request)
    {
        $request->validate([
            'uuid' => 'required|string',
            'chunk_index' => 'required|integer|min:0',
            'total_chunks' => 'required|integer|min:1',
            'filename' => 'required|string',
            'checksum' => 'required|string',
            'chunk' => 'required|file',
        ]);

        $uuid = $request->uuid;
        $chunkIndex = (int) $request->chunk_index;
        $totalChunks = (int) $request->total_chunks;
        $filename = $request->filename;
        $checksum = $request->checksum;

        // Use database transaction for concurrency safety
        return DB::transaction(function () use ($uuid, $chunkIndex, $totalChunks, $filename, $checksum, $request) {
            // Lock the upload record to prevent concurrent modifications
            $upload = Upload::lockForUpdate()
                ->where('uuid', $uuid)
                ->first();

            if (!$upload) {
                // Create new upload record
                $upload = Upload::create([
                    'uuid' => $uuid,
                    'original_name' => $filename,
                    'checksum' => $checksum,
                    'total_chunks' => $totalChunks,
                    'received_chunks' => [],
                    'completed' => false,
                ]);
            } else {
                // Validate checksum matches if already set
                if ($upload->checksum !== $checksum) {
                    throw new Exception('Checksum mismatch: upload already exists with different checksum');
                }

                // Validate total chunks matches
                if ($upload->total_chunks !== $totalChunks) {
                    throw new Exception('Total chunks mismatch: upload already exists with different total chunks');
                }

                // If already completed, return early (idempotent)
                if ($upload->completed) {
                    return $upload;
                }
            }

            // Store chunk file
            $chunkPath = self::CHUNK_DIR . '/' . $uuid;
            $chunkFile = $chunkPath . '/' . $chunkIndex . '.part';

            // Ensure directory exists
            if (!Storage::disk('local')->exists($chunkPath)) {
                Storage::disk('local')->makeDirectory($chunkPath);
            }

            // Re-sending chunks must not corrupt data - overwrite is safe
            if (!$request->hasFile('chunk')) {
                throw new Exception('Chunk file is required');
            }
            
            $chunkContent = $request->file('chunk')->get();
            Storage::disk('local')->put($chunkFile, $chunkContent);

            // Update received chunks array
            $received = $upload->received_chunks ?? [];
            $received[$chunkIndex] = true;
            $upload->received_chunks = $received;
            $upload->save();

            // Check if all chunks are received
            $receivedCount = count(array_filter($received));
            if ($receivedCount === $totalChunks) {
                $this->assembleFile($upload);
            }

            return $upload;
        });
    }

    public function getUploadStatus(string $uuid): ?array
    {
        $upload = Upload::where('uuid', $uuid)->first();

        if (!$upload) {
            return null;
        }

        $received = $upload->received_chunks ?? [];
        $receivedCount = count(array_filter($received));
        $missingChunks = [];

        for ($i = 0; $i < $upload->total_chunks; $i++) {
            if (!isset($received[$i]) || !$received[$i]) {
                $missingChunks[] = $i;
            }
        }

        return [
            'uuid' => $upload->uuid,
            'filename' => $upload->original_name,
            'total_chunks' => $upload->total_chunks,
            'received_chunks' => $receivedCount,
            'missing_chunks' => $missingChunks,
            'completed' => $upload->completed,
            'progress' => $upload->total_chunks > 0 
                ? round(($receivedCount / $upload->total_chunks) * 100, 2) 
                : 0,
        ];
    }

    protected function assembleFile(Upload $upload): void
    {
        // Double-check all chunks are present
        $received = $upload->received_chunks ?? [];
        $receivedCount = count(array_filter($received));

        if ($receivedCount !== $upload->total_chunks) {
            throw new Exception("Cannot assemble: missing chunks. Expected {$upload->total_chunks}, got {$receivedCount}");
        }

        $finalPath = self::UPLOAD_DIR . '/' . $upload->uuid;
        $chunkPath = self::CHUNK_DIR . '/' . $upload->uuid;

        // Ensure uploads directory exists
        if (!Storage::disk('local')->exists(self::UPLOAD_DIR)) {
            Storage::disk('local')->makeDirectory(self::UPLOAD_DIR);
        }

        // Assemble chunks in order
        $finalFullPath = Storage::disk('local')->path($finalPath);
        $finalHandle = fopen($finalFullPath, 'wb');

        if ($finalHandle === false) {
            throw new Exception("Failed to create final file: {$finalFullPath}");
        }

        for ($i = 0; $i < $upload->total_chunks; $i++) {
            $chunkFile = $chunkPath . '/' . $i . '.part';
            $chunkContent = Storage::disk('local')->get($chunkFile);

            if ($chunkContent === false) {
                fclose($finalHandle);
                throw new Exception("Missing chunk file: {$chunkFile}");
            }

            fwrite($finalHandle, $chunkContent);
        }

        fclose($finalHandle);

        // Verify checksum
        $calculatedChecksum = hash_file('sha256', $finalFullPath);

        if ($calculatedChecksum !== $upload->checksum) {
            // Clean up assembled file on checksum mismatch
            Storage::disk('local')->delete($finalPath);
            throw new Exception('Checksum mismatch: file integrity verification failed');
        }

        // Mark as completed
        $upload->completed = true;
        $upload->save();

        // Clean up chunk files
        Storage::disk('local')->deleteDirectory($chunkPath);

        // Dispatch job to process image variants
        dispatch(new ProcessImageVariants($upload));
    }
}
