<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use App\Services\SystemLogService;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'password' => 'required',
        ]);

        $login = trim($request->input('username', $request->input('email', '')));
        if (empty($login)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Username wajib diisi.',
            ], 422);
        }
        
        // Cek login murni via kolom username, name, atau email di database
        $user = User::where('username', $login)
            ->orWhere('name', $login)
            ->orWhere('email', $login)
            ->first();

        if ($user && \Illuminate\Support\Facades\Hash::check($request->input('password'), $user->password)) {
            Auth::login($user, $request->boolean('remember', false));
            $request->session()->regenerate();
            $request->session()->put('last_activity', time());
            SystemLogService::logActivity([
                'category' => 'auth',
                'title' => 'Login Berhasil',
                'description' => 'User masuk dari IP ' . $request->ip(),
                'status' => 'success',
                'actor' => $user->username ?? $user->name,
            ]);
            return response()->json([
                'status' => 'success',
                'message' => 'Login berhasil',
                'session_lifetime_seconds' => max(60, (int) config('session.lifetime', 60) * 60),
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'role' => $user->role ?? 'admin',
                ],
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Username atau password salah.',
        ], 401);
    }

    public function logout(Request $request)
    {
        $actor = Auth::user()?->username ?? Auth::user()?->name;
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($actor) {
            SystemLogService::logActivity([
                'category' => 'auth',
                'title' => 'Logout',
                'description' => 'User keluar dari dashboard (IP ' . $request->ip() . ')',
                'status' => 'info',
                'actor' => $actor,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logout berhasil',
        ]);
    }

    public function me(Request $request)
    {
        if (Auth::check()) {
            $user = Auth::user();
            return response()->json([
                'authenticated' => true,
                'session_lifetime_seconds' => max(60, (int) config('session.lifetime', 60) * 60),
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'role' => $user->role ?? 'admin',
                ],
            ]);
        }

        return response()->json([
            'authenticated' => false,
            'user' => null,
        ]);
    }

    public function ping(Request $request)
    {
        if (!Auth::check()) {
            return response()->json([
                'authenticated' => false,
                'session_expired' => true,
                'message' => 'Sesi Anda telah berakhir.',
            ], 401);
        }

        $request->session()->put('last_activity', time());

        return response()->json([
            'status' => 'ok',
            'authenticated' => true,
            'session_lifetime_seconds' => max(60, (int) config('session.lifetime', 60) * 60),
        ]);
    }
}
