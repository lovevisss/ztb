<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('department_head_assignments', function (Blueprint $table) {
            $table->foreignId('updated_by')->nullable()->change();
        });
        Schema::table('department_head_assignment_events', function (Blueprint $table) {
            $table->foreignId('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('department_head_assignments', function (Blueprint $table) {
            $table->foreignId('updated_by')->nullable(false)->change();
        });
        Schema::table('department_head_assignment_events', function (Blueprint $table) {
            $table->foreignId('actor_id')->nullable(false)->change();
        });
    }
};
