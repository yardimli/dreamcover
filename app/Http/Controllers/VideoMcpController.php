<?php

namespace App\Http\Controllers;

use App\Services\VideoRendering;
use App\Services\VoiceRendering;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class VideoMcpController extends Controller
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __invoke(Request $request, VideoRendering $videos)
    {
        abort_unless($request->isJson(), 415);
        $version = $request->header('MCP-Protocol-Version');
        abort_if($version !== null && !in_array($version, self::VERSIONS, true), 400);

        try {
            $rpc = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, -32700, 'Parse error', 400);
        }
        $id = $rpc['id'] ?? null;
        if (($rpc['jsonrpc'] ?? null) !== '2.0' || !is_string($rpc['method'] ?? null)) {
            return $this->error(null, -32600, 'Invalid request', 400);
        }
        $method = $rpc['method'];
        if (!array_key_exists('id', $rpc)) {
            return response('', 202);
        }
        if (!is_string($id) && !is_int($id)) {
            return $this->error(null, -32600, 'Invalid id', 400);
        }
        $params = $rpc['params'] ?? [];
        if (!is_array($params)) {
            return $this->error($id, -32602, 'Invalid params');
        }
        if ($method === 'initialize') {
            $requested = $params['protocolVersion'] ?? null;
            $result = [
                'protocolVersion' => in_array($requested, self::VERSIONS, true) ? $requested : self::VERSIONS[0],
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'dreamcover-video', 'version' => '1.1.0'],
                'instructions' => 'Check video_status before submitting. Wait for finished=true before the next video. For voice-enabled keys use voice_catalog, render_speech, voice_status then dub_video. Use your bearer key for downloads.',
            ];
        } elseif ($method === 'ping') {
            $result = (object) [];
        } elseif ($method === 'tools/list') {
            $result = ['tools' => array_values($this->tools())];
        } elseif ($method === 'tools/call') {
            $name = $params['name'] ?? null;
            $args = $params['arguments'] ?? [];
            if (!is_string($name) || !isset($this->tools()[$name]) || !is_array($args)) {
                return $this->error($id, -32602, 'Unknown tool or invalid arguments');
            }
            $user = $request->user();
            try {
                $schema = $this->tools()[$name]['inputSchema'];
                abort_if(array_diff_key($args, (array) $schema['properties']), 422, 'Unexpected tool arguments.');
                validator($args, ['id' => in_array('id', $schema['required']) ? 'required|integer|min:1' : 'sometimes|integer|min:1'])->validate();
                $value = match ($name) {
                    'video_catalog' => $videos->catalog(),
                    'upload_frame' => $videos->upload($user, $args),
                    'render_video' => $videos->submit($user, $args),
                    'video_status' => $videos->status($user, $args['id'] ?? null),
                    'cancel_video' => $videos->action($user, $args['id'], 'cancel'),
                    'resume_video' => $videos->action($user, $args['id'], 'resume'),
                    default => app(VoiceRendering::class)->call($user, $name, $args),
                };
                $result = ['content' => [['type' => 'text', 'text' => json_encode($value, JSON_THROW_ON_ERROR)]],
                    'structuredContent' => $value, 'isError' => false];
            } catch (ValidationException|HttpExceptionInterface|ModelNotFoundException $e) {
                $message = $e instanceof ModelNotFoundException ? 'Resource not found.' : ($e->getMessage() ?: 'Invalid video operation.');
                $result = ['isError' => true, 'content' => [['type' => 'text', 'text' => $message]]];
            }
        } else {
            return $this->error($id, -32601, 'Method not found');
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function tools(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];
        $tools = [];
        $add = function ($name, $description, $properties = [], $required = []) use (&$tools) {
            $inputSchema = ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false];
            $tools[$name] = compact('name', 'description', 'inputSchema');
        };
        $add('video_catalog', 'List available ComfyUI video engines, versions and required parameters.');
        $add('upload_frame', 'Upload raw base64 PNG, JPEG or WebP, up to 20 MiB. Returns frame_id.', ['base64' => ['type' => 'string']], ['base64']);
        $add('render_video', 'Start one video. Use uploaded frame IDs. Reuse request_id only to replay the same submission.', [
            'request_id' => ['type' => 'string', 'format' => 'uuid'],
            'engine' => ['type' => 'string'], 'version' => $id,
            'prompt' => ['type' => 'string', 'maxLength' => 10000],
            'parameters' => ['type' => 'object', 'description' => 'All parameters for this engine from video_catalog.'],
            'first' => $id, 'last' => $id, 'references' => ['type' => 'array', 'items' => $id, 'maxItems' => 9],
            'seed' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9007199254740988],
        ], ['request_id', 'engine', 'version', 'prompt', 'parameters', 'first']);
        $add('video_status', 'Omit id to check your slot. With id, poll every 10 seconds for progress and the authenticated MP4 URL.', ['id' => $id]);
        $add('cancel_video', 'Request cancellation. Wait for a terminal status before submitting again.', ['id' => $id], ['id']);
        $add('resume_video', 'Resume a paused transfer without starting another video.', ['id' => $id], ['id']);

        if (config('voice.enabled')) {
            $add('render_with_audio', 'Generate one H3 video with an uploaded opening frame, ordered Picture references and standalone Audio 1 (raw base64 WAV, MP3 or FLAC up to 12 MiB). Poll voice_status with the result id.', [
                'request_id' => ['type' => 'string', 'format' => 'uuid'], 'name' => ['type' => 'string'],
                'first' => $id, 'references' => ['type' => 'array', 'items' => $id, 'maxItems' => 4],
                'prompt' => ['type' => 'string', 'maxLength' => 10000], 'base64' => ['type' => 'string'],
                'seconds' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 15],
                'seed' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9007199254740988],
            ], ['request_id', 'name', 'first', 'prompt', 'base64', 'seconds']);
            $add('voice_status', 'Poll a render_with_audio, speech or dubbing job every 10s for status and authenticated download URL.', ['id' => $id], ['id']);
        }
        if (VoiceRendering::allowed(request()->user())) {
            $text = ['type' => 'string'];
            $base = ['request_id' => $text + ['format' => 'uuid'], 'name' => $text];
            $add('voice_catalog', 'Check worker, active voice job, languages, speakers and private voice IDs.');
            $add('create_voice', 'Save a permitted WAV, MP3 or FLAC sample (3-30s, 12 MiB). Require explicit permission to clone. Returns voice.',
                $base + ['base64' => $text, 'transcript' => $text, 'consent' => ['type' => 'boolean', 'const' => true]],
                ['request_id', 'name', 'base64', 'transcript', 'consent']);
            $add('render_speech', 'Queue a script using catalog voices. Pause is silence in seconds before each line.', $base + [
                'language' => $text + ['enum' => config('voice.languages')],
                'lines' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['voice', 'text', 'pause'],
                    'properties' => ['voice' => $text, 'text' => $text + ['maxLength' => 350],
                        'pause' => ['type' => 'number', 'minimum' => 0, 'maximum' => 15]],
                ]],
            ], ['request_id', 'name', 'language', 'lines']);
            $add('dub_video', 'Combine completed render_video and render_speech IDs. dub replaces audio, h3 regenerates visuals with approximate mouth motion.',
                $base + ['video_id' => $id, 'track_id' => $id, 'mode' => $text + ['enum' => ['dub', 'h3']], 'direction' => $text],
                ['request_id', 'name', 'mode', 'video_id', 'track_id']);
        }

        return $tools;
    }

    private function error($id, int $code, string $message, int $status = 200)
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => compact('code', 'message')], $status);
    }
}
