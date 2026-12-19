<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Membuat akun pemilik aplikasi (admin platform). Sengaja hanya lewat
 * console: tidak ada API yang bisa membuat user tanpa klinik.
 */
class CreatePlatformAdmin extends Command
{
    protected $signature = "platform:admin {email} {--name=Admin Platform}";

    protected $description = "Buat akun admin platform (pengelola semua klinik)";

    public function handle(): int
    {
        $password = $this->secret("Password (min. 8 karakter)");

        $validator = Validator::make(
            ["email" => $this->argument("email"), "password" => $password],
            ["email" => "required|email|unique:users,email", "password" => "required|string|min:8"],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $user = new User([
            "name" => $this->option("name"),
            "email" => $this->argument("email"),
            "password" => $password,
            "role" => User::ROLE_PLATFORM_ADMIN,
            "is_active" => true,
        ]);
        $user->clinic_id = null;
        $user->save();

        $this->info("Admin platform dibuat: {$user->email}");
        return self::SUCCESS;
    }
}
