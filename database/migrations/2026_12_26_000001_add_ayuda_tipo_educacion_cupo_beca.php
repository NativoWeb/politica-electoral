<?php

use App\Models\CatalogoOpcion;
use App\Services\Configuracion\CatalogoStore;
use App\Support\Configuracion\NombreCatalogo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Ayudas: nuevo tipo «Educación: cupo en entidad educativa o beca» en la lista ayuda_tipos del Centro de configuración.
// Solo datos: no toca ayudas ni otras listas. Idempotente y defensiva (producción puede diferir de las migraciones):
//  - si la lista no existe o no tiene filas, no hace nada (la siembra es de 2026_12_16_000001);
//  - si ya hay un tipo equivalente (mismo código o mismo nombre normalizado, activo o inactivo) no crea otro ni cambia
//    nada, tampoco reactiva uno inactivo;
//  - queda activo, después de los tipos normales y ANTES de «Otra/Otro», que sigue siendo el último (se le sube el orden).
// Como las migraciones que siembran las listas, no escribe en config_cambios (eso lo hace la creación desde el formulario).
return new class extends Migration
{
    private const TABLE = 'catalogo_opciones';

    private const LISTA = 'ayuda_tipos';

    private const VALOR = 'educacion_cupo_beca';

    private const ETIQUETA = 'Educación: cupo en entidad educativa o beca';

    public function up(): void
    {
        if (! $this->esquemaListo()) {
            return;
        }

        DB::transaction(function () {
            $filas = $this->filas(true);
            if ($filas->isEmpty()) {
                return;
            }
            $clave = NombreCatalogo::canonico(self::ETIQUETA);
            $equivalente = $filas->first(fn ($f) => strtolower((string) $f->valor) === self::VALOR || NombreCatalogo::canonico((string) $f->etiqueta) === $clave);
            if ($equivalente) {
                return;
            }

            $otras = $filas->filter(fn ($f) => NombreCatalogo::esOtra((string) $f->etiqueta));
            $orden = (int) $filas->reject(fn ($f) => NombreCatalogo::esOtra((string) $f->etiqueta))->max('orden') + 1;
            foreach ($otras as $otra) {
                if ((int) $otra->orden <= $orden) {
                    DB::table(self::TABLE)->where('id', $otra->id)->update(['orden' => $orden + 1, 'updated_at' => now()]);
                }
            }
            CatalogoOpcion::create(['catalogo' => self::LISTA, 'valor' => self::VALOR, 'etiqueta' => self::ETIQUETA, 'orden' => $orden, 'activo' => true]);
        });

        (new CatalogoStore)->olvidar();
    }

    // Borra solo la fila sembrada (mismo código y misma etiqueta) y solo si ninguna ayuda, borrada o no, la usa.
    public function down(): void
    {
        if (! $this->esquemaListo()) {
            return;
        }

        DB::transaction(function () {
            $fila = $this->filas(true)->first(fn ($f) => $f->valor === self::VALOR && $f->etiqueta === self::ETIQUETA);
            if (! $fila) {
                return;
            }
            if (Schema::hasTable('ayudas') && Schema::hasColumn('ayudas', 'tipo') && DB::table('ayudas')->where('tipo', self::VALOR)->exists()) {
                throw new RuntimeException('No se quitó el tipo de ayuda «'.self::VALOR.'»: hay ayudas que lo usan. Cámbieles el tipo o apáguelo desde el Centro de configuración.');
            }
            DB::table(self::TABLE)->where('id', $fila->id)->delete();

            // «Otra/Otro» vuelve a quedar justo después del último tipo normal.
            $restantes = $this->filas(false);
            $otras = $restantes->filter(fn ($f) => NombreCatalogo::esOtra((string) $f->etiqueta));
            $orden = (int) $restantes->reject(fn ($f) => NombreCatalogo::esOtra((string) $f->etiqueta))->max('orden') + 1;
            foreach ($otras as $otra) {
                if ((int) $otra->orden > $orden) {
                    DB::table(self::TABLE)->where('id', $otra->id)->update(['orden' => $orden, 'updated_at' => now()]);
                }
            }
        });

        (new CatalogoStore)->olvidar();
    }

    private function esquemaListo(): bool
    {
        if (! Schema::hasTable(self::TABLE)) {
            return false;
        }
        foreach (['id', 'catalogo', 'valor', 'etiqueta', 'orden', 'activo'] as $columna) {
            if (! Schema::hasColumn(self::TABLE, $columna)) {
                return false;
            }
        }

        return true;
    }

    private function filas(bool $bloquear)
    {
        return DB::table(self::TABLE)->where('catalogo', self::LISTA)->when($bloquear, fn ($q) => $q->lockForUpdate())->orderBy('orden')->get(['id', 'valor', 'etiqueta', 'orden', 'activo']);
    }
};
