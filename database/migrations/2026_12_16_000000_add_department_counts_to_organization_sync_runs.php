<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_sync_runs', function (Blueprint $table) {
            $table->unsignedInteger('departments_created')->nullable();
            $table->unsignedInteger('departments_updated')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_sync_runs', function (Blueprint $table) {
            $table->dropColumn(['departments_created', 'departments_updated']);
        });
    }
};
