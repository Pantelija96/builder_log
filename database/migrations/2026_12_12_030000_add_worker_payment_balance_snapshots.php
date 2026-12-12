<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['balance_before', 'balance_after', 'overpayment_amount'];

    public function up(): void
    {
        Schema::table('worker_payments', function (Blueprint $table) {
            foreach (self::COLUMNS as $field) {
                $table->decimal($field, 16, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (DB::table('worker_payments')->where(function ($query) {
            foreach (self::COLUMNS as $field) {
                $query->orWhereNotNull($field);
            }
        })->exists()) {
            throw new RuntimeException('Cannot remove recorded worker payment balance snapshots.');
        }

        Schema::table('worker_payments', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
