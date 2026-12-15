<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $role, bool $active = true): User
    {
        $user = User::factory()->create([
            "role" => $role === User::ROLE_APOTEKER ? User::ROLE_KASIR : $role,
            "is_active" => $active,
        ]);
        // SQLite keeps the original enum CHECK (no 'apoteker'); set it in memory.
        $user->role = $role;

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * [role, method, uri, allowed]
     */
    public static function accessMatrix(): array
    {
        return [
            // pasien: only own account endpoints
            "pasien me" => ["pasien", "GET", "/api/auth/me", true],
            "pasien active departments" => ["pasien", "GET", "/api/departments/active", true],
            "pasien users" => ["pasien", "GET", "/api/users", false],
            "pasien create user" => ["pasien", "POST", "/api/users", false],
            "pasien patients" => ["pasien", "GET", "/api/patients", false],
            "pasien medical records" => ["pasien", "GET", "/api/medical-records", false],
            "pasien pay invoice" => ["pasien", "PATCH", "/api/invoices/1/pay", false],
            "pasien reset queues" => ["pasien", "POST", "/api/queues/reset", false],
            "pasien approve PO" => ["pasien", "PATCH", "/api/purchase-orders/1/approve", false],
            "pasien role permissions" => ["pasien", "PUT", "/api/roles/1/permissions", false],

            // kasir
            "kasir invoices" => ["kasir", "GET", "/api/invoices", true],
            "kasir completed exams" => ["kasir", "GET", "/api/medical-records/completed", true],
            "kasir users" => ["kasir", "GET", "/api/users", false],
            "kasir medicine create" => ["kasir", "POST", "/api/medicines", false],
            "kasir reports" => ["kasir", "GET", "/api/reports/revenue", false],

            // dokter
            "dokter patients" => ["dokter", "GET", "/api/patients", true],
            "dokter icd search" => ["dokter", "GET", "/api/icd-codes/search", true],
            "dokter medicines" => ["dokter", "GET", "/api/medicines", true],
            "dokter invoices" => ["dokter", "GET", "/api/invoices", false],
            "dokter delete department" => ["dokter", "DELETE", "/api/departments/1", false],
            "dokter create schedule" => ["dokter", "POST", "/api/schedules", false],

            // perawat
            "perawat create patient" => ["perawat", "POST", "/api/patients", true],
            "perawat complete exam" => ["perawat", "PATCH", "/api/medical-records/1/complete", false],
            "perawat delete patient" => ["perawat", "DELETE", "/api/patients/1", false],

            // apoteker
            "apoteker suppliers" => ["apoteker", "GET", "/api/suppliers", true],
            "apoteker reports" => ["apoteker", "GET", "/api/reports/summary", true],
            "apoteker queue call" => ["apoteker", "PATCH", "/api/queues/1/call", false],
            "apoteker invoices" => ["apoteker", "GET", "/api/invoices", false],

            // admin
            "admin users" => ["admin_klinik", "GET", "/api/users", true],
            "admin roles" => ["admin_klinik", "GET", "/api/roles", true],
            "admin reports" => ["admin_klinik", "GET", "/api/reports/summary", true],

            // super admin passes everything
            "super admin permissions" => ["super_admin", "GET", "/api/permissions", true],
            "super admin suppliers" => ["super_admin", "GET", "/api/suppliers", true],
        ];
    }

    #[DataProvider("accessMatrix")]
    public function test_role_access(string $role, string $method, string $uri, bool $allowed): void
    {
        $this->actingAsRole($role);

        $response = $this->json($method, $uri);

        if ($allowed) {
            $this->assertNotContains(
                $response->status(),
                [401, 403],
                "{$role} should reach {$method} {$uri}, got {$response->status()}",
            );
        } else {
            $response->assertForbidden();
        }
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->getJson("/api/patients")->assertUnauthorized();
    }

    public function test_inactive_user_is_blocked_even_with_token(): void
    {
        $this->actingAsRole("admin_klinik", active: false);

        $this->getJson("/api/auth/me")->assertForbidden();
    }

    public function test_public_kiosk_routes_stay_open(): void
    {
        $this->getJson("/api/kiosk/departments")->assertOk();
        $this->getJson("/api/clinic-info")->assertOk();
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/auth/login", [
                "email" => "nobody@example.test",
                "password" => "wrong",
            ]);
        }

        $this->postJson("/api/auth/login", [
            "email" => "nobody@example.test",
            "password" => "wrong",
        ])->assertStatus(429);
    }
}
