<?php

namespace App\Support;

/**
 * Daftar tabel milik klinik (punya kolom clinic_id).
 *
 * Satu sumber kebenaran untuk migrasi, validasi exists/unique,
 * dan tes isolasi. Tabel baru yang menyimpan data klinik WAJIB
 * ditambahkan di sini dan modelnya memakai trait BelongsToClinic.
 */
final class Tenancy
{
    /** Tabel data klinik yang diakses langsung. */
    public const TABLES = [
        "clinic_settings",
        "departments",
        "doctor_schedules",
        "services",
        "patients",
        "queues",
        "queue_settings",
        "medical_records",
        "medical_letters",
        "invoices",
        "prescriptions",
        "medicines",
        "medicine_categories",
        "medicine_batches",
        "stock_movements",
        "suppliers",
        "purchase_orders",
        "goods_receipts",
        "roles",
        "satusehat_settings",
        "satusehat_logs",
    ];

    /** Tabel rincian; ikut induknya, tetap diberi clinic_id sebagai pengaman. */
    public const CHILD_TABLES = [
        "medical_record_diagnoses",
        "medical_record_services",
        "invoice_items",
        "prescription_items",
        "purchase_order_items",
        "goods_receipt_items",
    ];

    /**
     * Tabel global (dipakai bersama semua klinik), tidak diberi clinic_id:
     * clinics, permissions, icd_codes, notifications, device_tokens,
     * personal_access_tokens, password_reset_tokens, tabel sistem Laravel.
     * users punya clinic_id nullable (null = admin platform).
     */
    public static function scopedTables(): array
    {
        return [...self::TABLES, ...self::CHILD_TABLES, "users"];
    }
}
