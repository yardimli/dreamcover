<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;

class RenderAccessController extends Controller
{
    public function permission(Request $request, User $user)
    {
        $request->validate(['enabled' => 'required|boolean']);
        $enabled = $request->boolean('enabled');
        $user->forceFill(['render_enabled' => $enabled] + ($enabled ? [] : ['render_key_hash' => null, 'render_voices' => false]))->save();

        return back()->with('status', $user->name.($enabled ? ' can now create a rendering key.' : ' no longer has third-party rendering access.'));
    }

    public function guide()
    {
        return response()->view('rendering')->header('Cache-Control', 'private, no-store');
    }

    public function key(Request $request)
    {
        abort_unless(config('local-studio.enabled') && $request->user()->render_enabled && !session('impersonator_id'), 403);
        $key = $request->isMethod('delete') ? null : 'dcv_'.bin2hex(random_bytes(32));
        User::whereKey($request->user()->id)->where('render_enabled', true)
            ->update(['render_key_hash' => $key ? hash('sha256', $key) : null,
                'render_voices' => $key && config('voice.enabled') && $request->boolean('voices')]);
        $request->user()->refresh();
        abort_unless($request->user()->render_enabled, 403);

        return response()->view('rendering', compact('key'))->header('Cache-Control', 'private, no-store');
    }
}
