import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { CARGOS_2027, URL_VISTA_2027, esVista2027 } from '@/lib/vista2027';

describe('vista 2027', () => {
    it('los cargos coinciden con CargoCategorySeeder (detecta deriva)', () => {
        const seeder = readFileSync('database/seeders/CargoCategorySeeder.php', 'utf8');
        for (const cargo of CARGOS_2027) expect(seeder).toContain(`'name' => '${cargo}'`);
    });

    it('la URL del ítem es la del Mapa con los cargos 2027 y es vista 2027', () => {
        expect(URL_VISTA_2027.startsWith('/mapa-politico?cargo=')).toBe(true);
        expect(decodeURIComponent(URL_VISTA_2027.split('cargo=')[1]).split(',')).toEqual(CARGOS_2027);
        expect(esVista2027(URL_VISTA_2027)).toBe(true);
    });

    it.each([
        ['/mapa-politico', false],
        ['/mapa-politico?cargo=', false],
        ['/mapa-politico?cargo=Líder', false],
        ['/mapa-politico?cargo=Líder,Candidato Alcaldía 2027', false],
        ['/mapa-politico?cargo=Candidato%20Alcaldia%202027', true],
        ['/mapa-politico?cargo=candidato alcaldia 2027,CANDIDATO CONCEJO 2027', true],
        ['/mapa-politico?municipio=x&cargo=Candidato Directorio 2027', true],
        ['/votantes?cargo=Candidato Alcaldía 2027', false],
        ['/mapa-politico/otra?cargo=Candidato Alcaldía 2027', false],
        ['/mapa-politico?cargo=Candidato Edil 2027', true],
        [undefined, false],
    ])('esVista2027(%s) = %s', (url, esperado) => {
        expect(esVista2027(url)).toBe(esperado);
    });
});

describe('Vista 2027: todos los cargos 2027 del catálogo', () => {
    it('incluye exactamente los cargos «… 2027» del seeder, sin dejar ninguno fuera', async () => {
        const { readFileSync } = await import('node:fs');
        const seeder = readFileSync('database/seeders/CargoCategorySeeder.php', 'utf8');
        const delSeeder = [...seeder.matchAll(/'name' => '([^']*2027)'/g)].map(m => m[1]).sort();
        expect([...CARGOS_2027].sort()).toEqual(delSeeder);
    });
});
