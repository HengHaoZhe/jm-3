<?php

use App\Http\Controllers\Api\AlbumController;
use App\Http\Controllers\Api\PageController;
use Illuminate\Support\Facades\Route;

// Route::get('/user', function (Request $request) {
//   return $request->user();
// })->middleware('auth:sanctum');
Route::post('/albums/bulk', [AlbumController::class, 'bulkStore']);
Route::post('/albums/redownload-failed', [AlbumController::class, 'redownloadFailed']);
Route::post('/albums/{album}/redownload', [AlbumController::class, 'redownload']);
Route::post('/albums/{album}/count-pages', [AlbumController::class, 'countPages']);
Route::post('/albums/{album}/upload-pages', [AlbumController::class, 'uploadPages']);
Route::post('/albums/{album}/import-pages', [AlbumController::class, 'importPages']);
Route::get('/albums/{album}/reading-progress', [AlbumController::class, 'readingProgress']);
Route::post('/albums/{album}/reading-progress', [AlbumController::class, 'storeReadingProgress']);
Route::delete('/reading-progress', [AlbumController::class, 'clearReadingProgress']);
Route::get('albums/{album}/pages', [PageController::class, 'albumPages'])->name('albums.pages');
Route::get('albums/{album}/pages/{sort_order}/image', [PageController::class, 'image'])->name('pages.image');
Route::put('/albums/{album}/pages/order', [PageController::class, 'reorder']);
Route::get('/albums/{album}/reader', [AlbumController::class, 'reader']);
Route::get('/albums/{album}/edit', [AlbumController::class, 'edit']);
Route::apiResource('albums', AlbumController::class);

// Route::apiResource('pages', PageController::class);
