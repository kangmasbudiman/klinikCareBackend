<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\ClinicSettingController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\Inpatient\AdmissionController;
use App\Http\Controllers\Api\Inpatient\InpatientRoomController;
use App\Http\Controllers\Api\BpjsController;
use App\Http\Controllers\Api\OdontogramController;
use App\Http\Controllers\Api\ClinicModuleController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\ClinicRegistrationController;
use App\Http\Controllers\Api\IcdCodeController;
use App\Http\Controllers\Api\LoincCodeController;
use App\Http\Controllers\Api\SatuSehatController;
use App\Http\Controllers\Api\SatuSehatEncounterController;
use App\Http\Controllers\Api\Platform\SatuSehatController as PlatformSatuSehatController;
use App\Http\Controllers\Api\Platform\SatuSehatMonitorController as PlatformSatuSehatMonitorController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\QueueController;
use App\Http\Controllers\Api\QueueSettingController;
use App\Http\Controllers\Api\MedicalRecordController;
use App\Http\Controllers\Api\MedicalRecordResultController;
use App\Http\Controllers\Api\PrescriptionController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\MedicineCategoryController;
use App\Http\Controllers\Api\MedicineController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\GoodsReceiptController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\DoctorScheduleController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\MedicalLetterController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MeTelemedicineController;
use App\Http\Controllers\Api\TelemedicineController;
use App\Http\Controllers\Api\PatientAccountController;
use App\Http\Controllers\Api\Platform\ClinicController as PlatformClinicController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Access control is role based (users.role) via the "role:" middleware.
| super_admin passes every "role:" check automatically.
|
| Role groups below mirror the web sidebar (src/config/navigation.ts):
|   ADMIN    admin klinik
|   STAFF    every role except pasien
|   CLINICAL admin, dokter, perawat
|   DOCTOR   admin, dokter
|   PHARMACY admin, apoteker
|   CASHIER  admin, kasir
|   REPORTS  admin, apoteker
|
*/

$ADMIN = "role:admin_klinik";
$STAFF = "role:admin_klinik,dokter,perawat,kasir,apoteker";
$CLINICAL = "role:admin_klinik,dokter,perawat";
$DOCTOR = "role:admin_klinik,dokter";
$PHARMACY = "role:admin_klinik,apoteker";
$CASHIER = "role:admin_klinik,kasir";
$REPORTS = "role:admin_klinik,apoteker";

// Public routes
Route::post("/auth/login", [AuthController::class, "login"])->middleware(
    "throttle:10,1,login",
);
// Pendaftaran mandiri klinik baru (trial)
Route::get("/clinic-registration/check-code", [ClinicRegistrationController::class, "checkCode"])
    ->middleware("throttle:60,1,checkCode");
Route::post("/clinic-registration", [ClinicRegistrationController::class, "register"])
    ->middleware("throttle:10,60,register");

Route::post("/auth/activate-patient", [
    AuthController::class,
    "activatePatient",
])->middleware(["clinic", "throttle:5,1,activatePatient"]);
Route::post("/auth/forgot-password", [
    PasswordResetController::class,
    "sendCode",
])->middleware("throttle:3,1,sendCode");
Route::post("/auth/reset-password", [
    PasswordResetController::class,
    "reset",
])->middleware("throttle:10,1,reset");

