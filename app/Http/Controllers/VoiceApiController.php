<?php

namespace App\Http\Controllers;

use App\Services\VoiceRendering;
use Illuminate\Http\Request;

class VoiceApiController extends Controller
{
    public function __invoke(Request $request, VoiceRendering $voices)
    {
        $tool = match ($request->route()->getName()) {
            'render.voice.catalog' => 'voice_catalog',
            'render.voice.profiles' => 'create_voice',
            'render.voice.speech' => 'render_speech',
            'render.voice.images' => 'render_with_audio',
            'render.voice.dub' => 'dub_video',
            'render.voice.status' => 'voice_status',
            'render.voice.download' => 'download',
        };
        return $voices->call($request->user(), $tool, ['id' => $request->route('id')] + $request->all());
    }
}
