<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use App\Services\SystemLogService;

class SessionIdleTimeout
{
    /**
     * Enforce server-side idle session timeout for authenticated users.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            $timeoutSeconds = max(60, (int) config('session.lifetime', 60) * 60);
            $lastActivity = $request->session()->get('last_activity');
            $now = time();

            if ($lastActivity !== null && ($now - (int) $lastActivity) > $timeoutSeconds) {
                $actor = Auth::user()?->username ?? Auth::user()?->name;
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($actor) {
                    SystemLogService::logActivity([
                        'category' => 'auth',
                        'title' => 'Sesi Berakhir Otomatis',
                        'description' => 'Logout otomatis karena tidak ada aktivitas (IP ' . $request->ip() . ')',
                        'status' => 'warning',
                        'actor' => $actor,
                    ]);
                }

                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'authenticated' => false,
                        'session_expired' => true,
                        'message' => 'Sesi Anda telah berakhir karena tidak ada aktivitas.',
                    ], 401);
                }

                return redirect('/');
            }

            if (!$request->headers->has('X-Skip-Activity-Extend')) {
                $request->session()->put('last_activity', $now);
            }
        }

        return $next($request);
    }
}
