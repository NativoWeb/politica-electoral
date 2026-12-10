<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Alcance político (docs/alcance-politico.md): lider_municipios_influencia already says in which other municipios a
// ficha has influence. The new boolean marks the ones a person chose by hand as «this ficha also shows up here»
// (read-only lists and filters). The rows the Electo import created (origen = 'electo') stay informative (false); the
// ones made by hand before this migration (origen IS NULL) become alcance, as Marly decided on 2026-12-09.
// The column is a metadata-only change on PostgreSQL 11+ (constant default). The index is built CONCURRENTLY, so this
// runs outside a transaction. When the app user does not own the table (production schema differs from the
// migrations) nothing is changed and the SQL to run as postgres is printed: the feature stays off until the column
// exists (App\Support\AlcancePolitico::disponible).
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'lider_muni_alcance_geo_lider_idx';

    private const TABLE = 'lider_municipios_influencia';

    public function up(): void
    {
        $pg = DB::connection()->getDriverName() === 'pgsql';
        if ($pg && ! $this->ownsTable()) {
            fwrite(STDERR, 'AVISO: '.self::TABLE." no es del usuario de la app; correr como postgres:\n"
                .'ALTER TABLE '.self::TABLE." ADD COLUMN IF NOT EXISTS alcance_politico boolean NOT NULL DEFAULT false, ADD COLUMN IF NOT EXISTS created_by uuid;\n"
                .'UPDATE '.self::TABLE." SET alcance_politico = true WHERE origen IS NULL AND alcance_politico = false;  -- solo la primera vez\n"
                .'CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON '.self::TABLE." (geographic_unit_id, lider_id) WHERE alcance_politico;\n");

            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'alcance_politico')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->boolean('alcance_politico')->default(false);
                $table->uuid('created_by')->nullable();
            });
        }

        // Idempotent and outside the hasColumn check: a retry after a partial failure marks the hand-made rows too.
        DB::table(self::TABLE)->whereNull('origen')->where('alcance_politico', false)->update(['alcance_politico' => true]);

        if ($pg) {
            // A CONCURRENTLY build that failed halfway leaves an INVALID index that IF NOT EXISTS would keep.
            if (DB::selectOne('SELECT 1 AS ok FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid WHERE c.relname = ? AND NOT i.indisvalid', [self::INDEX])) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
            }
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::INDEX.' ON '.self::TABLE.' (geographic_unit_id, lider_id) WHERE alcance_politico');
            DB::statement('ANALYZE '.self::TABLE);
        } else {
            DB::statement('CREATE INDEX IF NOT EXISTS '.self::INDEX.' ON '.self::TABLE.' (geographic_unit_id, lider_id) WHERE alcance_politico');
        }
    }

    // The table and its Electo and old manual rows stay; only what this migration added goes away (export the marked
    // rows first if they are to be re-applied: lider_id, geographic_unit_id where alcance_politico).
    public function down(): void
    {
        $pg = DB::connection()->getDriverName() === 'pgsql';
        if ($pg && ! $this->ownsTable()) {
            fwrite(STDERR, 'AVISO: '.self::TABLE." no es del usuario de la app; correr como postgres:\nDROP INDEX CONCURRENTLY IF EXISTS ".self::INDEX.";\nALTER TABLE ".self::TABLE." DROP COLUMN IF EXISTS alcance_politico, DROP COLUMN IF EXISTS created_by;\n");

            return;
        }

        DB::statement(($pg ? 'DROP INDEX CONCURRENTLY IF EXISTS ' : 'DROP INDEX IF EXISTS ').self::INDEX);
        if (Schema::hasColumn(self::TABLE, 'alcance_politico')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(['alcance_politico', 'created_by']));
        }
    }

    private function ownsTable(): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 AS ok FROM pg_tables WHERE schemaname = current_schema() AND tablename = ? AND tableowner = current_user',
            [self::TABLE],
        );
    }
};
