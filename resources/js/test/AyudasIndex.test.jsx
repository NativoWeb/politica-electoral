import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within, act } from '@testing-library/react';
import { ayuda, catalogos, listaOk, mockFetch, municipios, resp } from './ayudasFixtures';

const visit = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    router: { get: visit.get, reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => () => {}) },
    Head: () => null,
    usePage: () => ({ props: {}, url: '/ayudas' }),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
const descargar = vi.hoisted(() => vi.fn());
vi.mock('@/lib/exportDownload', () => ({ descargarExportacion: descargar }));

import AyudasIndex from '@/Pages/Ayudas/Index';

const filas = [
    ayuda(1, { prioritaria: true }),
    ayuda(2, { fecha_solicitud: null, tipo: { codigo: 'traslado_policia', etiqueta: 'Traslado de policía' }, estado: { codigo: 'en_tramite', etiqueta: 'En trámite' }, solicitante: { nombre: 'Luis Muestra Dos', telefono: null, lider_id: null, lider_nombre: null }, municipio: null }),
];

function montar(props = {}) {
    return render(<AyudasIndex catalogos={catalogos} municipios={municipios} permisos={{ gestionar: true }} filtros={{}} {...props} />);
}

describe('Ayudas: lista', () => {
    const original = globalThis.fetch;
    let f;
    beforeEach(() => {
        visit.get.mockClear();
        descargar.mockClear();
        f = mockFetch([['/ayudas/lista', () => resp(200, listaOk(filas))]]);
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; vi.useRealTimers(); });

    it('muestra la fecha con formato dd/mm/aaaa, «Sin fecha», el municipio y la prioridad', async () => {
        montar();
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        const items = within(lista).getAllByRole('listitem');
        expect(items).toHaveLength(2);
        expect(items[0]).toHaveTextContent('05/03/2026');
        expect(items[0]).toHaveTextContent('Carla Ejemplo Prueba');
        expect(items[0]).toHaveTextContent('Pedro Inventado Muestra');
        expect(items[0]).toHaveTextContent('Valleverde');
        expect(items[0]).toHaveTextContent('Prioritaria');
        expect(items[1]).toHaveTextContent('Sin fecha');
        expect(items[1]).toHaveTextContent('Sin municipio');
        expect(items[1]).not.toHaveTextContent('Prioritaria');
    });

    it('cada estado lleva ícono y texto, no solo color', async () => {
        montar();
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        expect(within(lista).getByText('En trámite').parentElement.querySelector('svg')).toBeTruthy();
        expect(within(lista).getByText('Solicitada').parentElement.querySelector('svg')).toBeTruthy();
    });

    it('pide la lista sin filtros al abrir', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(f.mock.calls[0][0]).toBe('/ayudas/lista');
    });

    it('los filtros construyen la consulta y la URL (Inertia) en orden fijo', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        fireEvent.change(screen.getByLabelText('Municipio'), { target: { value: 'm-valle' } });
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?municipio=m-valle'));
        fireEvent.change(screen.getByLabelText('Estado'), { target: { value: 'en_tramite' } });
        fireEvent.change(screen.getByLabelText('Tipo de ayuda'), { target: { value: 'salud' } });
        fireEvent.change(screen.getByLabelText('Entidad'), { target: { value: 'policia' } });
        fireEvent.change(screen.getByLabelText('Desde (fecha de solicitud)'), { target: { value: '2026-01-01' } });
        fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-02-01' } });
        fireEvent.click(screen.getByLabelText('Solo prioritarias'));
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?municipio=m-valle&estado=en_tramite&tipo=salud&entidad=policia&desde=2026-01-01&hasta=2026-02-01&prioritaria=1'));
        expect(visit.get.mock.calls.at(-1)[0]).toBe('/ayudas');
        expect(visit.get.mock.calls.at(-1)[1]).toEqual({ municipio: 'm-valle', estado: 'en_tramite', tipo: 'salud', entidad: 'policia', desde: '2026-01-01', hasta: '2026-02-01', prioritaria: '1' });
    });

    it('la búsqueda espera una pausa y se manda recortada', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        vi.useFakeTimers({ shouldAdvanceTime: true });
        fireEvent.change(screen.getByLabelText('Buscar'), { target: { value: ' Carla ' } });
        expect(f.mock.calls.every(([u]) => !String(u).includes('q='))).toBe(true);
        await act(async () => { vi.advanceTimersByTime(450); });
        vi.useRealTimers();
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?q=Carla'));
        expect(visit.get.mock.calls.filter(c => c[1].q === 'Carla')).toHaveLength(1);
    });

    it('los filtros de la URL llegan activos y «Limpiar filtros» los quita', async () => {
        montar({ filtros: { estado: 'realizada', page: '2' } });
        await waitFor(() => expect(f.mock.calls[0][0]).toBe('/ayudas/lista?estado=realizada&page=2'));
        expect(screen.getByLabelText('Estado')).toHaveValue('realizada');
        fireEvent.click(screen.getByRole('button', { name: /Limpiar filtros/ }));
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista'));
        expect(visit.get).toHaveBeenLastCalledWith('/ayudas', {}, expect.any(Object));
        expect(screen.getByLabelText('Estado')).toHaveValue('');
    });

    it('las tarjetas son solo las 4 de estado (sin «Total de ayudas»), con ícono, y filtran; tocar la activa la desactiva', async () => {
        montar();
        const grupo = await screen.findByRole('group', { name: 'Resumen por estado' });
        expect(within(grupo).getAllByRole('button')).toHaveLength(4);
        expect(screen.queryByText('Total de ayudas')).not.toBeInTheDocument();
        const tramite = within(grupo).getByRole('button', { name: /En trámite/ });
        expect(tramite).toHaveAttribute('aria-pressed', 'false');
        expect(tramite.querySelector('svg')).toBeTruthy();
        fireEvent.click(tramite);
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?estado=en_tramite'));
        fireEvent.click(within(grupo).getByRole('button', { name: /En trámite/ }));
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista'));
        expect(screen.getByLabelText('Estado')).toHaveValue('');
        expect(screen.getByRole('heading', { name: /Lista de ayudas/ })).toHaveTextContent('en total');
    });

    it('la tabla va en el orden Municipio, Solicitante, Para quién, Tipo, Entidad, Fecha y Estado', async () => {
        montar();
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        const cabecera = [...lista.parentElement.querySelectorAll('[aria-hidden="true"] > span')].map(x => x.textContent).filter(Boolean);
        expect(cabecera).toEqual(['Municipio', 'Solicitante', 'Para quién', 'Tipo', 'Entidad', 'Fecha', 'Estado']);
        const celdas = [...within(lista).getAllByRole('listitem')[0].querySelectorAll('button > span')].map(x => x.textContent);
        expect(celdas[0]).toContain('Valleverde');
        expect(celdas[1]).toContain('Carla Ejemplo Prueba');
        expect(celdas[2]).toContain('Pedro Inventado Muestra');
        expect(celdas[3]).toContain('Salud: traslado a hospital');
        expect(celdas[4]).toContain('Secretaría de Salud');
        expect(celdas[5]).toContain('05/03/2026');
        expect(celdas[6]).toContain('Solicitada');
    });

    it('la tarjeta «Por municipio» ya no existe y el filtro Municipio sí filtra (también «Sin municipio»)', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(screen.queryByRole('region', { name: 'Por municipio' })).not.toBeInTheDocument();
        expect(screen.queryByText('Toque un municipio para ver solo sus ayudas.')).not.toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Municipio'), { target: { value: 'm-rio' } });
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?municipio=m-rio'));
        fireEvent.change(screen.getByLabelText('Municipio'), { target: { value: 'sin' } });
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?municipio=sin'));
    });

    it('el orden de la pantalla es encabezado, filtros, tarjetas de estado y tabla', async () => {
        montar();
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        const pos = (a, b) => !!(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
        const filtrosSec = screen.getByRole('region', { name: 'Filtros' });
        const tarjetas = screen.getByRole('group', { name: 'Resumen por estado' });
        expect(pos(screen.getByRole('heading', { level: 1 }), filtrosSec)).toBe(true);
        expect(pos(filtrosSec, tarjetas)).toBe(true);
        expect(pos(tarjetas, lista)).toBe(true);
    });

    it('con territorio limitado el filtro no ofrece «Sin municipio»; sin limitar, sí', async () => {
        const { unmount } = montar({ territorio_limitado: true });
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(within(screen.getByLabelText('Municipio')).queryByText('Sin municipio')).toBeNull();
        unmount();
        montar({ territorio_limitado: false });
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(within(screen.getByLabelText('Municipio')).getByText('Sin municipio')).toBeInTheDocument();
    });

    it('la página sale de filtros.page y, si no viene, de la URL', async () => {
        montar({ filtros: { page: 3 } });
        await waitFor(() => expect(f.mock.calls[0][0]).toBe('/ayudas/lista?page=3'));
        cleanup();
        window.history.pushState({}, '', '/ayudas?page=4');
        try {
            montar({ filtros: {} });
            await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?page=4'));
        } finally { window.history.pushState({}, '', '/'); }
    });

    it('los municipios muestran su nombre en el filtro', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(within(screen.getByLabelText('Municipio')).getByText('Riogris')).toBeInTheDocument();
    });

    it('una página fuera de rango no dice «Página 9 de 2»', async () => {
        f = mockFetch([['/ayudas/lista', () => resp(200, listaOk(filas, { meta: { page: 9, per_page: 25, total: 30, last_page: 2 } }))]]);
        montar({ filtros: { page: 9 } });
        expect(await screen.findByRole('navigation', { name: 'Páginas de ayudas' })).toHaveTextContent('Página 2 de 2');
    });

    it('pagina con Anterior y Siguiente', async () => {
        f = mockFetch([['/ayudas/lista', () => resp(200, listaOk(filas, { meta: { page: 1, per_page: 25, total: 60, last_page: 3 } }))]]);
        montar();
        const nav = await screen.findByRole('navigation', { name: 'Páginas de ayudas' });
        expect(nav).toHaveTextContent('Página 1 de 3');
        expect(within(nav).getByRole('button', { name: 'Anterior' })).toBeDisabled();
        fireEvent.click(within(nav).getByRole('button', { name: 'Siguiente' }));
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista?page=2'));
    });

    it('sin ayudas muestra un mensaje amable, con filtros ofrece limpiarlos', async () => {
        f = mockFetch([['/ayudas/lista', () => resp(200, listaOk([], { resumen: { total: 0, por_estado: {}, por_municipio: [] } }))]]);
        const { unmount } = montar();
        expect(await screen.findByText('Todavía no hay ayudas registradas.')).toBeInTheDocument();
        unmount();
        montar({ filtros: { estado: 'realizada' } });
        expect(await screen.findByText('No hay ayudas con estos filtros.')).toBeInTheDocument();
    });

    it('una página fuera de rango ofrece volver a la primera', async () => {
        f = mockFetch([['/ayudas/lista', () => resp(200, listaOk([], { meta: { page: 5, per_page: 25, total: 3, last_page: 1 } }))]]);
        montar({ filtros: { page: 5 } });
        fireEvent.click(await screen.findByRole('button', { name: 'Ir a la primera página' }));
        await waitFor(() => expect(f.mock.calls.at(-1)[0]).toBe('/ayudas/lista'));
    });

    it('muestra el error del servidor tal cual y permite reintentar', async () => {
        let n = 0;
        f = mockFetch([['/ayudas/lista', () => (++n === 1 ? resp(403, { message: 'No tiene permiso para ver las ayudas de este grupo.' }) : resp(200, listaOk(filas)))]]);
        montar();
        expect(await screen.findByRole('alert')).toHaveTextContent('No tiene permiso para ver las ayudas de este grupo.');
        fireEvent.click(screen.getByRole('button', { name: 'Intentar de nuevo' }));
        expect(await screen.findByRole('list', { name: 'Ayudas' })).toBeInTheDocument();
    });

    it('«Exportar» → Excel descarga con los filtros puestos', async () => {
        montar({ filtros: { estado: 'realizada', page: '3' } });
        await screen.findByRole('list', { name: 'Ayudas' });
        fireEvent.click(screen.getByRole('button', { name: /Exportar/ }));
        fireEvent.click(screen.getByRole('menuitem', { name: 'Excel (.xlsx)' }));
        expect(descargar).toHaveBeenCalledWith('/ayudas/exportar?estado=realizada', 'Ayudas');
    });
});

