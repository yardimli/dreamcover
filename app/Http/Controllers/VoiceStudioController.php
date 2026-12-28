<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\VoiceStudio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VoiceStudioController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(config('voice.enabled'), 404);
            abort_if(session('impersonator_id'), 403);
            return $next($request);
        });
    }

    private function studio(): VoiceStudio
    {
        return new VoiceStudio(auth()->id());
    }

    public function index()
    {
        $profiles = $this->studio()->profiles()->latest('id')->get();
        $jobs = $this->studio()->jobs()->latest('id')->paginate(12);
        $voices = collect(config('voice.speakers'))->mapWithKeys(fn ($v) => [$v => $v]);
        foreach ($profiles as $profile) {
            $voices['sample_'.$profile->id] = $profile->name;
        }
        $clips = $this->studio()->clips()->latest('id')->limit(60)->get();
        $tracks = $this->studio()->jobs()->where('mode', 'speech')->where('status', 'completed')->latest('id')->limit(60)->get();
        $online = Cache::has('voice-worker-online');
        $active = $this->studio()->jobs()->active()->first();

        return response()->view('voice.index', compact('profiles', 'jobs', 'voices', 'clips', 'tracks', 'online', 'active'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $this->studio()->save($request->all());

        return redirect()->route('voice.index')->with('status', 'Voice saved. Choose it below to test a line.');
    }

    public function media(string $type, int $id)
    {
        $file = $type === 'sample' ? $this->studio()->profiles()->where('id', $id)->firstOrFail()->sample
            : $this->studio()->jobs()->where('status', 'completed')->findOrFail($id)->result;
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
                $sample = $this->studio()->profiles()->where('id', $id)->firstOrFail();
                abort_if($this->studio()->jobs()->active()->get()->contains(fn ($job) => in_array($sample->sample, $job->files, true)), 409, 'Voice in use.');
                $this->studio()->profiles()->where('id', $id)->delete();
                return [$sample->sample];
            }
            $job = $this->studio()->jobs()->lockForUpdate()->findOrFail($id);
            abort_if($job->status === 'running' && $job->updated_at->gt(now()->subMinutes(5)), 409, 'Wait for the render to finish.');
            $job->delete();
            return array_filter([$job->result, ...array_intersect_key($job->files, array_flip(['video', 'audio', 'frame_0', 'frame_1', 'frame_2', 'frame_3', 'frame_4']))]);
        });
        Storage::disk('local')->delete(array_values($paths));
        return redirect()->route('voice.index')->with('status', 'Removed from your studio.');
    }

    public function render(Request $request)
    {
        if (!Cache::has('voice-worker-online')) {
            return back()->withErrors(['worker' => 'The voice worker is offline. Try again when it connects.'])->withInput();
        }
        $this->studio()->render($request->all());

        return redirect()->route('voice.index')->with('status', 'Queued. Your result will appear in Recent renders.');
    }

    public function status(int $id)
    {
        return response()->json($this->studio()->jobs()->findOrFail($id)->only('status'))->header('Cache-Control', 'no-store');
    }
}
