<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {

    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            // Restrict instead of cascade: deleting a driver or a state must never wipe trip history.
            $table->foreignId('driver_id')->nullable()->constrained('users')->restrictOnDelete();
            // Kept on the trip because the driver's assignment can change vehicles later.
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->foreignId('state_id')->constrained('states')->restrictOnDelete();
            $table->decimal('origin_lat', 10, 8);
            $table->decimal('origin_lng', 11, 8);
            $table->string('origin_address')->nullable();
            $table->decimal('destination_lat', 10, 8);
            $table->decimal('destination_lng', 11, 8);
            $table->string('destination_address')->nullable();
            $table->decimal('distance', 10, 2);
            $table->unsignedInteger('passengers_count')->default(1);
            $table->integer('request_attempt')->default(0);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();
            
            $table->index('state_id');
            $table->index('driver_id');
            $table->index('vehicle_id');
            $table->index(['driver_id', 'state_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trips');
    }
};
