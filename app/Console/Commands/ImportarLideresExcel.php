<?php

namespace App\Console\Commands;

use App\Services\Lideres\ImportadorLideresExcel;
use App\Support\CurrentCampaign;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

// docs/carga-lideres-excel.md. Siempre ensayo salvo --aplicar (que además exige --grupo escrito a propósito). La consola
// solo imprime conteos; el Excel de --revisar lleva datos personales y se escribe únicamente en la ruta indicada.
class ImportarLideresExcel extends Command
{
    protected $signature = 'lideres:importar-excel
        {archivo? : Ruta del Excel de líderes (fuera del repositorio)}
        {--municipio=Girón : Municipio de los líderes del archivo (por nombre, sin tildes)}
        {--grupo=centro-democratico : Grupo político (slug o id); con --aplicar hay que escribirlo}
        {--hoja= : Hoja del Excel (por defecto la primera)}
        {--ensayo : Ensayo explícito (es el modo por defecto: no escribe nada)}
        {--aplicar : Escribe en la base de datos (sin esta opción es siempre un ensayo)}
        {--revisar= : Ruta de un .xlsx para el reporte de revisión (datos personales: bórralo al terminar)}
        {--decisiones= : CSV fila,decision (crear | vincular:<id> | omitir) para resolver filas de «Revisar»}
        {--revertir= : Marca de una carga anterior: devuelve a vacío lo que llenó y borra las fichas que creó (con --aplicar; sin él solo cuenta)}';

    protected $description = 'Carga los líderes de un municipio desde un Excel: llena solo vacíos, crea a quien no está y deja lo dudoso en «Revisar»';

    public function handle(ImportadorLideresExcel $importador): int
    {
        if ($this->option('ensayo') && $this->option('aplicar')) {
            $this->error('--ensayo y --aplicar se contradicen: elige uno.');

            return self::FAILURE;
        }
        $aplicar = (bool) $this->option('aplicar');
        $grupoEscrito = $this->input->hasParameterOption('--grupo') && trim((string) $this->option('grupo')) !== '';
        if ($aplicar && ! $grupoEscrito) {
            $this->error('Para aplicar escribe el grupo político a propósito: --grupo=<slug|id>.');

            return self::FAILURE;
        }
        $campaignId = CurrentCampaign::resolveForCommand(trim((string) $this->option('grupo')) ?: null);
        if (! $campaignId || ! DB::table('campaigns')->where('id', $campaignId)->exists()) {
            $this->error('No encontré ese grupo político (--grupo).');

            return self::FAILURE;
        }
        ini_set('memory_limit', '1G');
        set_time_limit(0);
        $this->info('Grupo político: '.DB::table('campaigns')->where('id', $campaignId)->value('name'));

        if ($this->option('revertir')) {
            try {
                $cuenta = $importador->revertir((string) $this->option('revertir'), $aplicar, $campaignId);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->line($aplicar ? 'Reversa aplicada:' : 'ENSAYO de reversa (no se escribió nada; usa --aplicar):');
            $this->table(['Concepto', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());

            return self::SUCCESS;
        }

        $archivo = (string) $this->argument('archivo');
        if ($archivo === '') {
            $this->error('Falta la ruta del Excel.');

            return self::FAILURE;
        }
        $marca = 'lideres-excel-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        try {
            $ruta = $this->option('revisar') ? $this->rutaRevision((string) $this->option('revisar')) : null;
            $decisiones = $this->option('decisiones') ? $importador->leerDecisiones((string) $this->option('decisiones')) : [];
            $analisis = $importador->analizar($archivo, $campaignId, (string) $this->option('municipio'), $this->option('hoja') ?: null, $decisiones);
            if ($ruta) {
                $importador->escribirRevision($analisis, $ruta);
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($aplicar ? "APLICANDO (marca {$marca})" : 'ENSAYO: no se escribe nada en la base de datos (usa --aplicar).');
        $this->table(['Concepto', 'Total'], collect(ImportadorLideresExcel::resumen($analisis))->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->table(['Comprobación (solo conteos)', 'Valor'], collect($analisis['chequeos'] ?? [])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $motivos = collect(ImportadorLideresExcel::motivos($analisis))->map(fn ($m, $motivo) => [$m[0], $motivo, $m[1]])->values()->all();
        if ($motivos) {
            $this->table(['Efecto', 'Motivo de revisión', 'Total'], $motivos);
        }
        if ($aplicar) {
            try {
                $cuenta = $importador->aplicar($analisis, $campaignId, $marca, $archivo);
            } catch (Throwable $e) {
                $this->error('Falló y se deshizo el lote en curso ('.class_basename($e).'). Si hubo lotes anteriores, revísalos con --revertir='.$marca);

                return self::FAILURE;
            }
            $this->table(['Escrito', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());
            $this->info("Para deshacerla: php artisan lideres:importar-excel --grupo={$this->option('grupo')} --revertir={$marca} --aplicar");
        }
        if ($ruta) {
            $this->warn("Reporte de revisión escrito en: {$ruta}. Contiene datos personales: bórralo cuando termines.");
        }

        return self::SUCCESS;
    }

    // La ruta del reporte: un .xlsx fuera de public/ y del repositorio (salvo storage/app/private).
    private function rutaRevision(string $ruta): string
    {
        if (! str_ends_with(strtolower($ruta), '.xlsx')) {
            throw new \RuntimeException('--revisar debe ser un archivo .xlsx.');
        }
        ImportarAlcanceExcel::carpetaSegura(dirname($ruta));
        if (! is_dir(dirname($ruta))) {
            throw new \RuntimeException('La carpeta de --revisar no existe.');
        }

        return $ruta;
    }
}
