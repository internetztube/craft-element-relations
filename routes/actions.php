<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Internetztube\ElementRelations\ElementRelations;
use Internetztube\ElementRelations\Http\Controllers\ReplaceController;

// actions/element-relations/…, the same paths as in 4.x; control panel users only (the controller refuses site requests)
Route::middleware('auth')->group(function (): void {
    // the plugin's control panel script (ElementRelations::registerCpScript()); the `v` in its URL changes with the file
    Route::get('script', fn() => response()->file(ElementRelations::scriptPath(), ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'private, max-age=31536000']));
    Route::post('replace/wizard', [ReplaceController::class, 'wizard']);
    Route::post('replace/replace', [ReplaceController::class, 'replace']);
    Route::post('replace/status', [ReplaceController::class, 'status']);
    Route::post('replace/rollback', [ReplaceController::class, 'rollback']);
    Route::post('replace/resume', [ReplaceController::class, 'resume']);
    Route::post('rebuild', [ReplaceController::class, 'rebuild']);
});
