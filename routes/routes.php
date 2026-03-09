<?php

use Illuminate\Support\Facades\Route;
use RemarkHB\ChunkUploader\Http\Controllers\ChunkUploadController;

Route::group([
    'prefix' => config('chunk-uploader.route_prefix', 'chunk-uploader'),
    'middleware' => config('chunk-uploader.middleware', ['web']),
], function () {
    Route::post('/chunk', [ChunkUploadController::class, 'uploadChunk'])->name('chunk-uploader.chunk');
    Route::get('/status/{upload_id}', [ChunkUploadController::class, 'status'])->name('chunk-uploader.status');
    Route::post('/complete', [ChunkUploadController::class, 'completeUpload'])->name('chunk-uploader.complete');
});
