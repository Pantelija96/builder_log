<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_advances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('worker_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('workers')->cascadeOnUpdate()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('date');
            $table->text('note')->nullable();
            $this->snapshots($table);
            $table->timestamps();
            $table->index(['company_id', 'date']);
            $table->index(['company_id', 'worker_id', 'date']);
        });

        Schema::table('worker_attendances', fn (Blueprint $table) => $this->snapshots($table, nullable: true));
    }

    public function down(): void
    {
        if (DB::table('worker_advances')->exists() || DB::table('worker_attendances')->whereNotNull('balance_before')->exists()
            || DB::table('audit_logs')->where('event', 'worker_advance.attendance_changed')->exists()) {
            throw new RuntimeException('Cannot remove worker advances or attendance snapshots with recorded financial history.');
        }

        Schema::table('worker_attendances', fn (Blueprint $table) => $table->dropColumn([
            'balance_before', 'balance_after', 'overpayment_amount',
        ]));
        Schema::dropIfExists('worker_advances');
    }

    private function snapshots(Blueprint $table, bool $nullable = false): void
    {
        foreach (['balance_before', 'balance_after', 'overpayment_amount'] as $column) {
            $table->decimal($column, 16, 2)->nullable($nullable);
        }
    }
};
