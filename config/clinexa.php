<?php

return [
    // Lama masa trial (hari) untuk klinik yang mendaftar sendiri lewat web
    "trial_days" => (int) env("CLINIC_TRIAL_DAYS", 14),

    // Matikan pendaftaran mandiri bila hanya ingin mendaftarkan klinik manual
    "self_signup" => (bool) env("CLINIC_SELF_SIGNUP", true),
];
