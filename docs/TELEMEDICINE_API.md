# API Telemedisin Clinexa

Modul: `telemedisin` (rute ditolak 403 `code=module_disabled` bila modul tidak aktif).
Semua respons berbentuk `{ success, data, meta?, message? }`. Validasi gagal: 422 Laravel (`errors`).
Waktu jadwal (`scheduled_at`, `ends_at`, slot `start`/`end`) = jam dinding klinik, format `Y-m-d H:i:s`.
Timestamp lain (`created_at`, `payment_due_at`, …) = ISO 8601.

## Status konsultasi

| status | label | arti |
|---|---|---|
| `pending_payment` | Menunggu pembayaran | baru dibooking, pasien harus transfer + upload bukti sebelum `payment_due_at` |
| `awaiting_confirmation` | Menunggu konfirmasi pembayaran | bukti terkirim, menunggu admin/kasir |
| `rejected` | Bukti pembayaran ditolak | `payment_note` = alasan; pasien boleh upload ulang sebelum `payment_due_at` baru |
| `confirmed` | Terjadwal | sudah dibayar; chat terbuka; video terbuka 10 menit sebelum jadwal |
| `in_progress` | Sedang berlangsung | dokter menekan Mulai; chat + video terbuka |
| `completed` | Selesai | rekam medis dibuat; chat hanya-baca |
| `cancelled` | Dibatalkan | `cancel_reason` |
| `expired` | Kedaluwarsa | tidak dibayar sampai batas waktu |

Objek konsultasi (dasar, dari model) berisi: `id, consult_number, patient_id, doctor_id, department_id,
scheduled_at, ends_at, duration_minutes, fee, complaint, status, status_label, payment_due_at, payer_name,
payer_bank, transfer_date, submitted_at, payment_confirmed_at, payment_note, invoice_id, started_at, ended_at,
medical_record_id, cancel_reason, has_proof, can_chat, can_join_video, created_at, updated_at`
+ relasi `doctor {id,name}`, `department {id,name}|null`.

Objek pesan chat: `{ id, sender_type: "patient"|"doctor"|"staff"|"system", sender_name, body|null,
has_attachment, attachment_mime|null, is_read, created_at }`.
Lampiran diambil dari `.../messages/{id}/attachment` (butuh header Authorization; respons file biner).

Video: `{ url, base_url, room, display_name }`. `url` = tautan Jitsi lengkap (bisa dibuka di browser/iframe).
409 bila ruang belum/tidak dibuka.

---

## Aplikasi pasien (role `pasien`) — prefix `/api/me/telemedicine`

| Method | Path | Body / query | Respons `data` |
|---|---|---|---|
| GET | `/doctors` | – | `[{doctor_id, name, department{id,name}|null, fee, duration_minutes, bio, schedules:[{day_of_week(0=Minggu), day_label, start_time "HH:mm", end_time}]}]`, `meta {payment_ready, max_days_ahead}` |
| GET | `/doctors/{doctorId}/slots` | `?date=YYYY-MM-DD` | `[{start, end, time "HH:mm", available}]` |
| GET | `/payment-info` | – | `{ready, bank_name, account_number, account_name, payment_window_minutes, payment_instructions}` |
| GET | `/consultations` | `?scope=active|history&page=&per_page=` | daftar konsultasi (paginasi, `meta`) |
| POST | `/consultations` | JSON `{doctor_id, scheduled_at "Y-m-d H:i:s" (= slot.start), complaint (min 5)}` | detail (201) |
| GET | `/consultations/{id}` | – | detail |
| POST | `/consultations/{id}/proof` | multipart `proof` (jpg/png/webp/pdf ≤5MB), `payer_name`, `payer_bank`, `transfer_date` YYYY-MM-DD | detail |
| POST | `/consultations/{id}/cancel` | `{reason?}` (hanya sebelum bayar) | detail |
| GET | `/consultations/{id}/messages` | `?after_id=` | `[pesan]`, `meta {status, can_chat, can_join_video}` |
| POST | `/consultations/{id}/messages` | JSON `{body}` atau multipart `body?`, `attachment?` | pesan (201) |
| GET | `/consultations/{id}/messages/{msgId}/attachment` | – | file |
| GET | `/consultations/{id}/video` | – | video |