describe('Ayudas: permisos', () => {
    const original = globalThis.fetch;
    beforeEach(() => { mockFetch([['/ayudas/lista', () => resp(200, listaOk(filas))]]); });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('sin gestionar no hay «Nueva ayuda» y la lista se puede consultar', async () => {
        montar({ permisos: { gestionar: false } });
        await screen.findByRole('list', { name: 'Ayudas' });
        expect(screen.queryByRole('button', { name: /Nueva ayuda/ })).toBeNull();
        expect(screen.getByRole('button', { name: /Exportar/ })).toBeInTheDocument();
    });

    it('con gestionar aparece «Nueva ayuda» y abre el formulario', async () => {
        montar();
        await screen.findByRole('list', { name: 'Ayudas' });
        fireEvent.click(screen.getByRole('button', { name: /Nueva ayuda/ }));
        expect(await screen.findByRole('dialog', { name: 'Nueva ayuda' })).toBeInTheDocument();
    });

    it('al tocar una ayuda abre su detalle', async () => {
        mockFetch([['/ayudas/lista', () => resp(200, listaOk(filas))], ['/ayudas/a1', () => resp(200, { data: { ...ayuda(1), seguimientos: [] } })]]);
        montar();
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        fireEvent.click(within(lista).getAllByRole('button')[0]);
        expect(await screen.findByRole('dialog', { name: /Salud: traslado a hospital/ })).toBeInTheDocument();
    });
});

