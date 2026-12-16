<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create("device_tokens", function (Blueprint $table) {
            $table->id();
            $table->foreignId("user_id")->constrained()->cascadeOnDelete();
            // FCM registration tokens are long; keep them unique so one phone
            // only ever belongs to the account that registered it last.
            $table->string("token", 512)->unique();
            $table->string("platform", 20)->nullable();
            $table->timestamp("last_used_at")->nullable();
            $table->timestamps();
        });

        Schema::table("queues", function (Blueprint $table) {
            $table->timestamp("near_turn_notified_at")->nullable()->after("called_at");
        });
    }

    public function down(): void
    {
        Schema::table("queues", function (Blueprint $table) {
            $table->dropColumn("near_turn_notified_at");
        });
        Schema::dropIfExists("device_tokens");
    }
};
