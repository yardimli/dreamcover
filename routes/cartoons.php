<?php

use App\Http\Controllers\CartoonController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('cartoon-studio')->name('cartoon.')->controller(CartoonController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'create')->middleware('throttle:20,1');
    Route::get('models', 'models');
    Route::get('{id}', 'index')->whereNumber('id')->name('show');
    Route::get('{id}/media', 'media')->whereNumber('id');
    Route::put('{id}', 'save')->whereNumber('id');
    Route::post('{id}/write', 'write')->whereNumber('id')->middleware('throttle:6,1');
    Route::post('{id}/render', 'render')->whereNumber('id')->middleware('throttle:16,1');
    Route::get('{id}/film', 'film')->whereNumber('id')->middleware('throttle:6,1');
});
