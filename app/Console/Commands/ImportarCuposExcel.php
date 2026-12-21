<?php

namespace App\Console\Commands;

use App\Services\Cupos\ImportadorCuposOficiales;
use Illuminate\Console\Command;
use RuntimeException;

// docs/alcance-politico.md, «Cupos 2027». Always a dry run unless --aplicar. Public data (curules per municipio): nothing personal.
// To undo: delete from cupos_oficiales where periodo = '<periodo>' (or the rollback of the migration); contests.seats is never touched.
class ImportarCuposExcel extends Command
{
    protected $signature = 'cupos:importar-excel
        {archivo : Ruta del Excel oficial de curules de los concejos (fuera del repositorio)}
        {--periodo=2024-2027 : Periodo constitucional de los cupos (AAAA-AAAA)}
        {--fuente= : Texto de la fuente (por defecto la Registraduría/CNE, elecciones territoriales 2023)}
        {--hoja= : Hoja del Excel (por defecto «Concejales Santander 2023»)}
        {--aplicar : Escribe en la base de datos (sin esta opción es siempre un ensayo)}';

    protected $description = 'Carga los cupos oficiales (curules) de los concejos municipales desde el Excel oficial';

    public function handle(ImportadorCuposOficiales $importador): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $analisis = $importador->analizar(
            (string) $this->argument('archivo'),
            (string) $this->option('periodo'),
            (string) ($this->option('fuente') ?: ImportadorCuposOficiales::FUENTE),
            (string) ($this->option('hoja') ?: ImportadorCuposOficiales::HOJA),
        );

        if ($analisis['errores'] !== []) {
            $this->error('El archivo NO se puede cargar; no se escribió nada:');
            foreach ($analisis['errores'] as $e) {
                $this->line(' - '.$e);
            }

            return self::FAILURE;
        }

        $d = $analisis['diferencias'];
        $this->line($aplicar ? 'APLICANDO' : 'ENSAYO: no se escribe nada en la base de datos (usa --aplicar).');
        $this->table(['Concepto', 'Total'], [
            ['Archivo', $analisis['archivo']],
            ['Periodo', $analisis['periodo']],
            ['Municipios en el archivo (todos resueltos)', count($analisis['filas'])],
            ['Suma de curules', $analisis['suma']],
            ['Total declarado en el archivo', $analisis['total_excel'] ?? 'sin fila de total'],
            ['Hoy en contests.seats: suma del concejo', $d['contests_suma']],
            ['Coinciden con contests.seats', $d['contests_coinciden']],
            ['Difieren de contests.seats', $d['contests_difieren']],
            ['Sin dato en contests.seats', $d['contests_sin_dato']],
            ['cupos_oficiales: filas nuevas', $d['tabla_nuevas']],
            ['cupos_oficiales: sin cambio', $d['tabla_sin_cambio']],
            ['cupos_oficiales: se actualizarían', count($d['tabla_actualizadas'])],
            ['cupos_oficiales: del periodo y fuera del archivo (no se tocan)', $d['tabla_fuera_del_archivo']],
        ]);
        foreach ($d['tabla_actualizadas'] as $a) {
            $this->line("  actualiza {$a['municipio']}: {$a['antes']} -> {$a['ahora']}");
        }
        if ($d['difieren'] !== []) {
            $this->line('Diferencias contra contests.seats (municipio: oficial / contests):');
            foreach ($d['difieren'] as $x) {
                $this->line("  {$x['municipio']}: {$x['oficial']} / ".($x['contests'] ?? 'sin dato'));
            }
        }

        if ($aplicar) {
            try {
                $cuenta = $importador->aplicar($analisis);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->table(['Escrito', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());
            $this->info("Para deshacerlo: delete from cupos_oficiales where corporacion = 'concejo' and periodo = '{$analisis['periodo']}'; (o el rollback de la migración).");
        }

        return self::SUCCESS;
    }
}
