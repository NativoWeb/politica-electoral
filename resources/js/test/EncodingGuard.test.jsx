import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

// A file saved with a BOM or double-encoded UTF-8 shows «ProfesiÃ³n» on screen (it happened in the Navidad commit).
const FILES = [
    'resources/js/Pages/Admin/WhatsApp.jsx',
    'resources/js/Pages/Admin/WhatsAppTemplates.jsx',
    'app/Http/Controllers/Admin/WhatsAppController.php',
    'routes/web.php',
];

// «Ã» / «Â» followed by what the second encoding leaves behind, «â€» (a mangled quote or dash) and the replacement char.
const MOJIBAKE = /[ÃÂ][\u0080-¿ŒœŠšŸŽžƒˆ˜–—‘-„†-•…‰‹›€™]|â€|�/;

const read = (file) => readFileSync(join(process.cwd(), file));

describe('codificación de los archivos de WhatsApp', () => {
    for (const file of FILES) {
        it(`${file} es UTF-8 sin BOM`, () => {
            const bytes = read(file);
            expect(bytes.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf]))).toBe(false);
            expect(new TextDecoder('utf-8', { fatal: true }).decode(bytes)).toBeTypeOf('string');
        });

        it(`${file} no tiene doble codificación`, () => {
            const bad = read(file)
                .toString('utf8')
                .split('\n')
                .map((line, i) => [i + 1, line])
                .filter(([, line]) => MOJIBAKE.test(line))
                .map(([n, line]) => `${n}: ${line.trim().slice(0, 80)}`);

            expect(bad).toEqual([]);
        });

        it(`${file} conserva los finales de línea LF`, () => {
            expect(read(file).includes(Buffer.from('\r\n'))).toBe(false);
        });
    }

    it('detecta el texto mal codificado que protege', () => {
        for (const sample of ['ProfesiÃ³n', 'EnvÃ­o en progreso', 'LeÃ­do', 'cumpleaÃ±os', 'â€œhola', 'a�b']) {
            expect(MOJIBAKE.test(sample)).toBe(true);
        }
        for (const ok of ['Profesión', 'Envío en progreso', 'Leído', 'cumpleaños', 'teléfono', 'Número celular']) {
            expect(MOJIBAKE.test(ok)).toBe(false);
        }
    });

    it('los textos conocidos de la pantalla siguen escritos con sus acentos', () => {
        const screen = read('resources/js/Pages/Admin/WhatsApp.jsx').toString('utf8');
        for (const text of ['Envío en progreso', 'cumpleaños', 'Leído', 'Profesión', 'teléfono', 'Número celular', 'ENVÍOS DE WHATSAPP']) {
            expect(screen).toContain(text);
        }
    });
});
