<?php

namespace App\Http\Controllers;

use App\Services\VideoRendering;
use Illuminate\Http\Request;

class VideoApiController extends Controller
{
    public function __construct(private VideoRendering $videos) {}

    public function catalog()
    {
        return $this->videos->catalog();
    }

    public function upload(Request $request)
    {
        return response()->json($this->videos->upload($request->user(), $request->all()), 201);
    }

    public function submit(Request $request)
    {
        return response()->json($this->videos->submit($request->user(), $request->all()), 202);
    }

    public function status(Request $request, ?int $id = null)
    {
        return $this->videos->status($request->user(), $id);
    }

    public function action(Request $request, int $id, string $action)
    {
        return $this->videos->action($request->user(), $id, $action);
    }

    public function download(Request $request, int $id)
    {
        return $this->videos->download($request->user(), $id);
    }
}
