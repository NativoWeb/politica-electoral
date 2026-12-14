<?php

namespace App\Console\Commands;

use App\Services\Alcance\ImportadorAlcanceExcel;
use App\Support\CurrentCampaign;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

// docs/alcance-politico.md, «Carga desde Excel». Always a dry run unless --apply. The reports hold personal data: they
// are written under storage/app/private (or another folder outside public/ and the repository), never printed here.
class ImportarAlcanceExcel extends Command
{
    protected $signature = 'alcance:importar-excel
        {archivo? : Ruta del Excel «lideres provincia comunera.xlsx» (fuera del repositorio)}
        {--campaign= : OBLIGATORIA. Grupo político (slug o id): solo busca y crea fichas de ese grupo}
        {--hoja=COMUNERA : Hoja del Excel}
        {--apply : Escribe en la base de datos (sin esta opción es siempre un ensayo)}
        {--out= : Carpeta de los CSV (por defecto storage/app/private/alcance-excel/<marca>)}
        {--decisiones= : CSV revisado de ambiguas_revisar.csv: aplica SOLO esas decisiones (id de ficha, «nueva» u «omitir»); sin --apply solo cuenta}
        {--revert= : Marca de una carga anterior: quita su alcance y las fichas que creó (con --apply; sin él solo cuenta)}';

    protected $description = 'Carga el alcance político de los líderes del Excel de la provincia comunera';

    public function handle(ImportadorAlcanceExcel $importador): int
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
            $cuenta = $importador->revertir((string) $this->option('revert'), $apply, $campaignId);
            $this->line($apply ? 'Reversa aplicada:' : 'ENSAYO de reversa (no se escribió nada; usa --apply):');
            $this->table(['Concepto', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());

            return self::SUCCESS;
        }

        $archivo = (string) $this->argument('archivo');
        if ($archivo === '') {
            $this->error('Falta la ruta del Excel.');

            return self::FAILURE;
        }
        $marca = 'alcance-excel-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        try {
            $carpeta = $this->carpeta($marca);
            $analisis = $importador->analizar($archivo, $campaignId, (string) $this->option('hoja'));
            $importador->escribirCsv($analisis, $carpeta);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('decisiones')) {
            try {
                $decisiones = $importador->leerDecisiones((string) $this->option('decisiones'));
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->line($apply ? "APLICANDO LAS DECISIONES (marca {$marca})" : 'ENSAYO de las decisiones: no se escribe nada (usa --apply).');
            $cuenta = $importador->aplicarDecisiones($analisis, $decisiones, $campaignId, $marca, $archivo, $apply);
            $this->table(['Decisiones', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());
            if ($apply) {
                $this->info("Para deshacerla: php artisan alcance:importar-excel --campaign={$this->option('campaign')} --revert={$marca} --apply");
            }

            return self::SUCCESS;
        }

        $this->line($apply ? "APLICANDO (marca {$marca})" : 'ENSAYO: no se escribe nada en la base de datos (usa --apply).');
        $this->table(['Concepto', 'Total'], collect(ImportadorAlcanceExcel::resumen($analisis))->map(fn ($n, $k) => [$k, $n])->values()->all());
        if ($apply) {
            $cuenta = $importador->aplicar($analisis, $campaignId, $marca, $archivo);
            $this->table(['Escrito', 'Total'], collect($cuenta)->map(fn ($n, $k) => [$k, $n])->values()->all());
            $this->info("Para deshacerla: php artisan alcance:importar-excel --campaign={$this->option('campaign')} --revert={$marca} --apply");
        }
        $this->line("Reportes CSV (datos personales: no compartir): {$carpeta}");

        return self::SUCCESS;
    }

    // storage/app/private/alcance-excel/<marca> by default. --out is resolved against the current directory with its «..»
    // collapsed (and through symlinks of its existing part), and never inside public/ nor inside the repository, except
    // storage/app/private: the reports hold personal data. A folder outside the repository is fine.
    private function carpeta(string $marca): string
    {
        return self::carpetaSegura($this->option('out') ?: storage_path('app/private/alcance-excel').DIRECTORY_SEPARATOR.$marca);
    }

    // The folder for reports with personal data: refused when it is inside public/ or inside the repository (except
    // storage/app/private). Shared by the commands that write such reports.
    public static function carpetaSegura(string $out): string
    {
        $real = self::resolver($out);
        $dentro = fn (string $base) => $real === self::resolver($base) || str_starts_with($real.'/', self::resolver($base).'/');
        if ($dentro(public_path()) || ($dentro(base_path()) && ! $dentro(storage_path('app/private')))) {
            throw new RuntimeException('Los CSV tienen datos personales: la carpeta debe estar fuera de public/ y del repositorio (o en storage/app/private).');
        }

        return $out;
    }

    // An absolute, normalized path (forward slashes, lower case on Windows) without «.» and «..», even if it does not exist yet.
    public static function resolver(string $ruta): string
    {
        $ruta = str_replace(chr(92), '/', $ruta);
        if (! preg_match('#^([A-Za-z]:)?/#', $ruta)) {
            $ruta = str_replace(chr(92), '/', (string) getcwd()).'/'.$ruta;
        }
        $partes = [];
        foreach (explode('/', $ruta) as $parte) {
            if ($parte === '..') {
                array_pop($partes);
            } elseif ($parte !== '' && $parte !== '.') {
                $partes[] = $parte;
            }
        }
        $prefijo = str_starts_with($ruta, '/') ? '/' : '';
        // The existing ancestor through realpath (symlinks), the rest as typed.
        for ($n = count($partes); $n > 0; $n--) {
            $candidato = $prefijo.implode('/', array_slice($partes, 0, $n));
            if (file_exists($candidato) && ($real = realpath($candidato)) !== false) {
                $resto = implode('/', array_slice($partes, $n));

                return self::normal(rtrim(str_replace(chr(92), '/', $real), '/').($resto !== '' ? '/'.$resto : ''));
            }
        }

        return self::normal($prefijo.implode('/', $partes));
    }

    private static function normal(string $ruta): string
    {
        return chr(92) === DIRECTORY_SEPARATOR ? strtolower($ruta) : $ruta;
    }
}
