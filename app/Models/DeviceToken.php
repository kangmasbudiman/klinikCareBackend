<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone that should receive push notifications for a user (FCM token).
 */
class DeviceToken extends Model
{
    protected $fillable = ["user_id", "token", "platform", "last_used_at"];

    protected $casts = [
        "last_used_at" => "datetime",
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
