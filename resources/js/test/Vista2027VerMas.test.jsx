import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within, cleanup, act } from '@testing-library/react';

const page = { props: {} };
const routerMock = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn(), visit: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page, router: routerMock, Head: () => null, Link: ({ children }) => children }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Components/PersonaPanel', () => ({ default: () => null }));
vi.mock('@/Components/CrearLiderModal', () => ({ default: () => null }));
vi.mock('@/lib/offlineDb', () => ({ downloadMunicipio: vi.fn(), downloadProvincia: vi.fn(), isDownloaded: vi.fn().mockResolvedValue(false), getAllOfflineData: vi.fn().mockResolvedValue(null) }));
import MapaPolitico from '@/Pages/MapaPolitico';
import { URL_VISTA_2027, CARGOS_2027 } from '@/lib/vista2027';

const fila = (n) => ({ id: `p${n}`, nombre: `Persona ${String(n).padStart(3, '0')}`, municipio: 'Girón', tipo_registro: 'Líderes', cargo: 'Candidato Alcaldía 2027', campaign_id: 'cd' });
const primeras = Array.from({ length: 3 }, (_, i) => fila(i + 1));
const paging = { 'Líderes': { key: 'lideres', loaded: 3, total: 7 } };
const montar = (filters = { cargo: CARGOS_2027.join(',') }) => render(
    <MapaPolitico data={primeras} municipios={[]} filters={filters} cargosPorTipo={{ todos: CARGOS_2027 }} sectionPaging={paging} />,
);
const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const boton = () => screen.getByRole('button', { name: /Ver más \(faltan|Cargando…|Reintentar/ });

beforeEach(() => {
    vi.clearAllMocks();
    page.props = { auth: { user: { campaign: { id: 'cd', name: 'CD' }, permissions: [] } }, visibleCampaigns: [{ id: 'cd', name: 'CD' }] };
    window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(cleanup);

describe('Vista 2027: Ver más', () => {
    it('muestra «Mostrando X de Y» y el botón «Ver más (faltan N)» de 48 px', () => {
        globalThis.fetch = vi.fn();
        montar();
        expect(screen.getByText('Mostrando 3 de 7 registros')).toBeInTheDocument();
        expect(boton()).toHaveTextContent('Ver más (faltan 4)');
        expect(boton().className).toContain('min-h-[48px]');
        expect(screen.getByRole('status')).toHaveTextContent('Mostrando 3 de 7');
    });

    it('pide el siguiente offset con los filtros activos, añade sin repetidos y al final desaparece', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: [fila(3), fila(4), fila(5), fila(6)], has_more: true, next_offset: 6 }));
        montar({ cargo: 'Candidato Concejo 2027,Candidato Edil 2027', municipio: 'm1' });
        fireEvent.click(boton());
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        const url = decodeURIComponent(String(globalThis.fetch.mock.calls[0][0]).replaceAll('+', ' '));
        expect(url).toContain('/mapa-politico/seccion');
        expect(url).toContain('seccion=lideres');
        expect(url).toContain('offset=3');
        expect(url).toContain('Candidato Concejo 2027');
        expect(url).toContain('municipio=m1');
        await waitFor(() => expect(screen.getByText('Mostrando 6 de 7 registros')).toBeInTheDocument());
        expect(screen.getAllByText(/Persona 003/)).toHaveLength(2);
    });

    it('doble clic = una sola petición y el botón se bloquea cargando', async () => {
        let soltar;
        globalThis.fetch = vi.fn(() => new Promise(r => { soltar = () => r(new Response(JSON.stringify({ success: true, data: [fila(4)], has_more: true, next_offset: 4 }), { status: 200 })); }));
        montar();
        const b = boton();
        fireEvent.click(b); fireEvent.click(b);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(boton()).toBeDisabled();
        await act(async () => { soltar(); });
    });

    it('error: avisa con role=alert y permite reintentar', async () => {
        globalThis.fetch = vi.fn().mockResolvedValueOnce(new Response('{}', { status: 500 })).mockImplementationOnce(() => json({ success: true, data: [fila(4), fila(5), fila(6), fila(7)], has_more: false, next_offset: 7 }));
        montar();
        fireEvent.click(boton());
        expect(await screen.findByRole('alert')).toHaveTextContent('No se pudieron cargar');
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.queryByRole('button', { name: /Ver más/ })).toBeNull());
        expect(screen.getByText('7 registros')).toBeInTheDocument();
    });

    it('en la tabla de escritorio y en la lista compacta hay un solo control de Ver más', () => {
        globalThis.fetch = vi.fn();
        montar();
        expect(screen.getAllByRole('button', { name: /Ver más/ })).toHaveLength(1);
        expect(screen.getByRole('list', { name: 'Candidatos 2027' })).toBeInTheDocument();
        expect(document.querySelector('table')).toBeTruthy();
    });
});

