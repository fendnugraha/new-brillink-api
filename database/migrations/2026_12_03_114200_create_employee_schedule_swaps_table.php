<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('employee_schedule_swaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('target_employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('requester_schedule_id')->nullable()->constrained('employee_schedules')->nullOnDelete();
            $table->foreignId('target_schedule_id')->nullable()->constrained('employee_schedules')->nullOnDelete();
            $table->date('requester_date');
            $table->date('target_date');
            $table->string('reason')->nullable();
            $table->enum('status', [
                'pending_peer',
                'waiting_admin',
                'approved',
                'rejected',
                'cancelled',
            ])->default('pending_peer');
            $table->timestamp('peer_responded_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('admin_responded_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_schedule_swaps');
    }
};
