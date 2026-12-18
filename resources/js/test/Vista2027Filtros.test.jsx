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
const MUNICIPIOS = [
    { id: 'm1', name: 'Girón', provincia: 'Soto' },
    { id: 'm2', name: 'Lebrija', provincia: 'Soto' },
    { id: 'm3', name: 'Ñandú Ficticio', provincia: 'Norte' },
];
const RESUMEN = {
    alcance: { tipo: 'departamento', nombre: 'Santander' },
    fuente: 'Cupos provisionales',
    lineas: [{ clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: 87, tenemos: 1, faltan: 86, excedido: 0, candidatos: 1 }],
};

const montar = (filters = { cargo: CARGOS.join(',') }, extra = {}) => render(
    <MapaPolitico data={[]} municipios={MUNICIPIOS} provincias={['Soto', 'Norte']} filters={filters} cargosPorTipo={{ todos: CARGOS }} resumen2027={RESUMEN} {...extra} />,
);
const llamadas = () => routerMock.get.mock.calls.filter(([url]) => url === '/mapa-politico');
const boton = () => screen.getByLabelText('Municipio', { selector: 'button' });
const abrir = () => fireEvent.click(boton());
const grupoVer = () => screen.getByRole('group', { name: 'Ver' });
const antes = (a, b) => !!(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);

beforeEach(() => {
    vi.clearAllMocks();
    page.props = { auth: { user: { campaign: { id: 'cd', name: 'CD' }, permissions: [] } }, visibleCampaigns: [{ id: 'cd', name: 'CD' }] };
    globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 200 })));
    window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

