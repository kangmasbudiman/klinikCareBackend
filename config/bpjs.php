<?php

/*
 * Alamat web service BPJS PCare per lingkungan (katalog API JKN).
 * Bisa dioverride lewat .env bila BPJS mengubah alamatnya.
 */
return [
    "environments" => [
        "development" => [
            "pcare_url" => env("BPJS_DEV_PCARE_URL", "https://apijkn-dev.bpjs-kesehatan.go.id/pcare-rest-dev"),
        ],
        "production" => [
            "pcare_url" => env("BPJS_PROD_PCARE_URL", "https://apijkn.bpjs-kesehatan.go.id/pcare-rest"),
        ],
    ],

    "timeout" => (int) env("BPJS_TIMEOUT", 25),

    // Nilai bawaan kunjungan rawat jalan
    "default_awareness" => "01", // Compos mentis
    "default_discharge" => "3", // Berobat jalan
    "tkp_outpatient" => "10", // RJTP
];
