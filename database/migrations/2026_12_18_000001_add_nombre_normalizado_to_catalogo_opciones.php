<?php

use App\Support\Configuracion\CatalogoRegistry;
use App\Support\Configuracion\NombreCatalogo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Ayudas: «Otra» creates the option from the form, and two names that differ only in accents, capitals, spaces or
// punctuation must be one option. nombre_normalizado (NombreCatalogo::canonico of the etiqueta) is filled for the lists
// that forbid duplicates and made unique per list. Idempotent (production may differ from the migrations): the column
// and the index are created only when missing, the fill only touches rows that differ. If two existing options already
// normalize to the same name it aborts BEFORE changing anything, listing their codes; nothing is deleted or merged.
return new class extends Migration
{
    private const TABLE = 'catalogo_opciones';

    private const INDEX = 'catalogo_opciones_catalogo_nombre_normalizado_unique';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $rows = $this->rows();
        $conflicts = [];
        foreach ($rows->groupBy(fn ($r) => $r->catalogo."\0".NombreCatalogo::canonico((string) $r->etiqueta)) as $group) {
            if ($group->count() > 1) {
                $conflicts[] = $group->first()->catalogo.': '.$group->map(fn ($r) => "{$r->valor} («{$r->etiqueta}»)")->implode(', ');
            }
        }
        if ($conflicts !== []) {
            throw new RuntimeException('catalogo_opciones tiene opciones que se repiten al ignorar tildes, mayúsculas, espacios y puntuación. '
                .'Desactive o renombre una de cada grupo desde el Centro de configuración y vuelva a migrar (no se cambió nada). Grupos: '.implode(' | ', $conflicts));
        }

        if (! Schema::hasColumn(self::TABLE, 'nombre_normalizado')) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->string('nombre_normalizado', 255)->nullable());
        }
        foreach ($rows as $r) {
            DB::table(self::TABLE)->where('id', $r->id)->update(['nombre_normalizado' => NombreCatalogo::canonico((string) $r->etiqueta)]);
        }
        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->unique(['catalogo', 'nombre_normalizado'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropUnique(self::INDEX));
        }
        if (Schema::hasColumn(self::TABLE, 'nombre_normalizado')) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropColumn('nombre_normalizado'));
        }
    }

    private function rows()
    {
        $listas = array_values(array_filter(array_keys(CatalogoRegistry::DEFINICIONES), CatalogoRegistry::sinDuplicados(...)));

        return DB::table(self::TABLE)->whereIn('catalogo', $listas)->orderBy('catalogo')->orderBy('orden')->get(['id', 'catalogo', 'valor', 'etiqueta']);
    }
};
