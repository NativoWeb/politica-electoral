<?php

// Umbrales de la carga de líderes desde Excel (lideres:importar-excel, docs/carga-lideres-excel.md).
return [
    // Cargo que se agrega a las fichas (lista separada por comas en lideres.cargo).
    'cargo' => 'Líder',

    // Un cumpleaños solo se acepta si el año está en este rango y la persona tiene al menos la edad mínima hoy.
    // Un año igual o posterior a anio_captura es casi seguro la fecha en que se tomó el dato, no un nacimiento.
    'anio_minimo' => 1920,
    'anio_captura' => 2020,
    'edad_minima' => 14,

    // Operaciones por transacción al aplicar (una falla deshace solo ese lote).
    'lote' => 500,
];
