<?php

namespace App\Services\Bpjs;

use App\Models\BpjsSetting;
use App\Models\MedicalRecord;
use App\Models\Queue;
use Illuminate\Support\Carbon;

/**
 * Operasi PCare tingkat tinggi: cek peserta, referensi, pendaftaran, kunjungan.
 */
class PcareService
{
    public function __construct(private readonly PcareClient $client)
    {
    }

    public static function forCurrentClinic(): self
    {
        return new self(new PcareClient(BpjsSetting::current()));
    }

    /** Uji koneksi dengan mengambil referensi kesadaran (ringan, tanpa data pasien). */
    public function testConnection(): int
    {
        return count($this->references("kesadaran"));
    }

    /**
     * Data kepesertaan berdasarkan nomor kartu (13 digit) atau NIK (16 digit).
     * @return array{no_kartu:?string,nama:?string,...}
     */
    public function peserta(string $number, ?\Illuminate\Database\Eloquent\Model $subject = null): array
    {
        $number = preg_replace('/\D/', "", $number);
        $path = strlen($number) === 16 ? "peserta/nik/{$number}" : "peserta/{$number}";
        $p = $this->client->get($path, "peserta", "lookup", $subject);
        if (!is_array($p) || empty($p["noKartu"])) {
            throw new BpjsException("Peserta BPJS tidak ditemukan.");
        }

        return [
            "no_kartu" => $p["noKartu"] ?? null,
            "nik" => $p["noKTP"] ?? null,
            "nama" => $p["nama"] ?? null,
            "jenis_kelamin" => $p["sex"] ?? null,
            "tanggal_lahir" => $p["tglLahir"] ?? null,
            "hubungan_keluarga" => $p["hubunganKeluarga"] ?? null,
            "aktif" => (bool) ($p["aktif"] ?? false),
            "keterangan_aktif" => $p["ketAktif"] ?? null,
            "kode_provider" => $p["kdProviderPst"]["kdProvider"] ?? null,
            "nama_provider" => $p["kdProviderPst"]["nmProvider"] ?? null,
            "kelas" => $p["jnsKelas"]["nama"] ?? null,
            "jenis_peserta" => $p["jnsPeserta"]["nama"] ?? null,
            "no_hp" => $p["noHP"] ?? null,
            "tunggakan" => $p["tunggakan"] ?? null,
        ];
    }

    /** Referensi PCare: poli, dokter, kesadaran, statuspulang. */
    public function references(string $type): array
    {
        [$path, $code, $name] = match ($type) {
            "poli" => ["poli/fktp/0/100", "kdPoli", "nmPoli"],
            "dokter" => ["dokter/0/100", "kdDokter", "nmDokter"],
            "kesadaran" => ["kesadaran", "kdSadar", "nmSadar"],
            "statuspulang" => ["statuspulang/rawatInap/false", "kdStatusPulang", "nmStatusPulang"],
            default => throw new BpjsException("Referensi tidak dikenal."),
        };
        $data = $this->client->get($path, "referensi_{$type}", "reference");
        $list = is_array($data) ? ($data["list"] ?? (array_is_list($data) ? $data : [])) : [];

        return collect($list)->map(fn ($r) => array_filter([
            "code" => (string) ($r[$code] ?? ""),
            "name" => (string) ($r[$name] ?? ""),
            "is_sick_visit" => array_key_exists("poliSakit", $r) ? (bool) $r["poliSakit"] : null,
        ], fn ($v) => $v !== null))->filter(fn ($r) => $r["code"] !== "")->values()->all();
    }

    /** Daftarkan pasien antrian ke PCare. Mengembalikan noUrut. */
    public function register(Queue $queue): array
    {
        $queue->loadMissing(["patient", "department"]);
        $card = $this->cardNumber($queue);
        $poli = $queue->department?->bpjs_poli_code;
        if (!$poli) {
            throw new BpjsException("Poli \"{$queue->department?->name}\" belum dipetakan ke kode poli PCare.");
        }

        $peserta = $this->peserta($card, $queue);
        if (!$peserta["aktif"]) {
            throw new BpjsException("Peserta BPJS tidak aktif" . ($peserta["keterangan_aktif"] ? ": {$peserta["keterangan_aktif"]}" : "."));
        }

        $body = [
            "kdProviderPeserta" => $peserta["kode_provider"],
            "tglDaftar" => Carbon::parse($queue->queue_date)->format("d-m-Y"),
            "noKartu" => $peserta["no_kartu"],
            "kdPoli" => $poli,
            "keluhan" => null,
            "kunjSakit" => true,
            "sistole" => 0,
            "diastole" => 0,
            "beratBadan" => 0,
            "tinggiBadan" => 0,
            "respRate" => 0,
            "lingkarPerut" => 0,
            "heartRate" => 0,
            "rujukBalik" => 0,
            "kdTkp" => config("bpjs.tkp_outpatient"),
        ];
        $result = $this->client->post("pendaftaran", $body, "pendaftaran", "create", $queue);

        return [
            "queue_no" => $this->field($result, "noUrut"),
            "card_no" => $peserta["no_kartu"],
            "poli_code" => $poli,
        ];
    }

