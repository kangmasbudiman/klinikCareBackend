<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\MedicalRecord;
use App\Models\Patient;
use App\Models\Queue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Self-service endpoints for a logged-in patient (mobile app).
 * Every query is scoped to the patient linked to the current account,
 * so the client never sends a patient id.
 */
class MeController extends Controller
{
    public function patient(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        return response()->json([
            "success" => true,
            "data" => $patient,
        ]);
    }

    public function medicalHistory(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        $records = MedicalRecord::with([
            "department",
            "doctor:id,name,email,role",
            "diagnoses",
            "prescriptions.items",
            "services",
            "resume",
        ])
            ->where("patient_id", $patient->id)
            ->where("status", "completed")
            ->orderBy("visit_date", "desc")
            ->paginate($this->perPage($request, 10));

        return $this->paginated($records);
    }

    public function queues(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        $query = Queue::with(["department", "doctor:id,name,email,role", "service"])
            ->where("patient_id", $patient->id);

        if ($request->filled("date")) {
            $query->where("queue_date", $request->date);
        }
        if ($request->filled("status")) {
            $query->where("status", $request->status);
        }

        $queues = $query
            ->orderBy("queue_date", "desc")
            ->orderBy("queue_number", "desc")
            ->paginate($this->perPage($request, 10));

        return $this->paginated($queues);
    }

    public function queue(Request $request, Queue $queue): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        // Same response as a missing queue, so ids of others can't be probed
        if ($queue->patient_id !== $patient->id) {
            return response()->json(
                ["success" => false, "message" => "Antrian tidak ditemukan"],
                404,
            );
        }

        $queue->load(["department", "doctor:id,name,email,role", "service"]);

        // Position in line, only meaningful while still waiting
        $peopleAhead = null;
        if ($queue->status === "waiting") {
            $peopleAhead = Queue::waiting()
                ->where("department_id", $queue->department_id)
                ->whereDate("queue_date", $queue->queue_date)
                ->where("queue_number", "<", $queue->queue_number)
                ->count();
        }

        return response()->json([
            "success" => true,
            "data" => [
                ...$queue->toArray(),
                "people_ahead" => $peopleAhead,
                "position" => $peopleAhead === null ? null : $peopleAhead + 1,
            ],
        ]);
    }

    public function takeQueue(Request $request): JsonResponse
    {
        $patient = $this->currentPatient($request);
        if ($patient instanceof JsonResponse) {
            return $patient;
        }

        $validated = $request->validate([
            "department_id" => ["required", "exists:departments,id"],
            "doctor_id" => ["nullable", "exists:users,id"],
            "service_id" => ["nullable", "exists:services,id"],
        ]);

        $alreadyQueued = Queue::active()
            ->where("patient_id", $patient->id)
            ->where("department_id", $validated["department_id"])
            ->whereDate("queue_date", now()->toDateString())
            ->exists();

        if ($alreadyQueued) {
            return response()->json(
                [
                    "success" => false,
                    "message" =>
                        "Anda sudah memiliki antrian aktif di poli ini hari ini",
                ],
                422,
            );
        }

        // Reuse the normal queue flow, with the patient forced to self
        $request->replace([...$validated, "patient_id" => $patient->id]);

        return app(QueueController::class)->take($request);
    }

    /**
     * In-app notification list (newest first) with the unread count.
     */
    public function notifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->paginate($this->perPage($request, 20));

        return response()->json([
            "success" => true,
            "data" => collect($page->items())->map(fn ($n) => [
                "id" => $n->id,
                "type" => $n->data["type"] ?? "general",
                "title" => $n->data["title"] ?? "",
                "message" => $n->data["message"] ?? "",
                "data" => collect($n->data)->except(["type", "title", "message"]),
                "is_read" => $n->read_at !== null,
                "created_at" => $n->created_at?->toISOString(),
            ]),
            "meta" => [
                "current_page" => $page->currentPage(),
                "last_page" => $page->lastPage(),
                "per_page" => $page->perPage(),
                "total" => $page->total(),
                "unread_count" => $user->unreadNotifications()->count(),
            ],
        ]);
    }

    /**
     * Mark the given notifications (or all, when no ids) as read.
     */
    public function markNotificationsRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "ids" => ["nullable", "array"],
            "ids.*" => ["string"],
        ]);

        $query = $request->user()->unreadNotifications();
        if (!empty($validated["ids"])) {
            $query->whereIn("id", $validated["ids"]);
        }
        $query->update(["read_at" => now()]);

        return response()->json([
            "success" => true,
            "unread_count" => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * Register this phone for push notifications. A token already used by
     * another account moves to the current one (shared/handed-down phone).
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "token" => ["required", "string", "max:512"],
            "platform" => ["nullable", "in:android,ios"],
        ]);

        DeviceToken::updateOrCreate(
            ["token" => $validated["token"]],
            [
                "user_id" => $request->user()->id,
                "platform" => $validated["platform"] ?? null,
                "last_used_at" => now(),
            ],
        );

        return response()->json(["success" => true]);
    }

    /**
     * Stop push to this phone (called on logout).
     */
    public function unregisterDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            "token" => ["required", "string", "max:512"],
        ]);

        $request->user()->deviceTokens()->where("token", $validated["token"])->delete();

        return response()->json(["success" => true]);
    }

    /**
     * Patient linked to the current account, or an error response.
     */
    private function currentPatient(Request $request): Patient|JsonResponse
    {
        $patient = $request->user()->patient;

        if (!$patient) {
            return response()->json(
                [
                    "success" => false,
                    "message" =>
                        "Akun ini belum terhubung dengan data pasien. Silakan aktivasi akun atau hubungi klinik.",
                ],
                409,
            );
        }

        return $patient;
    }

    private function perPage(Request $request, int $default): int
    {
        return min(max((int) $request->get("per_page", $default), 1), 50);
    }

    private function paginated($paginator): JsonResponse
    {
        return response()->json([
            "success" => true,
            "data" => $paginator->items(),
            "meta" => [
                "current_page" => $paginator->currentPage(),
                "last_page" => $paginator->lastPage(),
                "per_page" => $paginator->perPage(),
                "total" => $paginator->total(),
            ],
        ]);
    }
}
