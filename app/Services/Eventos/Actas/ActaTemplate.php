<?php

namespace App\Services\Eventos\Actas;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Excel template of an acta (read back by ActaSheetReader): "Acta" (Campo | Valor), "Participantes", "Compromisos"
// and "Instrucciones" with a fictitious example. The data sheets carry no example rows, so nothing fake is loaded.
// The «Municipio» of a compromiso is a drop-down list of the municipios the user may choose, kept in a hidden sheet.
class ActaTemplate
{
    public const CAMPOS = [
        'Título', 'Fecha', 'Hora de inicio', 'Hora de fin', 'Municipio', 'Lugar', 'Objetivo / tema',
        'Orden del día', 'Desarrollo', 'Conclusiones', 'Cierre',
    ];

    public const PARTICIPANTES = ['Nombre', 'Cédula', 'Teléfono', 'Municipio', 'Perfil / cargo'];

    public const COMPROMISOS = ['Municipio', 'Descripción', 'Responsable', 'Teléfono del responsable', 'Fecha límite', 'Recordar el'];

    private const ROWS = 300;

    public const MUNICIPIOS_SHEET = 'Municipios';

    // $municipios: the names offered in the «Municipio» column of «Compromisos» (none: no list).
    public function build(array $municipios = []): string
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Inteligencia Electoral')->setTitle('Plantilla de acta de reunión');

        $acta = $book->getActiveSheet()->setTitle('Acta');
        $this->headers($acta, ['Campo', 'Valor'], ['A' => 22, 'B' => 90]);
        foreach (self::CAMPOS as $i => $campo) {
            $acta->setCellValueExplicit('A'.($i + 2), $campo, DataType::TYPE_STRING);
            $acta->getStyle('A'.($i + 2))->getFont()->setBold(true);
        }
        $acta->getStyle('B2:B'.(count(self::CAMPOS) + 30))->getAlignment()->setWrapText(true)->setVertical('top');
        $acta->getStyle('B'.(array_search('Fecha', self::CAMPOS, true) + 2))->getNumberFormat()->setFormatCode('dd/mm/yyyy');

