<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// The «Funcionario» box of the Votantes filter bar.
class VotantesFuncionarioFilterTest extends TestCase
{
    use BuildsCampanasScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
    }

    public function test_the_funcionario_filter_keeps_only_the_funcionarios_of_the_own_group(): void
    {
        $user = $this->manager();
        $a = $this->ficha($this->cd, $this->giron);
        $b = $this->ficha($this->cd, $this->giron);
        $this->ficha($this->cd, $this->lebrija);
        $this->ficha($this->campY, $this->giron);
        DB::table('lideres')->whereIn('id', [$a, $b])->update(['funcionario' => true]);
        DB::table('lideres')->where('campaign_id', $this->campY)->update(['funcionario' => true]);

        $this->actingAs($user)->get('/votantes?funcionario=1')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('filters.funcionario', '1')
            ->where('votantes.total', 2)
            ->where('votantes.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$a, $b])->sort()->values()->all()));

        // Without the box nothing is filtered out.
        $this->actingAs($user)->get('/votantes')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('votantes.total', 3)->missing('filters.funcionario'));
    }
}
