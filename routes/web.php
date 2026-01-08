<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\UploadController;

use App\Models\User;

Route::get('/', [ProductImportController::class, 'index'])->name('home');
Route::get('/products/import', [ProductImportController::class, 'index'])->name('products.import');
Route::post('/products/import', [ProductImportController::class, 'import'])->name('products.import.submit');
Route::post('/upload/chunk', [UploadController::class, 'store'])->name('upload.chunk');
Route::get('/upload/status/{uuid}', [UploadController::class, 'status'])->name('upload.status');

/* Route::prefix('products')->group(function () {
    Route::post('import', [ProductImportController::class, 'import']);
}); */