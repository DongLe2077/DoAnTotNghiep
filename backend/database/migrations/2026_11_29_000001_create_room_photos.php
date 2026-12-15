<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The older hosting release already created this table. Never replace an
        // existing album or reset its publication order when upgrading that DB.
        if (Schema::hasTable('room_photos')) return;
        Schema::create('room_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
            $table->string('mime', 32);
            $table->mediumText('content');
            $table->boolean('illustration')->default(false);
            $table->unsignedTinyInteger('public_order')->nullable();
            $table->index(['room_id', 'public_order']);
        });
    }

    public function down(): void
    {
        // Intentionally retain user images even when rolling back code.
        // This table may predate this release and does not block the old application.
    }
};
