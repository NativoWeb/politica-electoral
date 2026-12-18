<?php

// Módulo Ayudas (docs/ayudas.md).
return [

    // Most ayudas the PDF of the list admits (GET /ayudas/exportar?formato=pdf). DomPDF keeps every cell in memory: over this
    // the request is refused with 422 and the Excel is the way to get them all. Lowered in the tests to try the refusal.
    'pdf_max' => (int) env('AYUDAS_PDF_MAX', 2000),

];
