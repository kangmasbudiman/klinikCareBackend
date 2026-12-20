<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Api\ClinicModuleController;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Queue;
use App\Models\User;
use App\Services\ClinicProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Panel pemilik aplikasi: daftar klinik pelanggan, pendaftaran klinik
 * baru, dan pengaturan status/langganan. Tanpa klinik aktif, jadi query
 * model klinik di sini lintas klinik (sengaja, untuk statistik).
 */
class ClinicController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Clinic::query()->orderBy("name");

        if ($search = $request->get("search")) {
            $query->where(
                fn($q) => $q
                    ->where("name", "like", "%{$search}%")
                    ->orWhere("code", "like", "%{$search}%"),
            );
        }
        if ($request->filled("status")) {
            $request->status === "active"
                ? $query->where("is_active", true)
                : $query->where("is_active", false);
        }

        $clinics = $query->paginate((int) $request->get("per_page", 15));

        $ids = $clinics->pluck("id");
        $staff = User::whereIn("clinic_id", $ids)
            ->where("role", "!=", User::ROLE_PASIEN)
            ->selectRaw("clinic_id, count(*) c")->groupBy("clinic_id")->pluck("c", "clinic_id");
        $patients = Patient::whereIn("clinic_id", $ids)
            ->selectRaw("clinic_id, count(*) c")->groupBy("clinic_id")->pluck("c", "clinic_id");
        $visits = Queue::whereIn("clinic_id", $ids)
            ->where("queue_date", ">=", now()->subDays(30)->toDateString())
            ->selectRaw("clinic_id, count(*) c")->groupBy("clinic_id")->pluck("c", "clinic_id");

        $clinics->getCollection()->transform(fn(Clinic $c) => [
            ...self::present($c),
            "staff_count" => (int) ($staff[$c->id] ?? 0),
            "patient_count" => (int) ($patients[$c->id] ?? 0),
            "queues_last_30_days" => (int) ($visits[$c->id] ?? 0),
        ]);

        return response()->json([
            "success" => true,
            "data" => $clinics->items(),
            "meta" => [
                "current_page" => $clinics->currentPage(),
                "last_page" => $clinics->lastPage(),
                "per_page" => $clinics->perPage(),
                "total" => $clinics->total(),
            ],
        ]);
    }

    public function stats(): JsonResponse
    {
        return response()->json([
            "success" => true,
            "data" => [
                "total" => Clinic::count(),
                "active" => Clinic::where("is_active", true)->count(),
                "expiring_14_days" => Clinic::where("is_active", true)
                    ->whereBetween("subscription_ends_at", [now()->toDateString(), now()->addDays(14)->toDateString()])
                    ->count(),
                "expired" => Clinic::whereNotNull("subscription_ends_at")
                    ->where("subscription_ends_at", "<", now()->toDateString())
                    ->count(),
            ],
        ]);
    }

    public function store(Request $request, ClinicProvisioner $provisioner): JsonResponse
    {
        $validated = $request->validate([
            "code" => ["required", "string", "max:30", "regex:/^[A-Za-z0-9-]+$/", Rule::unique("clinics", "code")],
            "name" => ["required", "string", "max:255"],
            "plan" => ["nullable", Rule::in(Clinic::PLANS)],
            "subscription_ends_at" => ["nullable", "date"],
            "contact_name" => ["nullable", "string", "max:255"],
            "contact_phone" => ["nullable", "string", "max:30"],
            "contact_email" => ["nullable", "email", "max:255"],
            "notes" => ["nullable", "string"],
            "type" => ["nullable", Rule::in(array_keys(Clinic::TYPES))],
            "modules" => ["nullable", "array"],
            "modules.*" => ["string", Rule::in(array_keys(Clinic::MODULES))],
            "admin_name" => ["required", "string", "max:255"],
            "admin_email" => ["required", "email", "max:255", "unique:users,email"],
            "admin_password" => ["required", "string", "min:8"],
        ]);

        $type = $validated["type"] ?? "umum";
        $clinic = $provisioner->provision(
            collect($validated)->except(["admin_name", "admin_email", "admin_password"])
                ->put("code", strtoupper($validated["code"]))
                ->put("type", $type)
                ->put("modules", Clinic::normalizeModules($validated["modules"] ?? Clinic::defaultModulesFor($type)))
                ->filter(fn($v) => $v !== null)
                ->all(),
            [
                "name" => $validated["admin_name"],
                "email" => $validated["admin_email"],
                "password" => $validated["admin_password"],
            ],
        );

        // Modul yang dipilih di luar paket dicatat sebagai add-on
        $clinic->grantModules($clinic->modules ?? []);
        $clinic->save();

        return response()->json(
            ["success" => true, "message" => "Klinik berhasil didaftarkan", "data" => self::present($clinic->fresh())],
            201,
        );
    }

    public function show(Clinic $clinic): JsonResponse
    {
        $admins = User::where("clinic_id", $clinic->id)
            ->whereIn("role", [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN_KLINIK])
            ->get(["id", "name", "email", "role", "is_active"]);

        return response()->json([
            "success" => true,
            "data" => [...self::present($clinic), "admins" => $admins],
        ]);
    }

    public function update(Request $request, Clinic $clinic): JsonResponse
    {
        $validated = $request->validate([
            "name" => ["sometimes", "string", "max:255"],
            "plan" => ["sometimes", Rule::in(Clinic::PLANS)],
            "is_active" => ["sometimes", "boolean"],
            "subscription_ends_at" => ["nullable", "date"],
            "contact_name" => ["nullable", "string", "max:255"],
            "contact_phone" => ["nullable", "string", "max:30"],
            "contact_email" => ["nullable", "email", "max:255"],
            "notes" => ["nullable", "string"],
        ]);
        $modules = ClinicModuleController::validated($request);

        $oldPlanModules = Clinic::modulesForPlan($clinic->plan);
        $clinic->fill($validated);
        if (array_key_exists("type", $modules)) {
            $clinic->type = $modules["type"];
        }

        if (array_key_exists("modules", $modules)) {
            // Admin platform: modul dicentang = aktif; di luar paket = add-on
            $clinic->grantModules($modules["modules"]);
        } elseif ($clinic->isDirty("plan")) {
            // Ganti paket: modul baru dari paket langsung aktif, add-on yang
            // kini sudah termasuk paket tidak perlu dicatat lagi.
            $newPlanModules = Clinic::modulesForPlan($clinic->plan);
            if ($clinic->modules !== null) {
                $clinic->modules = Clinic::normalizeModules([
                    ...$clinic->modules,
                    ...array_diff($newPlanModules, $oldPlanModules),
                ]);
            }
            $clinic->extra_modules = array_values(array_diff($clinic->extra_modules ?? [], $newPlanModules)) ?: null;
        }

        $clinic->save();
        ClinicModuleController::stopSatuSehatIfOff($clinic);

        return response()->json([
            "success" => true,
            "message" => "Data klinik diperbarui",
            "data" => self::present($clinic->fresh()),
        ]);
    }

    /** Data klinik + modul aktif & hak modul (paket + add-on). */
    public static function present(Clinic $clinic): array
    {
        return [
            ...$clinic->toArray(),
            "active_modules" => $clinic->activeModules(),
            "entitled_modules" => $clinic->entitledModules(),
            "plan_label" => Clinic::PLAN_LABELS[$clinic->plan] ?? $clinic->plan,
        ];
    }
}