        $participantes = $book->createSheet()->setTitle('Participantes');
        $this->headers($participantes, self::PARTICIPANTES, ['A' => 34, 'B' => 16, 'C' => 16, 'D' => 20, 'E' => 30]);
        $participantes->getStyle('B2:C'.(self::ROWS + 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $compromisos = $book->createSheet()->setTitle('Compromisos');
        $this->headers($compromisos, self::COMPROMISOS, ['A' => 24, 'B' => 50, 'C' => 30, 'D' => 22, 'E' => 15, 'F' => 15]);
        $compromisos->getStyle('D2:D'.(self::ROWS + 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $compromisos->getStyle('E2:F'.(self::ROWS + 1))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $compromisos->getStyle('A2:C'.(self::ROWS + 1))->getAlignment()->setWrapText(true)->setVertical('top');

        $this->instructions($book);
        $this->municipios($book, $compromisos, array_values(array_unique(array_filter(array_map('strval', $municipios), 'strlen'))));
        $book->setActiveSheetIndex(0);

        ob_start();
        (new Xlsx($book))->save('php://output');
        $content = ob_get_clean();
        $book->disconnectWorksheets();

        return $content;
    }

    // The names in a hidden sheet (a list longer than 255 characters cannot go inside the validation) and the
    // drop-down in the «Municipio» column. Another value is allowed after a warning: the reading reports it.
    private function municipios(Spreadsheet $book, Worksheet $compromisos, array $names): void
    {
        if ($names === []) {
            return;
        }
        $sheet = $book->createSheet()->setTitle(self::MUNICIPIOS_SHEET);
        foreach ($names as $i => $name) {
            $sheet->setCellValueExplicit('A'.($i + 1), $name, DataType::TYPE_STRING);
        }
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        $validation = (new DataValidation)
            ->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_WARNING)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Municipio')
            ->setError('Ese municipio no está en la lista. Elija uno de la lista o déjelo vacío.')
            ->setShowInputMessage(true)
            ->setPromptTitle('Municipio')
            ->setPrompt('Elija el municipio del compromiso (opcional).')
            ->setFormula1("'".self::MUNICIPIOS_SHEET."'!\$A\$1:\$A\$".count($names));
        $compromisos->setDataValidation('A2:A'.(self::ROWS + 1), $validation);
    }

    private function headers(Worksheet $sheet, array $headers, array $widths): void
    {
        $sheet->fromArray($headers, null, 'A1');
        $last = chr(ord('A') + count($headers) - 1);
        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 12],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '003B71']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function instructions(Spreadsheet $book): void
    {
        $sheet = $book->createSheet()->setTitle('Instrucciones');
        $sheet->getColumnDimension('A')->setWidth(110);

        $lines = [
            ['Plantilla de acta de reunión', 'title'],
            ['', null],
            ['Cómo llenarla', 'heading'],
            ['1. Hoja «Acta»: escriba cada dato en la columna «Valor», al lado de su campo. No cambie los nombres de la columna «Campo» ni de las hojas.', null],
            ['2. La fecha va como DD/MM/AAAA (por ejemplo 08/11/2026) y las horas como HH:MM (por ejemplo 10:45 o 3:30 p. m.).', null],
            ['3. «Orden del día»: un punto por línea dentro de la celda (Alt + Enter para cambiar de línea), o repita la fila «Orden del día» una vez por punto.', null],
            ['4. «Desarrollo»: repita la fila «Desarrollo» una vez por cada punto del orden del día, en el mismo orden. «Conclusiones» queda como un punto más del desarrollo.', null],
            ['5. Hoja «Participantes»: una persona por fila. Solo el nombre es obligatorio; con la cédula o el celular el sistema le pregunta si ya está en la plataforma.', null],
            ['6. Hoja «Compromisos»: un compromiso por fila. Si tiene varios responsables, escriba uno por línea (o separados por «;») y sus teléfonos en el mismo orden.', null],
            ['7. Columna «Municipio» de «Compromisos»: elija de la lista el municipio al que corresponde el compromiso (útil cuando en la reunión hubo varios municipios). Puede dejarla vacía. Si escribe un municipio que el sistema no reconoce, se lo avisa al subir el archivo y ese compromiso queda sin municipio.', null],
            ['8. Al subir el archivo el formulario se llena solo: revise todo antes de guardar. Nada se guarda hasta que usted pulse «Guardar borrador».', null],
            ['', null],
            ['Ejemplo (ficticio)', 'heading'],
            ['Acta → Título: REUNIÓN DE PRUEBA VEREDA EJEMPLO · Fecha: 08/11/2026 · Hora de inicio: 10:00 · Lugar: Salón comunal', null],
            ['Participantes → Nombre: Persona De Ejemplo · Cédula: 1234567 · Teléfono: 3000000000 · Municipio: Bucaramanga · Perfil / cargo: Presidente JAC', null],
            ['Compromisos → Municipio: Bucaramanga · Descripción: Enviar el listado de necesidades · Responsable: Persona De Ejemplo · Fecha límite: 30/11/2026 · Recordar el: 25/11/2026', null],
        ];

        foreach ($lines as $i => [$text, $style]) {
            $cell = 'A'.($i + 1);
            $sheet->setCellValueExplicit($cell, $text, DataType::TYPE_STRING);
            $font = $sheet->getStyle($cell)->getFont();
            $sheet->getStyle($cell)->getAlignment()->setWrapText(true)->setVertical('top');
            match ($style) {
                'title' => $font->setBold(true)->setSize(15)->getColor()->setRGB('003B71'),
                'heading' => $font->setBold(true)->setSize(13),
                default => null,
            };
        }
    }
}
