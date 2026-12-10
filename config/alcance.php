<?php

// Alcance político (docs/alcance-politico.md). Interruptor lógico: en false las listas, filtros y fichas vuelven a
// mirar solo el municipio de origen y el PUT de alcance responde 503, sin tocar los datos ni la migración.
return [
    'activo' => (bool) env('ALCANCE_POLITICO_ACTIVO', true),
];
