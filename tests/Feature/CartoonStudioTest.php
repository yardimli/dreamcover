<?php

namespace Tests\Feature;

use App\Models\CartoonEpisode;
use App\Models\User;
use App\Models\VoiceJob;
use App\Services\LocalStudioPrompts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CartoonStudioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['2014_10_12_000000_create_users_table', '2026_12_15_120000_create_local_studio',
            '2026_12_28_000001_add_video_render_access','2026_12_28_000002_create_voice_studio',
            '2026_12_28_000003_add_voice_api_access','2026_12_28_000004_create_cartoon_episodes'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        DB::statement('create table prompts (id integer, generation_type text, render_status integer, user_id integer, filename text, model text, upscale_status integer, notes text)');
        $this->withoutVite();
        Storage::fake('local');
        config(['voice.enabled'=>true,'local-studio.enabled'=>true,'services.openrouter.key'=>'test']);
        cache()->put('voice-worker-online', true);
        Http::preventStrayRequests();
    }

    public function test_private_board_writing_scene_and_queue(): void
    {
        $base = '/cartoon-studio';
        $this->get($base)->assertRedirect('/login');
        $owner = User::factory()->create();
        $this->actingAs($owner)->get($base)->assertOk();
        $this->post($base,['title'=>'Pilot'])->assertRedirect("$base/1");
        $url = "$base/1";
        $this->get($url)->assertOk()->assertSee('Pilot');
        $ep = CartoonEpisode::firstOrFail();
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $this->getJson("$url/media")->assertNotFound();
        $this->get("$url/film")->assertNotFound();
        $this->actingAs($owner);
        $this->mock(LocalStudioPrompts::class)->shouldReceive('models')->andReturn([['id'=>'author']]);
        $scene = ['title'=>'The fan','frame'=>'A boy','script'=>'Look up','dialogue'=>'Hi','location'=>'Museum'];
        Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode(['scenes'=>[$scene]])]]]])]);
        $this->postJson("$url/write",['model'=>'author','count'=>1])->assertOk()->assertJsonPath('scenes.0.title','The fan');
        $board = $ep->board;
        $file = UploadedFile::fake()->image('a.png');
        $asset = $this->post('/local-studio/'.$ep->project_id.'/upload',['image'=>$file])->assertSuccessful()->json('id');
        $board['cast'][] = ['name'=>'Milo','description'=>'yellow','asset'=>$asset];
        $board['scenes'][] = $scene + ['seconds'=>10,'voice'=>'Aiden','pause'=>0,'effect'=>'both','refs'=>[],'cast'=>[0],'asset'=>$asset];
        $this->putJson($url,['board'=>$board,'revision'=>1])->assertOk()->assertJsonPath('revision',2);
        $this->putJson($url,['board'=>$board,'revision'=>1])->assertConflict();
        $this->get("$url/film")->assertConflict();
        $this->postJson("$url/render",['revision'=>2,'index'=>0,'kind'=>'video'])->assertUnprocessable();
        $this->postJson("$url/render",['revision'=>2,'index'=>0,'kind'=>'speech'])->assertOk()->assertJsonPath('board.scenes.0.track',1);
        Storage::disk('local')->put('voice.wav','test');
        VoiceJob::first()->update(['result'=>'voice.wav','status'=>'completed']);
        $this->postJson("$url/render",['revision'=>3,'index'=>0,'kind'=>'video'])->assertOk()->assertJsonPath('board.scenes.0.video',2);
        $this->getJson("$url/media")->assertOk()->assertJsonPath('jobs.2.status','queued')->assertDontSee('voice.wav');
        $this->assertNull(VoiceJob::find(2)->api_request);
        $this->assertSame('both', VoiceJob::find(2)->payload['effect']);
        $this->postJson("$url/render",['revision'=>4,'index'=>0,'kind'=>'video'])->assertConflict();
    }
}
