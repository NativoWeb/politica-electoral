<?php

// Business values of the Campañas electorales module (docs/campanas-electorales.md). The on/off switch and beta users
// live in config/features.php.
return [

    // DANE code of the departamento whose municipios a campaign covers.
    'departamento_codigo' => '68',

    // How the goals are suggested: defaults of a new campaign and the range each campaign may use.
    'factores' => [
        'factor_votos' => ['defecto' => 1.10, 'min' => 0.50, 'max' => 3.00],
        'factor_registro' => ['defecto' => 1.00, 'min' => 0.10, 'max' => 3.00],
        'votos_por_lider' => ['defecto' => 50, 'min' => 5, 'max' => 1000],
    ],

    'anio' => ['min' => 2024, 'max' => 2040, 'defecto' => 2027],

    'meta_max' => 10_000_000,

    // Goals saved in one PUT /metas.
    'lote_max' => 300,

    'importacion' => ['max_kb' => 2048, 'max_filas' => 2000],

    'listado_max' => 200,

    'historial_max' => 100,

    'candidatos_max' => 20,

    // Parties a campaign may mark (coalitions).
    'partidos_max' => 20,

    // Elecciones de referencia (ADR-F6): how many per campaign, the years they may be of, and the fuente of the
    // puestos de votación the team adds to the common list.
    'referencias' => [
        'max' => 10,
        'anio' => ['min' => 2000, 'max' => 2040],
        'fuente_puesto' => 'digitado campañas',
        'avisos_max' => 200,
    ],

    // Tablero (Fase 5): how progress is measured and shown.
    'tablero' => [
        'peso_votantes' => 0.6,
        'peso_lideres' => 0.4,
        // Counts from 1 to k-1 go out as null ("menos de 5") in the breakdowns and weeks.
        'k' => 5,
        // Share of a municipio's fichas with a comuna below which its comunas are "insuficiente".
        'cobertura_comuna_min' => 0.30,
        'ranking' => ['top' => 5, 'min_votantes_meta' => 20, 'min_lideres_meta' => 3, 'una_lista_max' => 10],
        // Confirmados por semana (Fase C): from the Monday of the first confirmation, in this zone.
        'evolucion' => ['semanas_defecto' => 26, 'zona' => 'America/Bogota'],
        // A territory with fewer fichas has no weekly chart.
        'pocos_registros' => 50,
        // Mapa «% de los que votaron» (R3): registered fichas over those who voted in the principal reference, in 5
        // tramos with these 4 cuts (%): under 5, 5 to 9, 10 to 14, 15 to 19, 20 or more.
        'votaron_tramos' => [5, 10, 15, 20],
        'cache_minutos' => 5,
        'actualizar_por_minuto' => 6,
    ],
];
