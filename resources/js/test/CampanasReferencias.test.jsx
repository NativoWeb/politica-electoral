// Lives outside Pages/: app.jsx bundles every Pages/**/*.jsx file into the app.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, within } from '@testing-library/react';

const { page, mockRouter } = vi.hoisted(() => ({
    page: { props: {}, url: '/campanas-electorales/e1' },
    mockRouter: { on: vi.fn(() => () => {}), visit: vi.fn(), get: vi.fn(), reload: vi.fn() },
}));

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, prefetch: _p, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => page,
    router: mockRouter,
}));

import Referencia from '@/Pages/CampanasElectorales/Referencia';
import Detalle from '@/Pages/CampanasElectorales/Detalle';
import { TEXTO_SALIR } from '@/lib/campanas';
import {
    borradorPantalla, cambiosPantalla, conCambio, erroresDeDatos, erroresFila, guiaPuestos, habilitadosAuto, normalizarPantalla, sumasPantalla, textoProgreso,
    textoSuma,
} from '@/lib/referencias';

function json(body, status = 200) {
    return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}
const llamadas = (metodo, parte) => globalThis.fetch.mock.calls.filter(([u, o = {}]) => (o.method || 'GET') === metodo && String(u).includes(parte));
const cuerpo = (call) => JSON.parse(call[1].body);

const campana = {
    id: 'e1', name: 'Alcaldía Bucaramanga', cargo: 'alcaldia', cargo_label: 'Alcaldía', election_year: 2027, status: 'active',
    candidato: { nombre: null }, partido: null, partidos: [], scope_level: 'municipality', territorio: { resumen: 'Bucaramanga', unidades: [] },
    metas: { cargadas: 0, total: 3 }, factores: { factor_votos: 1.1, factor_registro: 1, votos_por_lider: 50 }, grupo: { id: 'g', nombre: 'CD', propio: true },
};
const REF = { id: 'r1', nombre: 'Alcaldía 2023', anio: 2023, fecha: '2023-10-29', fuente: 'Registraduría', es_principal: true };
const sin = { puestos: null, mesas: null, habilitados: null, hombres: null, mujeres: null, votaron: null };

function pantallaProps(over = {}) {
    return {
        campana,
        referencia: REF,
        referencias: [REF],
        filas: [
            { id: 'bga', nombre: 'Bucaramanga', tipo: 'municipality', codigo: '68001', padre_id: null, municipio_id: 'bga', con_comunas: true, valores: { ...sin, habilitados: 470000, votaron: 260000 } },
            { id: 'c1', nombre: 'Comuna 1 - Norte', tipo: 'comuna', codigo: '68001-C01', padre_id: 'bga', municipio_id: 'bga', con_comunas: false, valores: null },
        ],
        puestos: [{ id: 'p1', nombre: 'IE INEM SEDE A', municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: null }],
        avisos: [],
        limites: { lote: 300, maximo: 10000000 },
        ...over,
    };
}

const originalFetch = globalThis.fetch;
beforeEach(() => {
    page.props = { auth: { user: { permissions: ['manage.campanas'] } } };
    mockRouter.on.mockClear();
    mockRouter.visit.mockClear();
    mockRouter.get.mockClear();
    globalThis.fetch = vi.fn(() => json({ success: true, data: {} }));
});
afterEach(() => {
    cleanup();
    globalThis.fetch = originalFetch;
    vi.restoreAllMocks();
});

/* ── lib ── */

