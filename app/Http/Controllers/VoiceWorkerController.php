<?php

namespace App\Http\Controllers;

use App\Models\VoiceJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VoiceWorkerController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $hash = config('voice.worker_hash');
            abort_unless(config('voice.enabled') && $hash && $request->bearerToken()
                && hash_equals($hash, hash('sha256', $request->bearerToken())), 401);
            Cache::put('voice-worker-online', true, 90);
            return $next($request);
        });
    }

    public function claim()
    {
        return DB::transaction(function () {
            VoiceJob::where('status', 'running')->where('updated_at', '<', now()->subMinutes(5))
                ->update(['status' => 'failed', 'claim' => null, 'error' => 'The worker stopped responding.']);
            $job = VoiceJob::where('status', 'queued')->oldest('id')->lockForUpdate()->first();
            if (!$job) {
                return response()->noContent();
            }
            $token = bin2hex(random_bytes(32));
            $job->update(['status' => 'running', 'claim' => hash('sha256', $token)]);

            return response()->json(['id' => $job->id, 'token' => $token, 'mode' => $job->mode,
                'inputs' => array_keys($job->files), 'data' => $job->payload])->header('Cache-Control', 'no-store');
        });
    }

    private function claimed(int $id): VoiceJob
    {
        return VoiceJob::where('status', 'running')->where('claim', hash('sha256', request()->header('X-Voice-Claim', '')))
            ->findOrFail($id);
    }

    public function input(int $id, string $key)
    {
        $job = $this->claimed($id);
        abort_unless(isset($job->files[$key]), 404);
        return response()->download(Storage::disk('local')->path($job->files[$key]), 'input.bin', ['Cache-Control' => 'no-store']);
    }

    public function update(Request $request, int $id)
    {
        $job = $this->claimed($id);
        $status = $request->validate(['status' => 'required|in:running,completed,failed'])['status'];
        if ($status === 'running') {
            $job->touch();
            return response()->noContent();
        }
        $path = null;
        if ($status === 'completed') {
            $speech = $job->mode === 'speech';
            $file = $request->validate(['output' => 'required|file|max:49152|mimetypes:'.($speech ? 'audio/x-wav,audio/wav,audio/vnd.wave' : 'video/mp4')])['output'];
            $path = $file->storeAs('voice/'.$job->user_id, bin2hex(random_bytes(16)).($speech ? '.wav' : '.mp4'), 'local');
            abort_unless($path, 500);
        }
        $error = $status === 'failed' ? match ($request->input('code')) {
            'short' => 'Use a clear recording of one speaker, 3 to 30 seconds long.',
            'length' => 'Use a 5 to 15 second video for H3 and a speech track no longer than the video.',
            'media' => 'Could not read the supplied media. Check its format and duration.',
            default => 'Render failed. Check the Windows voice worker and ComfyUI logs.',
        } : null;
        $changed = VoiceJob::whereKey($id)->where('claim', $job->claim)->where('status', 'running')->update([
            'status' => $status, 'claim' => null, 'result' => $path, 'error' => $error,
            'files' => json_encode([]), 'payload' => json_encode(collect($job->payload)->except('transcripts')->all()),
        ]);
        if (!$changed) {
            if ($path) Storage::disk('local')->delete($path);
            abort(409);
        }
        Storage::disk('local')->delete(array_values(array_intersect_key($job->files, array_flip(['video', 'audio', 'frame_0', 'frame_1', 'frame_2', 'frame_3', 'frame_4']))));
        return response()->noContent();
    }
}
