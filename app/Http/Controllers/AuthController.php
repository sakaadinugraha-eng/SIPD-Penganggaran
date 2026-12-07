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

    public function changePassword(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi tidak valid.',
            ], 401);
        }

        $validated = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed',
        ], [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'new_password.required' => 'Password baru wajib diisi.',
            'new_password.min' => 'Password baru minimal 8 karakter.',
            'new_password.confirmed' => 'Konfirmasi password baru tidak cocok.',
        ]);

        if (!\Illuminate\Support\Facades\Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Password saat ini salah.',
            ], 422);
        }

        $user->password = \Illuminate\Support\Facades\Hash::make($validated['new_password']);
        $user->save();

        SystemLogService::logActivity([
            'category' => 'auth',
            'title' => 'Ubah Password Mandiri',
            'description' => 'User memperbarui password akun sendiri (IP ' . $request->ip() . ')',
            'status' => 'info',
            'actor' => $user->username ?? $user->name,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Password berhasil diperbarui.',
        ]);
    }
}
