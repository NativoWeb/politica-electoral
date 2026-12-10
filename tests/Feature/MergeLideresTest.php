<?php

namespace Tests\Feature;

use App\Actions\Votantes\FindPossibleDuplicates;
use App\Actions\Votantes\MergeLideres;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\MapaPoliticoController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// The same person entered twice: the panel merges the duplicate into the record being edited.
class MergeLideresTest extends TestCase
{
    use WithCampaignColumns;

    private string $municipio;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('lideres', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('nombre');
            $t->string('municipio')->nullable();
            $t->string('provincia')->nullable();
            $t->string('cargo')->default('');
            $t->string('nivel_confianza')->default('sin_llamar');
            $t->uuid('geographic_unit_id')->nullable();
            $t->string('cedula')->nullable()->unique();
            foreach (['telefono', 'email', 'observacion', 'barrio', 'partido'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('votos')->default(0);
            $t->boolean('militante')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        foreach (['lider_contactos', 'lider_info_politica', 'lider_seguimientos'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('lider_id');
            });
        }
        Schema::create('lider_municipios_influencia', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->uuid('geographic_unit_id');
            $t->boolean('alcance_politico')->default(false);
            $t->uuid('created_by')->nullable();
            $t->string('origen', 20)->nullable();
            $t->unique(['lider_id', 'geographic_unit_id']);
        });
        foreach (['nexos_familiares', 'whatsapp_send_recipients'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('person_id');
            });
        }
        Schema::create('favorites', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('favoritable_id');
        });
        Schema::create('recent_views', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('viewable_id');
        });
        Schema::create('persons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('full_name');
        });
        Schema::create('contests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id');
        });
        // A linked candidacy is checked against the territory below its contest's unit.
        Schema::create('geographic_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
        });
        Schema::create('candidacies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->uuid('contest_id');
        });
        Schema::create('taggables', function (Blueprint $t) {
            $t->uuid('tag_id');
            $t->uuid('taggable_id');
        });
        foreach (['event_attendees', 'event_organizers', 'data_consents'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('lider_id')->nullable();
            });
        }

        $this->addCampaignColumns();
        $this->municipio = (string) Str::uuid();
    }

    private function lider(array $attrs): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert($attrs + ['id' => $id, 'municipio' => 'Concepcion', 'geographic_unit_id' => $this->municipio]);

        return $id;
    }

    public function test_the_two_records_become_one_with_the_edited_values_first(): void
    {
        $keep = $this->lider(['nombre' => 'Deisy Paola Villamizar Bohada', 'cargo' => 'Concejal', 'telefono' => '3143635963',
            'observacion' => 'Es concejal del partido CD.', 'partido' => 'Centro Democrático']);
        $drop = $this->lider(['nombre' => 'Paola Villamizar', 'cargo' => 'Directorio Municipal, Concejal', 'telefono' => '3143635993',
            'cedula' => '1098151229', 'observacion' => 'Llamada: si vota', 'email' => 'paola@example.com', 'votos' => 175, 'militante' => true]);
        $influencia = (string) Str::uuid();
        DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $drop]);
        DB::table('nexos_familiares')->insert(['id' => (string) Str::uuid(), 'person_id' => $drop]);
        DB::table('lider_municipios_influencia')->insert([
            ['id' => (string) Str::uuid(), 'lider_id' => $keep, 'geographic_unit_id' => $influencia],
            ['id' => (string) Str::uuid(), 'lider_id' => $drop, 'geographic_unit_id' => $influencia],
        ]);

        $merged = app(MergeLideres::class)->handle($keep, $drop);

        $this->assertSame($drop, $merged->id, 'the more complete record survives');
        $this->assertSame('Deisy Paola Villamizar Bohada', $merged->nombre);
        $this->assertSame('1098151229', $merged->cedula);
        $this->assertSame('Concejal, Directorio Municipal', $merged->cargo);
        $this->assertSame('3143635963', $merged->telefono);
        $this->assertSame("Es concejal del partido CD.\nLlamada: si vota\nOtro teléfono registrado: 3143635993.\nTambién registrado como: Paola Villamizar.", $merged->observacion);
        $this->assertSame('paola@example.com', $merged->email);
        $this->assertSame('Centro Democrático', $merged->partido);
        $this->assertSame(175, (int) $merged->votos);
        $this->assertTrue((bool) $merged->militante);

        $this->assertNull(DB::table('lideres')->where('id', $keep)->first());
        $this->assertSame(1, DB::table('lider_contactos')->where('lider_id', $drop)->count());
        $this->assertSame(1, DB::table('nexos_familiares')->where('person_id', $drop)->count());
        $this->assertSame(1, DB::table('lider_municipios_influencia')->count());
    }

    public function test_event_attendees_and_organizers_follow_the_survivor_but_consent_proofs_keep_their_id(): void
    {
        $keep = $this->lider(['nombre' => 'Ana Pérez', 'cedula' => '1098765432', 'telefono' => '3001234567', 'email' => 'ana@example.com']);
        $drop = $this->lider(['nombre' => 'Ana Perez']);
        $attendee = (string) Str::uuid();
        $organizer = (string) Str::uuid();
        $consent = (string) Str::uuid();
        DB::table('event_attendees')->insert(['id' => $attendee, 'lider_id' => $drop]);
        DB::table('event_organizers')->insert(['id' => $organizer, 'lider_id' => $drop]);
        DB::table('data_consents')->insert(['id' => $consent, 'lider_id' => $drop]);

        $merged = app(MergeLideres::class)->handle($keep, $drop);

        $this->assertSame($keep, $merged->id);
        $this->assertNull(DB::table('lideres')->where('id', $drop)->first());
        $this->assertSame($keep, DB::table('event_attendees')->where('id', $attendee)->value('lider_id'));
        $this->assertSame($keep, DB::table('event_organizers')->where('id', $organizer)->value('lider_id'));
        $this->assertSame($drop, DB::table('data_consents')->where('id', $consent)->value('lider_id'), 'append-only: keeps the historical id');
    }

    public function test_merging_from_the_sparse_record_keeps_the_complete_one_and_the_fullest_name(): void
    {
        $sparse = $this->lider(['nombre' => 'Cesar Silva Diaz', 'cargo' => 'Concejal', 'telefono' => '3204228817']);
        $complete = $this->lider(['nombre' => 'Cesar Ricardo Silva Diaz', 'cargo' => 'Directorio Municipal', 'telefono' => '3204228817',
            'cedula' => '91452739', 'email' => 'cesar@example.com']);
        DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $complete]);

        $merged = app(MergeLideres::class)->handle($sparse, $complete);

        $this->assertSame($complete, $merged->id);
        $this->assertSame('Cesar Ricardo Silva Diaz', $merged->nombre);
        $this->assertSame('Concejal, Directorio Municipal', $merged->cargo);
        $this->assertSame('91452739', $merged->cedula);
        $this->assertSame('cesar@example.com', $merged->email);
        $this->assertSame('También registrado como: Cesar Silva Diaz.', $merged->observacion);
        $this->assertSame(1, DB::table('lideres')->count());
    }

    public function test_the_survivor_stays_active_in_the_edited_records_municipio(): void
    {
        $edited = $this->lider(['nombre' => 'Ana Rojas', 'telefono' => '3001234567']);
        $otroMunicipio = (string) Str::uuid();
        $other = $this->lider(['nombre' => 'Ana Rojas', 'municipio' => 'Otro', 'geographic_unit_id' => $otroMunicipio,
            'cedula' => '1234567', 'email' => 'ana@example.com', 'barrio' => 'Centro', 'is_active' => false]);

        $merged = app(MergeLideres::class)->handle($edited, $other);

        $this->assertSame($other, $merged->id, 'the more complete record survives');
        $this->assertSame($this->municipio, $merged->geographic_unit_id);
        $this->assertSame('Concepcion', $merged->municipio);
        $this->assertTrue((bool) $merged->is_active);
    }

    public function test_a_name_linked_to_a_candidate_is_kept(): void
    {
        $edited = $this->lider(['nombre' => 'Cesar Silva Diaz', 'telefono' => '3204228817']);
        $other = $this->lider(['nombre' => 'Cesar Ricardo Silva Diaz', 'telefono' => '3204228817']);
        $person = (string) Str::uuid();
        $contest = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $person, 'full_name' => 'CESAR SILVA DIAZ']);
        DB::table('contests')->insert(['id' => $contest, 'geographic_unit_id' => $this->municipio]);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'person_id' => $person, 'contest_id' => $contest]);

        $merged = app(MergeLideres::class)->handle($edited, $other);

        $this->assertSame('Cesar Silva Diaz', $merged->nombre);
        $this->assertSame('También registrado como: Cesar Ricardo Silva Diaz.', $merged->observacion);
    }

    public function test_possible_duplicates_are_found_by_phone_or_contained_name_but_not_with_other_cedulas(): void
    {
        $cesar = $this->lider(['nombre' => 'Cesar Silva Diaz', 'telefono' => '320 422 8817']);
        $this->lider(['nombre' => 'Cesar Ricardo Silva Diaz', 'telefono' => '3204228817', 'cedula' => '91452739']);
        $this->lider(['nombre' => 'C. Silva', 'telefono' => '3204228817']);
        $this->lider(['nombre' => 'Maria Diaz', 'telefono' => '3204228817']);
        $this->lider(['nombre' => 'Pedro Gomez', 'telefono' => '3001112233']);
        $this->lider(['nombre' => 'Cesar Diaz Lopez', 'telefono' => '3005556677']);
        DB::table('lideres')->insert(['id' => (string) Str::uuid(), 'nombre' => 'Cesar Silva Diaz', 'municipio' => 'Otro', 'geographic_unit_id' => (string) Str::uuid()]);

        $found = collect(app(FindPossibleDuplicates::class)->handle($cesar))->pluck('motivo', 'nombre')->all();

        $this->assertSame(['Cesar Ricardo Silva Diaz' => 'Mismo teléfono', 'C. Silva' => 'Mismo teléfono'], $found);

        $withCedula = $this->lider(['nombre' => 'Cesar Silva Diaz Rojas', 'cedula' => '1234567']);
        $names = collect(app(FindPossibleDuplicates::class)->handle($withCedula))->pluck('nombre')->all();
        $this->assertNotContains('Cesar Ricardo Silva Diaz', $names, 'a different cédula is never offered');
        $this->assertContains('Cesar Silva Diaz', $names);
    }

    public function test_a_cedula_with_one_mistyped_digit_is_offered_with_both_cedulas(): void
    {
        $victor = $this->lider(['nombre' => 'Victor Manuel Celis Estupiñan', 'cedula' => '1096512334', 'telefono' => '3213323452']);
        $typo = $this->lider(['nombre' => 'Victor Manuel Celis Estupiñan', 'cedula' => '1095512334', 'telefono' => '3213323452']);
        $swap = $this->lider(['nombre' => 'Victor Celis', 'cedula' => '1069512334', 'telefono' => '3213323452']);
        $this->lider(['nombre' => 'Victor Manuel Celis Estupiñan', 'cedula' => '1095512399', 'telefono' => '3213323452']);
        $this->lider(['nombre' => 'Otra Persona Distinta', 'cedula' => '1096512335', 'telefono' => '3001112233']);

        $found = collect(app(FindPossibleDuplicates::class)->handle($victor))->keyBy('id');

        $this->assertEqualsCanonicalizing([$typo, $swap], $found->keys()->all(), 'one digit changed or two swapped; same phone or name');
        $this->assertSame(['1096512334', '1095512334'], $found[$typo]['cedulas']);
        $this->assertSame('Cédula casi igual', $found[$typo]['motivo']);
    }

    public function test_merging_with_the_edited_records_cedula_keeps_it_and_notes_the_mistyped_one(): void
    {
        $edited = $this->lider(['nombre' => 'Victor Manuel Celis Estupiñan', 'cedula' => '1096512334', 'telefono' => '3213323452']);
        $other = $this->lider(['nombre' => 'Victor Manuel Celis Estupiñan', 'cedula' => '1095512334', 'telefono' => '3213323452', 'email' => 'v@a.com']);

        $merged = app(MergeLideres::class)->handle($edited, $other, '1096512334');

        $this->assertSame('1096512334', $merged->cedula);
        $this->assertStringContainsString('Cédula anterior: 1095512334.', $merged->observacion);
        $this->assertSame(1, DB::table('lideres')->count());
    }

    public function test_records_with_different_cedulas_are_not_merged(): void
    {
        $keep = $this->lider(['nombre' => 'Juan Pedraza', 'cedula' => '1072365898']);
        $drop = $this->lider(['nombre' => 'Juan Ramon Pedraza', 'cedula' => '1072365893']);

        $this->expectException(BusinessRuleException::class);
        try {
            app(MergeLideres::class)->handle($keep, $drop);
        } finally {
            $this->assertSame(2, DB::table('lideres')->count());
        }
    }

    public function test_a_mistyped_cedula_is_replaced_by_the_duplicates_when_the_form_says_so(): void
    {
        $keep = $this->lider(['nombre' => 'Juan Ramon Pedraza Witinga', 'cedula' => '1072365898', 'email' => 'juan@a.com']);
        $drop = $this->lider(['nombre' => 'Juan Pedraza', 'cedula' => '1072365893', 'email' => 'juan@b.com']);

        $merged = app(MergeLideres::class)->handle($keep, $drop, '1072365893');

        $this->assertSame('1072365893', $merged->cedula);
        $this->assertSame('juan@a.com', $merged->email);
        $this->assertSame("Otro correo registrado: juan@b.com.\nTambién registrado como: Juan Pedraza.\nCédula anterior: 1072365898.", $merged->observacion);
        $this->assertSame(1, DB::table('lideres')->count());
    }

    public function test_saving_a_duplicate_cedula_offers_the_other_record_to_merge(): void
    {
        $keep = $this->lider(['nombre' => 'Deisy Paola Villamizar Bohada']);
        $drop = $this->lider(['nombre' => 'Paola Villamizar', 'cedula' => '1098151229', 'cargo' => 'Directorio Municipal']);

        $request = Request::create("/mapa-politico/persona/{$keep}", 'PUT', ['cedula' => '1.098.151.229'], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->app->instance('request', $request);
        $response = app(MapaPoliticoController::class)->updatePersona($request, $keep);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame($drop, $response->getData()->duplicado->id);
        $this->assertSame('Paola Villamizar', $response->getData()->duplicado->nombre);
    }

    private function alcanceRow(string $liderId, string $geoId, bool $alcance, ?string $origen = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lider_municipios_influencia')->insert(['id' => $id, 'lider_id' => $liderId, 'geographic_unit_id' => $geoId, 'alcance_politico' => $alcance, 'origen' => $origen]);

        return $id;
    }

    public function test_unifying_joins_the_alcance_politico_of_both_fichas_without_repeats_or_orphans(): void
    {
        [$x, $y, $z, $w] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $a = $this->lider(['nombre' => 'Ana Duplicada Uno', 'cedula' => '9001', 'telefono' => '3001112222']);
        $b = $this->lider(['nombre' => 'Ana Duplicada']);
        // A has alcance X and Y (marked) and Z as an informative Electo row; B has Y and Z marked and W.
        $this->alcanceRow($a, $x, true);
        $this->alcanceRow($a, $y, true);
        $this->alcanceRow($a, $z, false, 'electo');
        $this->alcanceRow($b, $y, true);
        $this->alcanceRow($b, $z, true);
        $this->alcanceRow($b, $w, true);

        $merged = app(MergeLideres::class)->handle($a, $b);

        $rows = DB::table('lider_municipios_influencia')->where('lider_id', $merged->id)->get()->keyBy('geographic_unit_id');
        $esperado = [$w, $x, $y, $z];
        sort($esperado);
        $this->assertSame($esperado, $rows->keys()->sort()->values()->all(), 'X, Y, Z and W once each');
        $this->assertTrue($rows->every(fn ($r) => (bool) $r->alcance_politico), 'Z: the mark of the ficha that went wins over the Electo row');
        $this->assertSame(4, DB::table('lider_municipios_influencia')->count(), 'no row left on the ficha that disappeared');
        $this->assertDatabaseMissing('lider_municipios_influencia', ['lider_id' => $merged->id === $a ? $b : $a]);
    }

    public function test_an_alcance_that_equals_the_final_origin_is_dropped_on_unify_but_an_electo_row_stays_informative(): void
    {
        $other = (string) Str::uuid();
        $edited = $this->lider(['nombre' => 'Carlos Duplicado Completo', 'cedula' => '9002', 'telefono' => '3003334444']);
        $dup = $this->lider(['nombre' => 'Carlos Duplicado', 'geographic_unit_id' => $other, 'municipio' => 'Otro']);
        $this->alcanceRow($dup, $this->municipio, true); // the duplicate lived in «Otro» with alcance in the edited one's municipio
        $electo = $this->alcanceRow($dup, (string) Str::uuid(), false, 'electo');

        $merged = app(MergeLideres::class)->handle($edited, $dup);

        $this->assertSame($this->municipio, $merged->geographic_unit_id);
        $this->assertDatabaseMissing('lider_municipios_influencia', ['geographic_unit_id' => $this->municipio, 'alcance_politico' => true]);
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $electo, 'lider_id' => $merged->id, 'alcance_politico' => false, 'origen' => 'electo']);
    }
}
