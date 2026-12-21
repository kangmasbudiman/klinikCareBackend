<?php

namespace App\Services;

use App\Models\DoctorSchedule;
use App\Models\Teleconsultation;
use App\Models\TelemedicineDoctor;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Slot telemedisin diturunkan dari jadwal praktik dokter (DoctorSchedule):
 * tiap jendela jadwal di hari itu dipotong per durasi sesi, dikurangi slot
 * yang sudah lewat / terlalu dekat dan slot yang sudah dipesan.
 */
class TelemedicineSlots
{
    /** Pasien bisa memesan paling cepat N menit dari sekarang. */
    public const MIN_LEAD_MINUTES = 30;
    /** ...dan paling jauh N hari ke depan. */
    public const MAX_DAYS_AHEAD = 14;

    /**
     * @return array<int, array{start: string, end: string, time: string, available: bool}>
     */
    public function forDate(TelemedicineDoctor $td, string $date): array
    {
        $day = Carbon::parse($date)->startOfDay();
        if (!$this->dateInRange($day)) {
            return [];
        }

        $duration = max(5, $td->duration_minutes);
        $earliest = now()->addMinutes(self::MIN_LEAD_MINUTES);

        $schedules = DoctorSchedule::active()
            ->where("doctor_id", $td->doctor_id)
            ->where("day_of_week", $day->dayOfWeek)
            ->orderBy("start_time")
            ->get();

        $booked = Teleconsultation::holdingSlot()
            ->where("doctor_id", $td->doctor_id)
            ->whereDate("scheduled_at", $day->toDateString())
            ->get(["scheduled_at", "duration_minutes", "status", "payment_due_at"])
            ->reject(fn ($c) => $c->isOverdue())
            ->map(fn ($c) => [$c->scheduled_at, $c->scheduled_at->copy()->addMinutes($c->duration_minutes)]);

        $slots = [];
        foreach ($schedules as $schedule) {
            $cursor = $day->copy()->setTimeFromTimeString(self::hm($schedule->start_time));
            $end = $day->copy()->setTimeFromTimeString(self::hm($schedule->end_time));

            while ($cursor->copy()->addMinutes($duration)->lte($end)) {
                $slotEnd = $cursor->copy()->addMinutes($duration);
                $taken = $booked->contains(fn ($b) => $cursor->lt($b[1]) && $slotEnd->gt($b[0]));
                $key = $cursor->format("H:i");

                if ($cursor->gte($earliest) && !isset($slots[$key])) {
                    $slots[$key] = [
                        "start" => $cursor->format("Y-m-d H:i:s"),
                        "end" => $slotEnd->format("Y-m-d H:i:s"),
                        "time" => $key,
                        "available" => !$taken,
                    ];
                }
                $cursor = $slotEnd;
            }
        }

        ksort($slots);

        return array_values($slots);
    }

    /** Slot tersebut ada di jadwal dokter dan masih kosong. */
    public function isBookable(TelemedicineDoctor $td, CarbonInterface $start): bool
    {
        foreach ($this->forDate($td, $start->toDateString()) as $slot) {
            if ($slot["start"] === $start->format("Y-m-d H:i:s")) {
                return $slot["available"];
            }
        }

        return false;
    }

    /** Jam "H:i" dari kolom waktu jadwal (di-cast Carbon atau string). */
    public static function hm(mixed $time): string
    {
        return $time instanceof CarbonInterface ? $time->format("H:i") : substr((string) $time, 0, 5);
    }

    public function dateInRange(CarbonInterface $day): bool
    {
        $today = now()->startOfDay();

        return $day->gte($today) && $day->lte($today->copy()->addDays(self::MAX_DAYS_AHEAD));
    }
}
