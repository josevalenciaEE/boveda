<?php

use App\Http\Controllers\SyncController;
use Illuminate\Support\Facades\Route;

/*
| Sincronización sin conexión (prefijo /api). Sin sesión ni CSRF: se autentica con el token del
| dispositivo vinculado (Authorization: Bearer). Solo maneja sobres cifrados.
*/
Route::prefix('sync')->middleware(['dispositivo', 'throttle:60,1'])->group(function () {
    Route::get('/calendario', [SyncController::class, 'snapshot'])->name('sync.snapshot');
    Route::post('/calendario', [SyncController::class, 'ops'])->name('sync.ops');
    Route::post('/adjuntos/{task}', [SyncController::class, 'upload'])->name('sync.attachments.store');
    Route::get('/adjuntos/{uuid}', [SyncController::class, 'download'])->name('sync.attachments.show');
    Route::delete('/dispositivo', [SyncController::class, 'unlink'])->name('sync.unlink');
});
