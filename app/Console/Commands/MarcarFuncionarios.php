<?php

namespace App\Console\Commands;

use App\Services\Funcionarios\MarcadorFuncionarios;
use App\Support\CurrentCampaign;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

// docs/alcance-politico.md, «Marcar funcionarios desde un Excel». Always a dry run unless --apply. It marks people who are
// already fichas of the campaign and creates the ficha of those who are nowhere (never of a doubtful one). The reports hold personal data: storage/app/private or a folder outside
// public/ and the repository; the console only prints counts.
class MarcarFuncionarios extends Command
{
    protected $signature = 'votantes:marcar-funcionarios
        {archivo? : Ruta del Excel de funcionarios (fuera del repositorio)}
        {--campaign= : OBLIGATORIA. Grupo político (slug o id): solo busca fichas de ese grupo}
        {--hoja=Activos : Hoja del Excel}
        {--apply : Escribe en la base de datos (sin esta opción es siempre un ensayo)}
        {--out= : Carpeta de los CSV (por defecto storage/app/private/funcionarios-excel/<marca>)}
        {--revert= : Marca de una carga anterior: quita «funcionario» de las fichas que marcó y borra las que creó, solo si siguen igual (con --apply; sin él solo cuenta)}';

    protected $description = 'Marca como funcionarios a las personas de un Excel y crea la ficha de quien no está';

    public function handle(MarcadorFuncionarios $marcador): int
    {
        $campaignId = CurrentCampaign::resolveForCommand((string) $this->option('campaign') ?: null);
        if (! $this->option('campaign') || ! $campaignId) {
            $this->error('Indica el grupo político con --campaign=<slug|id>: es obligatorio.');

            return self::FAILURE;
        }
        ini_set('memory_limit', '1G');
        set_time_limit(0);
        $this->info('Grupo político: '.DB::table('campaigns')->where('id', $campaignId)->value('name'));
        $apply = (bool) $this->option('apply');

        if ($this->option('revert')) {
            $cuenta = $marcador->revertir((string) $this->option('revert'), $apply, $campaignId);
            $this->line($apply ? 'Reversa aplicada:' : 'ENSAYO de reversa (no se escribió nada; usa --apply):');
            $this->table(['Concepto', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());

            return self::SUCCESS;
        }

        $archivo = (string) $this->argument('archivo');
        if ($archivo === '') {
            $this->error('Falta la ruta del Excel.');

            return self::FAILURE;
        }
        $marca = 'funcionarios-excel-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        try {
            $carpeta = ImportarAlcanceExcel::carpetaSegura($this->option('out') ?: storage_path('app/private/funcionarios-excel').DIRECTORY_SEPARATOR.$marca);
            $analisis = $marcador->analizar($archivo, $campaignId, (string) $this->option('hoja'));
            $marcador->escribirCsv($analisis, $carpeta);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($apply ? "APLICANDO (marca {$marca})" : 'ENSAYO: no se escribe nada en la base de datos (usa --apply).');
        $this->table(['Concepto', 'Total'], collect(MarcadorFuncionarios::resumen($analisis))->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($apply) {
            $cuenta = $marcador->aplicar($analisis, $campaignId, $marca, $archivo);
            $this->table(['Escrito', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());
            $this->info("Para deshacerla: php artisan votantes:marcar-funcionarios --campaign={$this->option('campaign')} --revert={$marca} --apply");
        }
        $this->line("Reportes CSV (datos personales: no compartir): {$carpeta}");

        return self::SUCCESS;
    }
}
