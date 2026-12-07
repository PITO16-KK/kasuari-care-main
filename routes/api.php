<?php

use App\Http\Controllers\GoogleFormIntakeWebhookController;
use App\Http\Controllers\GoogleFormRegistrationController;
use App\Http\Middleware\VerifyGoogleFormWebhookSignature;
use Illuminate\Support\Facades\Route;

Route::post('/integrations/google-form/intakes', GoogleFormIntakeWebhookController::class)
    ->middleware(['throttle:30,1', VerifyGoogleFormWebhookSignature::class])
    ->name('integrations.google-form.intakes.store');

Route::post('/integrations/google-form/pendaftaran', [GoogleFormRegistrationController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('integrations.google-form.pendaftaran.store');
