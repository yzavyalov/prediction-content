<?php

use App\Http\Controllers\Api\MarketResolutionController;
use App\Http\Middleware\VerifyWrangleResolutionSignature;
use Illuminate\Support\Facades\Route;

Route::post('/market-resolutions', [
    MarketResolutionController::class,
    'store',
])
    ->middleware(VerifyWrangleResolutionSignature::class)
    ->name('api.market-resolutions.store');