describe('referencias: reglas', () => {
    it('blocks hombres + mujeres ≠ habilitados and votaron > habilitados, like the server', () => {
        expect(erroresFila({ habilitados: '150', hombres: '100', mujeres: '100' })).toEqual({ habilitados: 'Hombres + mujeres dan 200 y habilitados dice 150: faltan 50 en habilitados.' });
        expect(erroresFila({ habilitados: '250', hombres: '100', mujeres: '100' }).habilitados).toBe('Hombres + mujeres dan 200 y habilitados dice 250: sobran 50 en habilitados.');
        expect(erroresFila({ hombres: '100', mujeres: '100', votaron: '201' })).toEqual({ votaron: 'votaron (201) es más que habilitados (200).' });
        expect(erroresFila({ habilitados: '150', votaron: '200' })).toEqual({ votaron: 'votaron (200) es más que habilitados (150).' });
        expect(erroresFila({ habilitados: '1.200', hombres: '600', mujeres: '600', votaron: '1.200' })).toEqual({});
        expect(erroresFila({ mesas: 'abc' }).mesas).toBe('Escribe un número entero, 0 o más');
    });

    it('sends only what changed: an emptied cell is null, an untouched empty one is not sent', () => {
        const p = normalizarPantalla(pantallaProps());
        const b = borradorPantalla(p);
        b['u:bga'].votaron = '';
        expect(cambiosPantalla(p, b, [])).toEqual([{ geographic_unit_id: 'bga', votaron: null }]);
        // A comuna typed makes the municipio its sum: the municipio is not sent (the server adds it up).
        b['u:c1'].mesas = '98';
        expect(cambiosPantalla(p, b, [])).toEqual([{ geographic_unit_id: 'c1', mesas: 98 }]);
        // A puesto with figures makes the comuna its sum: only the puesto goes.
        const nuevos = [{ clave: 'n:1', nombre: ' Colegio Nuevo ', duenoId: 'c1', municipioId: 'bga', comunaId: 'c1' }, { clave: 'n:2', nombre: 'Vacío', duenoId: 'c1', municipioId: 'bga', comunaId: 'c1' }];
        b['n:1'] = { mesas: '4', votaron: '' };
        b['n:2'] = {};
        expect(cambiosPantalla(p, b, nuevos)).toEqual([
            { puesto_nuevo: { nombre: 'Colegio Nuevo', municipio_id: 'bga', comuna_id: 'c1' }, mesas: 4, _clave: 'n:1' },
        ]);
    });

    it('adds up bottom-up: puestos make the comuna, comunas the municipio, with the partial note and the progress', () => {
        const p = normalizarPantalla(pantallaProps({
            filas: [...pantallaProps().filas, { id: 'c2', nombre: 'Comuna 2', tipo: 'comuna', codigo: '68001-C02', padre_id: 'bga', municipio_id: 'bga', con_comunas: false, valores: { ...sin, mesas: 40 } }],
            puestos: [
                { id: 'p1', nombre: 'A', municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: { ...sin, mesas: 22, habilitados: 7900, votaron: 5100 } },
                { id: 'p2', nombre: 'B', municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: { ...sin, mesas: 10, votaron: 2000 } },
                { id: 'p3', nombre: 'C', municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: null },
            ],
        }));
        const s = sumasPantalla(p, borradorPantalla(p));
        expect(s['u:c1']).toMatchObject({ calculado: true, valores: { puestos: 2, mesas: 32, habilitados: 7900, votaron: 7100 }, progreso: { con: 2, de: 3 } });
        expect(s['u:bga']).toMatchObject({ calculado: true, valores: { puestos: 2, mesas: 72, votaron: 7100 }, progreso: { con: 2, de: 2, nivel: 'comunas' } });
        expect(s['u:c2'].calculado).toBe(false);
        expect(textoSuma(s['u:c1'])).toEqual({ suma: 'suma de 2 puestos', parcial: 'Σ parcial: mesas en 2 de 3 · habilitados en 1 de 3 · votaron en 2 de 3' });
        expect(textoProgreso(s['u:c1'])).toBe('2 de 3 puestos con datos');
        expect(textoProgreso(s['u:bga'])).toBe('2 de 2 comunas con datos');
        // A comuna that came as a sum starts empty: what it shows is the live sum, and it is never sent.
        expect(p.planas.find(f => f.id === 'c1').calculado).toBe(true);
        expect(borradorPantalla(p)['u:c1'].mesas).toBe('');
        expect(cambiosPantalla(p, borradorPantalla(p), [])).toEqual([]);
    });

    it('guides «puestos» against the list and works habilitados out of hombres + mujeres', () => {
        const p = normalizarPantalla(pantallaProps());
        const b = borradorPantalla(p);
        const c1 = p.planas.find(f => f.id === 'c1');
        b['u:c1'].puestos = '3';
        let s = sumasPantalla(p, b);
        expect(guiaPuestos(c1, s['u:c1'])).toEqual({ tipo: 'mas', agregar: true, mensaje: 'Comuna 1 - Norte tiene 1 puesto en la lista. Si son 3, agrega los 2 que faltan.' });
        b['u:c1'].puestos = '0';
        s = sumasPantalla(p, b);
        expect(guiaPuestos(c1, s['u:c1'])).toEqual({ tipo: 'menos', agregar: false, mensaje: 'La lista tiene 1; si alguno no existe, déjalo vacío.' });
        b['u:c1'].puestos = '1';
        expect(guiaPuestos(c1, sumasPantalla(p, b)['u:c1'])).toBeNull();

        let celdas = conCambio(conCambio({}, 'hombres', '100'), 'mujeres', '120');
        expect(celdas.habilitados).toBe('220');
        expect(habilitadosAuto(celdas)).toBe(true);
        celdas = conCambio(celdas, 'mujeres', '130');
        expect(celdas.habilitados).toBe('230');
        // Habilitados typed first and not matching: it is kept and said, never overwritten.
        celdas = conCambio(conCambio({ habilitados: '500' }, 'hombres', '100'), 'mujeres', '120');
        expect(celdas.habilitados).toBe('500');
        expect(habilitadosAuto(celdas)).toBe(false);
        expect(erroresFila(celdas).habilitados).toBe('Hombres + mujeres dan 220 y habilitados dice 500: sobran 280 en habilitados.');
    });

    it('puts each 422 error on its cell', () => {
        const enviados = [{ geographic_unit_id: 'c1', votaron: 9 }, { puesto_nuevo: { nombre: 'X' }, mesas: 1, _clave: 'n:3' }];
        const r = erroresDeDatos({ errors: { 'datos.0.votaron': ['votaron (9) es más que habilitados (5).'], 'datos.1.puesto_nuevo': ['¿Es «IE INEM SEDE A»? Escribe ese nombre exacto.'], datos: ['Otro'] } }, enviados);
        expect(r.celdas).toEqual({ 'u:c1': { votaron: 'votaron (9) es más que habilitados (5).' }, 'n:3': { nombre: '¿Es «IE INEM SEDE A»? Escribe ese nombre exacto.' } });
        expect(r.general).toBe('Otro');
    });
});

