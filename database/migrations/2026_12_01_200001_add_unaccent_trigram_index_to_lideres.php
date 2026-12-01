<?php

use App\Support\NombreSinTildes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Name search without accents (docs/campanas-electorales.md, QA 2026-12-01 BUG-02). unaccent() is STABLE and cannot be
// indexed: public.f_unaccent wraps it as IMMUTABLE (fixed dictionary) and a trigram index on f_unaccent(nombre) keeps
// «dario» → «Darío» at index speed (measured in production: 453 ms without it, 10 ms with the plain trigram index).
// PostgreSQL only. If the user running it may not create the function or the index (lideres owned by another role),
// the migration logs it and goes on: App\Support\NombreSinTildes then falls back to a plain ILIKE.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        try {
            // A savepoint: a refused statement must not abort the migration's transaction.
            DB::transaction(function () {
                DB::statement("CREATE OR REPLACE FUNCTION public.f_unaccent(text) RETURNS text LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT
                    AS \$\$ SELECT public.unaccent('public.unaccent'::regdictionary, \$1) \$\$");
                DB::statement('CREATE INDEX IF NOT EXISTS lideres_nombre_unaccent_trgm ON lideres USING gin (public.f_unaccent(nombre) gin_trgm_ops)');
            });
        } catch (QueryException $e) {
            Log::warning('f_unaccent / lideres_nombre_unaccent_trgm not created: the name search falls back to ILIKE.', ['error' => $e->getMessage()]);
            fwrite(STDERR, "AVISO: no se creó f_unaccent ni su índice ({$e->getMessage()}). La búsqueda por nombre usa ILIKE con tildes.\n");
        }
        NombreSinTildes::olvidar();
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('DROP INDEX IF EXISTS lideres_nombre_unaccent_trgm');
        DB::statement('DROP FUNCTION IF EXISTS public.f_unaccent(text)');
        NombreSinTildes::olvidar();
    }
};
