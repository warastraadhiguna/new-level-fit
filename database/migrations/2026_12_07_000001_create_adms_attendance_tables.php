<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection('face_enrollment');
        if (!$schema->hasTable('adms_devices')) {
            $schema->create('adms_devices', function (Blueprint $table) {
                $table->id();
                $table->string('serial', 64)->unique();
                $table->unsignedInteger('branch_store_id');
                $table->string('source_ip', 45);
                $table->dateTime('accept_from');
                $table->dateTime('last_seen_at')->nullable();
                $table->string('attlog_stamp', 32)->default('0');
                $table->timestamps();
            });
        }
        if (!$schema->hasTable('adms_employee_links')) {
            $schema->create('adms_employee_links', function (Blueprint $table) {
                $table->unsignedBigInteger('device_id');
                $table->string('pin', 32);
                $table->unsignedBigInteger('employee_id');
                $table->primary(['device_id', 'pin']);
                $table->unique(['device_id', 'employee_id']);
            });
        }
        if (!$schema->hasTable('adms_punches')) {
            $schema->create('adms_punches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('device_id');
                $table->string('pin', 32);
                $table->dateTime('punched_at');
                $table->unsignedTinyInteger('punch_state');
                $table->string('result', 32)->default('pending');
                $table->unsignedBigInteger('attendance_id')->nullable();
                $table->unique(['device_id', 'pin', 'punched_at', 'punch_state'], 'adms_punch_event_unique');
                $table->index(['result', 'punched_at']);
            });
        }
    }

    public function down(): void
    {
        // Keep device mappings and received events for audit and retry.
    }
};
