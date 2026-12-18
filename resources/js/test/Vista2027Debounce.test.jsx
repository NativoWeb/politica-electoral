import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, within, cleanup, act } from '@testing-library/react';

const page = { props: {}, url: '/mapa-politico' };
const routerMock = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn(), visit: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: routerMock,
    Head: () => null,
    Link: ({ children }) => children,
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Components/PersonaPanel', () => ({ default: () => null }));
vi.mock('@/Components/CrearLiderModal', () => ({ default: () => null }));
vi.mock('@/lib/offlineDb', () => ({
    downloadMunicipio: vi.fn(), downloadProvincia: vi.fn(),
    isDownloaded: vi.fn().mockResolvedValue(false), getAllOfflineData: vi.fn().mockResolvedValue(null),
}));

import MapaPolitico from '@/Pages/MapaPolitico';

const CARGOS = ['Candidato Alcaldía 2027', 'Candidato Concejo 2027', 'Candidato Asamblea 2027', 'Candidato Edil 2027', 'Candidato Directorio 2027'];
const MUNICIPIOS = [{ id: 'm1', name: 'Girón', provincia: 'Soto' }, { id: 'm2', name: 'Lebrija', provincia: 'Soto' }];

const montar = (filters = { cargo: CARGOS.join(',') }) => render(
    <MapaPolitico data={[]} municipios={MUNICIPIOS} filters={filters} cargosPorTipo={{ todos: CARGOS }} />,
);
const llamadas = () => routerMock.get.mock.calls.filter(([url]) => url === '/mapa-politico');
const quitarCargo = (c) => fireEvent.click(screen.getByRole('button', { name: `Quitar filtro ${c}` }));
const pastilla = (nombre) => fireEvent.click(within(screen.getByRole('group', { name: 'Ver' })).getByRole('button', { name: nombre }));
const elegirMunicipio = (nombre) => {
    fireEvent.click(screen.getByLabelText('Municipio', { selector: 'button' }));
    fireEvent.click(within(screen.getByRole('listbox', { name: 'Municipio' })).getByRole('option', { name: new RegExp(nombre) }));
};
// The filters block is not in the 2027 view: the tests of the filters block (Limpiar, search box) use the normal view with two cargos.
const montarNormal = () => montar({ cargo: 'Líder,Concejal' });
const pasar = (ms) => act(() => { vi.advanceTimersByTime(ms); });

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    page.props = { auth: { user: { campaign: { id: 'cd', name: 'CD' }, permissions: [] } }, visibleCampaigns: [{ id: 'cd', name: 'CD' }] };
    globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 200 })));
    window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => { vi.useRealTimers(); cleanup(); });

describe('Filtro Cargo con espera: otros filtros y Limpiar', () => {
    it('(a) cargo pendiente + cambio de municipio antes de 500 ms: UNA petición con el cargo nuevo y el municipio nuevo', () => {
        montar();
        pastilla('Concejo');
        elegirMunicipio('Girón');
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1]).toMatchObject({ municipio: 'm1', cargo: 'Candidato Concejo 2027' });

        pasar(1000);
        expect(llamadas()).toHaveLength(1);
    });

    it('(b) cargo pendiente + «Limpiar»: ninguna petición con cargo después de limpiar', () => {
        montarNormal();
        quitarCargo('Concejal');
        fireEvent.click(screen.getAllByRole('button', { name: 'Limpiar' })[0]);
        expect(llamadas()).toHaveLength(1);
        expect(routerMock.get).toHaveBeenLastCalledWith('/mapa-politico', {}, expect.anything());

        pasar(1000);
        const conCargo = routerMock.get.mock.calls.filter(([, params]) => params && params.cargo);
        expect(conCargo).toHaveLength(0);
        expect(routerMock.get).toHaveBeenCalledTimes(1);
    });

    it('(c) cargo pendiente + Enter en el buscador: una petición con cargo y búsqueda', () => {
        montarNormal();
        quitarCargo('Concejal');
        const caja = screen.getAllByPlaceholderText('Nombre o cédula…')[0];
        fireEvent.change(caja, { target: { value: 'ana' } });
        fireEvent.keyDown(caja, { key: 'Enter' });
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1]).toMatchObject({ search: 'ana', cargo: 'Líder' });
        pasar(1000);
        expect(llamadas()).toHaveLength(1);
    });

    it('(d) el timer que dispara tras desmontar no pide nada', () => {
        const { unmount } = montar();
        pastilla('Concejo');
        unmount();
        pasar(1000);
        expect(routerMock.get).not.toHaveBeenCalled();
    });

    it('(e) petición de cargo en vuelo + otro filtro: la última lleva todo lo último, y un cargo posterior no pierde el municipio', () => {
        montar();
        pastilla('Concejo');
        pasar(600);
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].cargo).toBe('Candidato Concejo 2027');

        // The answer has not come back: the server's filters are still the old ones.
        elegirMunicipio('Lebrija');
        expect(llamadas()).toHaveLength(2);
        expect(llamadas()[1][1]).toMatchObject({ municipio: 'm2', cargo: 'Candidato Concejo 2027' });

        pastilla('Edil');
        pasar(600);
        expect(llamadas()).toHaveLength(3);
        expect(llamadas()[2][1]).toMatchObject({ municipio: 'm2', cargo: 'Candidato Edil 2027' });
    });
});
