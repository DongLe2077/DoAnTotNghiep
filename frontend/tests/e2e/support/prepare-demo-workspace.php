<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function nameLegacyDemoIndexes(): void
{
    $catalog = ['rooms' => 'room_number', 'services' => 'service_code',
        'rental_groups' => 'group_code', 'tenants' => 'identity_number'];
    $inline = array_filter($catalog, fn ($column, $table) => collect(Schema::getIndexes($table))
        ->contains(fn ($index) => str_starts_with($index['name'], 'sqlite_autoindex_') && $index['columns'] === [$column]), ARRAY_FILTER_USE_BOTH);
    if ($inline === []) {
        return;
    }

    Schema::disableForeignKeyConstraints();
    try {
        DB::transaction(function () use ($inline): void {
            $views = DB::table('sqlite_schema')->where('type', 'view')->get(['name', 'sql']);
            foreach ($views as $view) {
                DB::statement('DROP VIEW "'.str_replace('"', '""', $view->name).'"');
            }
            foreach ($inline as $table => $column) {
                $definition = DB::table('sqlite_schema')->where('type', 'table')->where('name', $table)->value('sql');
                $definition = preg_replace('/(\b'.$column.'\s+[^,]*?)\s+UNIQUE\b/i', '$1', $definition, 1, $removed);
                $definition = preg_replace('/^CREATE TABLE\s+"?'.$table.'"?\s*\(/i', 'CREATE TABLE demo_catalog_rebuild (', $definition, 1, $renamed);
                if ($removed !== 1 || $renamed !== 1) {
                    throw new RuntimeException('Unrecognized demo catalog table: '.$table);
                }
                $objects = DB::table('sqlite_schema')->where('tbl_name', $table)
                    ->whereIn('type', ['index', 'trigger'])->whereNotNull('sql')->pluck('sql');
                $sequence = DB::table('sqlite_sequence')->where('name', $table)->value('seq');
                DB::statement($definition);
                DB::statement("INSERT INTO demo_catalog_rebuild SELECT * FROM \"$table\"");
                DB::statement("DROP TABLE \"$table\"");
                DB::statement("ALTER TABLE demo_catalog_rebuild RENAME TO \"$table\"");
                if ($sequence !== null) {
                    DB::table('sqlite_sequence')->updateOrInsert(['name' => $table], ['seq' => $sequence]);
                }
                foreach ($objects as $sql) {
                    DB::statement($sql);
                }
                DB::statement("CREATE UNIQUE INDEX \"demo_legacy_{$table}_{$column}\" ON \"$table\" (\"$column\")");
            }
            foreach ($views as $view) {
                DB::statement($view->sql);
            }
            if (DB::select('PRAGMA foreign_key_check') !== []) {
                throw new RuntimeException('Demo catalog rebuild did not preserve foreign keys.');
            }
        });
    } finally {
        Schema::enableForeignKeyConstraints();
    }
}

// Invoked after the manual demo's SQLite/storage guards, snapshot and account setup.
return static function (string $backend, string $backup): void {
    $migrations = $backend.'/database/migrations/';
    $apply = static fn (string $name) => (require $migrations.$name.'.php')->up();

    if (! Schema::hasTable('property_memberships')) {
        nameLegacyDemoIndexes();
        $apply('2026_11_15_000001_add_property_ownership_foundation');
    }
    if (! DB::table('property_migration_runs')->where('migration_key', 'legacy-property-1')->exists()) {
        $admin = DB::table('users')->where('username', 'admin')->where('role', 'owner')->where('is_active', true)->value('id');
        if (! $admin) {
            throw new RuntimeException('Demo workspace requires the active admin account.');
        }
        if (! DB::table('rental_properties')->exists()) {
            DB::table('rental_properties')->insert([
                'id' => 1, 'name' => 'Nhà trọ demo RentBase', 'address' => 'Khu trọ dùng thử',
                'updated_by' => $admin, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Artisan::call('down');
        try {
            if (Artisan::call('rental:prepare-property-ownership', [
                '--owner' => $admin, '--apply' => true, '--backup-reference' => $backup,
            ]) !== 0) {
                throw new RuntimeException(Artisan::output());
            }
        } finally {
            Artisan::call('up');
        }
    }
    if (! Schema::hasIndex('rooms', 'rooms_property_code_unique')) {
        $apply('2026_11_15_000003_scope_catalog_unique_keys');
    }

    foreach ([
        'cash_creation_requests' => '2026_10_20_000004_create_cash_creation_requests',
        'invoice_payos_checkouts' => '2026_11_09_000001_create_payos_checkout_tables',
        'property_payment_settings' => '2026_11_15_000002_create_property_payment_settings',
        'property_invitations' => '2026_11_16_000001_create_property_onboarding',
        'room_listings' => '2026_11_16_000002_create_room_marketplace',
        'live_revisions' => '2026_11_18_000001_add_reporting_and_live_revisions',
        'scheduled_deletion_receipts' => '2026_11_23_000002_create_scheduled_deletion_receipts',
        'checkout_requests' => '2026_11_23_000003_create_checkout_requests',
    ] as $table => $migration) {
        if (! Schema::hasTable($table)) {
            $apply($migration);
        }
    }
    foreach ([
        ['invoices', 'invoice_kind', '2026_11_23_000001_add_one_time_and_rounded_invoices'],
        ['tenants', 'hometown', '2026_11_27_000001_add_hometown_to_tenants'],
        ['rooms', 'area_label', '2026_12_11_000001_add_room_catalog_details'],
        ['room_listings', 'latitude', '2026_12_12_000001_add_map_coordinates_to_room_listings'],
    ] as [$table, $column, $migration]) {
        if (! Schema::hasColumn($table, $column)) {
            $apply($migration);
        }
    }
    $requestOwner = collect(Schema::getColumns('room_requests'))->firstWhere('name', 'user_id');
    if (! $requestOwner['nullable']) {
        $apply('2026_12_11_000002_allow_guest_room_viewings');
    }
    if (Artisan::call('rental:audit-property-ownership') !== 0) {
        throw new RuntimeException(Artisan::output());
    }
};
