<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['excavator_logs', 'worker_attendances'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                // NULL identifies attendance rows from before completion provenance was recorded.
                $table->boolean('manager_finish_confirmed')->nullable($name === 'worker_attendances')
                    ->default($name === 'worker_attendances' ? null : false);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('manager_finish_confirmed');
            });
        }
    }
};
