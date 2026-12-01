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
import { cambiosPantalla, borradorPantalla, erroresDeDatos, erroresFila, normalizarPantalla } from '@/lib/referencias';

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
            { id: 'bga', nombre: 'Bucaramanga', tipo: 'municipality', codigo: '68001', padre_id: null, municipio_id: 'bga', con_comunas: true, valores: { ...sin, votaron: 260000 } },
            { id: 'c1', nombre: 'Comuna 1 - Norte', tipo: 'comuna', codigo: '68001-C01', padre_id: 'bga', municipio_id: 'bga', con_comunas: false, valores: null },
        ],
        puestos: [{ id: 'p1', nombre: 'IE INEM SEDE A', municipio_id: 'bga', comuna_id: 'c1', digitado: false, valores: { ...sin, mesas: 22 } }],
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
        expect(erroresFila({ habilitados: '150', hombres: '100', mujeres: '100' })).toEqual({ habilitados: 'hombres + mujeres (200) no da los habilitados (150).' });
        expect(erroresFila({ habilitados: '150', votaron: '200' })).toEqual({ votaron: 'votaron (200) es más que habilitados (150).' });
        expect(erroresFila({ habilitados: '1.200', hombres: '600', mujeres: '600', votaron: '1.200' })).toEqual({});
        expect(erroresFila({ mesas: 'abc' }).mesas).toBe('Escribe un número entero, 0 o más');
    });

    it('sends only what changed: an emptied cell is null, an untouched empty one is not sent', () => {
        const p = normalizarPantalla(pantallaProps());
        const b = borradorPantalla(p);
        b['u:bga'].votaron = '';
        b['u:c1'].mesas = '98';
        b['p:p1'].mesas = '22';
        const nuevos = [{ clave: 'n:1', nombre: ' Colegio Nuevo ', municipioId: 'bga', comunaId: 'c1' }, { clave: 'n:2', nombre: 'Vacío', municipioId: 'bga', comunaId: 'c1' }];
        b['n:1'] = { mesas: '4', votaron: '' };
        b['n:2'] = {};
        expect(cambiosPantalla(p, b, nuevos)).toEqual([
            { geographic_unit_id: 'bga', votaron: null },
            { geographic_unit_id: 'c1', mesas: 98 },
            { puesto_nuevo: { nombre: 'Colegio Nuevo', municipio_id: 'bga', comuna_id: 'c1' }, mesas: 4, _clave: 'n:1' },
        ]);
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
