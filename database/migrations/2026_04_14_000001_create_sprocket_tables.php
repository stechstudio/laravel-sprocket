<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('workflows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('event')->nullable()->index();
            $table->json('event_conditions')->nullable();
            $table->string('poll_handler')->nullable();
            $table->unsignedInteger('poll_interval')->nullable();
            $table->timestamp('next_poll_at')->nullable();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('workflow_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->constrained('workflows')->cascadeOnDelete();
            $table->string('name');
            $table->string('handler')->nullable();
            $table->unsignedSmallInteger('order')->default(0);
            $table->json('run_if')->nullable();
            $table->string('wait_event')->nullable();
            $table->json('wait_conditions')->nullable();
            $table->string('poll_handler')->nullable();
            $table->unsignedInteger('poll_interval')->nullable();
            $table->unsignedInteger('timeout')->nullable();
            $table->string('timeout_handler')->nullable();
            $table->json('config')->nullable();
            $table->timestamps();

            $table->unique(['workflow_id', 'name']);
        });

        Schema::create('workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->foreignId('workflow_id')->constrained('workflows')->cascadeOnDelete();
            $table->string('status')->default('pending')->index();
            $table->json('payload')->nullable();
            $table->json('output')->nullable();
            $table->nullableMorphs('initiator');
            $table->nullableMorphs('subject');
            $table->foreignId('current_step_id')->nullable()->constrained('workflow_steps')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('workflow_step_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->foreignId('workflow_step_id')->constrained('workflow_steps')->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->text('error')->nullable();
            $table->string('wait_event')->nullable();
            $table->json('wait_conditions')->nullable();
            $table->string('poll_handler')->nullable();
            $table->unsignedInteger('poll_interval')->nullable();
            $table->timestamp('next_poll_at')->nullable();
            $table->timestamp('timeout_at')->nullable();
            $table->string('timeout_handler')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['workflow_run_id', 'status']);
            $table->index(['status', 'wait_event']);
            $table->index(['status', 'next_poll_at']);
            $table->index(['status', 'timeout_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_step_runs');
        Schema::dropIfExists('workflow_runs');
        Schema::dropIfExists('workflow_steps');
        Schema::dropIfExists('workflows');
    }
};
