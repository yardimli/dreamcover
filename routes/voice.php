<?php

use App\Http\Controllers\VoiceStudioController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('voice-studio')->name('voice.')->controller(VoiceStudioController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/profiles', 'save')->middleware('throttle:10,1')->name('save');
    Route::post('/render', 'render')->middleware('throttle:10,1')->name('render');
    Route::get('/status/{id}', 'status')->whereNumber('id')->name('status');
    Route::get('/{type}/{id}', 'media')->whereIn('type', ['sample','result'])->whereNumber('id')->name('media');
    Route::delete('/{type}/{id}', 'delete')->whereIn('type', ['sample','result'])->whereNumber('id')->name('delete');
});
