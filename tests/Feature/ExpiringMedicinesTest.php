<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpiringMedicinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_months_query_string_is_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create(["role" => User::ROLE_SUPER_ADMIN, "is_active" => true]));

        // Dulu 500: "3" dari query string diteruskan ke Carbon::addMonths().
        $this->getJson("/api/medicines/expiring?months=3")->assertOk();
        $this->getJson("/api/medicines/expiring")->assertOk();
        $this->getJson("/api/medicines/expiring?months=abc")->assertStatus(422);
    }

    public function test_guest_without_json_accept_gets_401_not_500(): void
    {
        $this->get("/api/medicines/expiring")->assertStatus(401);
    }
}
