<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\JobyController;
use App\Http\Controllers\LobWebhookController;
use App\Http\Controllers\MailingController;
use App\Http\Controllers\OwnerReviewController;
use App\Http\Controllers\ParcelController;
use App\Http\Controllers\PostcardDesignController;
use App\Http\Controllers\SqidWebhookController;
use App\Http\Controllers\SuppressionController;
use App\Http\Controllers\TargetAreaController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TwilioSmsWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Lob delivery-tracking webhooks: no login, signed by Lob (see LobWebhookController).
Route::post('/webhooks/lob', LobWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:600,1')
    ->name('webhooks.lob');

// Texts to a company's Twilio number (text-in opt-in): no login, signed by Twilio (see TwilioSmsWebhookController).
Route::post('/webhooks/twilio/sms', TwilioSmsWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:600,1')
    ->name('webhooks.twilio-sms');

// SQID website visitor identification: no login, HTTP Basic auth set on SQID's endpoint (see SqidWebhookController).
Route::post('/webhooks/sqid', SqidWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:600,1')
    ->name('webhooks.sqid');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/new', [TargetAreaController::class, 'map'])->name('map');

    Route::get('/target-areas', [TargetAreaController::class, 'index'])->name('target-areas.index');
    Route::post('/target-areas', [TargetAreaController::class, 'store'])->name('target-areas.store');
    Route::get('/target-areas/{id}', [TargetAreaController::class, 'show'])->name('target-areas.show');
    Route::patch('/target-areas/{id}', [TargetAreaController::class, 'update'])->name('target-areas.update');
    Route::delete('/target-areas/{id}', [TargetAreaController::class, 'destroy'])->name('target-areas.destroy');
    Route::post('/target-areas/{id}/homes', [TargetAreaController::class, 'home'])->name('target-areas.home');
    Route::get('/target-areas/{id}/export', [TargetAreaController::class, 'export'])->name('target-areas.export');
    Route::get('/target-areas/{id}/tracerfy', [TargetAreaController::class, 'tracerfyDownload'])->name('target-areas.tracerfy');
    Route::post('/target-areas/{id}/tracerfy', [TargetAreaController::class, 'tracerfyUpload'])->name('target-areas.tracerfy.upload');
    Route::get('/target-areas/{id}/tracerfy/balance', [TargetAreaController::class, 'tracerfyBalance'])->name('target-areas.tracerfy.balance');
    Route::post('/target-areas/{id}/tracerfy/trace', [TargetAreaController::class, 'tracerfyTrace'])->name('target-areas.tracerfy.trace');
    Route::get('/target-areas/{id}/owners', [OwnerReviewController::class, 'show'])->name('target-areas.owners');
    Route::put('/target-areas/{id}/owners', [OwnerReviewController::class, 'update'])->name('target-areas.owners.update');
    Route::get('/target-areas/{id}/owners/zerobounce/balance', [OwnerReviewController::class, 'zerobounceBalance'])->name('target-areas.owners.zerobounce.balance');
    Route::post('/target-areas/{id}/owners/check-emails', [OwnerReviewController::class, 'checkEmails'])->name('target-areas.owners.check-emails');
    Route::post('/target-areas/{id}/owners/check-phones', [OwnerReviewController::class, 'checkPhones'])->name('target-areas.owners.check-phones');
    Route::patch('/target-areas/{id}/owners/{parcelId}', [OwnerReviewController::class, 'edit'])->name('target-areas.owners.edit');
    Route::post('/target-areas/{id}/{action}', [TargetAreaController::class, 'transition'])
        ->whereIn('action', ['submit', 'approve', 'send-back', 'archive'])->name('target-areas.transition');

    Route::get('/target-areas/{id}/mailings/estimate', [MailingController::class, 'estimate'])->name('mailings.estimate');
    Route::post('/target-areas/{id}/mailings', [MailingController::class, 'store'])->name('mailings.store');
    Route::get('/mailings/{id}', [MailingController::class, 'show'])->name('mailings.show');
    Route::post('/mailings/{id}/cancel', [MailingController::class, 'cancel'])->name('mailings.cancel');
    Route::post('/mailings/{id}/joby', [MailingController::class, 'pushToJoby'])->name('mailings.joby');

    Route::get('/designs', [PostcardDesignController::class, 'index'])->name('designs.index');
    Route::get('/designs/preview', [PostcardDesignController::class, 'preview'])->name('designs.preview');
    Route::get('/designs/{id}/preview', [PostcardDesignController::class, 'show'])->name('designs.show');
    Route::post('/designs', [PostcardDesignController::class, 'store'])->name('designs.store');
    Route::patch('/designs/{id}', [PostcardDesignController::class, 'update'])->name('designs.update');

    Route::get('/joby', [JobyController::class, 'index'])->name('joby.index');
    Route::post('/joby/{id}/dismiss', [JobyController::class, 'dismiss'])->name('joby.dismiss');
    Route::post('/joby/{id}/unhide', [JobyController::class, 'unhide'])->name('joby.unhide');

    Route::get('/team', [TeamController::class, 'index'])->name('team.index');
    Route::post('/team', [TeamController::class, 'store'])->name('team.store');
    Route::patch('/team/{id}', [TeamController::class, 'update'])->name('team.update');

    Route::get('/suppressions', [SuppressionController::class, 'index'])->name('suppressions.index');
    Route::post('/suppressions', [SuppressionController::class, 'store'])->name('suppressions.store');
    Route::post('/suppressions/import', [SuppressionController::class, 'import'])->name('suppressions.import');
    Route::delete('/suppressions/{id}', [SuppressionController::class, 'destroy'])->name('suppressions.destroy');

    // JSON for the map (session-authenticated, read-only).
    Route::prefix('api')->middleware('throttle:240,1')->group(function () {
        Route::get('/parcels', [ParcelController::class, 'index']);
        Route::get('/parcels/at', [ParcelController::class, 'at']);
        Route::get('/parcels/search', [ParcelController::class, 'search']);
        Route::get('/places/suggest', [ParcelController::class, 'suggest']);
        Route::get('/places/pick', [ParcelController::class, 'pick']);
        Route::get('/lookalikes', [TargetAreaController::class, 'preview']);
    });
});
