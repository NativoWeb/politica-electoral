<?php

namespace App\Services\Ayudas;

use App\Models\AuditLog;
use App\Models\CatalogoOpcion;
use App\Models\ConfigCambio;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use App\Support\Configuracion\NombreCatalogo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// «Otra» in the ayuda form: creates the tipo / entidad on the spot (docs/ayudas.md, «Crear tipo o entidad desde el formulario»).
// A name equal to an existing one (any state, seeded ones included) once accents, capitals, spaces and punctuation
// are ignored (NombreCatalogo) is never created: the existing option comes back instead. The unique index of
// catalogo_opciones (catalogo, nombre_normalizado) decides when two requests race.
class AyudaCatalogoService
{
    // URL segment => list of the Centro de configuración.
    public const CATALOGOS = ['tipos' => 'ayuda_tipos', 'entidades' => 'ayuda_entidades'];

    private const INTENTOS = 5;

    // ['creado' => true, 'item' => [...]] or ['creado' => false, 'item' => existing, 'inactivo' => bool].
    public function crear(string $lista, string $etiqueta, User $user): array
    {
        $clave = NombreCatalogo::canonico($etiqueta);
        if (NombreCatalogo::esVacio($etiqueta)) {
            throw ValidationException::withMessages(['nombre' => 'Ese nombre no es una opción: escriba el nombre real.']);
        }

        for ($intento = 0; $intento < self::INTENTOS; $intento++) {
            try {
                $res = DB::transaction(fn () => $this->insertar($lista, $etiqueta, $clave, $intento, $user));
            } catch (UniqueConstraintViolationException) {
                // Another request created the same name (or the same code) between our read and our insert.
                $igual = $this->equivalente($this->opciones($lista), $clave);
                if ($igual) {
                    return $this->repetido($igual);
                }

                continue;
            }
            Catalogo::olvidar();

            return $res;
        }

        throw ValidationException::withMessages(['nombre' => 'No se pudo guardar. Vuelva a intentarlo.']);
    }

    // Inside the transaction, with the rows of the list locked: reads, decides and writes.
    private function insertar(string $lista, string $etiqueta, string $clave, int $intento, User $user): array
    {
        $opciones = $this->opciones($lista, true);
        if ($igual = $this->equivalente($opciones, $clave)) {
            return $this->repetido($igual);
        }
        if ($clave === NombreCatalogo::OTRA) {
            // «Otra/Otro» is reserved and this list lost it: there is nothing to answer with.
            throw ValidationException::withMessages(['nombre' => 'Ese nombre está reservado.']);
        }

        // After the last normal option and BEFORE «Otra/Otro», which always stays the last one.
        $otras = $opciones->filter(fn ($o) => NombreCatalogo::esOtra($o->etiqueta));
        $orden = (int) $opciones->diff($otras)->max('orden') + 1;
        foreach ($otras as $otra) {
            if ((int) $otra->orden <= $orden) {
                $otra->update(['orden' => $orden + 1]);
            }
        }

        $opcion = CatalogoOpcion::create([
            'catalogo' => $lista, 'valor' => $this->codigo($clave, $opciones, $intento), 'etiqueta' => $etiqueta,
            'orden' => $orden, 'activo' => true,
        ]);
        if (Schema::hasTable('config_cambios')) {
            ConfigCambio::create([
                'tipo' => ConfigCambio::TIPO_CATALOGO, 'catalogo' => $lista, 'referencia' => $opcion->valor, 'accion' => 'crear',
                'antes' => null, 'despues' => $opcion->estado(), 'user_id' => $user->id, 'created_at' => now(),
            ]);
        }

        return ['creado' => true, 'item' => self::item($opcion)];
    }

    // otro_<slug>; a collision (or the retry after a lost race on the code) adds a number. The unique index is the last word.
    private function codigo(string $clave, Collection $opciones, int $intento): string
    {
        $slug = Str::slug(Str::limit($clave, 60, ''), '_') ?: substr(md5($clave), 0, 8);
        $usados = $opciones->pluck('valor')->map(fn ($v) => mb_strtolower($v))->all();
        $base = "otro_{$slug}";
        $codigo = $intento > 0 ? "{$base}_".($intento + 1) : $base;
        for ($n = 2; in_array($codigo, $usados, true); $n++) {
            $codigo = "{$base}_{$n}";
        }

        return $codigo;
    }

    private function opciones(string $lista, bool $bloquear = false): Collection
    {
        return CatalogoOpcion::where('catalogo', $lista)->when($bloquear, fn ($q) => $q->lockForUpdate())->get();
    }

    private function equivalente(Collection $opciones, string $clave): ?CatalogoOpcion
    {
        return $opciones->first(fn ($o) => NombreCatalogo::canonico($o->etiqueta) === $clave);
    }

    private function repetido(CatalogoOpcion $opcion): array
    {
        return ['creado' => false, 'item' => self::item($opcion), 'inactivo' => ! $opcion->activo];
    }

    // The shape of an option of the catalogs the screen receives ({codigo, etiqueta}) plus the id of the option.
    public static function item(CatalogoOpcion $opcion): array
    {
        return ['id' => $opcion->id, 'codigo' => $opcion->valor, 'etiqueta' => $opcion->etiqueta];
    }

    // Own rows of audit_logs (the generic one of the request keeps only the names of the fields). The name of a list is
    // not personal data; what the user typed is stored only when it became an option of the list.
    public function auditar(Request $request, string $lista, array $resultado): void
    {
        $item = $resultado['item'];
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $resultado['creado'] ? 'AYUDA_CATALOGO_CREADO' : 'AYUDA_CATALOGO_DUPLICADO',
            'entity_type' => 'ayuda_catalogo',
            'entity_id' => $item['id'],
            'metadata' => $resultado['creado']
                ? ['catalogo' => $lista, 'codigo' => $item['codigo'], 'etiqueta' => $item['etiqueta']]
                : ['catalogo' => $lista, 'existente' => $item['codigo'], 'inactivo' => $resultado['inactivo']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
