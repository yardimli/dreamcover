@extends('layouts.app')
@section('title', 'Voice Studio — DreamCover')
@section('content')
<div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8" id="voice-studio">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-xs font-bold uppercase tracking-widest text-dream-600">ComfyUI · Qwen3-TTS</p>
            <h1 class="mt-2 text-3xl font-bold">Voice Studio</h1>
            <p class="mt-2 text-sm text-slate-500">Test a voice, build a conversation or add dialogue to a video.</p>
        </div>
        <span class="rounded-full border px-4 py-2 text-sm font-semibold {{ $online ? 'text-emerald-600' : 'text-amber-600' }}">{{ $online ? 'Worker online' : 'Worker offline' }}</span>
    </header>
    @if(session('status'))<p role="status" class="rounded-xl bg-emerald-50 p-4 text-emerald-800">{{ session('status') }}</p>@endif
    @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if($active)
        <p class="rounded-xl bg-dream-100 p-4 text-dream-800" id="job" data-url="{{ route('voice.status', $active) }}">
            <strong>{{ $active->name }}</strong> · <span>{{ ucfirst($active->status) }}</span> · You can leave this page while the worker renders.
        </p>
    @endif
    <div class="grid gap-6 lg:grid-cols-3">
        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-xl font-semibold">My voice library</h2>
            <p class="text-sm text-slate-500">Save a clean 3–30 second recording of one speaker. Each render uses the recording and transcript as a reference.</p>
            <form method="POST" action="{{ route('voice.save') }}" enctype="multipart/form-data" class="space-y-3">
                @csrf
                <label>Voice name<input name="name" required maxlength="80" placeholder="e.g. Storyteller"></label>
                <label>Sample · WAV, MP3 or FLAC, up to 12 MiB<input type="file" name="sample" accept=".wav,.mp3,.flac" required></label>
                <label>Exact words spoken<textarea name="transcript" required rows="3" maxlength="800" placeholder="Type what you hear in the sample."></textarea></label>
                <label class="flex items-start gap-2"><input type="checkbox" name="consent" required class="mt-1">This is my voice or I have the speaker’s permission to clone it.</label>
                <button class="primary">Save voice</button>
            </form>
            @forelse($profiles as $p)
                <article class="space-y-2 border-t pt-4">
                    <strong>{{ $p->name }}</strong>
                    <audio controls preload="none" class="w-full" src="{{ route('voice.media', ['sample', $p->id]) }}"></audio>
                    <div class="flex justify-between">
                        <button type="button" class="text-sm font-semibold text-dream-600" data-audition="sample_{{ $p->id }}">Test this voice</button>
                        <form method="POST" action="{{ route('voice.delete', ['sample', $p->id]) }}" onsubmit="return confirm('Remove the recording? Previous renders will remain.')">
                            @csrf @method('DELETE')<button class="text-sm text-red-600">Delete</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="border-t pt-4 text-sm text-slate-500">No recordings yet. Try one of the nine built-in voices.</p>
            @endforelse
        </section>
        <div class="space-y-6 lg:col-span-2">
            <section id="audition" class="scroll-mt-24 space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900">
                <h2 class="text-xl font-semibold">Test a voice</h2>
                <form method="POST" action="{{ route('voice.render') }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="name" value="Voice test"><input type="hidden" name="mode" value="speech"><input type="hidden" name="lines[0][pause]" value="0">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label>Speaker<select name="lines[0][voice]" id="test-voice">@foreach($voices as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                        <label>Language<select name="language">@foreach(config('voice.languages') as $lang)<option>{{ $lang }}</option>@endforeach</select></label>
                    </div>
                    <label>Test line<input name="lines[0][text]" required maxlength="180" value="Hello, little pup! Are you ready to play?"></label>
                    <button class="primary" @disabled(!$online || $active)>Render preview</button>
                </form>
            </section>
            <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900">
                <h2 class="text-xl font-semibold">Script</h2>
                <p class="text-sm text-slate-500">Lines play in order. Set the silence before each line to time your dialogue.</p>
                <form method="POST" action="{{ route('voice.render') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="mode" value="speech">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label>Track name<input required maxlength="100" name="name" value="My dialogue"></label>
                        <label>Language<select name="language">@foreach(config('voice.languages') as $lang)<option>{{ $lang }}</option>@endforeach</select></label>
                    </div>
                    <div id="lines" class="space-y-3">
                        <div class="space-y-2 rounded-xl bg-slate-50 p-4 dark:bg-slate-800">
                            <div class="flex flex-wrap items-end gap-3">
                                <label class="flex-1">Speaker<select name="lines[0][voice]">@foreach($voices as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                                <label>Pause before (s)<input name="lines[0][pause]" type="number" min="0" max="15" step="0.1" value="0" required></label>
                                <button type="button" data-remove class="mb-3 text-sm text-red-600">Remove</button>
                            </div>
                            <label>Line<textarea name="lines[0][text]" rows="2" required maxlength="350" placeholder="Write this speaker’s line…"></textarea></label>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-4">
                        <button type="button" id="add-line" class="font-semibold text-dream-600">+ Add line</button>
                        <button class="primary" @disabled(!$online || $active)>Render dialogue</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
    <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-xl font-semibold">Voice to video</h2>
        <p class="text-sm text-slate-500">Choose one video and one track. Both modes replace the original soundtrack. Shorter audio ends in silence. The result is a separate MP4.</p>
        <form action="{{ route('voice.render') }}" method="POST" enctype="multipart/form-data" class="space-y-4">
            @csrf
            <div class="grid gap-4 md:grid-cols-2">
                <label>Result name<input name="name" required maxlength="100" value="My dubbed video"></label>
                <label>Mode<select name="mode" id="mode"><option value="dub">Replace soundtrack · Keep original frames</option><option value="h3">H3 lip sync · Generate new frames (experimental)</option></select></label>
                <label>Local Studio video<select name="clip"><option value="">Choose a clip or upload below</option>@foreach($clips as $clip)<option value="{{ $clip->id }}">#{{ $clip->id }} · {{ $clip->name }}</option>@endforeach</select></label>
                <label>Voice Studio track<select name="track"><option value="">Choose a track or upload below</option>@foreach($tracks as $track)<option value="{{ $track->id }}">#{{ $track->id }} · {{ $track->name }} · {{ $track->created_at->format('M j H:i') }}</option>@endforeach</select></label>
                <label>Or upload MP4 · up to 40 MiB<input type="file" name="video" accept="video/mp4"></label>
                <label>Or upload speech · up to 12 MiB<input type="file" name="audio" accept=".wav,.mp3,.flac"></label>
            </div>
            <p class="text-sm text-slate-500">Keep speech within the clip length. Soundtrack replacement accepts up to 2 minutes. H3 uses 5–15 seconds of video and can change faces and scenery. Mouth timing may vary.</p>
            <label id="direction">H3 speaker directions<textarea name="direction" maxlength="1000" rows="2" placeholder="At 5 seconds the girl in blue overalls speaks. The other children listen."></textarea></label>
            <button class="primary" @disabled(!$online || $active)>Render new video</button>
        </form>
    </section>
    <section id="results" class="space-y-4">
        <h2 class="text-xl font-semibold">Recent renders</h2>
        <div class="grid gap-4 md:grid-cols-2">
            @forelse($jobs as $job)
                <article class="min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <h3 class="font-semibold">#{{ $job->id }} · {{ $job->name }}</h3>
                    <p class="text-sm text-slate-500">{{ strtoupper($job->mode) }} · {{ ucfirst($job->status) }} · {{ $job->created_at->diffForHumans() }}</p>
                    @if($job->error)<p class="text-sm text-red-600">{{ $job->error }}</p>@endif
                    @if($job->status === 'completed')
                        @if($job->mode === 'speech')
                            <audio class="w-full" controls preload="none" src="{{ route('voice.media', ['result', $job->id]) }}"></audio>
                        @else
                            <video controls class="w-full rounded-xl" preload="metadata" src="{{ route('voice.media', ['result', $job->id]) }}"></video>
                        @endif
                        <a class="text-sm font-semibold text-dream-600" href="{{ route('voice.media', ['result', $job->id, 'download'=>1]) }}">Download {{ $job->mode === 'speech' ? 'WAV' : 'MP4' }}</a>
                    @endif
                    @if(isset($job->payload['lines']))
                        <details class="text-sm"><summary>View script</summary>@foreach($job->payload['lines'] as $line)<p class="mt-2">{{ $voices[$line['voice']] ?? 'Deleted voice' }} · {{ $line['text'] }}</p>@endforeach</details>
                    @endif
                    @if($job->status !== 'running' || $job->updated_at->lt(now()->subMinutes(5)))
                        <form method="POST" action="{{ route('voice.delete', ['result', $job->id]) }}" onsubmit="return confirm('Remove this job and its result?')">@csrf @method('DELETE')<button class="text-sm text-red-600">{{ $job->status === 'queued' ? 'Cancel' : 'Delete' }}</button></form>
                    @endif
                </article>
            @empty
                <p class="text-slate-500">Your voice previews, dialogue tracks and videos will appear here.</p>
            @endforelse
        </div>
        {{ $jobs->links() }}
    </section>
</div>
@endsection
@section('styles')
<style>
#voice-studio label{display:block;font-size:.875rem;font-weight:500}
#voice-studio input:not([type=checkbox],[type=hidden]),#voice-studio textarea,#voice-studio select{display:block;width:100%;margin-top:.4rem;padding:.65rem;border:1px solid #94a3b880;border-radius:.6rem;background:transparent;font-weight:400}
#voice-studio option{background:Canvas;color:CanvasText}
#voice-studio .primary{background:#6544d4;color:white;font-weight:600;padding:.65rem 1.1rem;border-radius:.65rem}
#voice-studio button:disabled{opacity:.5;cursor:not-allowed}
</style>
@endsection
@section('scripts')
<script>
(() => {
    const lines = document.getElementById('lines'), add = document.getElementById('add-line');
    function numberLines() {
        Array.from(lines.children).forEach((row, i) => {
            row.querySelectorAll('[name]').forEach(el => el.name = el.name.replace(/lines\[\d+\]/, 'lines['+i+']'));
            row.querySelector('button').disabled = lines.children.length === 1;
        });
        add.disabled = lines.children.length >= 12;
    }
    numberLines();
    add.onclick = () => {
        const row = lines.lastElementChild.cloneNode(true);
        row.querySelector('textarea').value = '';
        row.querySelector('input').value = '0.3';
        lines.append(row);
        numberLines();
        row.querySelector('textarea').focus();
    };
    lines.onclick = e => {
        if (e.target.matches('[data-remove]') && lines.children.length > 1) {
            e.target.closest('#lines > div').remove();
            numberLines();
        }
    };
    document.querySelectorAll('[data-audition]').forEach(button => button.onclick = () => {
        document.getElementById('test-voice').value = button.dataset.audition;
        location.hash = 'audition';
        document.querySelector('#audition input[required]').focus();
    });
    const mode = document.getElementById('mode');
    mode.onchange = () => document.getElementById('direction').style.display = mode.value === 'h3' ? 'block' : 'none';
    mode.onchange();
    const job = document.getElementById('job');
    if (job) {
        let editing = false;
        document.getElementById('voice-studio').addEventListener('input', () => editing = true);
        const poll = setInterval(async () => {
            try {
                const res = await fetch(job.dataset.url, { headers: {Accept:'application/json'} });
                if (!res.ok) return;
                const data = await res.json();
                job.querySelector('span').textContent = data.status;
                if (['failed','completed'].includes(data.status)) {
                    clearInterval(poll);
                    if (!editing) {
                        location.replace(location.pathname + '?result=' + Date.now() + '#results');
                        return;
                    }
                    document.querySelectorAll('#voice-studio button.primary').forEach(b => b.disabled = false);
                    const link = document.createElement('a');
                    link.href = location.pathname + '#results';
                    link.className = 'underline font-semibold';
                    link.textContent = 'View result';
                    job.replaceChildren(data.status + ' · ', link);
                }
            } catch {}
        }, 6000);
    }
})();
</script>
@endsection
