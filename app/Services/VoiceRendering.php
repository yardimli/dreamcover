<?php

namespace App\Services;

use App\Models\User;
use App\Models\VoiceJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class VoiceRendering
{
    public static function allowed(User $user): bool
    {
        return config('voice.enabled') && $user->render_voices;
    }

    public function call(User $user, string $tool, array $args)
    {
        abort_unless(config('voice.enabled'), 403);
        $studio = new VoiceStudio($user->id);
        $jobs = $studio->jobs()->whereNotNull('api_request');
        if (!self::allowed($user)) {
            abort_unless(in_array($tool, ['render_with_audio', 'voice_status', 'download'], true), 403,
                'Create a key with voice access on the rendering page.');
            $jobs->where('mode', 'images');
        }
        if ($tool === 'voice_catalog') {
            return ['online' => Cache::has('voice-worker-online'), 'busy' => $studio->jobs()->active()->exists(),
                'active_id' => $jobs->active()->value('id'),
                'languages' => config('voice.languages'), 'speakers' => config('voice.speakers'),
                'profiles' => $studio->profiles()->get(['id', 'name'])->map(fn ($p) => ['voice' => 'sample_'.$p->id, 'name' => $p->name])];
        }
        if (in_array($tool, ['voice_status', 'download'], true)) {
            $job = $jobs->findOrFail($args['id']);
            if ($tool === 'voice_status') {
                return $this->present($job);
            }
            abort_unless($job->status === 'completed', 409, 'Render is not ready.');
            $ext = $job->mode === 'speech' ? 'wav' : 'mp4';
            return Storage::disk('local')->download($job->result, "voice-$job->id.$ext");
        }
        $uuid = validator($args, ['request_id' => 'required|string|uuid'])->validate()['request_id'];
        if (in_array($tool, ['create_voice', 'render_with_audio'], true)) {
            $field = $tool === 'create_voice' ? 'sample' : 'audio';
            if (!isset($args[$field])) {
                $encoded = validator($args, ['base64' => 'required|string|max:16777216'])->validate()['base64'];
                $audio = base64_decode($encoded, true);
                abort_unless($audio, 422, 'Invalid sample.');
                $tmp = tmpfile();
                abort_unless($tmp && fwrite($tmp, $audio) === strlen($audio), 500);
                $args[$field] = new UploadedFile(stream_get_meta_data($tmp)['uri'], 'sample.wav', null, null, true);
            }
            if ($tool === 'render_with_audio') {
                return $this->present($studio->render(['mode' => 'images'] + $args, $uuid));
            }
            return ['voice' => 'sample_'.$studio->save($args, $uuid)];
        }
        if ($tool === 'render_speech') {
            return $this->present($studio->render(['mode' => 'speech'] + $args, $uuid));
        }
        abort_unless($tool === 'dub_video', 404);
        $data = validator($args, ['mode' => 'required|string|in:dub,h3', 'name' => 'required|string',
            'direction' => 'nullable|string', 'video_id' => 'required|integer|min:1', 'track_id' => 'required|integer|min:1'])->validate();
        $track = $jobs->where('mode', 'speech')->where('status', 'completed')->findOrFail($data['track_id']);
        $asset = app(VideoRendering::class)->completedAsset($user, $data['video_id']);
        return $this->present($studio->render($data + ['clip' => $asset->id, 'track' => $track->id], $uuid));
    }

    private function present(VoiceJob $job): array
    {
        return $job->only(['id', 'mode', 'status', 'error']) + [
            'finished' => in_array($job->status, ['completed', 'failed'], true),
            'download_url' => $job->status === 'completed' ? route('render.voice.download', $job->id) : null,
        ];
    }
}
