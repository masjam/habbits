<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name');
            $table->string('source', 20)->default('manual'); // manual | online
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('special_schedules', function (Blueprint $table) {
            $table->string('target_type', 20)->default('all')->after('is_active');
        });

        Schema::create('special_schedule_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('special_schedule_id')->constrained('special_schedules')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unique(['special_schedule_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_schedule_user');

        Schema::table('special_schedules', function (Blueprint $table) {
            $table->dropColumn('target_type');
        });

        Schema::dropIfExists('holidays');
    }
};
