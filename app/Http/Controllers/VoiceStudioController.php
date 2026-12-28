<?php

namespace App\Http\Controllers;

use App\Models\LocalStudioAsset;
use App\Models\User;
use App\Models\VoiceJob;
use App\Models\VoiceProfile;
use App\Services\LocalStudioQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class VoiceStudioController extends Controller
{
    private const AUDIO = 'file|mimetypes:audio/wav,audio/x-wav,audio/vnd.wave,audio/mpeg,audio/mp3,audio/flac,audio/x-flac|max:12288';

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(config('voice.enabled'), 404);
            abort_if(session('impersonator_id'), 403);
            return $next($request);
        });
    }

    private function profiles()
    {
        return VoiceProfile::where('user_id', auth()->id());
    }

    private function jobs()
    {
        return VoiceJob::where('user_id', auth()->id());
    }

    private function checkSpace(): void
    {
        $disk = Storage::disk('local');
        $free = disk_free_space($disk->path(''));
        abort_if($free !== false && $free < 1024 ** 3, 503, 'Voice storage is low. Contact an administrator.');
        $bytes = 0;
        foreach ($disk->files('voice/'.auth()->id()) as $file) {
            $bytes += $disk->size($file);
        }
        abort_if($bytes >= 512 * 1024 ** 2, 422, 'Remove old voice renders or samples to free up space.');
    }

    private function clips()
    {
        return LocalStudioAsset::where('kind', 'video')->whereIn('project_id', DB::table('local_studio_projects')
            ->select('id')->where('user_id', auth()->id()));
    }

    public function index()
    {
        $profiles = $this->profiles()->latest('id')->get();
        $jobs = $this->jobs()->latest('id')->paginate(12);
        $voices = collect(config('voice.speakers'))->mapWithKeys(fn ($v) => [$v => $v]);
        foreach ($profiles as $profile) {
            $voices['sample_'.$profile->id] = $profile->name;
        }
        $clips = $this->clips()->latest('id')->limit(60)->get();
        $tracks = $this->jobs()->where('mode', 'speech')->where('status', 'completed')->latest('id')->limit(60)->get();
        $online = Cache::has('voice-worker-online');
        $active = $this->jobs()->active()->first();

        return response()->view('voice.index', compact('profiles', 'jobs', 'voices', 'clips', 'tracks', 'online', 'active'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'sample' => 'required|'.self::AUDIO,
            'transcript' => 'required|string|max:800', 'consent' => 'accepted']);
        abort_if($this->profiles()->count() >= 30, 422, 'Voice library full.');
        $this->checkSpace();
        $sample = $data['sample']->store('voice/'.auth()->id(), 'local');
        abort_unless($sample, 500);
        try {
            $this->profiles()->insert(['name' => $data['name'], 'user_id' => auth()->id(), 'sample' => $sample,
                'transcript' => $data['transcript'], 'created_at' => now(), 'updated_at' => now(), 'consented_at' => now()]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($sample);
            throw $e;
        }

        return redirect()->route('voice.index')->with('status', 'Voice saved. Choose it below to test a line.');
    }

    public function media(string $type, int $id)
    {
        $file = $type === 'sample' ? $this->profiles()->where('id', $id)->firstOrFail()->sample
            : $this->jobs()->where('status', 'completed')->findOrFail($id)->result;
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file), 404);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        return request()->boolean('download') ? response()->download($disk->path($file), 'voice-'.$id.'.'.pathinfo($file, PATHINFO_EXTENSION), $headers)
            : response()->file($disk->path($file), $headers);
    }

    public function delete(string $type, int $id)
    {
        $paths = DB::transaction(function () use ($type, $id) {
            User::lockForUpdate()->findOrFail(auth()->id());
            if ($type === 'sample') {
                $sample = $this->profiles()->where('id', $id)->firstOrFail();
                abort_if($this->jobs()->active()->get()->contains(fn ($job) => in_array($sample->sample, $job->files, true)), 409, 'Voice in use.');
                $this->profiles()->where('id', $id)->delete();
                return [$sample->sample];
            }
            $job = $this->jobs()->lockForUpdate()->findOrFail($id);
            abort_if($job->status === 'running' && $job->updated_at->gt(now()->subMinutes(5)), 409, 'Wait for the render to finish.');
            $job->delete();
            return array_filter([$job->result, ...array_intersect_key($job->files, array_flip(['video', 'audio']))]);
        });
        Storage::disk('local')->delete(array_values($paths));
        return redirect()->route('voice.index')->with('status', 'Removed from your studio.');
    }

    public function render(Request $request, LocalStudioQueue $queue)
    {
        $speech = $request->input('mode') === 'speech';
        $data = $request->validate(['name' => 'required|string|max:100', 'mode' => 'required|in:speech,dub,h3'] + ($speech ? [
            'language' => ['required', Rule::in(config('voice.languages'))],
            'lines' => 'required|array|min:1|max:12', 'lines.*' => 'array:voice,text,pause',
            'lines.*.voice' => 'required|string|max:48', 'lines.*.text' => 'required|string|max:350',
            'lines.*.pause' => 'required|numeric|min:0|max:15',
        ] : [
            'video' => 'required_without:clip|prohibits:clip|file|mimetypes:video/mp4|max:40960',
            'clip' => 'nullable|required_without:video|integer|min:1',
            'audio' => 'required_without:track|prohibits:track|'.self::AUDIO,
            'track' => 'nullable|required_without:audio|integer|min:1',
            'direction' => 'nullable|string|max:1000',
        ]));
        if (!Cache::has('voice-worker-online')) {
            return back()->withErrors(['worker' => 'The voice worker is offline. Try again when it connects.'])->withInput();
        }
        $this->checkSpace();
        $saved = [];
        try {
            DB::transaction(function () use ($data, $speech, $queue, &$saved) {
                $uid = auth()->id();
                User::lockForUpdate()->findOrFail($uid);
                abort_if($this->jobs()->active()->exists(), 409, 'Finish your current voice job first.');
                $payload = [];
                $files = [];
                if ($speech) {
                    $payload = ['lines' => array_values($data['lines']), 'language' => $data['language'], 'transcripts' => []];
                    foreach ($payload['lines'] as $line) {
                        $key = $line['voice'];
                        if (in_array($key, config('voice.speakers'), true)) {
                            continue;
                        }
                        abort_unless(preg_match('/^sample_([1-9][0-9]*)$/D', $key, $match), 422);
                        $profile = $this->profiles()->where('id', $match[1])->firstOrFail();
                        $files[$key] = $profile->sample;
                        $payload['transcripts'][$key] = $profile->transcript;
                    }
                } else {
                    abort_if($queue->videoBusy($uid), 409, 'A video is already active.');
                    $payload['direction'] = $data['direction'] ?? '';
                    foreach (['video', 'audio'] as $key) {
                        if (isset($data[$key])) {
                            $file = $data[$key]->store("voice/$uid", 'local');
                        } else {
                            $source = $key === 'video' ? $this->clips()->findOrFail($data['clip'])->path
                                : $this->jobs()->where('mode', 'speech')->where('status', 'completed')->findOrFail($data['track'])->result;
                            $file = "voice/$uid/".bin2hex(random_bytes(20));
                            abort_unless(Storage::disk('local')->copy($source, $file), 500);
                        }
                        abort_unless($file, 500);
                        $saved[] = $files[$key] = $file;
                    }
                }
                VoiceJob::create(['user_id' => $uid, 'name' => $data['name'], 'mode' => $data['mode'],
                    'payload' => $payload, 'files' => $files, 'status' => 'queued']);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($saved);
            throw $e;
        }

        return redirect()->route('voice.index')->with('status', 'Queued. Your result will appear in Recent renders.');
    }

    public function status(int $id)
    {
        return response()->json($this->jobs()->findOrFail($id)->only('status'))->header('Cache-Control', 'no-store');
    }
}
