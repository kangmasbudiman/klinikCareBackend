<?php

namespace App\Services;

use App\Models\Teleconsultation;
use App\Models\TeleconsultationMessage;
use App\Models\User;
use App\Notifications\TeleconsultationNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chat konsultasi telemedisin, dipakai bersama oleh aplikasi pasien dan web
 * dokter. Tanpa websocket: klien mengambil pesan baru dengan ?after_id=.
 */
class TeleconsultationChat
{
    public const MAX_ATTACHMENT_KB = 5120;

    public function list(Request $request, Teleconsultation $c, string $viewerType): JsonResponse
    {
        $afterId = (int) $request->query("after_id", 0);

        $messages = $c->messages()
            ->with("sender:id,name,role")
            ->when($afterId > 0, fn ($q) => $q->where("id", ">", $afterId))
            ->orderBy("id")
            ->limit(200)
            ->get();

        // Pesan dari pihak lain yang ikut terambil dianggap sudah dibaca
        $c->messages()
            ->whereNull("read_at")
            ->where("sender_type", "!=", $viewerType)
            ->when($viewerType !== TeleconsultationMessage::FROM_PATIENT, fn ($q) => $q->where("sender_type", TeleconsultationMessage::FROM_PATIENT))
            ->update(["read_at" => now()]);

        return response()->json([
            "success" => true,
            "data" => $messages->map(fn ($m) => $this->present($m)),
            "meta" => [
                "status" => $c->fresh()->status,
                "can_chat" => $c->chatIsOpen(),
                "can_join_video" => $c->videoIsOpen(),
            ],
        ]);
    }

    public function send(Request $request, Teleconsultation $c, User $sender, string $senderType): JsonResponse
    {
        if (!$c->chatIsOpen()) {
            throw ValidationException::withMessages([
                "body" => ["Chat hanya bisa dipakai setelah pembayaran dikonfirmasi dan sebelum konsultasi selesai."],
            ]);
        }

        $validated = $request->validate([
            "body" => ["nullable", "string", "max:4000", "required_without:attachment"],
            "attachment" => ["nullable", "file", "mimes:jpg,jpeg,png,webp,pdf", "max:" . self::MAX_ATTACHMENT_KB],
        ]);

        $path = null;
        $mime = null;
        if ($request->hasFile("attachment")) {
            $file = $request->file("attachment");
            $path = $file->store("teleconsultations/{$c->clinic_id}/{$c->id}", "local");
            $mime = $file->getMimeType();
        }

        $message = $c->messages()->create([
            "sender_id" => $sender->id,
            "sender_type" => $senderType,
            "body" => isset($validated["body"]) ? trim($validated["body"]) : null,
            "attachment_path" => $path,
            "attachment_mime" => $mime,
        ]);

        if ($senderType !== TeleconsultationMessage::FROM_PATIENT) {
            $c->patient?->user?->notify(new TeleconsultationNotification(
                $c,
                TeleconsultationNotification::NEW_MESSAGE,
                $message->body ?: "Mengirim lampiran",
            ));
        }

        return response()->json(["success" => true, "data" => $this->present($message->load("sender:id,name,role"))], 201);
    }

    public function systemMessage(Teleconsultation $c, string $body): void
    {
        $c->messages()->create([
            "sender_type" => TeleconsultationMessage::FROM_SYSTEM,
            "body" => $body,
        ]);
    }

    public function attachment(Teleconsultation $c, TeleconsultationMessage $message): StreamedResponse|JsonResponse
    {
        if ($message->teleconsultation_id !== $c->id || !$message->attachment_path
            || !Storage::disk("local")->exists($message->attachment_path)) {
            return response()->json(["success" => false, "message" => "Lampiran tidak ditemukan"], 404);
        }

        return Storage::disk("local")->response($message->attachment_path);
    }

    public function present(TeleconsultationMessage $m): array
    {
        return [
            "id" => $m->id,
            "sender_type" => $m->sender_type,
            "sender_name" => $m->sender?->name,
            "body" => $m->body,
            "has_attachment" => $m->attachment_path !== null,
            "attachment_mime" => $m->attachment_mime,
            "is_read" => $m->read_at !== null,
            "created_at" => $m->created_at?->toISOString(),
        ];
    }
}
