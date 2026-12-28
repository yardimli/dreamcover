@extends('layouts.app')

@section('title', 'Third-party rendering — DreamCover')

@section('content')
<div class="mx-auto max-w-4xl space-y-7 px-4 pb-12 sm:px-6">
    <header>
        <p class="text-xs font-bold uppercase tracking-widest text-dream-600">Local Studio · ComfyUI</p>
        <h1 class="mt-2 text-3xl font-bold tracking-tight">Third-party rendering</h1>
        <p class="mt-3 text-slate-600 dark:text-slate-300">Connect an AI agent or app to your video queue. You can have one video waiting or running across Local Studio, MCP and the HTTP API.</p>
    </header>
    <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-700 dark:bg-slate-900">
        <h2 class="text-xl font-semibold">Your rendering key</h2>
        @if(!config('local-studio.enabled'))
            <p>Local Studio is disabled on this server.</p>
        @elseif(!auth()->check())
            <p>Sign in personally to create your key. Your agent only needs the key and the public setup URL below.</p>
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
    <section class="space-y-3">
        <h2 class="text-xl font-semibold">Connect your agent</h2>
        <dl class="grid gap-3 rounded-xl bg-slate-100 p-5 text-sm dark:bg-slate-800 sm:grid-cols-[10rem_1fr]">
            <dt>Public setup URL</dt><dd class="break-all font-mono">{{ route('render.guide') }}</dd>
            <dt>MCP · Streamable HTTP</dt><dd class="break-all font-mono">{{ route('render.mcp') }}</dd>
            <dt>HTTP API base</dt><dd class="break-all font-mono">{{ url('/api/render/v1') }}</dd>
            <dt>Request header</dt><dd class="break-all font-mono">Authorization: Bearer &lt;rendering-key&gt;</dd>
        </dl>
        <p>Give your agent the public setup URL. Configure the MCP endpoint with a bearer token in a client that supports custom headers. Use HTTPS. Only send the key to this DreamCover host.</p>
        <p>Start with <code>video_status</code> without an ID. If busy, wait. Use <code>video_catalog</code> to choose an engine and its parameters. Use <code>upload_frame</code> with raw base64 image data, then <code>render_video</code> with the returned frame ID.</p>
        <p>Save the video ID and call <code>video_status</code> with it every 10 seconds until <code>finished</code> is true. Fetch <code>download_url</code> with the same header. Use <code>resume_video</code> for paused transfers or <code>cancel_video</code> to request cancellation. Wait for confirmation before submitting another video.</p>
    </section>
    <section class="space-y-4">
        <h2 class="text-xl font-semibold">Plain HTTP API</h2>
        <p>Use the paths below relative to the API base. Send JSON unless uploading a file. All requests require the bearer header.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr><th class="py-3">Request</th><th>Purpose</th></tr></thead>
                <tbody>
                @foreach([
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
