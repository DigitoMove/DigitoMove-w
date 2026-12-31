<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('deployment_projects', function (Blueprint $table) {
            $table->text('application_roots')->nullable();
            $table->string('detected_repository',160)->nullable();
            $table->string('detected_branch',120)->nullable();
            $table->string('application_path', 240)->nullable();
            $table->string('configuration_source', 24)->nullable();
            $table->string('config_revision', 64)->nullable();
            $table->boolean('self_locked')->default(false);
        });
        Schema::table('deployment_jobs', function (Blueprint $table) {
            $table->string('config_revision', 64)->nullable();
            $table->string('application_path',240)->nullable();
        });
        Schema::table('deployment_scan_state', function (Blueprint $table) {
            $table->text('runtime_profiles')->nullable();
            $table->unsignedInteger('interval_minutes')->nullable();
        });
        Schema::create('deployment_registrations', function (Blueprint $table) {
            $table->string('project_id', 64)->primary();
            $table->string('relative_path', 240);
            $table->string('repository', 160);
            $table->string('branch', 120);
            $table->string('application_path', 240);
            $table->string('runtime_profile', 40);
            $table->text('actions');
            $table->unsignedBigInteger('actor_id');
            $table->boolean('enabled')->default(true);
            $table->string('signature', 64);
            $table->timestamps();
        });
        Schema::create('deployment_settings_audit', function (Blueprint $table) {
            $table->id();
            $table->string('project_id', 64)->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 40);
            $table->text('details');
            $table->timestamp('created_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('deployment_settings_audit');
        Schema::dropIfExists('deployment_registrations');
        Schema::table('deployment_scan_state', fn (Blueprint $table) => $table->dropColumn(['runtime_profiles','interval_minutes']));
        Schema::table('deployment_jobs', fn (Blueprint $table) => $table->dropColumn(['config_revision','application_path']));
        Schema::table('deployment_projects', fn (Blueprint $table) => $table->dropColumn(['application_roots','detected_repository','detected_branch','application_path','configuration_source','config_revision','self_locked']));
    }
};
