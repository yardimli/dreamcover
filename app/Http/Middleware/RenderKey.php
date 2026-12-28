<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class RenderKey
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');
        abort_unless(config('local-studio.enabled'), 404);
        $origin = $request->header('Origin');
        // Local browser clients call the same HTTPS API as desktop agents.
        // Match only exact loopback origins, never arbitrary subdomains or file origins.
        if ($origin !== null && $origin !== $request->getSchemeAndHttpHost()) {
            $loopback = preg_match('~\Ahttps?://(?:localhost|127\.0\.0\.1|\[::1\])(?::([0-9]{1,5}))?\z~i', $origin, $parts);
            abort_unless($loopback && (!isset($parts[1]) || ((int) $parts[1] >= 1 && (int) $parts[1] <= 65535)), 403);
        }

        $key = $request->bearerToken();
        $user = is_string($key) && preg_match('/^dcv_[a-f0-9]{64}$/D', $key)
            ? User::where('render_enabled', true)->where('render_key_hash', hash('sha256', $key))->first()
            : null;
        if (!$user) {
            return response()->json(['message' => 'A valid DreamCover rendering key is required.'], 401)
                ->header('WWW-Authenticate', 'Bearer realm="DreamCover"');
        }
        $request->setUserResolver(fn () => $user);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
