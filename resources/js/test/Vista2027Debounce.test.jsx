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
const dropdown = (label) => screen.getByText(label, { selector: 'label' }).parentElement.querySelector('button');
const llamadas = () => routerMock.get.mock.calls.filter(([url]) => url === '/mapa-politico');
const quitarCargo = (c) => fireEvent.click(screen.getByRole('button', { name: `Quitar filtro ${c}` }));
const elegirMunicipio = (nombre) => {
    fireEvent.click(dropdown('Municipio'));
    fireEvent.click(within(screen.getByRole('listbox', { name: 'Municipio' })).getByRole('checkbox', { name: new RegExp(nombre) }));
};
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
        quitarCargo(CARGOS[1]);
        elegirMunicipio('Girón');
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1]).toMatchObject({ municipio: 'm1', cargo: CARGOS.filter(c => c !== CARGOS[1]).join(',') });

        pasar(1000);
        expect(llamadas()).toHaveLength(1);
    });

    it('(b) cargo pendiente + «Limpiar»: ninguna petición con cargo después de limpiar', () => {
        montar();
        quitarCargo(CARGOS[1]);
        fireEvent.click(screen.getAllByRole('button', { name: 'Limpiar' })[0]);
        expect(llamadas()).toHaveLength(1);
        expect(routerMock.get).toHaveBeenLastCalledWith('/mapa-politico', {}, expect.anything());

        pasar(1000);
        const conCargo = routerMock.get.mock.calls.filter(([, params]) => params && params.cargo);
        expect(conCargo).toHaveLength(0);
        expect(routerMock.get).toHaveBeenCalledTimes(1);
    });

    it('(c) cargo pendiente + Enter en el buscador: una petición con cargo y búsqueda', () => {
        montar();
        quitarCargo(CARGOS[1]);
        const caja = screen.getAllByPlaceholderText('Nombre o cédula…')[0];
        fireEvent.change(caja, { target: { value: 'ana' } });
        fireEvent.keyDown(caja, { key: 'Enter' });
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1]).toMatchObject({ search: 'ana', cargo: CARGOS.filter(c => c !== CARGOS[1]).join(',') });
        pasar(1000);
        expect(llamadas()).toHaveLength(1);
    });

    it('(d) el timer que dispara tras desmontar no pide nada', () => {
        const { unmount } = montar();
        quitarCargo(CARGOS[1]);
        unmount();
        pasar(1000);
        expect(routerMock.get).not.toHaveBeenCalled();
    });

    it('(e) petición de cargo en vuelo + otro filtro: la última lleva todo lo último, y un cargo posterior no pierde el municipio', () => {
        montar();
        quitarCargo(CARGOS[1]);
        pasar(600);
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].cargo).toBe(CARGOS.filter(c => c !== CARGOS[1]).join(','));

        // The answer has not come back: the server's filters are still the old ones.
        elegirMunicipio('Lebrija');
        expect(llamadas()).toHaveLength(2);
        expect(llamadas()[1][1]).toMatchObject({ municipio: 'm2', cargo: CARGOS.filter(c => c !== CARGOS[1]).join(',') });

        quitarCargo(CARGOS[2]);
        pasar(600);
        expect(llamadas()).toHaveLength(3);
        expect(llamadas()[2][1]).toMatchObject({ municipio: 'm2', cargo: [CARGOS[0], CARGOS[3], CARGOS[4]].join(',') });
    });
});
