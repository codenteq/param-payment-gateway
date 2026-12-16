<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Webkul\ParamPOS\Http\Controllers\PaymentController;

$csrfMiddleware = array_values(array_filter([
    VerifyCsrfToken::class,
    ValidateCsrfToken::class,
    PreventRequestForgery::class,
], 'class_exists'));

Route::group(['middleware' => ['web']], function () use ($csrfMiddleware) {
    Route::controller(PaymentController::class)->prefix('parampos')->group(function () use ($csrfMiddleware) {
        /**
         * ParamPOS payment routes
         */
        Route::get('/redirect', 'redirect')->name('parampos.redirect');

        Route::get('/success', 'success')->name('parampos.success');

        Route::get('/cancel', 'failure')->name('parampos.cancel');

        Route::post('/callback', 'callback')->name('parampos.callback')
            ->withoutMiddleware($csrfMiddleware);
    });
});