describe('Ayudas: lo creado desde «Otra» llega a los filtros sin recargar', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('una entidad creada en el formulario aparece en el filtro Entidad antes de «Otra»', async () => {
        const cat = { ...catalogos, entidades: [...catalogos.entidades, { codigo: 'otra', etiqueta: 'Otra' }] };
        mockFetch([
            ['/ayudas/lista', () => resp(200, listaOk(filas))],
            [(u, m) => u === '/ayudas/catalogos/entidades' && m === 'POST', () => resp(201, { item: { id: 'e9', codigo: 'defensoria', etiqueta: 'Defensoría Ficticia' } })],
        ]);
        render(<AyudasIndex catalogos={cat} municipios={municipios} permisos={{ gestionar: true }} filtros={{}} />);
        await screen.findByRole('list', { name: 'Ayudas' });
        fireEvent.click(screen.getByRole('button', { name: /Nueva ayuda/ }));
        fireEvent.change(await screen.findByLabelText(/Entidad que la gestiona/), { target: { value: 'otra' } });
        fireEvent.change(screen.getByLabelText('Escriba el nombre de la entidad'), { target: { value: 'Defensoría Ficticia' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        await waitFor(() => expect(screen.getByLabelText(/Entidad que la gestiona/)).toHaveValue('defensoria'));
        const opciones = [...document.querySelectorAll('#f-entidad option')].map(o => o.textContent);
        expect(opciones.slice(-2)).toEqual(['Defensoría Ficticia', 'Otra']);
    });
});