// Protected routes (require authentication)
Route::middleware(["auth:sanctum", "active"])->group(function () use (
    $ADMIN,
    $STAFF,
    $CLINICAL,
    $DOCTOR,
    $PHARMACY,
    $CASHIER,
    $REPORTS,
) {
    // =====================
    // ANY AUTHENTICATED USER (incl. pasien / mobile app)
    // =====================
    Route::post("/auth/logout", [AuthController::class, "logout"]);
    Route::get("/auth/me", [AuthController::class, "me"]);
    Route::put("/auth/profile", [AuthController::class, "updateProfile"]);
    Route::put("/auth/password", [AuthController::class, "updatePassword"]);

    Route::get("/departments/active", [DepartmentController::class, "active"]);
    Route::get("/clinic-settings", [ClinicSettingController::class, "show"]);

    // =====================
    // PATIENT SELF-SERVICE (mobile app), scoped to own patient record
    // =====================
    Route::prefix("me")
        ->middleware("role:pasien")
        ->group(function () {
            Route::get("/patient", [MeController::class, "patient"]);
            Route::get("/medical-history", [
                MeController::class,
                "medicalHistory",
            ]);
            Route::get("/resumes", [\App\Http\Controllers\Api\MeResumeController::class, "index"]);
            Route::post("/resumes/{resume}/link", [\App\Http\Controllers\Api\MeResumeController::class, "link"])
                ->middleware("throttle:30,1,resumeLink");
            Route::get("/queues", [MeController::class, "queues"]);
            Route::post("/queues", [
                MeController::class,
                "takeQueue",
            ])->middleware("throttle:10,1,takeQueue");
            Route::get("/queues/{queue}", [MeController::class, "queue"]);
            Route::get("/notifications", [
                MeController::class,
                "notifications",
            ]);
            Route::post("/notifications/read", [
                MeController::class,
                "markNotificationsRead",
            ]);
            Route::post("/device-tokens", [
                MeController::class,
                "registerDevice",
            ])->middleware("throttle:20,1,registerDevice");
            Route::delete("/device-tokens", [
                MeController::class,
                "unregisterDevice",
            ]);

            // Telemedisin (konsultasi online)
            Route::middleware("module:telemedisin")->prefix("telemedicine")->group(function () {
                Route::get("/doctors", [MeTelemedicineController::class, "doctors"]);
                Route::get("/doctors/{doctor}/slots", [MeTelemedicineController::class, "slots"])->whereNumber("doctor");
                Route::get("/payment-info", [MeTelemedicineController::class, "paymentInfo"]);
                Route::get("/consultations", [MeTelemedicineController::class, "index"]);
                Route::post("/consultations", [MeTelemedicineController::class, "store"])->middleware("throttle:10,1,teleBook");
                Route::get("/consultations/{teleconsultation}", [MeTelemedicineController::class, "show"]);
                Route::post("/consultations/{teleconsultation}/proof", [MeTelemedicineController::class, "submitProof"])->middleware("throttle:10,1,teleProof");
                Route::post("/consultations/{teleconsultation}/cancel", [MeTelemedicineController::class, "cancel"]);
                Route::get("/consultations/{teleconsultation}/messages", [MeTelemedicineController::class, "messages"]);
                Route::post("/consultations/{teleconsultation}/messages", [MeTelemedicineController::class, "sendMessage"])->middleware("throttle:60,1,teleChat");
                Route::get("/consultations/{teleconsultation}/messages/{message}/attachment", [MeTelemedicineController::class, "attachment"]);
                Route::get("/consultations/{teleconsultation}/video", [MeTelemedicineController::class, "video"]);
            });
        });

    // =====================
    // TELEMEDISIN (klinik)
    // =====================
    Route::prefix("telemedicine")->middleware("module:telemedisin")->group(function () use ($ADMIN, $DOCTOR, $CASHIER) {
        $VIEW = "role:admin_klinik,dokter,kasir";
        Route::middleware($VIEW)->group(function () {
            Route::get("/consultations", [TelemedicineController::class, "index"]);
            Route::get("/summary", [TelemedicineController::class, "summary"]);
            Route::get("/consultations/{teleconsultation}", [TelemedicineController::class, "show"]);
            Route::get("/consultations/{teleconsultation}/proof", [TelemedicineController::class, "proof"]);
        });
        Route::middleware($CASHIER)->group(function () {
            Route::post("/consultations/{teleconsultation}/confirm-payment", [TelemedicineController::class, "confirmPayment"]);
            Route::post("/consultations/{teleconsultation}/reject-payment", [TelemedicineController::class, "rejectPayment"]);
        });
        Route::middleware($DOCTOR)->group(function () {
            Route::post("/consultations/{teleconsultation}/start", [TelemedicineController::class, "start"]);
            Route::post("/consultations/{teleconsultation}/complete", [TelemedicineController::class, "complete"]);
            Route::post("/consultations/{teleconsultation}/cancel", [TelemedicineController::class, "cancel"]);
            Route::get("/consultations/{teleconsultation}/messages", [TelemedicineController::class, "messages"]);
            Route::post("/consultations/{teleconsultation}/messages", [TelemedicineController::class, "sendMessage"])->middleware("throttle:120,1,teleChatStaff");
            Route::get("/consultations/{teleconsultation}/messages/{message}/attachment", [TelemedicineController::class, "attachment"]);
            Route::get("/consultations/{teleconsultation}/video", [TelemedicineController::class, "video"]);
        });
        Route::middleware($ADMIN)->group(function () {
            Route::get("/settings", [TelemedicineController::class, "settings"]);
            Route::put("/settings", [TelemedicineController::class, "updateSettings"]);
            Route::get("/doctors", [TelemedicineController::class, "doctors"]);
            Route::put("/doctors/{doctor}", [TelemedicineController::class, "updateDoctor"])->whereNumber("doctor");
        });
    });

    // =====================
    // USERS, ROLES, PERMISSIONS
    // =====================
    Route::get("/users/doctors", [
        UserController::class,
        "getDoctorsByDepartment",
    ])->middleware($STAFF);

    Route::middleware($ADMIN)->group(function () {
        Route::get("/users/stats", [UserController::class, "stats"]);
        Route::patch("/users/{user}/toggle-status", [
            UserController::class,
            "toggleStatus",
        ]);
        Route::get("/users/{user}/departments", [
            UserController::class,
            "getDepartments",
        ]);
        Route::post("/users/{user}/departments", [
            UserController::class,
            "assignDepartments",
        ]);
        Route::apiResource("/users", UserController::class);

        // Role routes
        Route::get("/roles/stats", [RoleController::class, "stats"]);
        Route::get("/roles/active", [RoleController::class, "active"]);
        Route::get("/roles/permissions-matrix", [
            RoleController::class,
            "permissionsMatrix",
        ]);
        Route::patch("/roles/{role}/toggle-status", [
            RoleController::class,
            "toggleStatus",
        ]);
        Route::put("/roles/{role}/permissions", [
            RoleController::class,
            "updatePermissions",
        ]);
        Route::apiResource("/roles", RoleController::class);

        // Permission routes
        Route::get("/permissions/stats", [
            PermissionController::class,
            "stats",
        ]);
        Route::get("/permissions/grouped", [
            PermissionController::class,
            "grouped",
        ]);
        Route::get("/permissions/modules", [
            PermissionController::class,
            "modules",
        ]);
        // Permission bersifat global: hanya dibaca di klinik, diubah di /platform
        Route::apiResource("/permissions", PermissionController::class)->only([
            "index",
            "show",
        ]);
    });

    // =====================
    // MASTER DATA (read: staff, write: admin)
    // =====================

    // Department routes
    Route::middleware($STAFF)->group(function () {
        Route::get("/departments/stats", [
            DepartmentController::class,
            "stats",
        ]);
        Route::get("/departments/colors", [
            DepartmentController::class,
            "colors",
        ]);
        Route::get("/departments/icons", [
            DepartmentController::class,
            "icons",
        ]);
    });
    Route::patch("/departments/{department}/toggle-status", [
        DepartmentController::class,
        "toggleStatus",
    ])->middleware($ADMIN);
    Route::apiResource("/departments", DepartmentController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/departments", DepartmentController::class)
        ->except(["index", "show"])
        ->middleware($ADMIN);

    // Service routes
    Route::middleware($STAFF)->group(function () {
        Route::get("/services/stats", [ServiceController::class, "stats"]);
        Route::get("/services/active", [ServiceController::class, "active"]);
        Route::get("/services/categories", [
            ServiceController::class,
            "categories",
        ]);
        Route::get("/services/colors", [ServiceController::class, "colors"]);
        Route::get("/services/icons", [ServiceController::class, "icons"]);
    });
    Route::patch("/services/{service}/toggle-status", [
        ServiceController::class,
        "toggleStatus",
    ])->middleware($ADMIN);
    Route::apiResource("/services", ServiceController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/services", ServiceController::class)
        ->except(["index", "show"])
        ->middleware($ADMIN);

    // ICD Code routes
    Route::middleware($STAFF)->group(function () {
        Route::get("/icd-codes/stats", [IcdCodeController::class, "stats"]);
        Route::get("/icd-codes/search", [IcdCodeController::class, "search"]);
        Route::get("/icd-codes/types", [IcdCodeController::class, "types"]);
        Route::get("/icd-codes/chapters", [
            IcdCodeController::class,
            "chapters",
        ]);
    });
    // Rekomendasi kode LOINC untuk layanan laboratorium/radiologi
    Route::get("/loinc-codes/search", [LoincCodeController::class, "search"])->middleware($STAFF);

    // Kode ICD dipakai bersama semua klinik: klinik hanya membaca,
    // perubahan dilakukan admin platform (lihat grup /platform).
    Route::apiResource("/icd-codes", IcdCodeController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);

    // BPJS Kesehatan (PCare FKTP)
    // Odontogram (modul gigi)
    Route::middleware([$STAFF, "module:gigi"])->get("/patients/{patient}/odontogram", [OdontogramController::class, "show"]);
    Route::middleware([$CLINICAL, "module:gigi"])->group(function () {
        Route::post("/medical-records/{medicalRecord}/odontogram", [OdontogramController::class, "store"]);
        Route::delete("/odontogram-entries/{entry}", [OdontogramController::class, "destroy"]);
    });

    Route::middleware([$STAFF, "module:bpjs"])->get("/bpjs/peserta", [BpjsController::class, "peserta"])
        ->middleware("throttle:60,1,bpjsPeserta");
    Route::middleware([$ADMIN, "module:bpjs"])->prefix("bpjs")->group(function () {
        Route::get("/settings", [BpjsController::class, "showSettings"]);
        Route::put("/settings", [BpjsController::class, "updateSettings"]);
        Route::post("/test", [BpjsController::class, "testConnection"])->middleware("throttle:10,1,bpjsTest");
        Route::get("/references/{type}", [BpjsController::class, "references"])->middleware("throttle:30,1,bpjsRef");
        Route::get("/mapping", [BpjsController::class, "mapping"]);
        Route::put("/departments/{department}/poli", [BpjsController::class, "setDepartmentPoli"]);
        Route::put("/doctors/{user}/code", [BpjsController::class, "setDoctorCode"]);
        Route::get("/visits", [BpjsController::class, "visits"]);
        Route::post("/queues/{queue}/register", [BpjsController::class, "register"])->middleware("throttle:30,1,bpjsRegister");
        Route::post("/visits/{medicalRecord}/send", [BpjsController::class, "sendVisit"])->middleware("throttle:30,1,bpjsVisit");
        Route::get("/logs", [BpjsController::class, "logs"]);
    });

    // SATUSEHAT (Kemenkes) tahap 1: koneksi, ID IHS, Location
    Route::middleware([$ADMIN, "module:satusehat"])->prefix("satusehat")->group(function () {
        Route::get("/settings", [SatuSehatController::class, "showSettings"]);
        Route::put("/settings", [SatuSehatController::class, "updateSettings"]);
        Route::post("/test", [SatuSehatController::class, "testConnection"])->middleware("throttle:10,1,testConnection");
        Route::get("/readiness", [SatuSehatController::class, "readiness"]);
        Route::get("/logs", [SatuSehatController::class, "logs"]);
        Route::post("/practitioners/sync", [SatuSehatController::class, "syncAllPractitioners"]);
        Route::post("/practitioners/{user}/sync", [SatuSehatController::class, "syncPractitioner"]);
        Route::post("/patients/sync", [SatuSehatController::class, "syncPatientsBatch"]);
        Route::post("/patients/{patient}/sync", [SatuSehatController::class, "syncPatient"]);
        Route::post("/locations/sync", [SatuSehatController::class, "syncAllLocations"]);
        Route::post("/locations/{department}/sync", [SatuSehatController::class, "syncLocation"]);
        Route::get("/encounters", [SatuSehatEncounterController::class, "index"]);
        Route::post("/encounters/send", [SatuSehatEncounterController::class, "sendBatch"])->middleware("throttle:20,1,sendBatch");
        Route::get("/encounters/{medicalRecord}/remote", [SatuSehatEncounterController::class, "remote"])->middleware("throttle:30,1,remote");
        Route::post("/encounters/{medicalRecord}/dispense", [SatuSehatEncounterController::class, "sendDispense"])->middleware("throttle:30,1,sendDispense");
        Route::post("/encounters/{medicalRecord}/results", [SatuSehatEncounterController::class, "sendResults"])->middleware("throttle:30,1,sendResults");
        Route::get("/kfa", [SatuSehatController::class, "searchKfa"])->middleware("throttle:60,1,searchKfa");
        Route::put("/medicines/{medicine}/kfa", [SatuSehatController::class, "setMedicineKfa"]);
        Route::post("/encounters/{medicalRecord}/send", [SatuSehatEncounterController::class, "send"])->middleware("throttle:30,1,send");
    });

    // Clinic Settings routes (read is above, for everyone)
    Route::middleware($ADMIN)->group(function () {
        Route::get("/onboarding", [OnboardingController::class, "show"]);
        Route::get("/clinic-modules", [ClinicModuleController::class, "show"]);
        Route::get("/subscription", [\App\Http\Controllers\Api\SubscriptionController::class, "show"]);
        Route::post("/subscription/orders", [\App\Http\Controllers\Api\SubscriptionController::class, "createOrder"]);
        Route::post("/subscription/orders/{order}/proof", [\App\Http\Controllers\Api\SubscriptionController::class, "submitProof"]);
        Route::post("/subscription/orders/{order}/cancel", [\App\Http\Controllers\Api\SubscriptionController::class, "cancelOrder"]);
        Route::put("/clinic-modules", [ClinicModuleController::class, "update"]);
        Route::put("/clinic-settings", [
            ClinicSettingController::class,
            "update",
        ]);
        Route::post("/clinic-settings/logo", [
            ClinicSettingController::class,
            "uploadLogo",
        ]);
        Route::post("/clinic-settings/favicon", [
            ClinicSettingController::class,
            "uploadFavicon",
        ]);
        Route::get("/clinic-settings/timezones", [
            ClinicSettingController::class,
            "timezones",
        ]);
    });

    // =====================
    // PATIENTS
    // =====================
    Route::middleware($STAFF)->group(function () {
        Route::get("/patients/stats", [PatientController::class, "stats"]);
        Route::get("/patients/search", [PatientController::class, "search"]);
        Route::get("/patients/options", [
            PatientController::class,
            "options",
        ]);
        Route::get("/patients/{patient}/visits", [
            PatientController::class,
            "visits",
        ]);
        Route::get("/patients/{patient}/medical-history", [
            MedicalRecordController::class,
            "patientHistory",
        ]);
    });
    Route::middleware($CLINICAL)->group(function () {
        Route::post("/patients/generate-mrn", [
            PatientController::class,
            "generateMrn",
        ]);
        Route::patch("/patients/{patient}/toggle-status", [
            PatientController::class,
            "toggleStatus",
        ]);
        Route::get("/patients/{patient}/account", [
            PatientAccountController::class,
            "show",
        ]);
        Route::post("/patients/{patient}/account", [
            PatientAccountController::class,
            "store",
        ]);
        Route::post("/patients/{patient}/account/reset-password", [
            PatientAccountController::class,
            "resetPassword",
        ]);
        Route::patch("/patients/{patient}/account/status", [
            PatientAccountController::class,
            "updateStatus",
        ]);
    });
    Route::apiResource("/patients", PatientController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/patients", PatientController::class)
        ->only(["store", "update"])
        ->middleware($CLINICAL);
    Route::apiResource("/patients", PatientController::class)
        ->only(["destroy"])
        ->middleware($ADMIN);

    // =====================
    // QUEUES
    // =====================
    Route::middleware($STAFF)->group(function () {
        Route::get("/queues/stats", [QueueController::class, "stats"]);
        Route::get("/queues/today", [QueueController::class, "today"]);
        Route::get("/queues/display", [QueueController::class, "display"]);
        Route::get("/queues/current/{department}", [
            QueueController::class,
            "current",
        ]);
    });
    Route::middleware($CLINICAL)->group(function () {
        Route::post("/queues/take", [QueueController::class, "take"]);
        Route::patch("/queues/{queue}/call", [QueueController::class, "call"]);
        Route::patch("/queues/{queue}/start", [
            QueueController::class,
            "start",
        ]);
        Route::patch("/queues/{queue}/complete", [
            QueueController::class,
            "complete",
        ]);
        Route::patch("/queues/{queue}/skip", [QueueController::class, "skip"]);
        Route::patch("/queues/{queue}/cancel", [
            QueueController::class,
            "cancel",
        ]);
        Route::patch("/queues/{queue}/assign-patient", [
            QueueController::class,
            "assignPatient",
        ]);
    });
    Route::post("/queues/reset", [QueueController::class, "reset"])->middleware(
        $ADMIN,
    );
    Route::apiResource("/queues", QueueController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);

    // Queue Settings routes
    Route::get("/queue-settings", [
        QueueSettingController::class,
        "index",
    ])->middleware($STAFF);
    Route::put("/queue-settings/{department}", [
        QueueSettingController::class,
        "update",
    ])->middleware($ADMIN);

    // =====================
    // MEDICAL RECORDS & PRESCRIPTIONS
    // =====================
    Route::middleware($STAFF)->group(function () {
        Route::get("/medical-records/stats", [
            MedicalRecordController::class,
            "stats",
        ]);
        Route::get("/medical-records/pending", [
            MedicalRecordController::class,
            "pending",
        ]);
        Route::get("/medical-records/completed", [
            MedicalRecordController::class,
            "completed",
        ]);
    });
    Route::middleware($DOCTOR)->group(function () {
        Route::patch("/medical-records/{medicalRecord}/complete", [
            MedicalRecordController::class,
            "complete",
        ]);
        Route::post("/medical-records/{medicalRecord}/prescription", [
            MedicalRecordController::class,
            "addPrescription",
        ]);
    });
    // Hasil pemeriksaan penunjang (lab/radiologi) per layanan pada kunjungan
    Route::middleware([$CLINICAL, "module:penunjang"])->group(function () {
        Route::get("/medical-records/{medicalRecord}/results", [MedicalRecordResultController::class, "index"]);
        Route::put("/medical-records/{medicalRecord}/results/{service}", [MedicalRecordResultController::class, "upsert"]);
        Route::delete("/medical-records/{medicalRecord}/results/{service}", [MedicalRecordResultController::class, "destroy"]);
    });
    Route::apiResource("/medical-records", MedicalRecordController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/medical-records", MedicalRecordController::class)
        ->only(["store", "update"])
        ->middleware($CLINICAL);
    Route::apiResource("/medical-records", MedicalRecordController::class)
        ->only(["destroy"])
        ->middleware($ADMIN);

    // Resume medis: disusun dari kunjungan, ditandatangani dokter, dikirim ke pasien
    Route::middleware($CLINICAL)->group(function () {
        Route::get("/resumes/context", [\App\Http\Controllers\Api\MedicalResumeController::class, "context"]);
        Route::get("/resumes/{resume}/pdf", [\App\Http\Controllers\Api\MedicalResumeController::class, "pdf"]);
        Route::post("/resumes/{resume}/share", [\App\Http\Controllers\Api\MedicalResumeController::class, "share"])
            ->middleware("throttle:20,1,resumeShare");
    });
    Route::middleware($DOCTOR)->group(function () {
        Route::post("/resumes", [\App\Http\Controllers\Api\MedicalResumeController::class, "sign"])
            ->middleware("throttle:30,1,resumeSign");
        Route::get("/doctor-signature", [\App\Http\Controllers\Api\DoctorSignatureController::class, "show"]);
        Route::put("/doctor-signature", [\App\Http\Controllers\Api\DoctorSignatureController::class, "update"])
            ->middleware("throttle:10,1,doctorSignature");
    });

    // Prescription routes
    Route::patch("/prescriptions/{prescription}/status", [
        PrescriptionController::class,
        "updateStatus",
    ])->middleware([$PHARMACY, "module:farmasi"]);
    Route::apiResource("/prescriptions", PrescriptionController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/prescriptions", PrescriptionController::class)
        ->only(["store", "update"])
        ->middleware($DOCTOR);
    Route::apiResource("/prescriptions", PrescriptionController::class)
        ->only(["destroy"])
        ->middleware($ADMIN);

    // =====================
    // BILLING
    // =====================
    Route::middleware($CASHIER)->group(function () {
        Route::get("/invoices/stats", [InvoiceController::class, "stats"]);
        Route::get("/invoices/unpaid", [InvoiceController::class, "unpaid"]);
        Route::patch("/invoices/{invoice}/pay", [
            InvoiceController::class,
            "pay",
        ]);
        Route::get("/invoices/{invoice}/print", [
            InvoiceController::class,
            "print",
        ]);
    });
    Route::apiResource("/invoices", InvoiceController::class)
        ->except(["destroy"])
        ->middleware($CASHIER);
    Route::apiResource("/invoices", InvoiceController::class)
        ->only(["destroy"])
        ->middleware($ADMIN);

    // =====================
    // PHARMACY MODULE
    // =====================

    // Medicines: read for all staff (prescribing, dashboard), write for pharmacy
    Route::middleware($STAFF)->group(function () {
        Route::get("/medicines/stats", [MedicineController::class, "stats"]);
        Route::get("/medicines/active", [
            MedicineController::class,
            "active",
        ]);
        Route::get("/medicines/low-stock", [
            MedicineController::class,
            "lowStock",
        ]);
        Route::get("/medicines/expiring", [
            MedicineController::class,
            "expiring",
        ]);
        Route::get("/medicines/units", [MedicineController::class, "units"]);
    });
    // Rekomendasi kode KFA saat mengetik nama obat (sebelum /medicines/{medicine})
    Route::get("/medicines/kfa-search", [SatuSehatController::class, "searchKfa"])
        ->middleware([$PHARMACY, "throttle:60,1,searchKfa2"]);
    Route::apiResource("/medicines", MedicineController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);

    Route::middleware($PHARMACY)->group(function () {
        Route::post("/medicines/calculate-price", [
            MedicineController::class,
            "calculatePrice",
        ]);
        Route::patch("/medicines/{medicine}/toggle-status", [
            MedicineController::class,
            "toggleStatus",
        ]);
        Route::get("/medicines/{medicine}/stock-card", [
            MedicineController::class,
            "stockCard",
        ]);
        Route::get("/medicines/{medicine}/batches", [
            MedicineController::class,
            "batches",
        ]);
        Route::apiResource("/medicines", MedicineController::class)->except([
            "index",
            "show",
        ]);

        // Kategori obat dipakai form master obat
        Route::apiResource(
            "/medicine-categories",
            MedicineCategoryController::class,
        );
    });

    // Apotek & stok (modul farmasi). Master obat di atas tetap terbuka:
    // klinik tanpa apotek tetap butuh daftar obat untuk menulis resep.
    Route::middleware([$PHARMACY, "module:farmasi"])->group(function () {
        // Supplier routes
        Route::get("/suppliers/stats", [SupplierController::class, "stats"]);
        Route::get("/suppliers/active", [
            SupplierController::class,
            "active",
        ]);
        Route::patch("/suppliers/{supplier}/toggle-status", [
            SupplierController::class,
            "toggleStatus",
        ]);
        Route::apiResource("/suppliers", SupplierController::class);

        // Purchase Order routes
        Route::get("/purchase-orders/stats", [
            PurchaseOrderController::class,
            "stats",
        ]);
        Route::get("/purchase-orders/pending-approval", [
            PurchaseOrderController::class,
            "pendingApproval",
        ]);
        Route::get("/purchase-orders/needs-receiving", [
            PurchaseOrderController::class,
            "needsReceiving",
        ]);
        Route::patch("/purchase-orders/{purchaseOrder}/submit", [
            PurchaseOrderController::class,
            "submitForApproval",
        ]);
        Route::patch("/purchase-orders/{purchaseOrder}/approve", [
            PurchaseOrderController::class,
            "approve",
        ]);
        Route::patch("/purchase-orders/{purchaseOrder}/reject", [
            PurchaseOrderController::class,
            "reject",
        ]);
        Route::patch("/purchase-orders/{purchaseOrder}/mark-ordered", [
            PurchaseOrderController::class,
            "markAsOrdered",
        ]);
        Route::patch("/purchase-orders/{purchaseOrder}/cancel", [
            PurchaseOrderController::class,
            "cancel",
        ]);
        Route::apiResource(
            "/purchase-orders",
            PurchaseOrderController::class,
        );

        // Goods Receipt routes
        Route::get("/goods-receipts/stats", [
            GoodsReceiptController::class,
            "stats",
        ]);
        Route::get("/goods-receipts/from-po/{purchaseOrder}", [
            GoodsReceiptController::class,
            "createFromPo",
        ]);
        Route::patch("/goods-receipts/{goodsReceipt}/complete", [
            GoodsReceiptController::class,
            "complete",
        ]);
        Route::patch("/goods-receipts/{goodsReceipt}/cancel", [
            GoodsReceiptController::class,
            "cancel",
        ]);
        Route::apiResource("/goods-receipts", GoodsReceiptController::class);

        // Stock Movement routes
        Route::get("/stock-movements/stats", [
            StockMovementController::class,
            "stats",
        ]);
        Route::get("/stock-movements/reasons", [
            StockMovementController::class,
            "reasons",
        ]);
        Route::get("/stock-movements/summary", [
            StockMovementController::class,
            "summary",
        ]);
        Route::get("/stock-movements/stock-card/{medicine}", [
            StockMovementController::class,
            "stockCard",
        ]);
        Route::post("/stock-movements/adjustment", [
            StockMovementController::class,
            "adjustment",
        ]);
        Route::apiResource(
            "/stock-movements",
            StockMovementController::class,
        )->only(["index", "show"]);
    });

    // =====================
    // DOCTOR SCHEDULE MODULE (read: staff, write: admin)
    // =====================
    Route::middleware($STAFF)->group(function () {
        Route::get("/schedules/available-doctors", [
            DoctorScheduleController::class,
            "availableDoctors",
        ]);
        Route::get("/schedules/day-options", [
            DoctorScheduleController::class,
            "dayOptions",
        ]);
        Route::get("/doctors/{doctor}/schedules", [
            DoctorScheduleController::class,
            "doctorSchedule",
        ]);
    });
    Route::patch("/schedules/{schedule}/toggle-status", [
        DoctorScheduleController::class,
        "toggleStatus",
    ])->middleware($ADMIN);
    Route::apiResource("/schedules", DoctorScheduleController::class)
        ->only(["index", "show"])
        ->middleware($STAFF);
    Route::apiResource("/schedules", DoctorScheduleController::class)
        ->except(["index", "show"])
        ->middleware($ADMIN);

    // =====================
    // REPORTS MODULE
    // =====================
    Route::prefix("reports")
        ->middleware($REPORTS)
        ->group(function () {
            Route::get("/summary", [ReportController::class, "summary"]);
            Route::get("/visits", [ReportController::class, "visits"]);
            Route::get("/revenue", [ReportController::class, "revenue"]);
            Route::get("/diagnoses", [ReportController::class, "diagnoses"]);
            Route::get("/doctors", [ReportController::class, "doctors"]);
            Route::get("/departments", [
                ReportController::class,
                "departments",
            ]);
        });

    // =====================
    // MEDICAL LETTERS MODULE (read: clinical, write: doctor)
    // =====================
    Route::middleware([$CLINICAL, "module:surat_medis"])->group(function () {
        Route::get("/medical-letters/stats", [
            MedicalLetterController::class,
            "stats",
        ]);
        Route::get("/medical-letters/{medicalLetter}/print", [
            MedicalLetterController::class,
            "print",
        ]);
    });
    Route::apiResource("/medical-letters", MedicalLetterController::class)
        ->only(["index", "show"])
        ->middleware([$CLINICAL, "module:surat_medis"]);
    Route::apiResource("/medical-letters", MedicalLetterController::class)
        ->except(["index", "show"])
        ->middleware([$DOCTOR, "module:surat_medis"]);

    // =====================
    // RAWAT INAP (modul rawat_inap)
    // =====================
    Route::prefix("inpatient")->group(function () use ($STAFF, $CLINICAL, $ADMIN, $CASHIER) {
        Route::middleware([$STAFF, "module:rawat_inap"])->group(function () {
            Route::get("/rooms", [InpatientRoomController::class, "index"]);
            Route::get("/admissions", [AdmissionController::class, "index"]);
            Route::get("/admissions/{admission}", [AdmissionController::class, "show"]);
        });
        Route::middleware([$CLINICAL, "module:rawat_inap"])->group(function () {
            Route::patch("/beds/{bed}/status", [InpatientRoomController::class, "updateBedStatus"]);
            Route::post("/admissions", [AdmissionController::class, "store"]);
            Route::post("/admissions/{admission}/transfer", [AdmissionController::class, "transfer"]);
            Route::post("/admissions/{admission}/notes", [AdmissionController::class, "addNote"]);
            Route::post("/admissions/{admission}/charges", [AdmissionController::class, "addCharge"]);
            Route::delete("/admissions/{admission}/charges/{charge}", [AdmissionController::class, "removeCharge"]);
            Route::post("/admissions/{admission}/discharge", [AdmissionController::class, "discharge"]);
        });
        Route::middleware([$ADMIN, "module:rawat_inap"])->group(function () {
            Route::post("/rooms", [InpatientRoomController::class, "store"]);
            Route::put("/rooms/{room}", [InpatientRoomController::class, "update"]);
            Route::delete("/rooms/{room}", [InpatientRoomController::class, "destroy"]);
            Route::post("/rooms/{room}/beds", [InpatientRoomController::class, "addBed"]);
            Route::delete("/beds/{bed}", [InpatientRoomController::class, "destroyBed"]);
            Route::post("/admissions/{admission}/cancel", [AdmissionController::class, "cancel"]);
        });
        Route::get("/invoices/unpaid", [AdmissionController::class, "unpaidInvoices"])
            ->middleware([$CASHIER, "module:rawat_inap"]);
    });
});

// Public route for clinic info (no auth required)
Route::get("/clinic-info", [ClinicSettingController::class, "publicInfo"])->middleware("clinic");

// Pencarian klinik untuk aplikasi pasien (publik, dibatasi)
Route::get("/public/clinics", [\App\Http\Controllers\Api\PublicClinicController::class, "search"])
    ->middleware("throttle:30,1");

// Resume medis untuk pasien (tautan + tanggal lahir) dan cek keaslian QR
Route::prefix("public/resumes")->group(function () {
    Route::post("/open", [\App\Http\Controllers\Api\PublicResumeController::class, "open"])
        ->middleware("throttle:15,1,resumeOpen");
    Route::get("/verify/{token}", [\App\Http\Controllers\Api\PublicResumeController::class, "verify"])
        ->middleware("throttle:30,1,resumeVerify");
    Route::get("/{id}/pdf", [\App\Http\Controllers\Api\PublicResumeController::class, "pdf"])
        ->whereNumber("id")
        ->middleware(["signed:relative", "throttle:30,1,resumePdf"])
        ->name("public.resume.pdf");
});

// =====================
// PLATFORM (pemilik aplikasi): kelola klinik pelanggan & data global
// =====================
Route::prefix("platform")
    ->middleware(["auth:sanctum", "active", "platform"])
    ->group(function () {
        Route::get("/clinics/stats", [PlatformClinicController::class, "stats"]);
        Route::apiResource("/clinics", PlatformClinicController::class)->except(["destroy"]);

        Route::get("/plan-modules", [\App\Http\Controllers\Api\Platform\PlanModuleController::class, "show"]);
        Route::put("/plan-modules", [\App\Http\Controllers\Api\Platform\PlanModuleController::class, "update"]);
        Route::put("/sales-contact", [\App\Http\Controllers\Api\Platform\PlanModuleController::class, "updateContact"]);

        // Pembayaran langganan (transfer manual)
        Route::get("/subscription-orders", [\App\Http\Controllers\Api\Platform\SubscriptionOrderController::class, "index"]);
        Route::get("/subscription-orders/{order}/proof", [\App\Http\Controllers\Api\Platform\SubscriptionOrderController::class, "proof"]);
        Route::post("/subscription-orders/{order}/confirm", [\App\Http\Controllers\Api\Platform\SubscriptionOrderController::class, "confirm"]);
        Route::post("/subscription-orders/{order}/reject", [\App\Http\Controllers\Api\Platform\SubscriptionOrderController::class, "reject"]);
        Route::put("/payment-bank", [\App\Http\Controllers\Api\Platform\SubscriptionOrderController::class, "updateBank"]);

        Route::get("/satusehat/overview", [PlatformSatuSehatMonitorController::class, "overview"]);

        // Panel SATUSEHAT per klinik (baca saja + tes koneksi)
        Route::prefix("/clinics/{clinic}/satusehat")->group(function () {
            Route::get("/settings", [PlatformSatuSehatController::class, "settings"]);
            Route::post("/test", [PlatformSatuSehatController::class, "test"])->middleware("throttle:10,1,test");
            Route::get("/readiness", [PlatformSatuSehatController::class, "readiness"]);
            Route::get("/logs", [PlatformSatuSehatController::class, "logs"]);
            Route::get("/encounters", [PlatformSatuSehatController::class, "encounters"]);
            Route::get("/encounters/{medicalRecord}/remote", [PlatformSatuSehatController::class, "remote"])
                ->whereNumber("medicalRecord")->middleware("throttle:30,1,remote2");
        });

        // Data global yang dipakai semua klinik (dikelola pusat)
        Route::get("/icd-codes/stats", [IcdCodeController::class, "stats"]);
        Route::get("/icd-codes/search", [IcdCodeController::class, "search"]);
        Route::get("/icd-codes/types", [IcdCodeController::class, "types"]);
        Route::get("/icd-codes/chapters", [IcdCodeController::class, "chapters"]);
        Route::post("/icd-codes/import", [IcdCodeController::class, "import"]);
        Route::patch("/icd-codes/{icdCode}/toggle-status", [IcdCodeController::class, "toggleStatus"]);
        Route::apiResource("/icd-codes", IcdCodeController::class);

        Route::get("/permissions/stats", [PermissionController::class, "stats"]);
        Route::get("/permissions/grouped", [PermissionController::class, "grouped"]);
        Route::get("/permissions/modules", [PermissionController::class, "modules"]);
        Route::post("/permissions/bulk-create", [PermissionController::class, "bulkCreate"]);
        Route::apiResource("/permissions", PermissionController::class);
    });

// Public routes for Kiosk (no auth required)
Route::prefix("kiosk")->middleware("clinic")->group(function () {
    Route::get("/departments", [DepartmentController::class, "active"]);
    Route::get("/departments/{departmentId}/schedules", [
        DoctorScheduleController::class,
        "kioskSchedules",
    ]);
    Route::get("/doctor-schedules", [
        DoctorScheduleController::class,
        "weeklySchedules",
    ]);
    Route::post("/take-queue", [QueueController::class, "kioskTake"])->middleware([
        "throttle:30,1,kioskTake",
        "module:antrian_mandiri",
    ]);
    Route::get("/queue-display", [QueueController::class, "display"])->middleware("module:antrian_mandiri");
});
