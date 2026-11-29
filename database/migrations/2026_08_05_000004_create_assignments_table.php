<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        // A table-wide UNIQUE(user_id) would block re-assigning a driver whose old assignment was
        // soft-deleted or deactivated; the real rule is one live, active assignment per driver.
        DB::statement('CREATE UNIQUE INDEX assignments_active_user_unique ON assignments (user_id) WHERE deleted_at IS NULL AND is_active');
    }

    public function down(): void
    {
        Schema::dropIfExists('assignments');
    }
};
