<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VoiceJob;
use App\Services\LocalStudioQueue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VoiceStudioTest extends TestCase
{
    private User $owner;
    private const WORKER = '/api/voice-worker';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2014_10_12_000000_create_users_table', '2026_12_15_120000_create_local_studio',
            '2026_12_28_000001_add_video_render_access', '2026_12_28_000002_create_voice_studio',
            '2026_12_28_000003_add_voice_api_access'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        DB::statement('create table prompts (id integer, generation_type text, render_status integer, user_id integer)');
        $this->withoutVite();
        Storage::fake('local');
        config(['voice.enabled' => true, 'voice.worker_hash' => hash('sha256', 'test-worker')]);
        $this->owner = User::factory()->create();
    }

    private function online(): void
    {
        $this->withToken('test-worker')->postJson(self::WORKER.'/claim')->assertNoContent();
        $this->actingAs($this->owner);
    }

    private function sample(): array
    {
        return ['name' => 'Alex', 'transcript' => 'Test recording', 'sample' => UploadedFile::fake()->create('clip.wav', 5, 'audio/x-wav')];
    }

    private function script(string $voice = 'Ryan'): array
    {
        return ['name' => 'Preview', 'mode' => 'speech', 'language' => 'English', 'lines' => [
            ['voice' => $voice, 'text' => 'Hello', 'pause' => 0],
            ['voice' => 'Aiden', 'text' => 'Welcome', 'pause' => 0.3],
        ]];
    }

    public function test_private_library_and_worker_delivery(): void
    {
        $this->get('/voice-studio')->assertRedirect('/login');
        $this->postJson(self::WORKER.'/claim')->assertUnauthorized();
        $this->online();
        $this->get('/voice-studio')->assertOk()->assertSee('Test a voice');
        $this->post('/voice-studio/profiles', $this->sample())->assertSessionHasErrors('consent');
        $this->post('/voice-studio/profiles', $this->sample() + ['consent' => 'on'])->assertSessionHasNoErrors();
        $this->get('/voice-studio/sample/1')->assertOk();
        $this->post('/voice-studio/render', $this->script('sample_1'))->assertSessionHasNoErrors();
        $this->postJson('/voice-studio/render', $this->script())->assertConflict();
        $this->delete('/voice-studio/sample/1')->assertConflict();
        $claim = $this->postJson(self::WORKER.'/claim')->assertOk()->assertJsonPath('data.lines.1.voice', 'Aiden');
        $this->postJson(self::WORKER.'/claim')->assertNoContent();
        $this->getJson(self::WORKER.'/1/sample_1')->assertNotFound();
        $this->withHeader('X-Voice-Claim', $claim->json('token'))->get(self::WORKER.'/1/sample_1')->assertOk();
        $this->post(self::WORKER.'/1', ['status' => 'completed', 'output' => UploadedFile::fake()->create('a.wav', 42, 'audio/x-wav')])->assertNoContent();
        $this->getJson(self::WORKER.'/1/sample_1')->assertNotFound();
        $this->get('/voice-studio/result/1')->assertOk();
        $this->get('/voice-studio')->assertOk()->assertSee('Download WAV');
        $this->actingAs(User::factory()->create());
        $this->postJson('/voice-studio/render', $this->script('sample_1'))->assertNotFound();
        $this->get('/voice-studio/sample/1')->assertNotFound();
        $this->get('/voice-studio/result/1')->assertNotFound();
        $this->delete('/voice-studio/sample/1')->assertNotFound();
        $this->actingAs($this->owner)->delete('/voice-studio/sample/1')->assertRedirect();
        $this->assertDatabaseCount('voice_profiles', 0);
    }

    public function test_video_uses_shared_slot_and_handles_failed_worker(): void
    {
        $this->online();
        $this->post('/voice-studio/render', [
            'name' => 'H3', 'mode' => 'h3', 'clip' => null, 'track' => null,
            'video' => UploadedFile::fake()->create('v.mp4', 100, 'video/mp4'),
            'audio' => UploadedFile::fake()->create('a.wav', 50, 'audio/wav'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue(app(LocalStudioQueue::class)->videoBusy($this->owner->id));
        $claim = $this->postJson(self::WORKER.'/claim')->assertOk()->json('token');
        $this->withHeader('X-Voice-Claim', $claim)->postJson(self::WORKER.'/1', ['status' => 'failed', 'code' => 'length'])->assertNoContent();
        $this->assertFalse(app(LocalStudioQueue::class)->videoBusy($this->owner->id));
        $this->assertSame('failed', VoiceJob::first()->status);
        $this->assertEmpty(Storage::disk('local')->allFiles());
        $this->postJson('/voice-studio/render', ['mode' => 'dub', 'name' => 'bad', 'clip' => 100, 'track' => 100])->assertNotFound();
    }

    public function test_h3_with_existing_video_and_rendered_speech_keeps_both_sources(): void
    {
        $this->online();
        $project = \App\Models\LocalStudioProject::create(['user_id' => $this->owner->id, 'name' => 'Test']);
        $disk = Storage::disk('local');
        $disk->put('original.mp4', 'source video');
        $disk->put('original.wav', 'original speech');
        $clip = $project->assets()->create(['kind' => 'video', 'path' => 'original.mp4', 'name' => 'Test', 'mime' => 'video/mp4']);
        $speech = VoiceJob::create(['user_id' => $this->owner->id, 'name' => 'Voice', 'mode' => 'speech',
            'status' => 'completed', 'result' => 'original.wav', 'payload' => [], 'files' => []]);
        $data = ['name' => 'New video', 'mode' => 'h3', 'clip' => $clip->id, 'track' => $speech->id, 'direction' => 'One speaker.'];
        $this->actingAs(User::factory()->create())->postJson('/voice-studio/render', $data)->assertNotFound();
        $this->actingAs($this->owner)->post('/voice-studio/render', $data)->assertSessionHasNoErrors();
        $job = VoiceJob::where('mode', 'h3')->firstOrFail();
        $this->assertSame('source video', $disk->get($job->files['video']));
        $this->assertSame('original speech', $disk->get($job->files['audio']));
        $this->delete('/voice-studio/result/'.$job->id)->assertRedirect();
        $disk->assertExists(['original.wav', 'original.mp4']);
        $disk->assertMissing(array_values($job->files));
    }
}
