<?php

namespace App\Services;

use App\Models\LocalStudioGeneration as Run;
use App\Models\LocalStudioProject as Project;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

class VideoRendering
{
    public function __construct(
        private LocalStudioHub $hub,
        private LocalStudioFiles $files,
        private LocalStudioQueue $queue,
    ) {}

    public function catalog(): array
    {
        try {
            return ['videos' => $this->hub->catalog()['videos']];
        } catch (\Illuminate\Http\Client\HttpClientException $e) {
            abort(503, 'Video catalog unavailable. Try again later.');
        }
    }

    private function project(User $user): Project
    {
        return Project::firstOrCreate(['user_id' => $user->id, 'third_party' => true], ['name' => 'Third-party rendering']);
    }

    public function upload(User $user, array $input): array
    {
        $limit = 'render-upload:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($limit, 12), 429, 'Wait before uploading more frames.');
        RateLimiter::hit($limit);
        if (isset($input['image'])) {
            $image = validator($input, ['image' => 'required|file|image|mimes:jpg,jpeg,png,webp|max:20480'])->validate()['image'];
            $path = $image->getRealPath();
        } else {
            $encoded = validator($input, ['base64' => 'required|string|max:27962028'])->validate()['base64'];
            $bytes = base64_decode($encoded, true);
            abort_if(!$bytes || strlen($bytes) > 20971520, 422, 'Expected a base64 image of at most 20 MiB.');
            $tmp = tmpfile();
            throw_unless($tmp && fwrite($tmp, $bytes) === strlen($bytes), new \RuntimeException('Frame storage unavailable.'));
            $path = stream_get_meta_data($tmp)['uri'];
        }
        $asset = $this->files->store($this->project($user), $path, 'upload', 'frame');

        return ['frame_id' => $asset->id, 'width' => $asset->width, 'height' => $asset->height];
    }

    public function submit(User $user, array $data): array
    {
        validator($data, [
            'prompt' => 'required|string|max:10000', 'first' => 'required|integer|min:1',
            'prompts' => 'prohibited', 'count' => 'prohibited',
        ])->validate();
        $this->catalog();
        $project = $this->project($user);
        $payload = ['prompts' => [$data['prompt']]] + $data + ['references' => []];
        $batch = $this->queue->generate($project, $payload, true);

        return $this->present($batch->generations()->where('kind', 'video')->oldest('id')->firstOrFail());
    }

    private function find(User $user, int $id): Run
    {
        return Run::where('kind', 'video')->whereHas('project', fn ($q) => $q
            ->where('user_id', $user->id)->where('third_party', true))->findOrFail($id);
    }

    public function status(User $user, ?int $id = null): array
    {
        if ($id !== null) {
            return $this->present($this->find($user, $id));
        }
        $run = Run::active()->where('kind', 'video')
            ->whereHas('project', fn ($q) => $q->where('user_id', $user->id))->first();

        return ['busy' => $run !== null || \App\Models\VoiceJob::videoBusy($user->id),
            'video' => $run?->project->third_party ? $this->present($run) : null];
    }

    public function action(User $user, int $id, string $action): array
    {
        $run = $this->find($user, $id);

        return $this->present($this->queue->action($run->project, $id, $action));
    }

    public function completedAsset(User $user, int $id)
    {
        $run = $this->find($user, $id);
        abort_unless($run->status === 'completed', 409, 'Video is not ready.');
        return $run->project->assets()->where('generation_id', $id)->where('kind', 'video')->firstOrFail();
    }

    public function download(User $user, int $id)
    {
        $asset = $this->completedAsset($user, $id);
        return response()->download($asset->file(), "video-$id.mp4", ['Content-Type' => 'video/mp4']);
    }

    private function present(Run $run): array
    {
        return $run->only(['id', 'status', 'progress', 'position', 'cancel_requested']) + [
            'finished' => in_array($run->status, Run::FINISHED, true),
            'download_url' => $run->status === 'completed' ? route('render.download', $run->id) : null,
        ];
    }
}
