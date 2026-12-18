<?php

namespace Tests\Unit;

use App\Support\Configuracion\NombreCatalogo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The single definition of «same name» for the lists of Ayudas (docs/ayudas.md).
class AyudaNombreCatalogoTest extends TestCase
{
    public static function canonicos(): array
    {
        return [
            'plain' => ['Policía Nacional', 'policia nacional'],
            'no accent' => ['Policia nacional', 'policia nacional'],
            'spaces and dot' => [' POLICÍA   NACIONAL. ', 'policia nacional'],
            'tabs and nbsp' => ["Policía\t\u{00A0}Nacional", 'policia nacional'],
            'seeded with de' => ['Gobernación de Santander', 'gobernacion de santander'],
            'lower no accent' => ['gobernacion de santander', 'gobernacion de santander'],
            'enye' => ['Año', 'ano'],
            'enye upper' => ['AÑO', 'ano'],
            'diaeresis' => ['Pingüino', 'pinguino'],
            'NFD a' => ["Ana\u{0301}", 'ana'],
            'NFC a' => ["An\u{00E1}", 'ana'],
            'NFD enye' => ["Pen\u{0303}a", 'pena'],
            'NFC enye' => ["Pe\u{00F1}a", 'pena'],
            'colon' => ['Salud: traslado o atención', 'salud traslado o atencion'],
            'slash and hyphen' => ['Hospital/clínica - norte', 'hospital clinica norte'],
            'dots inside' => ['E.S.E. Hospital', 'ese hospital'],
            'apostrophe' => ["O'Brien", 'obrien'],
            'curly apostrophe' => ['O’Brien', 'obrien'],
            'digits kept' => ['Hospital 2 de Mayo', 'hospital 2 de mayo'],
            'otra' => ['Otra', 'otra'],
            'otro' => ['OTRO', 'otra'],
            'otras' => ['otras.', 'otra'],
            'otros' => [' Otros ', 'otra'],
            'otro hospital is not otra' => ['Otro hospital', 'otro hospital'],
            'emoji alone' => ['😀😀', ''],
            'symbols alone' => ['!!! ??? ###', ''],
            'only spaces' => ["   \t ", ''],
            'emoji between words' => ['Hospital 😀 Norte', 'hospital norte'],
        ];
    }

    #[DataProvider('canonicos')]
    public function test_canonical_form(string $input, string $expected): void
    {
        $this->assertSame($expected, NombreCatalogo::canonico($input));
    }

    public function test_nfc_and_nfd_of_the_same_text_are_the_same_name(): void
    {
        $this->assertSame(NombreCatalogo::canonico("Educaci\u{00F3}n: ubicaci\u{00F3}n docente"), NombreCatalogo::canonico("Educacio\u{0301}n: ubicacio\u{0301}n docente"));
    }

    public function test_the_label_keeps_accents_and_capitals_and_only_trims_and_collapses_spaces(): void
    {
        $this->assertSame('Policía Nacional', NombreCatalogo::etiqueta("  Policía \t\u{00A0} Nacional \n"));
        $this->assertSame('Médico o GESTOR', NombreCatalogo::etiqueta("  Médico   o\tGESTOR "));
    }

    public function test_reserved_names(): void
    {
        foreach (['Otra', 'otro', 'OTRAS', 'Otros.'] as $nombre) {
            $this->assertTrue(NombreCatalogo::esOtra($nombre), $nombre);
        }
        $this->assertFalse(NombreCatalogo::esOtra('Otro hospital'));
        $this->assertTrue(NombreCatalogo::esVacio('Aún no se sabe'));
        $this->assertTrue(NombreCatalogo::esVacio(' AUN  NO SE SABE. '));
        $this->assertFalse(NombreCatalogo::esVacio('Aún no se sabe quién'));
    }
}
