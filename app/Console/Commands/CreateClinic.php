<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Services\ClinicProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Daftarkan klinik pelanggan baru beserta admin pertamanya. */
class CreateClinic extends Command
{
    protected $signature = "clinic:create {code} {name} {admin_email} {--admin-name=Admin Klinik} {--plan=trial} {--until= : Langganan berakhir (Y-m-d)}";

    protected $description = "Daftarkan klinik baru (multi-tenant)";

    public function handle(ClinicProvisioner $provisioner): int
    {
        $password = $this->secret("Password admin klinik (min. 8 karakter)");

        $data = [
            "code" => strtoupper($this->argument("code")),
            "name" => $this->argument("name"),
            "admin_email" => $this->argument("admin_email"),
            "password" => $password,
            "plan" => $this->option("plan"),
            "until" => $this->option("until"),
        ];
        $validator = Validator::make($data, [
            "code" => ["required", "max:30", "regex:/^[A-Z0-9-]+$/", Rule::unique("clinics", "code")],
            "name" => "required|string|max:255",
            "admin_email" => "required|email|unique:users,email",
            "password" => "required|string|min:8",
            "plan" => [Rule::in(Clinic::PLANS)],
            "until" => "nullable|date_format:Y-m-d",
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $clinic = $provisioner->provision(
            array_filter([
                "code" => $data["code"],
                "name" => $data["name"],
                "plan" => $data["plan"],
                "subscription_ends_at" => $data["until"],
            ]),
            ["name" => $this->option("admin-name"), "email" => $data["admin_email"], "password" => $password],
        );

        $this->info("Klinik {$clinic->name} ({$clinic->code}) dibuat. Admin: {$data["admin_email"]}");
        return self::SUCCESS;
    }
}
