<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\CsvImportService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class ProductImportController extends Controller
{
    public function index()
    {
        return view('products.import');
    }

    public function import(Request $request, CsvImportService $service)
    {
        $validator = Validator::make($request->all(), [
            'csv' => 'required|file|mimes:csv,txt|max:102400', // 100MB max
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        try {
            // Store the file and get the relative path
            $path = $request->file('csv')->store('imports', 'local');

            // Get the full absolute path using Storage facade
            $fullPath = Storage::disk('local')->path($path);
            
            $summary = $service->import($fullPath);

            return back()->with('summary', $summary)->with('success', 'CSV imported successfully!');
        } catch (\Exception $e) {
            return back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }
}
