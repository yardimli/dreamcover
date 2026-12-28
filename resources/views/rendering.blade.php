@extends('layouts.app')

@section('title', 'Third-party rendering — DreamCover')

@section('content')
<div class="mx-auto max-w-4xl space-y-7 px-4 pb-12 sm:px-6">
    <header>
        <p class="text-xs font-bold uppercase tracking-widest text-dream-600">Local Studio · ComfyUI</p>
        <h1 class="mt-2 text-3xl font-bold tracking-tight">Third-party rendering</h1>
        <p class="mt-3 text-slate-600 dark:text-slate-300">Connect an AI agent or app to your video queue. You can have one video waiting or running across Local Studio, MCP and the HTTP API.</p>
    </header>
    <section id="key" class="scroll-mt-24 space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-700 dark:bg-slate-900">
        <h2 class="text-xl font-semibold">Your rendering key</h2>
        @if(!config('local-studio.enabled'))
            <p>Local Studio is disabled on this server.</p>
        @elseif(!auth()->check())
            <p>Sign in personally to create your key. Use the connection settings below in your agent.</p>
            <a href="{{ route('render.connect') }}" class="inline-block rounded-lg bg-dream-600 px-4 py-2 font-semibold text-white">Sign in to connect</a>
        @elseif(session('impersonator_id'))
            <p>Key management is unavailable while impersonating another user.</p>
        @elseif(!auth()->user()->render_enabled)
            <p>Ask an administrator to allow third-party rendering for your account in Users &amp; stats.</p>
        @else
            @if(isset($key))
                <label for="render-key" class="block font-semibold">Copy your key now. It will only be shown once.</label>
                <input id="render-key" class="w-full rounded-lg border bg-transparent p-3 font-mono text-sm" readonly autocomplete="off" onclick="this.select()" value="{{ $key }}">
            @endif
            <p>{{ auth()->user()->render_key_hash ? 'Your key is active. Replacing or revoking it disconnects all apps using it.' : 'No active key. Create one to connect your app.' }}</p>
            <p class="text-sm">Anyone with the key can upload frames, render, cancel and download videos in your Third-party rendering project. Store it in your client’s secret settings. Keep it out of URLs and chat messages.</p>
            <div class="flex flex-wrap gap-3">
                <form method="POST" action="{{ route('render.key') }}">@csrf
                    @if(config('voice.enabled'))
                        <p class="mb-2 text-sm">Current voice access is {{ auth()->user()->render_voices ? 'enabled' : 'off' }}.</p>
                        <label class="mb-4 block"><input type="checkbox" name="voices" value="1"> Allow the new key to list and use all my saved voices, add voices, generate speech and dub API videos</label>
                    @endif
                    <button class="rounded-lg bg-dream-600 px-4 py-2 font-semibold text-white">{{ auth()->user()->render_key_hash ? 'Replace key' : 'Create key' }}</button>
                </form>
                @if(auth()->user()->render_key_hash)
                    <form method="POST" action="{{ route('render.key') }}">@csrf @method('DELETE')
                        <button class="rounded-lg border px-4 py-2 font-semibold text-red-600">Revoke key</button>
                    </form>
                @endif
            </div>
        @endif
    </section>
    <section id="connect" class="scroll-mt-24 space-y-3">
        <h2 class="text-xl font-semibold">Connect your agent</h2>
        <dl class="grid gap-3 rounded-xl bg-slate-100 p-5 text-sm dark:bg-slate-800 sm:grid-cols-[10rem_1fr]">
            <dt>Public setup URL</dt><dd class="break-all font-mono">{{ route('render.guide') }}</dd>
            <dt>MCP · Streamable HTTP</dt><dd class="break-all font-mono">{{ route('render.mcp') }}</dd>
            <dt>HTTP API base</dt><dd class="break-all font-mono">{{ url('/api/render/v1') }}</dd>
            <dt>Request header</dt><dd class="break-all font-mono">Authorization: Bearer &lt;rendering-key&gt;</dd>
        </dl>
        <ol class="list-decimal space-y-2 pl-5">
            <li>In your agent’s MCP settings, add a remote server named <strong>DreamCover</strong>. Choose <strong>Streamable HTTP</strong> and paste the MCP URL above.</li>
            <li><a class="font-semibold text-dream-600 underline" href="#key">Create your rendering key</a>. If the client has a bearer token field, paste just the key. For custom headers, use <code>Authorization</code> with the value <code>Bearer &lt;rendering-key&gt;</code>.</li>
            <li>Save and reconnect. Ask the agent to list the DreamCover video engines and check your queue. This checks access without starting a render.</li>
        </ol>
        <p><strong>Running on localhost?</strong> Your agent can run on your computer without a public server or local SSL certificate. Keep the DreamCover URL on HTTPS. Local web apps can run on <code>http://localhost</code>, <code>http://127.0.0.1</code> or <code>http://[::1]</code> with a local port. Keep the key in the agent’s secret settings and out of browser source code.</p>
    </section>
    <section id="first-video" class="scroll-mt-24 space-y-3">
        <h2 class="text-xl font-semibold">Try your first video</h2>
        <p>Attach a starting image to your connected agent and give it this instruction.</p>
        <blockquote class="rounded-xl bg-slate-100 p-5 dark:bg-slate-800">Check my DreamCover queue. If it’s busy, wait. Otherwise, use the attached image as the first frame and make one short video with a slow camera pan. Choose supported settings from the catalog. Check progress every 10 seconds, then give me the download link when it finishes.</blockquote>
        <p>Open <a class="font-semibold text-dream-600 underline" href="{{ route('local.index') }}">Local Studio</a> and select <strong>Third-party rendering</strong> to watch the result in your browser. Direct API downloads require the same rendering key.</p>
        <h3 class="font-semibold">How the agent uses the tools</h3>
        <p>Start with <code>video_status</code> without an ID. If busy, wait. Use <code>video_catalog</code> to choose an engine and its parameters. Use <code>upload_frame</code> with raw base64 image data, then <code>render_video</code> with the returned frame ID.</p>
        <p>Save the video ID and call <code>video_status</code> with it every 10 seconds until <code>finished</code> is true. Fetch <code>download_url</code> with the same header. Use <code>resume_video</code> for paused transfers or <code>cancel_video</code> to request cancellation. Wait for confirmation before submitting another video.</p>
    </section>
    <section id="voices" class="scroll-mt-24 space-y-4">
        <h2 class="text-xl font-semibold">Give your video a voice</h2>
        <a class="font-semibold underline" download href="{{ asset('skills/dreamcover-rendering/SKILL.md') }}">Download the DreamCover agent skill (SKILL.md)</a>
        <h3 class="font-semibold">Start with images and a soundtrack</h3>
        <p>Use <code>render_with_audio</code> for a new H3 video. A video key is enough. Send a fresh <code>request_id</code>, name, seconds (5-15), first frame ID, up to four ordered reference IDs, prompt and raw <code>base64</code> of a WAV, MP3 or FLAC up to 12 MiB. Use <code>&lt;Picture 1&gt;</code> for the first extra reference and <code>&lt;Audio 1&gt;</code> for the track. Poll <code>voice_status</code> with the returned ID. The track must fit the duration. Mouth timing is approximate.</p>
        <h3 class="font-semibold">Create speech and dub an existing video</h3>
        <p>Check voice access when creating or replacing your key, update your client and reconnect. Existing keys are video-only by default. Use <code>voice_catalog</code> to check the worker and choose a preset or a saved voice from <a class="underline" href="{{ route('voice.index') }}">Voice Studio</a>.</p>
        <p>To add a voice with permission, call <code>create_voice</code> with a fresh UUID as <code>request_id</code>, name, exact transcript, <code>consent: true</code> and raw <code>base64</code> of a 3-30 second WAV, MP3 or FLAC up to 12 MiB. Use the returned voice ID in place of Aiden below.</p>
        <p>Call <code>render_speech</code> with up to 12 lines. Pause sets silence before each line in seconds. Generate a fresh UUID per submission and reuse it for identical retries.</p>
        <pre class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-sm text-white">{"request_id":"176f88ee-c197-445e-b409-05910bbaf623","name":"Greeting",
 "language":"English","lines":[{"voice":"Aiden","text":"Hello there!","pause":0.5}]}</pre>
        <p>Poll <code>voice_status</code> with the speech ID every 10 seconds. Check the completed WAV fits your video. When the queue is free, call <code>dub_video</code> using your completed API video ID and speech ID.</p>
        <pre class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-sm text-white">{"request_id":"ffce494b-222d-406e-86b1-10706b90387c","name":"Greeting video",
 "video_id":42,"track_id":7,"mode":"h3","direction":"The boy on the left speaks."}</pre>
        <p>Use <code>dub</code> to preserve frames and replace audio (up to two minutes). <code>h3</code> regenerates the scene (5-15 seconds) and can change faces and motion. Lip timing is approximate. Poll <code>voice_status</code> with the new ID, then download the completed MP4 using your key.</p>
    </section>
    <section id="api" class="scroll-mt-24 space-y-4">
        <h2 class="text-xl font-semibold">Plain HTTP API</h2>
        <p>Use the paths below relative to the API base. Send JSON unless uploading a file. All requests require the bearer header.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr><th class="py-3">Request</th><th>Purpose</th></tr></thead>
                <tbody>
                @foreach([
                    'GET /voice/catalog' => 'List voices, languages, worker and queue status.',
                    'POST /voice/profiles' => 'Create a voice with consent. Accepts multipart sample instead of base64.',
                    'POST /voice/speech' => 'Queue a script using the render_speech example.',
                    'POST /voice/images' => 'Render images with a soundtrack. Accepts render_with_audio JSON or multipart audio instead of base64.',
                    'POST /voice/dub' => 'Queue a new MP4 using the dub_video example.',
                    'GET /voice/jobs/{id}' => 'Check a speech or dub job.',
                    'GET /voice/jobs/{id}/download' => 'Fetch a completed WAV or MP4.',
                    'GET /queue' => 'Check busy and the current third-party video.',
                    'GET /catalog' => 'Read videos, engine versions and parameter ranges.',
                    'POST /frames' => 'Send multipart image or JSON base64. PNG, JPEG or WebP up to 20 MiB. Returns frame_id.',
                    'POST /videos' => 'Submit one video using the example format below.',
                    'GET /videos/{id}' => 'Check progress, position and download URL.',
                    'POST /videos/{id}/resume' => 'Resume a paused transfer.',
                    'POST /videos/{id}/cancel' => 'Request cancellation.',
                    'GET /videos/{id}/download' => 'Download the completed MP4.',
                ] as $path => $purpose)
                    <tr class="border-t border-slate-200 dark:border-slate-700"><td class="whitespace-nowrap py-3 pr-5 font-mono">{{ $path }}</td><td>{{ $purpose }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p>Example for <code>POST /videos</code> or <code>render_video</code>. Replace the example engine, version and parameters with catalog values and use your uploaded first frame. Optional fields include <code>seed</code>, <code>last</code> and ordered <code>references</code> when supported.</p>
        <pre class="overflow-x-auto rounded-xl bg-slate-950 p-5 text-sm text-slate-100">{
  "request_id": "c550d886-65d7-478f-b38b-4a0ac1ad1435",
  "engine": "movie",
  "version": 1,
  "first": 42,
  "prompt": "A slow pan across the garden at sunrise",
  "parameters": { "seconds": 5 }
}</pre>
        <p>Use a fresh UUID for every new video. Reuse the same UUID if a submission times out. HTTP 409 means a conflict. Check the queue before trying again. HTTP 401 means the key is missing or invalid, and 422 means the inputs need correction.</p>
    </section>
</div>
@endsection
