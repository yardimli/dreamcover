<?php

    use App\Http\Controllers\VideoApiController;
    use App\Http\Controllers\VideoMcpController;
    use App\Http\Controllers\VoiceApiController;
    use App\Http\Controllers\VoiceWorkerController;
    use App\Http\Middleware\RenderKey;
    use Illuminate\Http\Request;
	use Illuminate\Support\Facades\Route;

	/*
	|--------------------------------------------------------------------------
	| API Routes
	|--------------------------------------------------------------------------
	|
	| Here is where you can register API routes for your application. These
	| routes are loaded by the RouteServiceProvider and all of them will
	| be assigned to the "api" middleware group. Make something great!
	|
	*/

	Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
		return $request->user();
	});

Route::middleware(RenderKey::class)->prefix('render/v1')->group(function () {
    Route::get('voice/catalog', VoiceApiController::class)->name('render.voice.catalog');
    Route::post('voice/profiles', VoiceApiController::class)->name('render.voice.profiles');
    Route::post('voice/speech', VoiceApiController::class)->name('render.voice.speech');
    Route::post('voice/images', VoiceApiController::class)->name('render.voice.images');
    Route::post('voice/dub', VoiceApiController::class)->name('render.voice.dub');
    Route::get('voice/jobs/{id}', VoiceApiController::class)->whereNumber('id')->name('render.voice.status');
    Route::get('voice/jobs/{id}/download', VoiceApiController::class)->whereNumber('id')->name('render.voice.download');
    Route::post('mcp', VideoMcpController::class)->name('render.mcp');
    Route::get('catalog', [VideoApiController::class, 'catalog'])->name('render.catalog');
    Route::post('frames', [VideoApiController::class, 'upload']);
    Route::post('videos', [VideoApiController::class, 'submit']);
    Route::get('queue', [VideoApiController::class, 'status']);
    Route::get('videos/{id}', [VideoApiController::class, 'status'])->whereNumber('id');
    Route::post('videos/{id}/{action}', [VideoApiController::class, 'action'])
        ->whereNumber('id')->whereIn('action', ['cancel', 'resume']);
    Route::get('videos/{id}/download', [VideoApiController::class, 'download'])->whereNumber('id')->name('render.download');
});

Route::prefix('voice-worker')->controller(VoiceWorkerController::class)->group(function () {
    Route::post('claim', 'claim');
    Route::get('{id}/{key}', 'input')->whereNumber('id');
    Route::post('{id}', 'update')->whereNumber('id');
});
