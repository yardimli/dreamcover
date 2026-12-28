<?php

namespace App\Http\Controllers;

use App\Models\CartoonEpisode as Episode;
use App\Models\LocalStudioProject;
use App\Services\LocalStudioHub;
use App\Services\LocalStudioPrompts;
use App\Services\LocalStudioQueue;
use App\Services\VoiceStudio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class CartoonController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(config('local-studio.enabled'), 404);
            abort_if(session('impersonator_id'), 403);
            return $next($request);
        });
    }

    private function episode(int $id): Episode
    {
        return Episode::owned(auth()->id())->findOrFail($id);
    }

    public function index(?int $id = null)
    {
        $episodes = Episode::owned(auth()->id())->latest('id')->get(['id','title']);
        $id ??= $episodes->first()?->id;
        $episode = $id ? $this->episode($id) : null;
        $voices = collect(config('voice.speakers'))->mapWithKeys(fn ($v) => [$v => $v]);
        if (config('voice.enabled')) {
            foreach ((new VoiceStudio(auth()->id()))->profiles()->get() as $profile) {
                $voices['sample_'.$profile->id] = $profile->name;
            }
        }
        return response()->view('cartoons', compact('episodes','episode','voices'))->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request)
    {
        $title = $request->validate(['title' => 'required|string|max:120'])['title'];
        $episode = DB::transaction(function () use ($title) {
            $project = LocalStudioProject::create(['user_id' => auth()->id(), 'name' => $title]);
            return Episode::create(['project_id' => $project->id, 'title' => $title,
                'board' => ['title' => $title, 'brief' => '', 'style' => 'Cinematic stylized 3D family animation, warm light, expressive faces and tactile details.',
                    'cast' => [], 'scenes' => []]]);
        });
        return redirect()->route('cartoon.show', $episode->id);
    }

    public function media(int $id)
    {
        $episode = $this->episode($id);
        $p = $episode->project;
        $scenes = collect($episode->board['scenes']);
        $ids = $scenes->pluck('track')->merge($scenes->pluck('video'))->filter()->all();
        $jobs = config('voice.enabled') ? (new VoiceStudio(auth()->id()))->jobs()->whereIn('id', $ids)
            ->get(['id','mode','status','error'])->keyBy('id') : [];
        return response()->json([
            'jobs' => $jobs, 'revision' => $episode->revision,
            'board' => request()->integer('revision') === $episode->revision ? null : $episode->board,
            'runs' => $p->generations()->get(['id','status','error'])->keyBy('id'),
            'images' => $p->assets()->where('mime', 'like', 'image/%')->latest('id')->get(['id','generation_id','name']),
            'online' => config('voice.enabled') && cache()->has('voice-worker-online'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function check(array $board): array
    {
        $rules = ['title' => 'required|string|max:120', 'brief' => 'nullable|string|max:6000', 'style' => 'nullable|string|max:1000',
            'cast' => 'present|array|max:24', 'cast.*' => 'array:name,description,run,asset',
            'cast.*.name' => 'required|string|max:100', 'cast.*.description' => 'nullable|string|max:1500',
            'scenes' => 'present|array|max:40',
            'scenes.*' => 'array:title,location,frame,script,seconds,dialogue,voice,pause,effect,cast,refs,asset,run,track,video',
            'scenes.*.title' => 'required|string|max:120', 'scenes.*.seconds' => 'required|integer|min:5|max:15',
            'scenes.*.voice' => 'required|string|max:48', 'scenes.*.pause' => 'required|numeric|min:0|max:14',
            'scenes.*.effect' => 'required|in:none,room,ceiling_on,desk_on,both,desk_off,ceiling_off',
            'scenes.*.cast' => 'present|array|max:4', 'scenes.*.cast.*' => 'integer|min:0|max:23',
            'scenes.*.refs' => 'present|array|max:4', 'scenes.*.refs.*' => 'integer|min:1'];
        foreach (['location'=>200,'frame'=>2500,'script'=>3500,'dialogue'=>350] as $key=>$limit) {
            $rules["scenes.*.$key"] = "nullable|string|max:$limit";
        }
        foreach (['cast.*.asset','cast.*.run','scenes.*.asset','scenes.*.run','scenes.*.track','scenes.*.video'] as $key) {
            $rules[$key] = 'nullable|integer|min:1';
        }
        $data = validator($board, $rules)->validate();
        abort_unless(array_is_list($data['scenes']) && array_is_list($data['cast']), 422);
        foreach ($data['scenes'] as $scene) {
            abort_if(count($scene['refs']) + count($scene['cast']) > 4 || array_diff($scene['cast'], array_keys($data['cast'])), 422, 'Choose up to four available references per scene.');
        }
        return $data;
    }

    private function persist(Episode $episode, array $board)
    {
        $episode->board = $board;
        $episode->title = $board['title'];
        $episode->revision++;
        $episode->save();
        return $episode->only(['board','revision']);
    }

    public function save(Request $request, int $id)
    {
        $board = $this->check($request->validate(['board' => 'required|array'])['board']);
        return DB::transaction(fn () => $this->persist($this->locked($request, $id), $board));
    }

    private function locked(Request $request, int $id): Episode
    {
        $episode = Episode::owned(auth()->id())->lockForUpdate()->findOrFail($id);
        abort_if($episode->revision !== $request->integer('revision'), 409, 'Episode changed in another tab. Reload before editing.');
        return $episode;
    }

    public function models(LocalStudioPrompts $prompts)
    {
        return $prompts->models();
    }

    public function write(Request $request, int $id, LocalStudioPrompts $prompts)
    {
        $board = $this->episode($id)->board;
        $args = $request->validate(['model' => 'required|string', 'count' => 'required|integer|min:1|max:20']);
        abort_unless(config('services.openrouter.key') && in_array($args['model'], array_column($prompts->models(), 'id'), true), 422, 'Choose an available OpenRouter model.');
        $count = $args['count'];
        $response = Http::withToken(config('services.openrouter.key'))->acceptJson()->withoutRedirecting()->timeout(115)
            ->post('https://openrouter.ai/api/v1/chat/completions', [
                'model' => $args['model'], 'max_tokens' => 8000, 'messages' => [
                    ['role'=>'system','content'=>'Write exactly '.$count.' connected cartoon scenes. Return JSON only {"scenes":[{"title":"","location":"","frame":"static first image prompt","script":"action and camera directions","dialogue":"one spoken line under 16 words"}]}. Include all five strings. Keep dialogue short enough for ten seconds and preserve character appearances.'],
                    ['role'=>'user','content'=>json_encode([$board['title'],$board['brief'],$board['style'],collect($board['cast'])->map(fn ($c)=>[$c['name'],$c['description']])])],
                ],
            ]);
        abort_unless($response->successful(), 422, 'Story request failed. Check the model and OpenRouter account.');
        $text = trim((string) $response->json('choices.0.message.content'));
        $scenes = json_decode(preg_replace('/^\x60{3}(?:json)?|\x60{3}$/i', '', $text), true)['scenes'] ?? null;
        abort_unless(is_array($scenes) && count($scenes) == $count, 422, 'Incomplete script. Your board is unchanged.');
        return validator(['scenes'=>array_values($scenes)], [
            'scenes'=>'array','scenes.*'=>'array:title,location,script,frame,dialogue',
            'scenes.*.title'=>'required|string|max:120','scenes.*.location'=>'required|string|max:200',
            'scenes.*.frame'=>'required|string|max:2500','scenes.*.script'=>'required|string|max:3500',
            'scenes.*.dialogue'=>'present|string|max:350',
        ])->validate();
    }

    private function image(LocalStudioProject $project, array $entry): int
    {
        $query = $project->assets()->where('mime','like','image/%');
        $asset = !empty($entry['asset']) ? $query->find($entry['asset']) :
            $query->where('generation_id', $entry['run'] ?? -1)->first();
        abort_unless($asset, 422, 'Finish or select the frame and each selected reference first.');
        return $asset->id;
    }

    public function render(Request $request, int $id)
    {
        $input = $request->validate(['kind'=>'required|in:cast,frame,speech,video','index'=>'required|integer|min:0',
            'model'=>'nullable|in:minimax_h3_image,moss,ideogram']);
        return DB::transaction(function () use ($request,$id,$input) {
            $ep = $this->locked($request,$id);
            $board = $ep->board;
            $project = $ep->project;
            $kind = $input['kind'];
            $cast = $kind === 'cast';
            $list = $cast ? 'cast' : 'scenes';
            $index = (int) $input['index'];
            abort_unless(isset($board[$list][$index]), 404);
            $row = &$board[$list][$index];
            $refs = [];
            $labels = [];
            if (!$cast && $kind !== 'speech') {
                foreach ($row['cast'] as $c) {
                    $ref = $board['cast'][$c];
                    $refs[] = $this->image($project, $ref);
                    $labels[] = '<Picture '.count($refs).'> is '.$ref['name'].'.';
                }
                $refs = array_values(array_unique([...$refs, ...$row['refs']]));
            }
            $prefix = ($board['style'] ?? '').' '.implode(' ', $labels).' ';
            if ($cast || $kind === 'frame') {
                abort_if(!empty($row['run']) && $project->generations()->active()->whereKey($row['run'])->exists(), 409, 'Artwork is already in progress.');
                $prompt = $cast ? $row['name'].'. '.$row['description'] : $row['frame'];
                $engine = ($input['model'] ?? 'minimax_h3_image').($refs ? '_edit' : '_t2i');
                $model = app(LocalStudioHub::class)->catalog()['models'][$engine] ?? null;
                abort_unless($model, 422, 'This local model is unavailable.');
                $batch = app(LocalStudioQueue::class)->generate($project, [
                    'request_id'=>(string) Str::uuid(), 'engine'=>$engine, 'version'=>$model['version'],
                    'parameters'=>['resolution'=>$model['resolutions'][0], 'aspect_ratio'=>$cast?'1:1':'16:9','enhancer'=>'off'],
                    'prompts'=>[$prefix.$prompt], 'references'=>$refs,
                ]);
                $row['run'] = $batch->generations()->firstOrFail()->id;
                unset($row['asset']);
            } else {
                abort_unless(config('voice.enabled'), 503, 'Enable Voice Studio first.');
                $studio = new VoiceStudio(auth()->id());
                $name = Str::limit($ep->title.' / '.$row['title'], 95);
                if ($kind === 'speech') {
                    $row['track'] = $studio->render(['mode'=>'speech','name'=>$name,'language'=>'Auto','lines'=>[
                        ['voice'=>$row['voice'],'text'=>$row['dialogue'],'pause'=>$row['pause']],
                    ]])->id;
                } else {
                    $dialogue = trim($row['dialogue'] ?? '');
                    abort_if($dialogue !== '' && empty($row['track']), 422, 'Generate dialogue first.');
                    $audio = $dialogue === '' ? '' : ' Synchronize the speaking character to <Audio 1> saying "'.$dialogue.'".';
                    $row['video'] = $studio->render([
                        'mode'=>'images','name'=>$name,'first'=>$this->image($project,$row),'references'=>$refs,
                        'track'=>$dialogue === '' ? null : $row['track'], 'seconds'=>$row['seconds'],'effect'=>$row['effect'],
                        'prompt'=>$prefix.$row['script'].$audio.' Single continuous animated shot. No subtitles.',
                    ], null, $project)->id;
                }
            }
            return $this->persist($ep, $board);
        });
    }

    public function film(int $id)
    {
        $ep = $this->episode($id);
        $ids = array_column($ep->board['scenes'], 'video');
        $jobs = (new VoiceStudio(auth()->id()))->jobs()->where('mode','images')->where('status','completed')
            ->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($ids && count($ids) === count($ep->board['scenes']) && !array_diff($ids, $jobs->keys()->all()), 409, 'Finish every scene first.');
        $disk = Storage::disk('local');
        $dir = 'cartoon-exports/'.Str::uuid();
        $disk->makeDirectory($dir);
        $folder = $disk->path($dir);
        $output = $folder.'/film.mp4';
        try {
            $manifest = '';
            foreach ($ids as $i=>$jobId) {
                $path = $disk->path($jobs[$jobId]->result);
                abort_unless(is_file($path), 409, 'Missing clip.');
                abort_unless(link($path, "$folder/clip$i.mp4"), 500);
                $manifest .= "file 'clip$i.mp4'\n";
            }
            file_put_contents($folder.'/list.txt', $manifest);
            $ff = is_file('/opt/dreamcover-ffmpeg/ffmpeg') ? '/opt/dreamcover-ffmpeg/ffmpeg' : 'ffmpeg';
            (new Process([$ff,'-nostdin','-v','error','-f','concat','-safe','1','-i','list.txt',
                '-c','copy','-movflags','+faststart','film.mp4'], $folder))->setTimeout(120)->mustRun();
            return response()->download($output, (Str::slug($ep->title) ?: 'cartoon').'.mp4',
                ['Content-Type'=>'video/mp4','Cache-Control'=>'private, no-store'])->deleteFileAfterSend(true);
        } finally {
            app()->terminating(fn () => $disk->deleteDirectory($dir));
        }
    }
}
