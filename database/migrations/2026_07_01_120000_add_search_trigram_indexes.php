<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        DB::statement('CREATE INDEX IF NOT EXISTS salons_name_trgm_idx ON salons USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS salons_description_trgm_idx ON salons USING gin (description gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS salons_city_trgm_idx ON salons USING gin (city gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS services_name_trgm_idx ON services USING gin (name gin_trgm_ops)');
        DB::statement('CREATE INDEX IF NOT EXISTS services_category_trgm_idx ON services USING gin (category gin_trgm_ops)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS salons_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS salons_description_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS salons_city_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS services_name_trgm_idx');
        DB::statement('DROP INDEX IF EXISTS services_category_trgm_idx');
    }
};
