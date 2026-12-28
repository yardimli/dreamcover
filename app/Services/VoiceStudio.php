<?php

namespace App\Services;

use App\Models\LocalStudioAsset;
use App\Models\LocalStudioProject;
use App\Models\User;
use App\Models\VoiceJob;
use App\Models\VoiceProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class VoiceStudio
{
    private const AUDIO = 'file|mimetypes:audio/wav,audio/x-wav,audio/vnd.wave,audio/mpeg,audio/mp3,audio/flac,audio/x-flac|max:12288';

    public function __construct(private int $uid) {}

    public function profiles()
    {
        return VoiceProfile::where('user_id', $this->uid);
    }

    public function jobs()
    {
        return VoiceJob::where('user_id', $this->uid);
    }

    private function checkSpace(): void
    {
        $disk = Storage::disk('local');
        $free = disk_free_space($disk->path(''));
        abort_if($free !== false && $free < 1024 ** 3, 503, 'Voice storage is low. Contact an administrator.');
        $bytes = 0;
        foreach ($disk->files('voice/'.$this->uid) as $file) {
            $bytes += $disk->size($file);
        }
        abort_if($bytes >= 512 * 1024 ** 2, 422, 'Remove old voice renders or samples to free up space.');
    }

    public function clips()
    {
        return LocalStudioAsset::where('kind', 'video')->whereIn('project_id', DB::table('local_studio_projects')
            ->select('id')->where('user_id', $this->uid));
    }

    public function save(array $input, ?string $uuid = null): int
    {
        $data = validator($input, ['name' => 'required|string|max:80', 'sample' => 'required|'.self::AUDIO,
            'transcript' => 'required|string|max:800', 'consent' => 'accepted'])->validate();
        return DB::transaction(function () use ($data, $uuid) {
            User::lockForUpdate()->findOrFail($this->uid);
            if ($uuid && ($previous = $this->profiles()->where('api_request', $uuid)->first())) {
                return $previous->id;
            }
            abort_if($this->profiles()->count() >= 30, 422, 'Voice library full.');
            $this->checkSpace();
            $sample = $data['sample']->store('voice/'.$this->uid, 'local');
            abort_unless($sample, 500);
            try {
                return $this->profiles()->insertGetId(['name' => $data['name'], 'user_id' => $this->uid, 'sample' => $sample,
                    'transcript' => $data['transcript'], 'created_at' => now(), 'updated_at' => now(), 'consented_at' => now()]
                    + ($uuid ? ['api_request' => $uuid] : []));
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($sample);
                throw $e;
            }
        });
    }

    public function render(array $input, ?string $uuid = null, ?LocalStudioProject $cartoon = null): VoiceJob
    {
        $speech = ($input['mode'] ?? null) === 'speech';
        $images = ($uuid || $cartoon) && ($input['mode'] ?? null) === 'images';
        $rules = $images ? [
            'first' => 'required|integer|min:1', 'references' => 'sometimes|array|max:4',
            'references.*' => 'integer|min:1|distinct', 'audio' => $cartoon ? 'prohibited' : 'required|'.self::AUDIO,
            'track' => $cartoon ? 'nullable|integer|min:1' : 'prohibited',
            'effect' => $cartoon ? 'required|in:none,room,ceiling_on,desk_on,both,desk_off,ceiling_off' : 'prohibited',
            'prompt' => 'required|string|max:10000', 'seconds' => 'required|integer|min:5|max:15',
            'seed' => 'sometimes|integer|min:0|max:9007199254740988',
        ] : ($speech ? [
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
        ]);
        $data = validator($input, ['name' => 'required|string|max:100',
            'mode' => $images ? 'required|in:images' : 'required|in:speech,dub,h3'] + $rules)->validate();
        $saved = [];
        try {
            return DB::transaction(function () use ($data, $speech, $images, $uuid, $cartoon, &$saved) {
                $uid = $this->uid;
                User::lockForUpdate()->findOrFail($uid);
                if ($uuid && ($previous = $this->jobs()->where('api_request', $uuid)->first())) {
                    abort_if($previous->mode !== $data['mode'], 409, 'Request ID already used.');
                    return $previous;
                }
                abort_unless(Cache::has('voice-worker-online'), 503, 'Voice worker offline.');
                $this->checkSpace();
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
                    abort_if(app(LocalStudioQueue::class)->videoBusy($uid), 409, 'A video is already active.');
                    if ($images) {
                        abort_if($cartoon && ($cartoon->user_id != $uid || $cartoon->third_party), 403);
                        $project = $cartoon ?? LocalStudioProject::where('user_id', $uid)->where('third_party', true)->firstOrFail();
                        $payload = ['prompt' => $data['prompt'], 'seconds' => (int) $data['seconds']];
                        if ($cartoon) {
                            $payload['effect'] = $data['effect'];
                        }
                        if (isset($data['seed'])) {
                            $payload['seed'] = (int) $data['seed'];
                        }
                        foreach (array_merge([$data['first']], array_values($data['references'] ?? [])) as $i => $id) {
                            $asset = $project->assets()->where('mime', 'like', 'image/%')
                                ->when(!$cartoon, fn ($query) => $query->where('kind', 'upload'))->findOrFail($id);
                            $file = "voice/$uid/".bin2hex(random_bytes(20));
                            abort_unless(Storage::disk('local')->copy($asset->path, $file), 500);
                            $saved[] = $files["frame_$i"] = $file;
                        }
                    } else {
                        $payload['direction'] = $data['direction'] ?? '';
                    }
                    $keys = $images ? ['audio'] : ['video', 'audio'];
                    if ($cartoon && empty($data['track'])) {
                        $keys = [];
                    }
                    foreach ($keys as $key) {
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
                return VoiceJob::create(['user_id' => $uid, 'name' => $data['name'], 'mode' => $data['mode'],
                    'payload' => $payload, 'files' => $files, 'status' => 'queued'] + ($uuid ? ['api_request' => $uuid] : []));
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($saved);
            throw $e;
        }
    }
}
