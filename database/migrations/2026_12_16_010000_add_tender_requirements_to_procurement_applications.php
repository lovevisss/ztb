<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procurement_applications', function (Blueprint $table) {
            $table->json('tender_requirements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('procurement_applications', function (Blueprint $table) {
            $table->dropColumn('tender_requirements');
        });
    }
};
