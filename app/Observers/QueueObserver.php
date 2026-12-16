<?php

namespace App\Observers;

use App\Models\Queue;
use App\Notifications\QueueStatusNotification;

/**
 * Sends patient notifications when staff move the queue along.
 */
class QueueObserver
{
    /** Patients this many places from the front get a "get ready" notice. */
    private const NEAR_TURN_WINDOW = 3;

    public function updated(Queue $queue): void
    {
        if (!$queue->wasChanged("status")) {
            return;
        }

        match ($queue->status) {
            "called" => $this->notifyOwner($queue, QueueStatusNotification::CALLED),
            "skipped" => $this->notifyOwner($queue, QueueStatusNotification::SKIPPED),
            default => null,
        };

        // Someone left the waiting line, so everyone behind moved up.
        if ($queue->getOriginal("status") === "waiting") {
            $this->notifyNearTurn($queue);
        }
    }

    private function notifyNearTurn(Queue $changed): void
    {
        $front = Queue::with(["patient.user", "department"])
            ->where("department_id", $changed->department_id)
            ->whereDate("queue_date", $changed->queue_date)
            ->where("status", "waiting")
            ->orderBy("queue_number")
            ->limit(self::NEAR_TURN_WINDOW)
            ->get();

        foreach ($front as $ahead => $queue) {
            if ($queue->near_turn_notified_at) {
                continue;
            }
            if ($this->notifyOwner($queue, QueueStatusNotification::NEAR, $ahead)) {
                $queue->near_turn_notified_at = now();
                $queue->saveQuietly();
            }
        }
    }

    /** @return bool whether a patient account was notified */
    private function notifyOwner(Queue $queue, string $type, int $ahead = 0): bool
    {
        $user = $queue->patient?->user;
        if (!$user || !$user->is_active) {
            return false;
        }

        $queue->loadMissing("department");
        $user->notify(new QueueStatusNotification($queue, $type, $ahead));

        return true;
    }
}
