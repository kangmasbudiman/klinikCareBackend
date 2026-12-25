<?php

namespace App\Services;

use App\Models\ClinicSetting;
use App\Models\MedicalResume;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/** PDF resume medis, dibuat dari salinan isi yang terkunci. */
class MedicalResumePdf
{
    public function render(MedicalResume $resume): string
    {
        $cache = storage_path("framework/cache/dompdf");
        if (!is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }

        $options = new Options();
        $options->setDefaultFont("DejaVu Sans");
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setFontCache($cache);
        $options->setTempDir($cache);

        $pdf = new Dompdf($options);
        $pdf->setPaper("A4");
        $pdf->loadHtml(view("pdf.medical-resume", [
            "resume" => $resume,
            "d" => $resume->data(),
            "logo" => $this->logo($resume->clinic_id),
            "qr" => $this->qr($resume->verifyUrl()),
        ])->render(), "UTF-8");
        $pdf->render();
        $pdf->addInfo("Title", "Resume Medis {$resume->resume_number}");

        return (string) $pdf->output();
    }

    public function response(MedicalResume $resume): Response
    {
        $name = "resume-medis-{$resume->resume_number}" . ($resume->version > 1 ? "-v{$resume->version}" : "") . ".pdf";

        return response($this->render($resume), 200, [
            "Content-Type" => "application/pdf",
            "Content-Disposition" => "inline; filename=\"{$name}\"",
            "Cache-Control" => "private, no-store",
            "X-Robots-Tag" => "noindex, nofollow",
        ]);
    }

    /** Logo klinik sebagai data URI; tanpa logo bila formatnya tidak bisa dibaca. */
    private function logo(int $clinicId): ?string
    {
        $path = ClinicSetting::withoutGlobalScopes()->where("clinic_id", $clinicId)->value("logo");
        if (!$path || !Storage::disk("public")->exists($path)) {
            return null;
        }
        $bytes = Storage::disk("public")->get($path);
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            "jpg", "jpeg" => "image/jpeg",
            "svg" => "image/svg+xml",
            // dompdf butuh GD untuk format selain JPEG/SVG
            "png" => extension_loaded("gd") ? "image/png" : null,
            "webp" => extension_loaded("gd") && function_exists("imagecreatefromwebp") ? "image/webp" : null,
            "gif" => extension_loaded("gd") ? "image/gif" : null,
            default => null,
        };

        return $mime ? "data:{$mime};base64," . base64_encode($bytes) : null;
    }

    /** QR sebagai SVG sederhana (tanpa ekstensi gambar PHP). */
    private function qr(string $text): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $n = $matrix->getWidth();
        $rects = "";
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($matrix->get($x, $y) !== 1) {
                    continue;
                }
                $start = $x;
                while ($x + 1 < $n && $matrix->get($x + 1, $y) === 1) {
                    $x++;
                }
                $rects .= sprintf('<rect x="%d" y="%d" width="%d" height="1.02" fill="#000"/>', $start, $y, $x - $start + 1);
            }
        }
        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$n}\" height=\"{$n}\" viewBox=\"0 0 {$n} {$n}\">{$rects}</svg>";

        return "data:image/svg+xml;base64," . base64_encode($svg);
    }
}
