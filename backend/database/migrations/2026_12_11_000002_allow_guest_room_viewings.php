<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_requests', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->change());
    }

    public function down(): void
    {
        if (DB::table('room_requests')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Guest viewing appointments must be preserved.');
        }

        Schema::table('room_requests', fn (Blueprint $table) => $table->foreignId('user_id')->nullable(false)->change());
    }
};
