<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\ChunkUploadService;
use App\Models\Upload;

class UploadController extends Controller
{
    public function store(Request $request, ChunkUploadService $service)
    {
        try {
            $upload = $service->storeChunk($request);
            
            return response()->json([
                'status' => 'ok',
                'upload' => [
                    'uuid' => $upload->uuid,
                    'received_chunks' => count(array_filter($upload->received_chunks ?? [])),
                    'total_chunks' => $upload->total_chunks,
                    'completed' => $upload->completed,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Chunk upload error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all(),
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function status(string $uuid, ChunkUploadService $service)
    {
        $status = $service->getUploadStatus($uuid);

        if (!$status) {
            return response()->json([
                'status' => 'error',
                'message' => 'Upload not found',
            ], 404);
        }

        return response()->json([
            'status' => 'ok',
            'upload' => $status,
        ]);
    }
}
