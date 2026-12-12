<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->foreignId('site_manager_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('delivery_notes')->whereNull('site_manager_id')->exists()) {
            throw new RuntimeException('Cannot make delivery_notes.site_manager_id required while unattributed delivery notes exist.');
        }

        Schema::table('delivery_notes', function (Blueprint $table) {
            $table->foreignId('site_manager_id')->nullable(false)->change();
        });
    }
};