describe('Vista 2027: sin sección de filtros, con filtro de Municipio', () => {
    it('no está la sección de filtros y sí, en este orden, las tarjetas, los botones Ver, el filtro de Municipio y el contador', () => {
        montar();
        ['Provincia', 'Tipo', 'Cargo', 'Partido', 'Profesión', 'Estado', 'Buscar'].forEach(l => expect(screen.queryByText(l, { selector: 'label' })).not.toBeInTheDocument());
        expect(screen.queryByRole('button', { name: 'Filtrar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Limpiar' })).not.toBeInTheDocument();
        expect(screen.queryByPlaceholderText('Nombre o cédula…')).not.toBeInTheDocument();

        const tarjeta = document.querySelector('[data-linea]');
        const conteo = screen.getByText(/0 registros/);
        expect(antes(screen.getByRole('heading', { level: 1 }), tarjeta)).toBe(true);
        expect(antes(tarjeta, grupoVer())).toBe(true);
        expect(antes(grupoVer(), boton())).toBe(true);
        expect(antes(boton(), conteo)).toBe(true);
        expect(screen.getByRole('button', { name: 'Destacados' })).toBeInTheDocument();
    });

    it('fuera de la vista 2027 la sección de filtros sigue igual y no hay filtro de Municipio nuevo', () => {
        render(<MapaPolitico data={[]} municipios={MUNICIPIOS} provincias={['Soto']} filters={{ cargo: 'Líder' }} />);
        ['Provincia', 'Municipio', 'Tipo', 'Cargo', 'Partido', 'Buscar'].forEach(l => expect(screen.getAllByText(l, { selector: 'label' }).length).toBeGreaterThan(0));
        expect(screen.getByRole('button', { name: 'Filtrar' })).toBeInTheDocument();
        expect(screen.queryByRole('group', { name: 'Ver' })).not.toBeInTheDocument();
        expect(screen.getAllByText('Municipio', { selector: 'label' })).toHaveLength(1);
    });

    it('elegir un municipio pide municipio por el router conservando cargo, partido y búsqueda', () => {
        montar({ cargo: CARGOS.join(','), partido: 'Partido Ficticio', search: 'ana' });
        abrir();
        fireEvent.click(screen.getByRole('option', { name: /Lebrija/ }));
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1]).toMatchObject({ municipio: 'm2', cargo: CARGOS.join(','), partido: 'Partido Ficticio', search: 'ana' });
        expect(llamadas()[0][2]).toMatchObject({ preserveState: true, replace: true });
    });

    it('«Todos los municipios» es la primera opción y quita el filtro', () => {
        montar({ cargo: CARGOS.join(','), municipio: 'm1' });
        expect(boton()).toHaveTextContent('Girón');
        abrir();
        const opciones = screen.getAllByRole('option');
        expect(opciones[0]).toHaveTextContent('Todos los municipios');
        fireEvent.click(opciones[0]);
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].municipio).toBeUndefined();
        expect(llamadas()[0][1].cargo).toBe(CARGOS.join(','));
    });

    it('el municipio elegido se ve en el propio control', () => {
        montar({ cargo: CARGOS.join(','), municipio: 'm2' });
        expect(boton()).toHaveTextContent('Lebrija');
        expect(boton()).not.toHaveTextContent('Todos los municipios');
    });

    it('la búsqueda ignora tildes y mayúsculas', () => {
        montar();
        abrir();
        const caja = screen.getByRole('combobox', { name: 'Buscar municipio' });
        fireEvent.change(caja, { target: { value: 'GIRON' } });
        expect(screen.getAllByRole('option').map(o => o.textContent)).toEqual(['Girón']);
        fireEvent.change(caja, { target: { value: 'nandu' } });
        expect(screen.getAllByRole('option').map(o => o.textContent)).toEqual(['Ñandú Ficticio']);
        fireEvent.change(caja, { target: { value: 'zzz' } });
        expect(screen.getByText('Sin resultados')).toBeInTheDocument();
    });

    it('teclado: flechas y Enter eligen; Escape cierra solo la lista y devuelve el foco al control', () => {
        montar();
        fireEvent.keyDown(boton(), { key: 'ArrowDown' });
        const caja = screen.getByRole('combobox', { name: 'Buscar municipio' });
        expect(caja).toHaveFocus();
        fireEvent.keyDown(caja, { key: 'ArrowDown' });
        fireEvent.keyDown(caja, { key: 'ArrowDown' });
        fireEvent.keyDown(caja, { key: 'ArrowUp' });
        fireEvent.keyDown(caja, { key: 'Enter' });
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].municipio).toBe('m1');

        abrir();
        const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        act(() => { screen.getByRole('combobox', { name: 'Buscar municipio' }).dispatchEvent(escape); });
        expect(escape.defaultPrevented).toBe(true);
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(boton()).toHaveFocus();
        expect(screen.getByRole('heading', { level: 1 })).toBeInTheDocument();
    });

    it('con territorio limitado solo lista los municipios que la página recibe', () => {
        montar({ cargo: CARGOS.join(',') }, { municipios: [MUNICIPIOS[1]] });
        abrir();
        expect(screen.getAllByRole('option').map(o => o.textContent)).toEqual(['Todos los municipios', 'Lebrija']);
    });

    it('los botones Ver son una barra unida de tamaño normal: 44 px y texto de 15 px', () => {
        montar();
        const botones = within(grupoVer()).getAllByRole('button');
        expect(botones).toHaveLength(6);
        botones.forEach(b => {
            expect(b.className).toContain('min-h-[44px]');
            expect(b.className).toContain('text-[15px]');
        });
        expect(grupoVer().className).toContain('gap-px');
        const activo = within(grupoVer()).getByRole('button', { name: 'Todos' });
        expect(activo).toHaveAttribute('aria-pressed', 'true');
        expect(activo.querySelector('svg')).toBeTruthy();
        expect(activo.className).toContain('bg-[var(--color-primary)]');
    });

    it('el filtro de Municipio tiene el mismo alto (44 px) y texto de 15 px que la barra', () => {
        montar();
        expect(boton().className).toContain('min-h-[44px]');
        expect(boton().className).toContain('text-[15px]');
    });

    it('en celular (375 px) la barra es una cuadrícula de 3 columnas y el Municipio va debajo a ancho completo; desde md, al lado', () => {
        montar();
        expect(grupoVer().className).toContain('grid-cols-3');
        const fila = grupoVer().parentElement.parentElement;
        expect(fila.className).toContain('flex-col');
        expect(fila.className).toContain('md:flex-row');
        expect(fila.className).toContain('md:flex-wrap');
        const filtro = boton().closest('.relative');
        expect(filtro.className).toContain('w-full');
        expect(filtro.className).toContain('md:w-[200px]');
        expect(filtro.className).toContain('lg:w-[260px]');
        expect(fila.contains(filtro)).toBe(true);
    });

    it('un filtro oculto activo (partido, barrio, búsqueda) se muestra como chip removible y no hay chips de cargo ni de municipio', () => {
        montar({ cargo: CARGOS.join(','), municipio: 'm1', partido: 'Partido Ficticio', barrio: 'Barrio Inventado', search: 'ana' });
        const chips = screen.getByRole('group', { name: 'Filtros activos' });
        expect(within(chips).getByText('Partido Ficticio')).toBeInTheDocument();
        expect(within(chips).getByText('Barrio Inventado')).toBeInTheDocument();
        expect(within(chips).getByText('"ana"')).toBeInTheDocument();
        expect(within(chips).queryByText('Girón')).not.toBeInTheDocument();
        expect(within(chips).queryByText(/Candidato/)).not.toBeInTheDocument();

        fireEvent.click(within(chips).getByRole('button', { name: 'Quitar filtro Partido Ficticio' }));
        expect(llamadas()).toHaveLength(1);
        expect(llamadas()[0][1].partido).toBeUndefined();
        expect(llamadas()[0][1]).toMatchObject({ municipio: 'm1', cargo: CARGOS.join(','), barrio: 'Barrio Inventado' });
    });

    it('sin filtros ocultos activos no hay fila de chips', () => {
        montar();
        expect(screen.queryByRole('group', { name: 'Filtros activos' })).not.toBeInTheDocument();
    });
});
