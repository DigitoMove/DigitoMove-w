<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('deployment_projects', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('relative_path', 240);
            $table->string('repository', 160)->nullable();
            $table->string('branch', 120)->nullable();
            $table->string('local_sha', 64)->nullable();
            $table->string('remote_sha', 64)->nullable();
            $table->string('status', 40);
            $table->boolean('approved')->default(false);
            $table->text('actions')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('deployment_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('project_id', 64);
            $table->string('project_path', 240);
            $table->string('repository', 160);
            $table->string('branch', 120);
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 30);
            $table->string('local_sha', 64);
            $table->string('remote_sha', 64)->nullable();
            $table->boolean('backup_confirmed')->default(false);
            $table->string('status', 24)->default('queued');
            $table->text('steps')->nullable();
            $table->string('result', 240)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::create('deployment_scan_state', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_completed_at')->nullable();
            $table->string('status', 30)->nullable();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('deployment_scan_state');
        Schema::dropIfExists('deployment_jobs');
        Schema::dropIfExists('deployment_projects');
    }
};
