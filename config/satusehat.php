<?php

/*
 * Alamat API SATUSEHAT per lingkungan. Cocokkan dengan dokumentasi resmi
 * terbaru di portal SATUSEHAT; bisa dioverride lewat .env bila berubah.
 */
return [
    "environments" => [
        "sandbox" => [
            "auth_url" => env("SATUSEHAT_SANDBOX_AUTH_URL", "https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1"),
            "fhir_url" => env("SATUSEHAT_SANDBOX_FHIR_URL", "https://api-satusehat-stg.dto.kemkes.go.id/fhir-r4/v1"),
        ],
        "production" => [
            "auth_url" => env("SATUSEHAT_PRODUCTION_AUTH_URL", "https://api-satusehat.kemkes.go.id/oauth2/v1"),
            "fhir_url" => env("SATUSEHAT_PRODUCTION_FHIR_URL", "https://api-satusehat.kemkes.go.id/fhir-r4/v1"),
        ],
    ],

    "timeout" => (int) env("SATUSEHAT_TIMEOUT", 20),

    // Sistem identifier resmi
    "nik_system" => "https://fhir.kemkes.go.id/id/nik",
];
