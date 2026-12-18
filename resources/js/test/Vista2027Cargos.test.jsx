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
const MUNICIPIOS = [{ id: 'm1', name: 'Girón', provincia: 'Soto' }];
const RESUMEN = {
    alcance: { tipo: 'departamento', nombre: 'Santander' },
    fuente: 'Cupos provisionales según Elecciones territoriales 2023',
    lineas: [
        { clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: 87, tenemos: 1, faltan: 86, excedido: 0, candidatos: 1 },
        { clave: 'concejo', etiqueta: 'Concejo', cupos: 18, tenemos: 5, faltan: 13, excedido: 0 },
        { clave: 'asamblea', etiqueta: 'Asamblea', cupos: 16, tenemos: 3, faltan: 13, excedido: 0 },
        { clave: 'edil', etiqueta: 'Edil', cupos: null, tenemos: 4, faltan: null, excedido: 0 },
        { clave: 'directorio', etiqueta: 'Directorio', cupos: null, tenemos: 1, faltan: null, excedido: 0 },
    ],
};

const montar2027 = (cargo = CARGOS.join(','), extra = {}) => render(
    <MapaPolitico data={[]} municipios={MUNICIPIOS} filters={{ cargo }} cargosPorTipo={{ todos: CARGOS }} resumen2027={RESUMEN} {...extra} />,
);
const grupo = () => within(screen.getByRole('group', { name: 'Ver' }));
const llamadas = () => routerMock.get.mock.calls.filter(([url]) => url === '/mapa-politico');
const claves = () => [...document.querySelectorAll('[data-linea]')].map(e => e.getAttribute('data-linea'));

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    page.props = { auth: { user: { campaign: { id: 'cd', name: 'CD' }, permissions: [] } }, visibleCampaigns: [{ id: 'cd', name: 'CD' }] };
    globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 200 })));
    window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => { vi.useRealTimers(); cleanup(); });

describe('Vista 2027: elegir un solo cargo', () => {
    it('REGRESIÓN (causa): varios toques seguidos en las pastillas se ven al instante y llegan como UNA petición con lo último', () => {
        montar2027();
        fireEvent.click(grupo().getByRole('button', { name: 'Concejo' }));
        fireEvent.click(grupo().getByRole('button', { name: 'Edil' }));
        fireEvent.click(grupo().getByRole('button', { name: 'Alcaldía' }));

        // At once, even though the server has not answered; nothing sent yet.
        expect(grupo().getByRole('button', { name: 'Alcaldía' })).toHaveAttribute('aria-pressed', 'true');
        expect(grupo().getByRole('button', { name: 'Edil' })).toHaveAttribute('aria-pressed', 'false');
        expect(llamadas()).toHaveLength(0);

        act(() => { vi.advanceTimersByTime(600); });
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].cargo).toBe('Candidato Alcaldía 2027');
    });

    it('la vista sigue siendo 2027 tras elegir un solo cargo y no hay chips de cargo (los reemplazan los botones Ver)', () => {
        montar2027();
        fireEvent.click(grupo().getByRole('button', { name: 'Asamblea' }));
        act(() => { vi.advanceTimersByTime(600); });
        expect(llamadas().at(-1)[1].cargo).toBe('Candidato Asamblea 2027');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('· 2027');
        expect(screen.queryByRole('button', { name: /^Quitar filtro Candidato/ })).not.toBeInTheDocument();
    });

    it('las pastillas: Concejo deja solo Concejo y la tarjeta solo esa línea; Todos vuelve a los cinco', () => {
        montar2027();
        expect(claves()).toEqual(['alcaldia', 'concejo', 'asamblea']);

        fireEvent.click(within(screen.getByRole('group', { name: 'Ver' })).getByRole('button', { name: 'Concejo' }));
        expect(screen.getByRole('button', { name: 'Concejo' })).toHaveAttribute('aria-pressed', 'true');
        expect(claves()).toEqual(['concejo']);
        act(() => { vi.advanceTimersByTime(600); });
        expect(llamadas().at(-1)[1].cargo).toBe('Candidato Concejo 2027');

        fireEvent.click(within(screen.getByRole('group', { name: 'Ver' })).getByRole('button', { name: 'Todos' }));
        expect(claves()).toEqual(['alcaldia', 'concejo', 'asamblea']);
        act(() => { vi.advanceTimersByTime(600); });
        expect(llamadas().at(-1)[1].cargo).toBe(CARGOS.join(','));
    });

    it('las tarjetas clicables hacen lo mismo que la pastilla', () => {
        montar2027();
        fireEvent.click(screen.getByRole('button', { name: 'Ver solo candidatos de Asamblea' }));
        expect(claves()).toEqual(['asamblea']);
        act(() => { vi.advanceTimersByTime(600); });
        expect(llamadas().at(-1)[1].cargo).toBe('Candidato Asamblea 2027');
    });

    it('las pastillas solo existen en la vista 2027', () => {
        render(<MapaPolitico data={[]} municipios={MUNICIPIOS} filters={{ cargo: 'Líder' }} />);
        expect(screen.queryByRole('group', { name: 'Ver' })).not.toBeInTheDocument();
    });
});
