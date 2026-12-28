<?php

namespace App\Services;

use App\Jobs\SyncLocalStudio;
use App\Models\LocalStudioGeneration as Generation;
use App\Models\LocalStudioProject as Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LocalStudioQueue
{
    public function __construct(private LocalStudioHub $hub) {}

    public function videoBusy(int $userId): bool
    {
        return \App\Models\VoiceJob::videoBusy($userId)
            || Generation::active()->where('kind', 'video')->whereHas('project', fn ($q) => $q->where('user_id', $userId))->exists();
    }

    public function generate(Project $project, array $payload, bool $videoOnly = false)
    {
        $data = validator($payload, [
            'request_id' => 'required|uuid', 'engine' => 'required|string|max:100', 'version' => 'required|integer',
            'parameters' => 'present|array', 'seed' => 'nullable|integer|min:0|max:9007199254740988',
            'prompts' => 'required|array|min:1|max:4', 'prompts.*' => 'required|string|max:10000',
            'references' => 'present|array|max:9', 'references.*' => 'required|integer|min:1|distinct',
            'first' => 'nullable|integer|min:1', 'last' => 'nullable|integer|min:1',
        ])->validate();
        $hub = $this->hub;
        $hub->catalog();

        return DB::transaction(function () use ($project, $data, $hub, $videoOnly) {
            User::lockForUpdate()->findOrFail($project->user_id);
            Project::lockForUpdate()->findOrFail($project->id);
            $existing = $project->batches()->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_if($videoOnly && !$existing->generations()->where('kind', 'video')->exists(), 409, 'Request ID already used.');
                return $existing;
            }
            abort_if(\App\Models\LocalStudioBatch::where('request_id', $data['request_id'])->exists(), 409, 'Request already used.');
            $fields = $hub->validate($project, $data);
            abort_if($fields['kind'] === 'video' && $this->videoBusy($project->user_id), 409, 'Only one video can be active at a time.');
            abort_if($videoOnly && $fields['kind'] !== 'video', 422, 'Choose a video engine.');
            $batch = $project->batches()->create(['request_id' => $data['request_id']]);
            foreach (array_values($data['prompts']) as $i => $prompt) {
                $this->queue($project, $batch->id, $fields + ['prompt' => $prompt,
                    'seed' => isset($data['seed']) ? (int) $data['seed'] + $i : random_int(1, 9007199254740988)]);
            }

            return $batch;
        });
    }

    public function queue(Project $project, int $batch, array $fields): Generation
    {
        $run = $project->generations()->create($fields + ['batch_id' => $batch, 'status' => 'queued', 'request_id' => (string) Str::uuid()]);
        $project->touch();
        SyncLocalStudio::dispatch($run->id);

        return $run;
    }

    public function action(Project $project, int $id, string $action)
    {
        return DB::transaction(function () use ($project, $id, $action) {
            User::lockForUpdate()->findOrFail($project->user_id);
            Project::lockForUpdate()->findOrFail($project->id);
            $run = $project->generations()->lockForUpdate()->findOrFail($id);
            if ($action === 'retry') {
                abort_unless(in_array($run->status, ['failed', 'cancelled']) && $run->kind !== 'upscaled', 409);
                abort_if($run->kind === 'video' && $this->videoBusy($project->user_id), 409, 'A video is already active.');
                $ids = collect($run->inputs)->flatten()->filter()->unique();
                abort_if($project->assets()->whereIn('id', $ids)->count() !== $ids->count(), 422, 'Replace deleted references before retrying.');

                return $this->queue($project, $run->batch_id, $run->only(['kind', 'engine', 'version', 'prompt', 'parameters', 'inputs', 'seed']));
            }
            abort_if(in_array($run->status, Generation::FINISHED), 409);
            if ($action === 'cancel') {
                abort_if($run->kind === 'upscaled', 409);
                $run->update(['cancel_requested' => true]);
            } else {
                abort_unless($run->status === 'paused', 409);
            }
            if ($run->status === 'paused') {
                $run->update(['status' => 'forwarding', 'error' => null]);
                SyncLocalStudio::dispatch($run->id);
            }

            return $run;
        });
    }
}
