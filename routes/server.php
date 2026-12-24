<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Importer\AfterController;
use Importer\ImportsController;
use Importer\LookController;

// /api/client/servers/{server}/extensions/importer. The panel lets every person of a server through: each action checks its own rights.
Route::get('/', [ImportsController::class, 'index']);
Route::middleware('throttle:60,1,importer-look')->group(function (): void {
    Route::post('/panel', [LookController::class, 'panel']);
    Route::post('/panel/server', [LookController::class, 'panelServer']);
    Route::post('/look', [LookController::class, 'look']);
});
Route::get('/here', [ImportsController::class, 'here']);
Route::post('/imports', [ImportsController::class, 'start'])->middleware('throttle:20,1,importer-start');
Route::whereUuid('id')->group(function (): void {
    Route::get('/imports/{id}', [ImportsController::class, 'show']);
    Route::delete('/imports/{id}', [ImportsController::class, 'stop']);
    Route::post('/imports/{id}/again', [ImportsController::class, 'again'])->middleware('throttle:20,1,importer-start');
    Route::post('/imports/{id}/settle', [ImportsController::class, 'settle']);
    Route::get('/imports/{id}/after', [AfterController::class, 'index'])->middleware('throttle:30,1,importer-after');
    Route::post('/imports/{id}/after', [AfterController::class, 'change']);
    Route::post('/imports/{id}/variables', [AfterController::class, 'variables']);
});
Route::delete('/places/{place}', [ImportsController::class, 'forgetPlace'])->whereNumber('place');