/* ── typing screen ── */

describe('Pantalla de digitación', () => {
    it('saves the batch and shows the server answer', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, message: 'Se guardó 1 fila.', data: { ...pantallaProps(), filas: pantallaProps().filas.map(f => (f.id === 'bga' ? { ...f, valores: { ...sin, votaron: 250000 } } : f)), cambiadas: 1, puestos_creados: [] } }));
        render(<Referencia {...pantallaProps()} />);
        const votaron = screen.getByLabelText('Votaron de Bucaramanga');
        expect(votaron.value).toBe('260.000');
        fireEvent.change(votaron, { target: { value: '250000' } });
        expect(screen.getByText('1 fila cambiada')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(llamadas('PUT', '/referencias/r1/datos')).toHaveLength(1));
        expect(cuerpo(llamadas('PUT', '/referencias/r1/datos')[0])).toEqual({ datos: [{ geographic_unit_id: 'bga', votaron: 250000 }] });
        await waitFor(() => expect(screen.getAllByText('Se guardó 1 fila.').length).toBeGreaterThan(0));
        expect(screen.getByLabelText('Votaron de Bucaramanga').value).toBe('250.000');
    });

    it('a broken rule is red and nothing is sent', async () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        fireEvent.change(screen.getByLabelText('Habilitados de Comuna 1 - Norte'), { target: { value: '150' } });
        fireEvent.change(screen.getByLabelText('Votaron de Comuna 1 - Norte'), { target: { value: '200' } });
        expect(screen.getByText('votaron (200) es más que habilitados (150).')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(await screen.findByRole('alert')).toHaveProperty('textContent', expect.stringContaining('Revisa las casillas marcadas en rojo.'));
        expect(llamadas('PUT', '/datos')).toHaveLength(0);
    });

    it('adds a puesto inside a comuna and shows the server error on its name', async () => {
        globalThis.fetch = vi.fn(() => json({ message: 'Error', errors: { 'datos.0.puesto_nuevo': ['¿Es «IE INEM SEDE A»? Escribe ese nombre exacto.'] } }, 422));
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        const comuna = screen.getByRole('list', { name: 'Comunas y corregimientos de Bucaramanga' });
        fireEvent.click(within(comuna).getByRole('button', { name: /Ver puestos \(1\)/ }));
        fireEvent.click(within(comuna).getByRole('button', { name: /Agregar puesto/ }));
        fireEvent.change(screen.getByLabelText('Nombre del puesto nuevo'), { target: { value: 'INEM sede B' } });
        fireEvent.change(screen.getByLabelText('Mesas de INEM sede B'), { target: { value: '4' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(llamadas('PUT', '/datos')).toHaveLength(1));
        expect(cuerpo(llamadas('PUT', '/datos')[0]).datos).toEqual([{ puesto_nuevo: { nombre: 'INEM sede B', municipio_id: 'bga', comuna_id: 'c1' }, mesas: 4 }]);
        expect(await screen.findByText('¿Es «IE INEM SEDE A»? Escribe ese nombre exacto.')).toBeTruthy();
    });

    it('three puestos typed: the comuna shows their sum locked, the municipio the sum of its comunas, only puestos are sent', async () => {
        const props = pantallaProps({
            puestos: ['p1', 'p2', 'p3'].map((id, i) => ({ id, nombre: `PUESTO ${i + 1}`, municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: null })),
        });
        render(<Referencia {...props} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        const comuna = screen.getByRole('list', { name: 'Comunas y corregimientos de Bucaramanga' });
        fireEvent.click(within(comuna).getByRole('button', { name: /Ver puestos \(3\)/ }));
        [['PUESTO 1', '10'], ['PUESTO 2', '20'], ['PUESTO 3', '5']].forEach(([n, v]) => fireEvent.change(screen.getByLabelText(`Mesas de ${n}`), { target: { value: v } }));

        const mesasC1 = screen.getByLabelText('Mesas de Comuna 1 - Norte (se calcula sola)');
        expect(mesasC1.readOnly).toBe(true);
        expect(mesasC1.value).toBe('35');
        expect(screen.getByText('Se calcula sola: suma de 3 puestos')).toBeTruthy();
        expect(screen.getByText('3 de 3 puestos con datos')).toBeTruthy();
        const mesasBga = screen.getByLabelText('Mesas de Bucaramanga (se calcula sola)');
        expect(mesasBga.value).toBe('35');
        expect(screen.getByText('Se calcula sola: suma de 1 comuna')).toBeTruthy();
        // Bucaramanga's own 260.000 is replaced by the sum of its comunas (no comuna has votaron).
        expect(screen.getByLabelText('Votaron de Bucaramanga (se calcula sola)').value).toBe('');

        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(llamadas('PUT', '/datos')).toHaveLength(1));
        expect(cuerpo(llamadas('PUT', '/datos')[0]).datos).toEqual([
            { puesto_votacion_id: 'p1', mesas: 10 }, { puesto_votacion_id: 'p2', mesas: 20 }, { puesto_votacion_id: 'p3', mesas: 5 },
        ]);
    });

    it('«puestos» above the list says so and «Agregar puesto» opens the new row in that comuna', () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        fireEvent.change(screen.getByLabelText('Puestos de Comuna 1 - Norte'), { target: { value: '2' } });
        const guia = screen.getByText(/Comuna 1 - Norte tiene 1 puesto en la lista\. Si son 2, agrega el que falta\./);
        fireEvent.click(within(guia).getByRole('button', { name: 'Agregar puesto' }));
        expect(screen.getByLabelText('Nombre del puesto nuevo')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Ocultar puestos' })).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Puestos de Comuna 1 - Norte'), { target: { value: '0' } });
        expect(screen.getByText('La lista tiene 2; si alguno no existe, déjalo vacío.')).toBeTruthy();
    });

    it('hombres and mujeres work habilitados out; votaron above it blocks and focuses the cell', async () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.change(screen.getByLabelText('Habilitados de Bucaramanga'), { target: { value: '' } });
        fireEvent.change(screen.getByLabelText('Hombres de Bucaramanga'), { target: { value: '100' } });
        fireEvent.change(screen.getByLabelText('Mujeres de Bucaramanga'), { target: { value: '120' } });
        const hab = screen.getByLabelText('Habilitados de Bucaramanga (hombres + mujeres)');
        expect(hab.readOnly).toBe(true);
        expect(hab.value).toBe('220');
        // votaron is 260.000: more than 220.
        expect(screen.getByText('votaron (260.000) es más que habilitados (220).')).toBeTruthy();
        expect(screen.getByText(/1 fila por corregir/)).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(await screen.findByRole('alert')).toHaveProperty('textContent', expect.stringContaining('Revisa las casillas marcadas en rojo.'));
        await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Votaron de Bucaramanga')));
        expect(llamadas('PUT', '/datos')).toHaveLength(0);
    });

    it('an error inside a closed comuna opens it and gets the focus', async () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        fireEvent.change(screen.getByLabelText('Mesas de Comuna 1 - Norte'), { target: { value: 'abc' } });
        fireEvent.click(screen.getByRole('button', { name: 'Ocultar comunas' }));
        expect(screen.queryByLabelText('Mesas de Comuna 1 - Norte')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Mesas de Comuna 1 - Norte')));
        expect(llamadas('PUT', '/datos')).toHaveLength(0);
    });

    it('saved hombres and mujeres (with or without habilitados) open with no pending change', () => {
        const conPuesto = normalizarPantalla(pantallaProps({ puestos: [{ ...pantallaProps().puestos[0], valores: { ...sin, hombres: 10, mujeres: 20 } }] }));
        expect(cambiosPantalla(conPuesto, borradorPantalla(conPuesto), [])).toEqual([]);
        const props = pantallaProps({ filas: [{ ...pantallaProps().filas[0], valores: { ...sin, hombres: 100, mujeres: 120, habilitados: 220 } }, pantallaProps().filas[1]] });
        const p = normalizarPantalla(props);
        expect(cambiosPantalla(p, borradorPantalla(p), [])).toEqual([]);
        expect(cambiosPantalla(normalizarPantalla(pantallaProps({ filas: [{ ...pantallaProps().filas[0], valores: { ...sin, hombres: 100, mujeres: 120 } }, pantallaProps().filas[1]] })),
            borradorPantalla(normalizarPantalla(pantallaProps({ filas: [{ ...pantallaProps().filas[0], valores: { ...sin, hombres: 100, mujeres: 120 } }, pantallaProps().filas[1]] }))), [])).toEqual([]);
        render(<Referencia {...props} />);
        expect(screen.getByText('Sin cambios')).toBeTruthy();
        expect(screen.getByLabelText('Habilitados de Bucaramanga (hombres + mujeres)').value).toBe('220');
    });

    it('a municipio typed by hand says, before saving, that it becomes the sum of its comunas', () => {
        render(<Referencia {...pantallaProps({ filas: [{ ...pantallaProps().filas[0], valores: { ...sin, mesas: 1450, votaron: 260000 } }, pantallaProps().filas[1]] })} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        fireEvent.change(screen.getByLabelText('Mesas de Comuna 1 - Norte'), { target: { value: '98' } });
        const aviso = 'Bucaramanga tenía 1.450 mesas y 260.000 que votaron escritas a mano; al digitar comunas pasa a ser la suma de sus comunas.';
        expect(screen.getAllByText(aviso).length).toBe(2);
        expect(within(screen.getByRole('list', { name: 'Cifras escritas a mano que pasan a ser suma' })).getByText(aviso)).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Mesas de Comuna 1 - Norte'), { target: { value: '' } });
        expect(screen.queryByText(aviso)).toBeNull();
    });

    it('a puesto without comuna is read only; its saved figures can be removed', async () => {
        render(<Referencia {...pantallaProps({ puestos: [...pantallaProps().puestos, { id: 'p9', nombre: 'CÁRCEL MODELO', municipio_id: 'bga', comuna_id: null, digitado: false, valores: { ...sin, mesas: 5 } }] })} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        expect(screen.queryByLabelText('Mesas de CÁRCEL MODELO')).toBeNull();
        expect(screen.getByText('Tiene cifras guardadas: mesas 5.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Quitar cifras/ }));
        expect(screen.getByText('Sus cifras se quitarán al guardar.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(llamadas('PUT', '/datos')).toHaveLength(1));
        expect(cuerpo(llamadas('PUT', '/datos')[0]).datos).toEqual([{ puesto_votacion_id: 'p9', mesas: null }]);
    });

    it('one live region says the sum of the territory of the focused row', () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        const comuna = screen.getByRole('list', { name: 'Comunas y corregimientos de Bucaramanga' });
        fireEvent.click(within(comuna).getByRole('button', { name: /Ver puestos \(1\)/ }));
        const mesas = screen.getByLabelText('Mesas de IE INEM SEDE A');
        fireEvent.focus(mesas);
        fireEvent.change(mesas, { target: { value: '22' } });
        const vivas = document.querySelectorAll('[aria-live]');
        const region = [...vivas].find(e => e.classList.contains('sr-only'));
        expect(region.textContent).toBe('Comuna 1 - Norte. se calcula sola, suma de 1 puesto, 22 mesas. 1 de 1 puesto con datos.');
        expect([...vivas].filter(e => e.closest('[data-cifras-referencia]'))).toHaveLength(0);
    });

    it('votaron without habilitados is a row error, live, and nothing is sent', async () => {
        render(<Referencia {...pantallaProps()} />);
        fireEvent.change(screen.getByLabelText('Habilitados de Bucaramanga'), { target: { value: '' } });
        expect(screen.getByText('Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Votaron de Bucaramanga')));
        expect(llamadas('PUT', '/datos')).toHaveLength(0);
        // Hombres and mujeres are enough.
        fireEvent.change(screen.getByLabelText('Hombres de Bucaramanga'), { target: { value: '200000' } });
        fireEvent.change(screen.getByLabelText('Mujeres de Bucaramanga'), { target: { value: '270000' } });
        expect(screen.queryByText('Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.')).toBeNull();
    });

    it('a 422 of the server puts the focus on the cell with the error once it is painted', async () => {
        globalThis.fetch = vi.fn(() => json({ message: 'Error', errors: { 'datos.0.puesto_nuevo': ['Escribe un nombre de puesto válido: letras, números y . , - / ( ) #.'] } }, 422));
        render(<Referencia {...pantallaProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        const comuna = screen.getByRole('list', { name: 'Comunas y corregimientos de Bucaramanga' });
        fireEvent.click(within(comuna).getByRole('button', { name: /Ver puestos \(1\)/ }));
        fireEvent.click(within(comuna).getByRole('button', { name: /Agregar puesto/ }));
        fireEvent.change(screen.getByLabelText('Nombre del puesto nuevo'), { target: { value: 'QA_G Nuevo' } });
        fireEvent.change(screen.getByLabelText('Mesas de QA_G Nuevo'), { target: { value: '4' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText('Nombre del puesto nuevo')));
    });

    it('emptying hombres or mujeres empties the habilitados they worked out, never one typed by hand', () => {
        let c = conCambio(conCambio({}, 'hombres', '100'), 'mujeres', '120');
        c = conCambio(c, 'hombres', '');
        expect(c.habilitados).toBe('');
        c = conCambio({ habilitados: '500', hombres: '', mujeres: '120' }, 'hombres', '');
        expect(c.habilitados).toBe('500');
    });

    it('a new puesto with only its name counts as a change; one puesto without comuna reads in singular', () => {
        render(<Referencia {...pantallaProps({ puestos: [...pantallaProps().puestos, { id: 'p9', nombre: 'CÁRCEL MODELO', municipio_id: 'bga', comuna_id: null, digitado: false, valores: null }] })} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver comunas y puestos/ }));
        expect(screen.getByText('1 puesto de la lista común no tiene comuna: no suma en ninguna comuna, así que no se digita aquí.')).toBeTruthy();
        const comuna = screen.getByRole('list', { name: 'Comunas y corregimientos de Bucaramanga' });
        fireEvent.click(within(comuna).getByRole('button', { name: /Ver puestos \(1\)/ }));
        fireEvent.click(within(comuna).getByRole('button', { name: /Agregar puesto/ }));
        fireEvent.change(screen.getByLabelText('Nombre del puesto nuevo'), { target: { value: 'Colegio Solo Nombre' } });
        expect(screen.getByText('1 fila cambiada')).toBeTruthy();
    });

    it('«Salir sin guardar» asks first and stays when the answer is no', () => {
        const confirmar = vi.spyOn(window, 'confirm').mockReturnValue(false);
        render(<Referencia {...pantallaProps()} />);
        fireEvent.change(screen.getByLabelText('Votaron de Bucaramanga'), { target: { value: '1' } });
        fireEvent.click(screen.getByRole('button', { name: 'Salir sin guardar' }));
        expect(confirmar).toHaveBeenCalledWith(TEXTO_SALIR);
        expect(mockRouter.visit).not.toHaveBeenCalled();
        confirmar.mockReturnValue(true);
        fireEvent.click(screen.getByRole('button', { name: 'Salir sin guardar' }));
        expect(mockRouter.visit).toHaveBeenCalledWith('/campanas-electorales/e1');
    });

    it('an Excel with errors lists every row', async () => {
        globalThis.fetch = vi.fn(() => json({ success: false, message: 'No se cargó nada. Corrige estas filas:', errors: { archivo: ['Fila 4: MESAS "abc" no es un número.', 'Fila 9: hombres + mujeres (200) no da los habilitados (150).'] } }, 422));
        render(<Referencia {...pantallaProps()} />);
        const archivo = new File(['x'], 'referencia.xlsx', { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
        fireEvent.change(screen.getByTestId('excel-referencia'), { target: { files: [archivo] } });
        expect(await screen.findByText('Fila 4: MESAS "abc" no es un número.')).toBeTruthy();
        expect(screen.getByText('Fila 9: hombres + mujeres (200) no da los habilitados (150).')).toBeTruthy();
        expect(llamadas('POST', '/referencias/r1/importar')).toHaveLength(1);
    });
});

/* ── Detalle ── */

function detalleProps(over = {}) {
    return {
        campana, can: { edit: true, archive: true, reactivate: false, plantilla: true }, soloLectura: null,
        sugerencias: { disponible: false, aviso: null }, filas: [], totales: { avance: {} },
        referencias: [], referencia: null, ...over,
    };
}

describe('Detalle: elección de referencia', () => {
    it('without references invites to add one and creates it', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, message: 'Elección de referencia creada.', data: { referencias: [REF], referencia: { ...REF, filas_por_unidad: {}, avisos: [] } } }, 201));
        render(<Detalle {...detalleProps()} />);
        expect(screen.getByText('Agrega una elección de referencia para comparar.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Agregar referencia/ }));
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Alcaldía 2023' } });
        fireEvent.change(screen.getByLabelText('Año'), { target: { value: '2023' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));
        await waitFor(() => expect(llamadas('POST', '/campanas-electorales/e1/referencias')).toHaveLength(1));
        expect(cuerpo(llamadas('POST', '/referencias')[0])).toEqual({ nombre: 'Alcaldía 2023', anio: 2023, fecha: null, fuente: null, es_principal: false });
        expect(await screen.findByRole('link', { name: 'Editar datos' })).toHaveProperty('href', expect.stringContaining('/campanas-electorales/e1/referencias/r1/editar'));
    });

    it('the form checks the year before sending', () => {
        render(<Detalle {...detalleProps()} />);
        fireEvent.click(screen.getByRole('button', { name: /Agregar referencia/ }));
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'X' } });
        fireEvent.change(screen.getByLabelText('Año'), { target: { value: '1990' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));
        expect(screen.getByText('Escribe el año de la elección, entre 2000 y 2040.')).toBeTruthy();
        expect(llamadas('POST', '/referencias')).toHaveLength(0);
    });

    it('who only sees the campaign gets no add, edit nor delete', () => {
        render(<Detalle {...detalleProps({ can: { edit: false }, referencias: [REF], referencia: { ...REF, filas_por_unidad: {}, avisos: [] } })} />);
        expect(screen.getByRole('combobox', { name: 'Elección de referencia' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Agregar referencia/ })).toBeNull();
        expect(screen.queryByRole('link', { name: 'Editar datos' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Borrar' })).toBeNull();
    });

    it('deleting asks first, then sends DELETE', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: { referencias: [], referencia: null } }));
        render(<Detalle {...detalleProps({ referencias: [REF], referencia: { ...REF, filas_por_unidad: {}, avisos: [] } })} />);
        fireEvent.click(screen.getByRole('button', { name: 'Borrar' }));
        expect(screen.getByText('¿Borrar «Alcaldía 2023»?')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Sí, borrar' }));
        await waitFor(() => expect(llamadas('DELETE', '/referencias/r1')).toHaveLength(1));
        expect(await screen.findByText('Agrega una elección de referencia para comparar.')).toBeTruthy();
    });
});

describe('Detalle: comparativo con la referencia (R3) y puestos (R4)', () => {
    const fila = (id, nombre, tipo, padre = null) => ({
        id, nombre, tipo, codigo: id, padre_id: padre, meta: null, editable: true, sugerencia: null, sin_sugerencia: null, avance: { votantes: 2000, lideres: 3 },
    });
    const comparativo = {
        votaron: 23000, habilitados: 31000, votantes: 2000, lideres: 3, meta: 10000, pct_votaron: 0.087, meta_pct_votaron: 0.4348, avance: 0.2, participacion: 0.7419,
        frase: 'En Comuna 1 - Norte votaron 23.000; tenemos 2.000 votantes → 8,7 %; la meta es 10.000 → vamos en 20 %.',
    };
    const referencia = {
        ...REF, filas_por_unidad: {}, avisos: [],
        unidades: {
            c1: { valores: { puestos: 6, mesas: 98, habilitados: 31000, hombres: 14500, mujeres: 16500, votaron: 23000 }, calculado: false, parcial: false, suma: null, comparativo },
            bga: { valores: { puestos: 6, mesas: 98, habilitados: 31000, hombres: 14500, mujeres: 16500, votaron: 23000 }, calculado: true, parcial: true,
                suma: { con: 1, de: 3, nivel: 'comunas' }, comparativo: { ...comparativo, frase: 'En Bucaramanga (comunas con dato: 1 de 3) votaron 23.000; tenemos 2.000 votantes → 8,7 %.' } },
        },
        tarjetas: {
            con_datos: 1, total: 1, nivel: 'municipios', mesas: 98, habilitados: 31000, hombres: 14500, mujeres: 16500, pct_hombres: 0.4677, pct_mujeres: 0.5323,
            votaron: 23000, participacion: 0.7419, votantes: 2000, lideres: 3, pct_votaron: 0.087, meta: 10000, meta_pct_votaron: 0.4348, avance: 0.2, nota: null,
            frase: 'Votaron 23.000 · tenemos 2.000 → 8,7 % · meta 10.000 → 20 %',
        },
    };
    const props = (over = {}) => detalleProps({ filas: [fila('bga', 'Bucaramanga', 'municipality'), fila('c1', 'Comuna 1 - Norte', 'comuna', 'bga')], referencias: [REF], referencia, ...over });

    it('shows the four cards with the totals against what the campaign has and the goal', () => {
        render(<Detalle {...props()} />);
        expect(screen.getByRole('region', { name: 'Habilitados' })).toHaveTextContent('31.000H 46,8 % · M 53,2 %98 mesas');
        expect(screen.getByRole('region', { name: 'Votaron' })).toHaveTextContent('23.000participación 74,2 %');
        expect(screen.getByRole('region', { name: 'Tenemos' })).toHaveTextContent('2.0008,7 % de los que votaron3 líderes');
        expect(screen.getByRole('region', { name: 'Meta de votantes' })).toHaveTextContent('10.00043,5 % de los que votaronvamos en 20 %');
        expect(screen.getByText('Votaron 23.000 · tenemos 2.000 → 8,7 % · meta 10.000 → 20 %')).toBeTruthy();
    });

    it('«Referencia» of a comuna opens its figures, the sentence and its puestos with our exact figures', async () => {
        globalThis.fetch = vi.fn((url) => (String(url).includes('/puestos?unidad=c1')
            ? json({ success: true, data: {
                unidad: { id: 'c1', nombre: 'Comuna 1 - Norte', tipo: 'comuna' }, nuestro: true,
                puestos: [
                    { id: 'p1', nombre: 'IE INEM SEDE A', digitado: false, valores: { mesas: 22, habilitados: 7900, hombres: null, mujeres: null, votaron: 5100 }, tenemos: { votantes: 12, lideres: 2 }, pct_votaron: 0.0024, participacion: 0.6456 },
                    { id: 'p2', nombre: 'COLEGIO NUEVO SOL', digitado: true, valores: { mesas: null, habilitados: null, hombres: null, mujeres: null, votaron: null }, tenemos: { votantes: 3, lideres: 0 }, pct_votaron: null, participacion: null },
                ],
                no_cruza: null, cobertura: { con_puesto: 2600, fichas: 37000, pct: 0.0703 }, nota: 'Tenemos = fichas cuyo puesto de votación escrito coincide…',
            } })
            : json({ success: false }, 404)));
        render(<Detalle {...props()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver por comunas/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Referencia de Comuna 1 - Norte' }));
        expect(screen.getByText('En Comuna 1 - Norte votaron 23.000; tenemos 2.000 votantes → 8,7 %; la meta es 10.000 → vamos en 20 %.')).toBeTruthy();
        const tabla = await screen.findByRole('table', { name: 'Puestos de votación' });
        expect(within(tabla).getByRole('rowheader', { name: 'IE INEM SEDE A' }).closest('tr')).toHaveTextContent('IE INEM SEDE A227.9005.100120,2 %2');
        expect(within(tabla).getByRole('rowheader', { name: /COLEGIO NUEVO SOL/ }).closest('tr')).toHaveTextContent('(agregado por el equipo)———3—0');
        expect(within(tabla).getByRole('columnheader', { name: 'Tenemos' })).toBeTruthy();
        expect(screen.getByText(/2.600 de 37.000 fichas del municipio \(7 %\) tienen puesto de votación escrito/)).toBeTruthy();
        expect(llamadas('GET', '/campanas-electorales/e1/referencias/r1/puestos?unidad=c1')).toHaveLength(1);
    });

    it('a municipio added up from its comunas says «Σ 1 de 3 comunas»; a 404 on the puestos is said with «Reintentar»', async () => {
        globalThis.fetch = vi.fn(() => json({ success: false }, 404));
        render(<Detalle {...props()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Referencia de Bucaramanga' }));
        expect(screen.getByText('(Σ 1 de 3 comunas)')).toBeTruthy();
        expect(screen.getByText(/En Bucaramanga \(comunas con dato: 1 de 3\)/)).toBeTruthy();
        expect(await screen.findByText('Este territorio ya no está en tu campaña.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeTruthy();
    });

    it('without view.votantes the puestos bring only the reference figures and say who sees ours', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: {
            unidad: { id: 'c1', nombre: 'Comuna 1 - Norte', tipo: 'comuna' }, nuestro: false,
            puestos: [{ id: 'p1', nombre: 'IE INEM SEDE A', digitado: false, valores: { mesas: 22, habilitados: 7900, hombres: null, mujeres: null, votaron: 5100 }, participacion: 0.6456 }],
            no_cruza: null, cobertura: null, nota: 'Las fichas por puesto las ve quien tiene acceso a Votantes.',
        } }));
        render(<Detalle {...props({ can: { edit: false } })} />);
        fireEvent.click(screen.getByRole('button', { name: /Ver por comunas/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Referencia de Comuna 1 - Norte' }));
        const tabla = await screen.findByRole('table', { name: 'Puestos de votación' });
        expect(within(tabla).getAllByRole('columnheader').map(c => c.textContent)).toEqual(['Puesto', 'Mesas', 'Habilitados', 'Votaron']);
        expect(within(tabla).getByRole('rowheader', { name: 'IE INEM SEDE A' }).closest('tr')).toHaveTextContent('IE INEM SEDE A227.9005.100');
        expect(screen.getByText('Las fichas por puesto las ve quien tiene acceso a Votantes.')).toBeTruthy();
        expect(screen.queryByText(/Tenemos \d/)).toBeNull();
        expect(screen.queryByText(/tienen puesto de votación escrito/)).toBeNull();
    });

    it('without a chosen reference the rows have no «Referencia»', () => {
        render(<Detalle {...props({ referencias: [], referencia: null })} />);
        expect(screen.queryByRole('button', { name: /^Referencia de/ })).toBeNull();
    });
});

describe('erroresBorrador only checks what changed', () => {
    it('a saved row nobody touched (e.g. a puesto without comuna) never blocks saving', async () => {
        const { erroresBorrador } = await import('@/lib/referencias');
        const borrador = { 'p:viejo': { votaron: '90' }, 'p:nuevo': { votaron: '5' } };
        expect(Object.keys(erroresBorrador(borrador, [], {}))).toEqual(['p:viejo', 'p:nuevo']);
        expect(Object.keys(erroresBorrador(borrador, [], {}, new Set(['p:nuevo'])))).toEqual(['p:nuevo']);
    });
});