Detail pasien = objek konsultasi + `unread_count` +
`payment` (hanya saat `pending_payment`/`rejected`): `{bank_name, account_number, account_name, amount, due_at, instructions}` +
`doctor_notes` (hanya saat `completed`): `{diagnosis, assessment, plan, recommendations, medical_record_id}`.

Aturan: satu pasien hanya boleh punya satu konsultasi belum dibayar; booking paling cepat 30 menit dari sekarang,
paling jauh 14 hari; slot yang dipakai orang lain → 422 `scheduled_at`.

Notifikasi (daftar `/api/me/notifications` + push FCM, `data.teleconsultation_id`):
`teleconsult_payment_confirmed`, `teleconsult_payment_rejected`, `teleconsult_started`, `teleconsult_completed`,
`teleconsult_cancelled`; `teleconsult_message` hanya push.

---

## Web klinik — prefix `/api/telemedicine`

Peran: lihat = admin_klinik, dokter, kasir · bayar = admin_klinik, kasir · sesi = admin_klinik, dokter · pengaturan = admin_klinik.
Dokter hanya melihat konsultasi miliknya.

| Method | Path | Peran | Body / query | Respons `data` |
|---|---|---|---|---|
| GET | `/consultations` | lihat | `?status=a,b&date=&doctor_id=&search=&sort=latest&page=&per_page=` | daftar + `patient` (objek pasien lengkap), `doctor`, `department`, `unread_count` |
| GET | `/summary` | lihat | – | `{by_status{status:n}, awaiting_confirmation, today, in_progress, upcoming, unread_messages}` |
| GET | `/consultations/{id}` | lihat | – | detail: objek + `patient`, `confirmer`, `medical_record` (+`prescriptions.items`), `unread_count` |
| GET | `/consultations/{id}/proof` | lihat | – | file bukti |
| POST | `/consultations/{id}/confirm-payment` | bayar | `{note?}` | detail |
| POST | `/consultations/{id}/reject-payment` | bayar | `{reason}` | detail |
| POST | `/consultations/{id}/start` | sesi | – | detail |
| POST | `/consultations/{id}/complete` | sesi | `{soap_subjective?, soap_objective?, soap_assessment (wajib), soap_plan?, diagnosis?, recommendations?, follow_up_date?, prescription?: {notes?, items:[{medicine_id?, medicine_name, dosage?, frequency?, duration?, quantity?, instructions?}]}}` | detail + `medical_record_id` |
| POST | `/consultations/{id}/cancel` | sesi | `{reason}` | detail |
| GET/POST | `/consultations/{id}/messages` | sesi | sama dengan pasien | |
| GET | `/consultations/{id}/messages/{msgId}/attachment` | sesi | – | file |
| GET | `/consultations/{id}/video` | sesi | – | video |
| GET | `/settings` | admin | – | `{bank_name, account_number, account_name, payment_window_minutes, payment_instructions}` |
| PUT | `/settings` | admin | `{bank_name, account_number, account_name, payment_window_minutes (15–1440), payment_instructions?}` | settings |
| GET | `/doctors` | admin | – | `[{doctor_id, name, email, configured, is_active, fee, duration_minutes (10/15/20/30/45/60), department{id,name}|null, department_id, bio}]` |
| PUT | `/doctors/{doctorId}` | admin | `{is_active, fee, duration_minutes, department_id?, bio?}` | konfigurasi |

Slot telemedisin diambil dari **Jadwal Dokter** yang sudah ada (hari & jam praktik), dipotong per durasi sesi.
Konfirmasi pembayaran membuat invoice lunas (metode transfer) sehingga masuk laporan pendapatan.
Penyelesaian membuat rekam medis `visit_channel = "telemedicine"` tanpa antrean (tidak dikirim ke SATUSEHAT
sebagai kunjungan rawat jalan) dan resep opsional yang langsung masuk antrean farmasi.

Konfigurasi server video: `JITSI_BASE_URL` (default `https://meet.jit.si`; untuk produksi disarankan Jitsi sendiri).
Jadwal: `telemedicine:expire-unpaid` tiap 5 menit.
