import { describe, it, expect, afterEach } from 'vitest';
import { render, screen, cleanup, within } from '@testing-library/react';
import Cupos2027 from '@/Components/Cupos2027';
import { estadoCupos, esProvisional } from '@/lib/vista2027';

const linea = (extra) => ({ clave: 'concejo', etiqueta: 'Concejo', unidad: 'candidatos', cupos: 18, tenemos: 5, faltan: 13, excedido: 0, ...extra });
const resumen = (lineas, extra = {}) => ({
    alcance: { tipo: 'departamento', nombre: 'Santander' },
    fuente: 'Cupos provisionales según Elecciones territoriales 2023',
    lineas,
    ...extra,
});
const sinTopes = [
    { clave: 'edil', etiqueta: 'Edil', unidad: 'candidatos', cupos: null, tenemos: 4, faltan: null, excedido: 0 },
    { clave: 'directorio', etiqueta: 'Directorio', unidad: 'candidatos', cupos: null, tenemos: 1, faltan: null, excedido: 0 },
];
const tarjeta = (clave) => document.querySelector(`[data-linea="${clave}"]`);

afterEach(cleanup);

describe('Cupos 2027', () => {
    it('5 de 18: «Tenemos 5 de 18», «Faltan 13» y el anillo con su texto alternativo', () => {
        render(<Cupos2027 resumen={resumen([linea()])} />);
        const t = tarjeta('concejo');
        expect(within(t).getByText('Tenemos 5 de 18')).toBeInTheDocument();
        expect(within(t).getByText('Faltan 13')).toBeInTheDocument();
        expect(within(t).getByRole('img', { name: 'Concejo: 5 de 18 cupos, faltan 13' })).toBeInTheDocument();
        expect(screen.getByRole('region', { name: 'Cupos 2027' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Cupos 2027 · Santander' })).toBeInTheDocument();
        expect(screen.getByText('Cuántos de los cupos tenemos cubiertos con candidatos')).toBeInTheDocument();
    });

    it('completo y excedido', () => {
        render(<Cupos2027 resumen={resumen([linea({ tenemos: 18, faltan: 0 }), linea({ clave: 'asamblea', etiqueta: 'Asamblea', ambito: 'departamento', cupos: 10, tenemos: 12, faltan: 0, excedido: 2 })])} />);
        expect(within(tarjeta('concejo')).getByText('Completo')).toBeInTheDocument();
        expect(within(tarjeta('asamblea')).getByText('Excede en 2')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Asamblea (departamento)' })).toBeInTheDocument();
    });

    it('Alcaldías se lee en municipios y muestra cuántos candidatos hay', () => {
        render(<Cupos2027 resumen={resumen([linea({ clave: 'alcaldia', etiqueta: 'Alcaldías', unidad: 'municipios', cupos: 87, tenemos: 36, faltan: 51, candidatos: 40 })])} />);
        const t = tarjeta('alcaldia');
        expect(within(t).getByText('Municipios con candidato: 36 de 87')).toBeInTheDocument();
        // «Faltan 51» only once: in the chip.
        expect(within(t).getAllByText(/faltan 51/i)).toHaveLength(1);
        expect(within(t).getByText('Faltan 51')).toBeInTheDocument();
        expect(within(t).getByText('40 candidatos')).toBeInTheDocument();
        expect(within(t).getByRole('img', { name: 'Alcaldías: 36 de 87 municipios con candidato, faltan 51' })).toBeInTheDocument();
    });

    it('Edil y Directorio sin cupos: solo candidatos y «Sin tope definido», sin tarjeta', () => {
        render(<Cupos2027 resumen={resumen([linea(), ...sinTopes])} />);
        const fila = screen.getByRole('list', { name: 'Cargos sin tope' });
        expect(within(fila).getByText('4 candidatos')).toBeInTheDocument();
        expect(within(fila).getByText('1 candidato')).toBeInTheDocument();
        expect(within(fila).getAllByText('Sin tope definido')).toHaveLength(2);
        expect(tarjeta('edil')).toBeNull();
    });

    it('la nota usa la fuente tal cual la manda el servidor y marca «Provisional» solo si lo es', () => {
        const { unmount } = render(<Cupos2027 resumen={resumen([linea()])} />);
        expect(screen.getByText(/Cupos provisionales según Elecciones territoriales 2023\. Se actualiza con los candidatos 2027 y los filtros de territorio\./)).toBeInTheDocument();
        expect(screen.getByText('Provisional')).toBeInTheDocument();
        unmount();

        render(<Cupos2027 resumen={resumen([linea()], { fuente: 'Cupos oficiales según Resolución 123' })} />);
        expect(screen.getByText(/Cupos oficiales según Resolución 123\. Se actualiza/)).toBeInTheDocument();
        expect(screen.queryByText('Provisional')).not.toBeInTheDocument();
    });

    it('`provisional` del servidor manda: true -> «Provisional»; false -> «Oficial» y sin aviso de municipios sin dato', () => {
        const fuente = 'Cupos de concejo: oficiales (periodo 2024-2027). Alcaldías y Asamblea: según Elecciones territoriales 2023';
        const { unmount } = render(<Cupos2027 resumen={resumen([linea()], { fuente, provisional: false, incompletos: 0 })} />);
        expect(screen.getByText('Oficial')).toBeInTheDocument();
        expect(screen.queryByText('Provisional')).not.toBeInTheDocument();
        expect(screen.getByText(/Cupos de concejo: oficiales \(periodo 2024-2027\)\. Alcaldías y Asamblea: según Elecciones territoriales 2023\. Se actualiza/)).toBeInTheDocument();
        expect(screen.queryByText(/sin dato de cupos/)).not.toBeInTheDocument();
        unmount();

        // The flag wins over the text: a «provisional» word in `fuente` does not matter when the server says it is official.
        const u = render(<Cupos2027 resumen={resumen([linea()], { provisional: false })} />);
        expect(screen.queryByText('Provisional')).not.toBeInTheDocument();
        u.unmount();

        render(<Cupos2027 resumen={resumen([linea()], { fuente: 'Cupos oficiales', provisional: true })} />);
        expect(screen.getByText('Provisional')).toBeInTheDocument();
        expect(screen.queryByText('Oficial')).not.toBeInTheDocument();
    });

    it('incompletos: avisa cuántos municipios no tienen dato de cupos', () => {
        render(<Cupos2027 resumen={resumen([linea()], { incompletos: 3 })} />);
        expect(screen.getByText(/3 municipios sin dato de cupos/)).toBeInTheDocument();
    });

    it('sin candidatos: lo dice y los cupos siguen visibles', () => {
        render(<Cupos2027 resumen={resumen([linea({ tenemos: 0, faltan: 18 }), ...sinTopes.map(l => ({ ...l, tenemos: 0 }))])} />);
        expect(screen.getByRole('status')).toHaveTextContent('Aún no hay candidatos 2027 en este territorio.');
        expect(within(tarjeta('concejo')).getByText('Tenemos 0 de 18')).toBeInTheDocument();
        expect(within(tarjeta('concejo')).getByText('Faltan 18')).toBeInTheDocument();
    });

    it('resumen null no pinta nada', () => {
        const { container } = render(<Cupos2027 resumen={null} />);
        expect(container).toBeEmptyDOMElement();
    });

    it('helpers: estados y provisional', () => {
        expect(estadoCupos(linea()).tipo).toBe('faltan');
        expect(estadoCupos(linea({ tenemos: 18, faltan: 0 })).tipo).toBe('completo');
        expect(estadoCupos(linea({ tenemos: 20, faltan: 0, excedido: 2 })).chip).toBe('Excede en 2');
        expect(estadoCupos(linea({ cupos: null })).tipo).toBe('sinTope');
        expect(esProvisional('Cupos provisionales según X')).toBe(true);
        expect(esProvisional('Cupos oficiales')).toBe(false);
    });

    it.each([0, 4])('sin_dato con %i candidatos: «Sin dato de cupos», sin anillo ni «de 0», nunca Completo/Excede', (tenemos) => {
        render(<Cupos2027 resumen={resumen([linea({ cupos: null, faltan: null, excedido: 0, sin_dato: true, tenemos })])} />);
        const t = tarjeta('concejo');
        expect(within(t).getByText('Sin dato de cupos')).toBeInTheDocument();
        expect(within(t).getByText(tenemos === 1 ? '1 candidato' : `${tenemos} candidatos`)).toBeInTheDocument();
        expect(within(t).queryByRole('img')).not.toBeInTheDocument();
        expect(t).not.toHaveTextContent(/de 0|Completo|Excede|Faltan|%/);
    });

    it('cupos 0 (aunque no venga sin_dato) se lee como sin dato, no como «Completo» ni «Excede en 4»', () => {
        render(<Cupos2027 resumen={resumen([linea({ cupos: 0, faltan: 0, excedido: 4, tenemos: 4 })])} />);
        expect(tarjeta('concejo')).not.toHaveTextContent(/Completo|Excede|de 0/);
        expect(within(tarjeta('concejo')).getByText('Sin dato de cupos')).toBeInTheDocument();
    });

    it('Alcaldías con sin_dato (alcance sin municipios) dice «Sin dato de cupos»', () => {
        render(<Cupos2027 resumen={resumen([linea({ clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: null, faltan: null, sin_dato: true, tenemos: 0, candidatos: 0 })])} />);
        expect(within(tarjeta('alcaldia')).getByText('Sin dato de cupos')).toBeInTheDocument();
    });

    it('parcial (Asamblea con territorio limitado): «Tenemos 3 en tu territorio», cupos del departamento, chip neutro, sin Faltan/Completo/Excede', () => {
        render(<Cupos2027 resumen={resumen([linea({ clave: 'asamblea', etiqueta: 'Asamblea', ambito: 'departamento', cupos: 16, tenemos: 3, faltan: null, excedido: 0, parcial: true })])} />);
        const t = tarjeta('asamblea');
        expect(within(t).getByText('Tenemos 3 en tu territorio')).toBeInTheDocument();
        expect(within(t).getByText('Cupos del departamento: 16')).toBeInTheDocument();
        expect(within(t).getByText('Solo tu territorio')).toBeInTheDocument();
        expect(within(t).getByRole('img', { name: 'Asamblea: 3 candidatos en tu territorio; cupos del departamento 16' })).toBeInTheDocument();
        expect(t).not.toHaveTextContent(/Faltan|Completo|Excede|de 16|%/);
    });

    it('«Completo»/«Excede» solo con cupos > 0 y sin parcial ni sin_dato', () => {
        expect(estadoCupos(linea({ tenemos: 18, faltan: 0 })).tipo).toBe('completo');
        expect(estadoCupos(linea({ tenemos: 20, excedido: 2, faltan: 0 })).tipo).toBe('excede');
        for (const extra of [{ cupos: 0, tenemos: 0, faltan: 0 }, { cupos: 0, tenemos: 4, excedido: 4, faltan: 0 }, { sin_dato: true, cupos: null, faltan: null, tenemos: 4 }, { parcial: true, faltan: null, tenemos: 30, excedido: 0 }]) {
            expect(['completo', 'excede']).not.toContain(estadoCupos(linea(extra)).tipo);
        }
    });

    it('sin_cupo_candidatos: aviso con singular/plural, M municipios si hay incompletos y «Tenemos X de Y» no cambia', () => {
        const { unmount } = render(<Cupos2027 resumen={resumen([linea({ sin_cupo_candidatos: 4 })], { incompletos: 2 })} />);
        const t = tarjeta('concejo');
        expect(within(t).getByText('Tenemos 5 de 18')).toBeInTheDocument();
        expect(within(t).getByText('Además hay 4 candidatos en 2 municipios sin dato de cupos (no se cuentan arriba).')).toBeInTheDocument();
        unmount();

        const u = render(<Cupos2027 resumen={resumen([linea({ sin_cupo_candidatos: 1 })], { incompletos: 1 })} />);
        expect(within(tarjeta('concejo')).getByText('Además hay 1 candidato en 1 municipio sin dato de cupos (no se cuentan arriba).')).toBeInTheDocument();
        u.unmount();

        render(<Cupos2027 resumen={resumen([linea({ sin_cupo_candidatos: 3 })])} />);
        expect(within(tarjeta('concejo')).getByText('Además hay 3 candidatos sin dato de cupos (no se cuentan arriba).')).toBeInTheDocument();
    });

    it('sin sin_cupo_candidatos no hay aviso', () => {
        render(<Cupos2027 resumen={resumen([linea({ sin_cupo_candidatos: 0 })])} />);
        expect(screen.queryByText(/Además hay/)).not.toBeInTheDocument();
    });

    it('concordancia: 1 candidato, 1 de 1 municipio, Falta 1', () => {
        render(<Cupos2027 resumen={resumen([
            linea({ clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: 1, tenemos: 1, faltan: 0, candidatos: 1 }),
            linea({ clave: 'asamblea', etiqueta: 'Asamblea', cupos: 16, tenemos: 1, faltan: null, parcial: true }),
            linea({ clave: 'concejo', cupos: 3, tenemos: 2, faltan: 1 }),
        ])} />);
        expect(within(tarjeta('alcaldia')).getByRole('img', { name: 'Alcaldías: 1 de 1 municipio con candidato, completo' })).toBeInTheDocument();
        expect(within(tarjeta('alcaldia')).getByText('Municipio con candidato: 1 de 1')).toBeInTheDocument();
        expect(within(tarjeta('alcaldia')).getByText('1 candidato')).toBeInTheDocument();
        expect(within(tarjeta('asamblea')).getByRole('img', { name: 'Asamblea: 1 candidato en tu territorio; cupos del departamento 16' })).toBeInTheDocument();
        expect(within(tarjeta('concejo')).getByText('Falta 1')).toBeInTheDocument();
    });

    it('el pie usa un color con contraste AA (ink-soft), no ink-faint', () => {
        render(<Cupos2027 resumen={resumen([linea()])} />);
        const pie = screen.getByText(/Se actualiza con los candidatos 2027/);
        expect(pie.className).toContain('--color-ink-soft');
        expect(pie.className).not.toContain('ink-faint');
    });
});

describe('Cupos 2027: tarjetas compactas en una fila desde md', () => {
    const tres = () => resumen([
        linea({ clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: 87, tenemos: 1, faltan: 86, candidatos: 1 }),
        linea(),
        linea({ clave: 'asamblea', etiqueta: 'Asamblea', ambito: 'departamento', cupos: 16, tenemos: 3, faltan: 13 }),
    ]);
    const lista = () => tarjeta('concejo').parentElement;

    it('tres tarjetas van en una fila de 3 columnas desde md y apiladas en celular', () => {
        render(<Cupos2027 resumen={tres()} />);
        expect(lista().className).toContain('grid-cols-1');
        expect(lista().className).toContain('md:grid-cols-3');
        expect(lista().className).not.toContain('lg:grid-cols-3');
    });

    it('con menos tarjetas usa solo las columnas que hacen falta', () => {
        render(<Cupos2027 resumen={resumen([linea()])} />);
        expect(lista().className).toContain('md:grid-cols-1');
        expect(lista().className).not.toContain('md:grid-cols-3');
    });

    it('la tarjeta es compacta: relleno chico, anillo de 52 px con su texto alternativo, frase fluida y barra fina', () => {
        render(<Cupos2027 resumen={tres()} />);
        const t = tarjeta('concejo');
        expect(t.className).toContain('p-2.5');
        expect(t.className).toContain('min-w-0');
        const anillo = within(t).getByRole('img', { name: 'Concejo: 5 de 18 cupos, faltan 13' });
        expect(anillo.querySelector('svg').getAttribute('width')).toBe('52');
        expect(within(t).getByText('Tenemos 5 de 18').className).toContain('text-[clamp(15px,1.8vw,17px)]');
        expect(t.querySelector('[class*="h-1.5"]')).toBeTruthy();
        expect(within(t).getByText('Faltan 13')).toBeInTheDocument();
    });

    it('la nota de sin dato de cupos no se pierde', () => {
        render(<Cupos2027 resumen={resumen([linea({ sin_cupo_candidatos: 9 })], { incompletos: 13 })} />);
        expect(within(tarjeta('concejo')).getByText(/Además hay 9 candidatos en 13 municipios sin dato de cupos/)).toBeInTheDocument();
    });
});
