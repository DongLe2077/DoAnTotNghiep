<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $indexes = collect(Schema::getIndexes('tenant_stays'));
        if (! $indexes->contains('name', 'uq_tenant_stays_active_occupancy')) {
            if ($this->usesPartialIndex()) {
                DB::statement('CREATE UNIQUE INDEX uq_tenant_stays_active_occupancy ON tenant_stays (tenant_id, occupancy_id) WHERE moved_out_at IS NULL');
            } else {
                Schema::table('tenant_stays', fn (Blueprint $table) => $table
                    ->unique(['active_tenant_id', 'occupancy_id'], 'uq_tenant_stays_active_occupancy'));
            }
        }

        $old = $indexes->first(fn (array $index) => $index['unique']
            && ($index['columns'] === ['active_tenant_id'] || $index['name'] === 'uq_tenant_stays_active'));
        if ($old !== null) {
            Schema::table('tenant_stays', fn (Blueprint $table) => $table->dropUnique($old['name']));
        }
    }

    public function down(): void
    {
        if (DB::table('tenant_stays')->whereNull('moved_out_at')->groupBy('tenant_id')
            ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot restore the single-room index while a tenant has multiple active stays.');
        }

        if ($this->usesPartialIndex()) {
            DB::statement('CREATE UNIQUE INDEX uq_tenant_stays_active ON tenant_stays (tenant_id) WHERE moved_out_at IS NULL');
        } else {
            Schema::table('tenant_stays', fn (Blueprint $table) => $table->unique('active_tenant_id', 'uq_tenant_stays_active'));
        }
        Schema::table('tenant_stays', fn (Blueprint $table) => $table->dropUnique('uq_tenant_stays_active_occupancy'));
    }

    private function usesPartialIndex(): bool
    {
        return DB::getDriverName() === 'sqlite' && ! Schema::hasColumn('tenant_stays', 'active_tenant_id');
    }
};
