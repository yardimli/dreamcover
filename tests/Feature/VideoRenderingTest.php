<?php

namespace Tests\Feature;

use App\Models\LocalStudioGeneration as Run;
use App\Models\LocalStudioProject as Project;
use App\Models\User;
use App\Services\LocalStudioFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class VideoRenderingTest extends TestCase
{
    private const API = '/api/render/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2014_10_12_000000_create_users_table', '2026_08_30_000000_add_is_admin_to_users_table',
            '2026_12_15_120000_create_local_studio', '2026_12_28_000001_add_video_render_access',
            '2026_12_28_000002_create_voice_studio', '2026_12_28_000003_add_voice_api_access'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        DB::statement('create table prompts (id integer, generation_type text, render_status integer, user_id integer, filename text, model text, upscale_status integer, notes text)');
        $this->withoutVite();
        config(['local-studio.enabled' => true, 'local-studio.hub' => 'https://hub.test', 'local-studio.token' => 'relay']);
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['https://hub.test/api/video/relay/catalog' => Http::response([
            'models' => [], 'ratios' => [], 'videos' => ['movie' => ['version' => 1, 'supports_last_frame' => false,
                'max_references' => 0, 'parameters' => ['seconds' => ['type' => 'integer', 'min' => 5, 'max' => 10]]]],
        ])]);
    }

    private function connect(): User
    {
        $key = 'dcv_'.bin2hex(random_bytes(32));
        $this->withToken($key);

        return User::factory()->create(['render_enabled' => true, 'render_key_hash' => hash('sha256', $key)]);
    }

    private function upload(): int
    {
        return $this->post(self::API.'/frames', ['image' => UploadedFile::fake()->image('frame.png')])
            ->assertCreated()->json('frame_id');
    }

    private function payload(int $first): array
    {
        return ['request_id' => (string) Str::uuid(), 'first' => $first, 'prompt' => 'Pan left',
            'engine' => 'movie', 'version' => 1, 'parameters' => ['seconds' => 5]];
    }

    private function tool(string $name, array $args = [])
    {
        return $this->postJson(self::API.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args]])->assertOk();
    }

    public function test_overview_links_to_agent_instructions(): void
    {
        $user = $this->connect();
        $overview = $this->actingAs($user)->get('/home')->assertOk();
        $guide = $this->get('/rendering')->assertOk()->assertSee('Running on localhost?');
        foreach (['connect', 'key', 'first-video', 'api'] as $anchor) {
            $overview->assertSee(route('render.guide').'#'.$anchor);
            $guide->assertSee('id="'.$anchor.'"', false);
        }
        config(['local-studio.enabled' => false]);
        $this->get('/home')->assertOk()->assertDontSee('Connect an MCP agent');
    }

    public function test_loopback_origins_require_keys_and_external_origins_remain_blocked(): void
    {
        $url = self::API.'/mcp';
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        $this->withHeader('Origin', 'http://localhost:3000')->postJson($url, $ping)->assertUnauthorized();
        $this->connect();
        foreach (['http://localhost:3000', 'http://127.0.0.1:8080', 'http://[::1]:5173', 'https://localhost'] as $origin) {
            $this->withHeader('Origin', $origin)->postJson($url, $ping)->assertOk()->assertJsonPath('id', 1);
            $this->getJson(self::API.'/queue')->assertOk();
        }
        foreach (['null', 'http://localhost.example.org', 'https://127.0.0.1:99999', 'http://localhost@external.test', 'https://example.org'] as $origin) {
            $this->withHeader('Origin', $origin)->postJson($url, $ping)->assertForbidden();
        }
    }

    public function test_keys_require_permission_and_are_rotated_and_revoked(): void
    {
        $this->get('/rendering')->assertOk()->assertSee('Sign in to connect');
        $this->getJson(self::API.'/catalog')->assertUnauthorized();
        $user = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $url = '/admin/users/'.$user->id.'/rendering';
        $this->actingAs($user)->put($url, ['enabled' => 1])->assertForbidden();
        $this->post('/rendering/key')->assertForbidden();
        $this->actingAs($admin)->put($url, ['enabled' => 1])->assertRedirect();
        $key = $this->actingAs($user->fresh())->post('/rendering/key')->assertOk()->viewData('key');
        $this->assertSame(hash('sha256', $key), $user->fresh()->render_key_hash);
        $this->get('/rendering')->assertDontSee($key);
        $this->withToken($key)->getJson(self::API.'/catalog')->assertOk();
        $next = $this->post('/rendering/key')->assertOk()->viewData('key');
        $this->getJson(self::API.'/catalog')->assertUnauthorized();
        $this->withToken($next)->getJson(self::API.'/catalog')->assertOk();
        $this->actingAs($admin)->put($url, ['enabled' => 0])->assertRedirect();
        $this->getJson(self::API.'/catalog')->assertUnauthorized();
        $this->assertNull($user->fresh()->render_key_hash);
    }

    public function test_mcp_handshake_and_shared_slot_with_http(): void
    {
        $this->connect();
        $url = self::API.'/mcp';
        $rpc = ['jsonrpc' => '2.0', 'id' => 0];
        $this->postJson($url, $rpc + ['method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']])
            ->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18');
        $this->postJson($url, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
        $this->postJson($url, $rpc + ['method' => 'tools/list'])->assertJsonCount(6, 'result.tools');
        $this->tool('video_catalog')->assertJsonPath('result.structuredContent.videos.movie.version', 1);
        $first = $this->tool('upload_frame', ['base64' => base64_encode(UploadedFile::fake()->image('x.png')->get())])
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.frame_id');
        $data = $this->payload($first);
        $id = $this->tool('render_video', $data)->assertJsonPath('result.isError', false)->json('result.structuredContent.id');
        $this->postJson(self::API.'/videos', $data)->assertStatus(202)->assertJsonPath('id', $id);
        $this->postJson(self::API.'/videos', $this->payload($first))->assertConflict();
        $this->tool('render_video', $this->payload($first))->assertJsonPath('result.isError', true);
        $this->getJson(self::API.'/queue')->assertJsonPath('video.id', $id);
        $this->assertDatabaseCount('local_studio_queue', 1);
        $this->tool('cancel_video', ['id' => $id])->assertJsonPath('result.structuredContent.cancel_requested', true);
        $this->postJson(self::API.'/videos', $this->payload($first))->assertConflict();
        Run::findOrFail($id)->update(['status' => 'cancelled']);
        $this->postJson(self::API.'/videos', $this->payload($first))->assertStatus(202);
        $this->withHeader('Origin', 'https://invalid.test')->postJson($url, $rpc + ['method' => 'ping'])->assertForbidden();
    }

    public function test_accounts_have_independent_slots_and_private_media(): void
    {
        $this->connect();
        $ownerKey = $this->defaultHeaders['Authorization'];
        $first = $this->upload();
        $url = self::API.'/videos';
        $id = $this->postJson($url, $this->payload($first))->assertStatus(202)->json('id');
        $run = Run::findOrFail($id);
        $this->getJson("$url/$id/download")->assertConflict();
        $this->connect();
        $this->getJson("$url/$id")->assertNotFound();
        $this->postJson("$url/$id/cancel")->assertNotFound();
        $this->postJson($url, $this->payload($first))->assertUnprocessable();
        $this->postJson($url, $this->payload($this->upload()))->assertStatus(202);
        $tmp = tmpfile();
        fwrite($tmp, '0000ftypmp42');
        app(LocalStudioFiles::class)->store($run->project, stream_get_meta_data($tmp)['uri'], 'video', 'movie', $run);
        $this->getJson("$url/$id/download")->assertNotFound();
        $this->withHeader('Authorization', $ownerKey)->getJson("$url/$id")->assertJsonPath('finished', true);
        $this->get("$url/$id/download")->assertDownload("video-$id.mp4");
        $this->assertDatabaseCount('local_studio_generations', 2);
    }

    public function test_local_studio_also_reserves_the_slot_and_keeps_its_jobs_private(): void
    {
        $user = $this->connect();
        $first = $this->upload();
        $project = Project::create(['user_id' => $user->id, 'name' => 'Private']);
        $url = '/local-studio/'.$project->id;
        $frame = $this->actingAs($user)->post($url.'/upload', ['image' => UploadedFile::fake()->image('x.jpg')])->json('id');
        $this->postJson($url.'/generate', $this->payload($frame) + ['prompts' => ['Pan'], 'references' => []])->assertCreated();
        $this->getJson(self::API.'/queue')->assertExactJson(['busy' => true, 'video' => null]);
        $this->getJson(self::API.'/videos/'.Run::first()->id)->assertNotFound();
        $this->postJson(self::API.'/videos', $this->payload($first))->assertConflict();
    }

    public function test_voice_scope_sample_script_and_video(): void
    {
        config(['voice.enabled' => true]);
        cache()->put('voice-worker-online', true);
        $user = $this->connect();
        $api = self::API.'/voice';
        $this->getJson("$api/catalog")->assertForbidden();
        $user->forceFill(['render_voices' => true])->save();
        $this->postJson(self::API.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertJsonCount(12, 'result.tools');
        $audio = 'RIFF'.pack('V', 96036).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 96000).str_repeat("\0", 96000);
        $input = ['request_id' => (string) Str::uuid(), 'name' => 'Alex', 'transcript' => 'Private example', 'base64' => base64_encode($audio)];
        $this->tool('create_voice', $input)->assertJsonPath('result.isError', true);
        $this->tool('create_voice', $input + ['consent' => true])->assertJsonPath('result.structuredContent.voice', 'sample_1');
        $this->postJson("$api/profiles", $input + ['consent' => true])->assertJsonPath('voice', 'sample_1');
        $this->tool('voice_catalog')->assertJsonPath('result.structuredContent.profiles.0.voice', 'sample_1')->assertDontSee('Private example');
        $script = ['name' => 'Clip', 'request_id' => (string) Str::uuid(), 'language' => 'English',
            'lines' => [['voice' => 'sample_1', 'text' => 'Hello', 'pause' => 0]]];
        $this->tool('render_speech', $script)->assertJsonPath('result.structuredContent.id', 1);
        $this->postJson("$api/speech", $script)->assertJsonPath('id', 1);
        $this->getJson("$api/jobs/1/download")->assertConflict();
        Storage::disk('local')->put('track.wav', $audio);
        \App\Models\VoiceJob::first()->update(['status' => 'completed', 'result' => 'track.wav']);
        $this->tool('voice_status', ['id' => 1])->assertJsonPath('result.structuredContent.finished', true);
        $this->get("$api/jobs/1/download")->assertDownload('voice-1.wav');
        $first = $this->upload();
        $id = $this->postJson(self::API.'/videos', $this->payload($first))->assertStatus(202)->json('id');
        $run = Run::findOrFail($id);
        $tmp = tmpfile();
        fwrite($tmp, '0000ftypmp42');
        app(LocalStudioFiles::class)->store($run->project, stream_get_meta_data($tmp)['uri'], 'video', 'movie', $run);
        $dub = ['name' => 'Dub', 'request_id' => (string) Str::uuid(), 'video_id' => $id, 'track_id' => 1, 'mode' => 'h3'];
        $this->tool('dub_video', $dub)->assertJsonPath('result.structuredContent.id', 2);
        $this->postJson("$api/dub", $dub)->assertJsonPath('id', 2);
        $this->getJson(self::API.'/queue')->assertJsonPath('busy', true);
        $this->postJson(self::API.'/videos', $this->payload($first))->assertConflict();
        $this->connect()->forceFill(['render_voices' => true])->save();
        $this->getJson("$api/jobs/1/download")->assertNotFound();
        $this->getJson("$api/jobs/2")->assertNotFound();
        $this->postJson("$api/dub", $dub)->assertNotFound();
        $this->postJson("$api/speech", $script)->assertNotFound();
    }

    public function test_audio_video_uses_only_owned_frames_and_does_not_grant_voice_access(): void
    {
        config(['voice.enabled' => true]);
        cache()->put('voice-worker-online', true);
        $this->connect();
        $audio = 'RIFF'.pack('V', 96036).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 96000).str_repeat("\0", 96000);
        $args = ['request_id' => (string) Str::uuid(), 'name' => 'Scene', 'seconds' => 10,
            'first' => $this->upload(), 'references' => [$this->upload(), $this->upload()],
            'prompt' => 'Use <Audio 1>', 'base64' => base64_encode($audio)];
        $this->tool('render_with_audio', $args)->assertJsonPath('result.structuredContent.id', 1);
        $this->postJson(self::API.'/voice/images', $args)->assertJsonPath('id', 1);
        $this->tool('voice_status', ['id' => 1])->assertJsonPath('result.structuredContent.mode', 'images');
        $this->getJson(self::API.'/voice/catalog')->assertForbidden();
        $this->getJson(self::API.'/queue')->assertJsonPath('busy', true);
        $this->assertSame(['frame_0', 'frame_1', 'frame_2', 'audio'], array_keys(\App\Models\VoiceJob::first()->files));
        $this->postJson(self::API.'/videos', $this->payload($args['first']))->assertConflict();
        $this->connect();
        $this->upload();
        $this->getJson(self::API.'/voice/jobs/1')->assertNotFound();
        $this->postJson(self::API.'/voice/images', $args)->assertNotFound();
    }
}