describe('Vista 2027: interruptor «Todo | 2027» en celular', () => {
    it('solo se muestra por debajo de 600 px (clase tablet:hidden), navega a cada vista y marca la activa', () => {
        globalThis.fetch = vi.fn();
        const { unmount } = montar();
        const grupo = screen.getByRole('group', { name: 'Vista' });
        expect(grupo.parentElement.className).toContain('tablet:hidden');
        expect(within(grupo).getByRole('button', { name: '2027' })).toHaveAttribute('aria-pressed', 'true');
        expect(within(grupo).getByRole('button', { name: 'Todo' })).toHaveAttribute('aria-pressed', 'false');
        within(grupo).getAllByRole('button').forEach(b => { expect(b.className).toContain('min-h-[44px]'); expect(b.className).toContain('text-[15px]'); });
        fireEvent.click(within(grupo).getByRole('button', { name: 'Todo' }));
        expect(routerMock.visit).toHaveBeenCalledWith('/mapa-politico');
        unmount();
        render(<MapaPolitico data={[]} municipios={[]} filters={{}} />);
        const g2 = screen.getByRole('group', { name: 'Vista' });
        expect(within(g2).getByRole('button', { name: 'Todo' })).toHaveAttribute('aria-pressed', 'true');
        fireEvent.click(within(g2).getByRole('button', { name: '2027' }));
        expect(routerMock.visit).toHaveBeenLastCalledWith(URL_VISTA_2027);
    });
});

describe('Vista 2027: respuesta tardía de «Ver más»', () => {
    const lista = (m, n0) => Array.from({ length: 3 }, (_, i) => ({ id: `${m}${n0 + i}`, nombre: `${m} ${n0 + i}`, municipio: m, tipo_registro: 'Líderes', cargo: 'Candidato Alcaldía 2027', campaign_id: 'cd' }));
    const montarCon = (rows, filters, pg) => <MapaPolitico data={rows} municipios={[]} filters={filters} cargosPorTipo={{ todos: CARGOS_2027 }} sectionPaging={pg} />;
    const F1 = { cargo: CARGOS_2027.join(','), municipio: 'm1' };
    const F2 = { cargo: CARGOS_2027.join(','), municipio: 'm2' };
    const PG = { 'Líderes': { key: 'lideres', loaded: 3, total: 9 } };
    const diferida = () => { let ok, ko; const p = new Promise((a, b) => { ok = a; ko = b; }); return { p, ok, ko }; };

    it('(a) la respuesta vieja llega después de cambiar de municipio: no mezcla filas y el botón sirve para el filtro nuevo', async () => {
        const d = diferida();
        globalThis.fetch = vi.fn().mockImplementationOnce(() => d.p).mockImplementationOnce(() => json({ success: true, data: lista('B', 10), has_more: true, next_offset: 6 }));
        const { rerender } = render(montarCon(lista('A', 1), F1, PG));
        fireEvent.click(boton());
        rerender(montarCon(lista('B', 1), F2, PG));
        await act(async () => { d.ok(new Response(JSON.stringify({ success: true, data: lista('A', 50), has_more: true, next_offset: 6 }), { status: 200 })); });
        expect(screen.queryByText('A 50')).toBeNull();
        expect(screen.getByText('Mostrando 3 de 9 registros')).toBeInTheDocument();
        expect(boton()).toBeEnabled();
        fireEvent.click(boton());
        await waitFor(() => expect(screen.getByText('Mostrando 6 de 9 registros')).toBeInTheDocument());
        expect(decodeURIComponent(String(globalThis.fetch.mock.calls[1][0]))).toContain('municipio=m2');
        expect(decodeURIComponent(String(globalThis.fetch.mock.calls[1][0]))).toContain('offset=3');
    });

    it('(b) la petición vieja falla después del cambio: no aparece el error viejo', async () => {
        const d = diferida();
        globalThis.fetch = vi.fn().mockImplementationOnce(() => d.p);
        const { rerender } = render(montarCon(lista('A', 1), F1, PG));
        fireEvent.click(boton());
        rerender(montarCon(lista('B', 1), F2, PG));
        await act(async () => { d.ko(new TypeError('net')); });
        expect(screen.queryByRole('alert')).toBeNull();
        expect(boton()).toBeEnabled();
    });

    it('(c) sin cambio de filtro el flujo normal sigue igual y (d) el doble clic es una petición', async () => {
        const d = diferida();
        globalThis.fetch = vi.fn(() => d.p);
        render(montarCon(lista('A', 1), F1, PG));
        const b = boton();
        fireEvent.click(b); fireEvent.click(b);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        await act(async () => { d.ok(new Response(JSON.stringify({ success: true, data: lista('A', 10), has_more: true, next_offset: 6 }), { status: 200 })); });
        await waitFor(() => expect(screen.getByText('Mostrando 6 de 9 registros')).toBeInTheDocument());
    });

    it('«hasta» solo si faltan secciones por cargar y hay personas en dos secciones', () => {
        globalThis.fetch = vi.fn();
        const dobles = lista('A', 1).map(r => ({ ...r, tipo_registro: 'Líderes, Directorio Municipal' }));
        const { unmount } = render(montarCon(dobles, F1, PG));
        expect(screen.getByText('Mostrando 3 de hasta 9 registros')).toBeInTheDocument();
        unmount();
        render(montarCon(lista('A', 1), F1, PG));
        expect(screen.getByText('Mostrando 3 de 9 registros')).toBeInTheDocument();
    });
});
