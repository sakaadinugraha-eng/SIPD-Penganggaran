<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = 'admin', string $username = 'admin'): User
    {
        return User::create([
            'name' => ucfirst($role) . ' User',
            'username' => $username,
            'email' => $username . '@sipd.local',
            'role' => $role,
            'password' => Hash::make('12345678'),
        ]);
    }

    public function test_protected_api_routes_require_authentication(): void
    {
        $this->getJson('/api/users')->assertStatus(401);
        $this->getJson('/api/data/stats')->assertStatus(401);
        $this->getJson('/api/posting')->assertStatus(401);
    }

    public function test_login_returns_role_and_session_lifetime(): void
    {
        $this->createUser('admin', 'admin');

        $this->postJson('/api/login', [
            'username' => 'admin',
            'password' => 'wrong-pass',
        ])->assertStatus(401);

        $response = $this->postJson('/api/login', [
            'username' => 'admin',
            'password' => '12345678',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('user.role', 'admin');

        $this->assertArrayHasKey('session_lifetime_seconds', $response->json());
    }

    public function test_idle_session_timeout_logs_out_expired_user(): void
    {
        $user = $this->createUser('admin', 'admin');
        config(['session.lifetime' => 60]);

        $response = $this->actingAs($user)
            ->withSession(['last_activity' => time() - 3700])
            ->getJson('/api/me');

        $response->assertStatus(401)
            ->assertJson([
                'authenticated' => false,
                'session_expired' => true,
            ]);

        $this->assertGuest();
    }

    public function test_rbac_restricts_admin_and_operator_endpoints(): void
    {
        $viewer = $this->createUser('viewer', 'viewer1');
        $operator = $this->createUser('operator', 'operator1');
        $admin = $this->createUser('admin', 'admin1');

        // Viewer cannot access admin or operator-write endpoints
        $this->actingAs($viewer)->getJson('/api/users')->assertStatus(403);
        $this->actingAs($viewer)->postJson('/api/data/reset-all', ['password' => '12345678'])->assertStatus(403);
        $this->actingAs($viewer)->postJson('/api/posting', [])->assertStatus(403);

        // Operator cannot access admin-only endpoints
        $this->actingAs($operator)->getJson('/api/users')->assertStatus(403);
        $this->actingAs($operator)->postJson('/api/data/reset-all', ['password' => '12345678'])->assertStatus(403);

        // Admin can access user management and activity logs
        $this->actingAs($admin)->getJson('/api/users')->assertStatus(200);
        $this->actingAs($admin)->getJson('/api/data/activity-logs')->assertStatus(200);
        $this->actingAs($operator)->getJson('/api/data/activity-logs')->assertStatus(403);
        $this->actingAs($viewer)->getJson('/api/data/activity-logs')->assertStatus(403);
    }

    public function test_password_policy_and_reset_all_password_verification(): void
    {
        $admin = $this->createUser('admin', 'admin1');

        // New user password shorter than 8 characters is rejected
        $this->actingAs($admin)->postJson('/api/users', [
            'username' => 'operator2',
            'name' => 'Operator Dua',
            'role' => 'operator',
            'password' => '1234',
        ])->assertStatus(422);

        // Hard reset without valid admin password is rejected
        $this->actingAs($admin)->postJson('/api/data/reset-all', [
            'tahun_anggaran' => 2026,
            'password' => 'wrong-password',
        ])->assertStatus(422);
    }

    public function test_sync_endpoint_enforces_token_when_configured(): void
    {
        config(['services.sync.token' => 'secret-sync-token']);

        $this->getJson('/api/sync-rka?action=ping')->assertStatus(401);

        $this->withHeaders(['X-Sync-Token' => 'wrong-token'])
            ->getJson('/api/sync-rka?action=ping')
            ->assertStatus(401);

        $this->withHeaders(['X-Sync-Token' => 'secret-sync-token'])
            ->getJson('/api/sync-rka?action=ping')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }

    public function test_security_headers_are_present_on_responses(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_sql_export_service_can_save_backup_file(): void
    {
        $exporter = app(\App\Services\SqlExportService::class);
        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sipd-test-backup-' . uniqid() . '.sql';

        try {
            $saved = $exporter->saveToFile(2026, $tempPath);
            $this->assertTrue($saved);
            $this->assertFileExists($tempPath);
            $content = file_get_contents($tempPath);
            $this->assertStringContainsString('SIPD-Local Database Export', $content);
        } finally {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    public function test_sql_export_supports_active_only_and_all_data_options(): void
    {
        $admin = $this->createUser('admin', 'admin_export');

        \Illuminate\Support\Facades\DB::table('data_sumber_dana')->insert([
            [
                'id_dana' => 101,
                'kode_dana' => '1.1',
                'nama_dana' => 'Dana Aktif',
                'tahun_anggaran' => 2026,
                'active' => 1,
            ],
            [
                'id_dana' => 102,
                'kode_dana' => '1.2',
                'nama_dana' => 'Dana Non-Aktif',
                'tahun_anggaran' => 2026,
                'active' => 0,
            ],
        ]);

        $this->actingAs($admin)
            ->getJson('/api/data/export-sql/summary?tahun_anggaran=2026&active_only=1')
            ->assertStatus(200)
            ->assertJsonPath('data.active_only', true)
            ->assertJsonPath('data.counts.data_sumber_dana', 1)
            ->assertJsonPath('data.total_rows', 1);

        $this->actingAs($admin)
            ->getJson('/api/data/export-sql/summary?tahun_anggaran=2026&active_only=0')
            ->assertStatus(200)
            ->assertJsonPath('data.active_only', false)
            ->assertJsonPath('data.counts.data_sumber_dana', 2)
            ->assertJsonPath('data.total_rows', 2);

        $activeResponse = $this->actingAs($admin)->get('/api/data/export-sql?tahun_anggaran=2026&active_only=1');
        $activeResponse->assertStatus(200);
        $activeSql = $activeResponse->streamedContent();
        $this->assertStringContainsString('Dana Aktif', $activeSql);
        $this->assertStringNotContainsString('Dana Non-Aktif', $activeSql);

        $allResponse = $this->actingAs($admin)->get('/api/data/export-sql?tahun_anggaran=2026&active_only=0');
        $allResponse->assertStatus(200);
        $allSql = $allResponse->streamedContent();
        $this->assertStringContainsString('Dana Aktif', $allSql);
        $this->assertStringContainsString('Dana Non-Aktif', $allSql);
    }

    public function test_authenticated_user_can_change_own_password(): void
    {
        $viewer = $this->createUser('viewer', 'viewer_pw');

        $this->actingAs($viewer)->postJson('/api/change-password', [
            'current_password' => 'wrong-pass',
            'new_password' => 'newpass123',
            'new_password_confirmation' => 'newpass123',
        ])->assertStatus(422);

        $this->actingAs($viewer)->postJson('/api/change-password', [
            'current_password' => '12345678',
            'new_password' => 'newpass123',
            'new_password_confirmation' => 'newpass123',
        ])->assertStatus(200)->assertJsonPath('status', 'success');

        $viewer->refresh();
        $this->assertTrue(Hash::check('newpass123', $viewer->password));
    }

    public function test_admin_can_download_and_delete_server_sql_files_with_traversal_protection(): void
    {
        $admin = $this->createUser('admin', 'admin_sql');
        $operator = $this->createUser('operator', 'op_sql');
        $filename = 'test-backup-' . uniqid() . '.sql';
        $fullPath = storage_path('app' . DIRECTORY_SEPARATOR . $filename);

        file_put_contents($fullPath, "-- test sql\n");

        try {
            // Non-admin cannot download or delete
            $this->actingAs($operator)->get('/api/data/sql-files/download?file=' . $filename)->assertStatus(403);
            $this->actingAs($operator)->deleteJson('/api/data/sql-files?file=' . $filename)->assertStatus(403);

            // Path traversal is rejected
            $this->actingAs($admin)->get('/api/data/sql-files/download?file=../../.env')->assertStatus(404);

            // Admin can download and delete
            $this->actingAs($admin)->get('/api/data/sql-files/download?file=' . $filename)->assertStatus(200);
            $this->actingAs($admin)->deleteJson('/api/data/sql-files?file=' . $filename)->assertStatus(200);
            $this->assertFileDoesNotExist($fullPath);
        } finally {
            if (file_exists($fullPath)) {
                @unlink($fullPath);
            }
        }
    }
}