    /** Hapus pendaftaran (antrian dibatalkan). */
    public function cancelRegistration(Queue $queue): void
    {
        $date = Carbon::parse($queue->queue_date)->format("d-m-Y");
        $this->client->delete(
            "pendaftaran/peserta/{$queue->bpjs_card_no}/tglDaftar/{$date}/noUrut/{$queue->bpjs_queue_no}/kdPoli/{$queue->bpjs_poli_code}",
            "pendaftaran", "delete", $queue,
        );
    }

    /** Kirim (atau perbarui) kunjungan pemeriksaan. Mengembalikan noKunjungan. */
    public function sendVisit(MedicalRecord $record): string
    {
        $record->loadMissing(["patient", "doctor", "queue.department", "diagnoses", "prescriptions.items"]);
        $queue = $record->queue;
        $card = $queue?->bpjs_card_no ?: preg_replace('/\D/', "", (string) $record->patient?->bpjs_number);
        if (!$card) {
            throw new BpjsException("Nomor kartu BPJS pasien belum diisi.");
        }
        $doctorCode = $record->doctor?->bpjs_doctor_code;
        if (!$doctorCode) {
            throw new BpjsException("Dokter \"{$record->doctor?->name}\" belum dipetakan ke kode dokter PCare.");
        }

        $diagnoses = $record->diagnoses
            ->sortBy(fn ($d) => $d->diagnosis_type === "primary" ? 0 : 1)
            ->pluck("icd_code")->filter()->unique()->values();
        if ($diagnoses->isEmpty()) {
            throw new BpjsException("Kunjungan BPJS wajib memiliki minimal satu diagnosis ICD-10.");
        }

        $visitDate = Carbon::parse($queue?->queue_date ?? $record->visit_date)->format("d-m-Y");
        $completed = $record->completed_at ? Carbon::parse($record->completed_at) : now();
        $drugs = $record->prescriptions
            ->where("status", "!=", "cancelled")
            ->flatMap(fn ($p) => $p->items)
            ->map(fn ($i) => trim("{$i->medicine_name} " . trim("{$i->dosage} {$i->frequency}") . ($i->quantity ? " ({$i->quantity})" : "")))
            ->implode("; ");

        $body = [
            "noKunjungan" => $record->bpjs_visit_no,
            "noKartu" => $card,
            "tglDaftar" => $visitDate,
            "kdPoli" => null,
            "keluhan" => $this->text($record->chief_complaint ?: $record->soap_subjective, 400) ?? "-",
            "kdSadar" => $record->bpjs_awareness_code ?: config("bpjs.default_awareness"),
            "sistole" => (int) $record->blood_pressure_systolic,
            "diastole" => (int) $record->blood_pressure_diastolic,
            "beratBadan" => (float) $record->weight,
            "tinggiBadan" => (float) $record->height,
            "respRate" => (int) $record->respiratory_rate,
            "heartRate" => (int) $record->heart_rate,
            "lingkarPerut" => 0,
            "kdStatusPulang" => $record->bpjs_discharge_code ?: config("bpjs.default_discharge"),
            "tglPulang" => $completed->format("d-m-Y"),
            "kdDokter" => $doctorCode,
            "kdDiag1" => $diagnoses[0],
            "kdDiag2" => $diagnoses[1] ?? null,
            "kdDiag3" => $diagnoses[2] ?? null,
            "kdPoliRujukInternal" => null,
            "rujukLanjut" => null,
            "kdTacc" => -1,
            "alasanTacc" => null,
            "anamnesa" => $this->text($record->present_illness ?: $record->soap_subjective ?: $record->chief_complaint, 1000) ?? "-",
            "alergiMakan" => "00",
            "alergiUdara" => "00",
            "alergiObat" => "00",
            "kdPrognosa" => "01",
            "terapiObat" => $this->text($drugs, 1000) ?? "-",
            "terapiNonObat" => $this->text($record->treatment ?: $record->recommendations, 1000) ?? "-",
            "bmhp" => "-",
            "suhu" => $record->temperature ? (string) $record->temperature : "0",
        ];

        if ($record->bpjs_visit_no) {
            $this->client->put("kunjungan", $body, "kunjungan", "update", $record);
            return $record->bpjs_visit_no;
        }

        $result = $this->client->post("kunjungan", $body, "kunjungan", "create", $record);
        $visitNo = $this->field($result, "noKunjungan");
        if (!$visitNo) {
            throw new BpjsException("BPJS tidak mengembalikan nomor kunjungan.");
        }
        return $visitNo;
    }

    private function cardNumber(Queue $queue): string
    {
        $card = preg_replace('/\D/', "", (string) $queue->patient?->bpjs_number);
        if (strlen($card) !== 13) {
            throw new BpjsException("Nomor kartu BPJS pasien belum diisi atau tidak 13 digit.");
        }
        return $card;
    }

    /** Ambil nilai dari respons {"field":..,"message":..} (tunggal atau daftar). */
    private function field(mixed $result, string $field): ?string
    {
        if (!is_array($result)) {
            return null;
        }
        foreach (array_is_list($result) ? $result : [$result] as $item) {
            if (is_array($item) && ($item["field"] ?? null) === $field) {
                return (string) $item["message"];
            }
        }
        return isset($result[$field]) ? (string) $result[$field] : null;
    }

    private function text(?string $value, int $max): ?string
    {
        $value = trim(preg_replace('/\s+/', " ", strip_tags((string) $value)));
        return $value === "" ? null : mb_substr($value, 0, $max);
    }
}
