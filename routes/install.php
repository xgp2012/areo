<?php

use App\Http\Controllers\InstallController;
use App\Http\Middleware\EnsurePanelIsNotInstalled;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Installer Routes
|--------------------------------------------------------------------------
|
| Loaded outside the `web` middleware group: the wizard must work before the
| panel has an APP_KEY or a database, which rules out encrypted cookies and
| the database session driver. CSRF is enforced with a file-backed token.
|
*/

Route::middleware(EnsurePanelIsNotInstalled::class)->group(function () {
    Route::get('/install', [InstallController::class, 'show'])->name('install');
    Route::post('/install', [InstallController::class, 'store'])->name('install.store');
});
