<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Operations\DashboardController;
use App\Http\Controllers\Operations\LoginController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\Nodes\NodeEnrollmentController;
use App\Http\Controllers\Observability\PostgresConnectionMetricsController;
use App\Http\Controllers\Operations\NodeController;
use App\Http\Controllers\Ui\ReactUiController;
use App\Http\Middleware\EnsureSuperAdministrator;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

Route::get('/metrics', PostgresConnectionMetricsController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('metrics');

Route::get('/', ReactUiController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);

Route::get('/files/download', [FileController::class, 'download'])
    ->middleware(['auth', EnsureSuperAdministrator::class, 'signed'])
    ->name('files.download');

Route::get('/login', [ReactUiController::class, 'login'])->name('login');
Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:6,1');
Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::get('/node/join.sh', [NodeEnrollmentController::class, 'script'])->name('nodes.join-script');
Route::post('/node/enroll', [NodeEnrollmentController::class, 'redeem'])->middleware('throttle:6,1')->name('nodes.enroll');

Route::middleware(['auth', EnsureSuperAdministrator::class])->group(static function (): void {
    Route::get('/ops/nodes', [NodeController::class, 'index'])->name('operations.nodes.index');
    Route::post('/ops/nodes', [NodeController::class, 'store'])->name('operations.nodes.store');
    Route::get('/ops', [DashboardController::class, 'index'])->name('operations.index');
    Route::get('/ops/data', [DashboardController::class, 'data'])->name('operations.data');
});

// Every other address of the React UI (deep links, a reload) gets the same page; the router in the browser does the rest.
Route::fallback([ReactUiController::class, 'fallback'])
    ->where('fallbackPlaceholder', ReactUiController::PAGE_ADDRESS)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);
