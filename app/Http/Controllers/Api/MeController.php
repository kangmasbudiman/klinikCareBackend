<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
