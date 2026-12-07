<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use App\Services\SystemLogService;

class UserController extends Controller
{
    public function index()
    {
        $users = User::select('id', 'name', 'username', 'email', 'role', 'created_at')
            ->orderBy('id', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $users,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string|max:50|unique:users,username',
            'name' => 'required|string|max:100',
            'email' => 'nullable|string|max:150',
            'role' => 'nullable|in:admin,operator,viewer',
            'password' => 'required|string|min:8',
        ], [
            'username.required' => 'Username wajib diisi.',
            'username.unique' => 'Username tersebut sudah digunakan oleh user lain.',
            'name.required' => 'Nama lengkap wajib diisi.',
            'role.in' => 'Role pengguna tidak valid.',
            'password.required' => 'Password wajib diisi.',
            'password.min' => 'Password minimal 8 karakter.',
        ]);

        $user = User::create([
            'username' => trim($validated['username']),
            'name' => trim($validated['name']),
            'email' => !empty($validated['email']) ? trim($validated['email']) : trim($validated['username']) . '@sipd.local',
            'role' => $validated['role'] ?? 'operator',
            'password' => Hash::make($validated['password']),
        ]);

        SystemLogService::logActivity([
            'category' => 'user',
            'title' => 'Tambah Pengguna',
            'description' => "Menambahkan user '{$user->username}' dengan role {$user->role}",
            'status' => 'success',
            'actor' => Auth::user()?->username ?? Auth::user()?->name,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Pengguna baru berhasil ditambahkan.',
            'data' => [
                'id' => $user->id,
                'username' => $user->username,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'created_at' => $user->created_at,
            ],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'username' => 'required|string|max:50|unique:users,username,' . $id,
            'name' => 'required|string|max:100',
            'email' => 'nullable|string|max:150',
            'role' => 'nullable|in:admin,operator,viewer',
            'password' => 'nullable|string|min:8',
        ], [
            'username.required' => 'Username wajib diisi.',
            'username.unique' => 'Username sudah digunakan oleh user lain.',
            'name.required' => 'Nama lengkap wajib diisi.',
            'role.in' => 'Role pengguna tidak valid.',
            'password.min' => 'Password baru minimal 8 karakter.',
        ]);

        $nextRole = $validated['role'] ?? ($user->role ?? 'admin');
        if (($user->role ?? 'admin') === 'admin' && $nextRole !== 'admin' && User::where('role', 'admin')->count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak dapat menurunkan role admin terakhir.',
            ], 422);
        }

        $user->username = trim($validated['username']);
        $user->name = trim($validated['name']);
        $user->role = $nextRole;
        if (!empty($validated['email'])) {
            $user->email = trim($validated['email']);
        }

        if (!empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        SystemLogService::logActivity([
            'category' => 'user',
            'title' => 'Ubah Pengguna',
            'description' => "Memperbarui user '{$user->username}' (role: {$user->role})",
            'status' => 'info',
            'actor' => Auth::user()?->username ?? Auth::user()?->name,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Data pengguna berhasil diperbarui.',
            'data' => [
                'id' => $user->id,
                'username' => $user->username,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'created_at' => $user->created_at,
            ],
        ]);
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);

        if (Auth::check() && Auth::id() == $id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak dapat menghapus akun yang sedang Anda gunakan saat ini.',
            ], 422);
        }

        if (User::count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak dapat menghapus user terakhir. Sistem harus memiliki minimal satu akun administrator.',
            ], 422);
        }

        $deletedUsername = $user->username;
        $user->delete();

        SystemLogService::logActivity([
            'category' => 'user',
            'title' => 'Hapus Pengguna',
            'description' => "Menghapus user '{$deletedUsername}'",
            'status' => 'warning',
            'actor' => Auth::user()?->username ?? Auth::user()?->name,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Pengguna berhasil dihapus.',
        ]);
    }
}
