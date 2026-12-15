import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, within, cleanup } from '@testing-library/react';

const page = { props: {}, url: '/votantes' };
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

import Votantes from '@/Pages/Votantes';
import VotanteTable from '@/Components/VotanteTable';
import VotanteFilters from '@/Components/VotanteFilters';
import MapaPolitico from '@/Pages/MapaPolitico';

const CD = { id: 'cd', name: 'Centro Democrático' };
const MUNICIPIOS = [
    { id: 'm-pie', name: 'Piedecuesta', provincia: 'Metropolitana' },
    { id: 'm-flo', name: 'Floridablanca', provincia: 'Metropolitana' },
];

const paginado = (data) => ({ data, current_page: 1, last_page: 1, links: [{ url: null, label: '&laquo;' }, { url: null, label: '1', active: true }, { url: null, label: '&raquo;' }], from: 1, to: data.length, total: data.length });
const fila = (id, nombre, extra = {}) => ({ id, nombre, cedula: `CC${id}`, municipio: 'Floridablanca', campaign_id: 'cd', nivel_confianza: 'sin_llamar', ...extra });

beforeEach(() => {
    vi.clearAllMocks();
    page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: [] } }, visibleCampaigns: [CD] };
    globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 200 })));
    window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
});
afterEach(() => cleanup());

describe('Votantes: marca y +N por alcance político', () => {
    it('una fila por alcance lleva el badge con su municipio de origen; las demás no', () => {
        render(<VotanteTable votantes={paginado([
            fila('1', 'Ana Nativa'),
            fila('2', 'Beto Alcance', { por_alcance: true, municipio_origen: 'Piedecuesta', municipio: 'Piedecuesta' }),
        ])} selectedId={null} onSelect={vi.fn()} />);

        const filas = screen.getAllByRole('row');
        expect(within(filas[1]).queryByText('Alcance político')).not.toBeInTheDocument();
        expect(within(filas[2]).getByText('Alcance político')).toBeInTheDocument();
        expect(within(filas[2]).getByText('de Piedecuesta')).toBeInTheDocument();
    });

    const montarPagina = (counters, filters = { municipio: 'Floridablanca' }) => render(
        <Votantes votantes={paginado([fila('1', 'Ana Nativa')])} counters={counters} municipios={MUNICIPIOS} filters={filters} />,
    );

    it('la tarjeta Total no suma el alcance y muestra «+N por alcance político» debajo', () => {
        montarPagina({ total: 100, gran_elector: 4, con_referidos: 2, por_alcance: 12 });

        const total = screen.getByRole('button', { name: /Total Votantes/ });
        expect(total).toHaveTextContent('100');
        expect(total).toHaveTextContent('+12 por alcance político');
        expect(screen.getByRole('button', { name: /Gran Elector/ })).not.toHaveTextContent('por alcance');
    });

    it('sin alcance (o con el modo «de este municipio») no hay línea y las tarjetas son las de antes', () => {
        const { unmount } = montarPagina({ total: 100, gran_elector: 4, con_referidos: 2 });
        expect(screen.queryByText(/por alcance político/)).not.toBeInTheDocument();
        unmount();
        montarPagina({ total: 100, gran_elector: 4, con_referidos: 2, por_alcance: 5 }, { municipio: 'Floridablanca', alcance: 'origen' });
        expect(screen.queryByText(/por alcance político/)).not.toBeInTheDocument();
    });

    it('presionar una tarjeta conserva el filtro alcance en la URL', () => {
        montarPagina({ total: 100, gran_elector: 4, con_referidos: 2, por_alcance: 1 }, { municipio: 'Floridablanca', alcance: 'solo' });
        fireEvent.click(screen.getByRole('button', { name: /Gran Elector/ }));
        expect(routerMock.get).toHaveBeenCalledWith('/votantes', expect.objectContaining({ municipio: 'Floridablanca', alcance: 'solo', gran_elector: '1' }), expect.anything());
    });
});

describe('Votantes: filtro «Municipio: origen o alcance»', () => {
    const montar = (filters = {}) => {
        const onApply = vi.fn();
        const onClear = vi.fn();
        render(<VotanteFilters filters={filters} municipios={MUNICIPIOS} onApply={onApply} onClear={onClear} />);
        return { onApply, onClear };
    };
    const elegirMunicipio = (nombre) => {
        fireEvent.click(screen.getByRole('button', { name: /^Municipio/ }));
        fireEvent.click(screen.getByRole('button', { name: new RegExp(`^${nombre}`) }));
    };
    const aplicar = () => fireEvent.click(screen.getByRole('button', { name: 'Aplicar' }));

    it('solo aparece cuando hay municipio elegido y ofrece los tres modos', () => {
        montar();
        expect(screen.queryByLabelText('Municipio: origen o alcance')).not.toBeInTheDocument();
        elegirMunicipio('Floridablanca');
        const select = screen.getByLabelText('Municipio: origen o alcance');
        expect([...select.options].map(o => [o.value, o.textContent])).toEqual([
            ['', 'Todos (origen y alcance)'], ['origen', 'De este municipio'], ['solo', 'Solo alcance político'],
        ]);
    });

    it('«solo alcance» viaja en la aplicación; «todos» no manda el parámetro; sin municipio tampoco', () => {
        const { onApply } = montar();
        elegirMunicipio('Floridablanca');
        fireEvent.change(screen.getByLabelText('Municipio: origen o alcance'), { target: { value: 'solo' } });
        aplicar();
        expect(onApply).toHaveBeenLastCalledWith(expect.objectContaining({ municipio: 'Floridablanca', alcance: 'solo' }));

        fireEvent.change(screen.getByLabelText('Municipio: origen o alcance'), { target: { value: '' } });
        aplicar();
        expect(onApply.mock.calls.at(-1)[0]).not.toHaveProperty('alcance');

        fireEvent.change(screen.getByLabelText('Municipio: origen o alcance'), { target: { value: 'origen' } });
        fireEvent.click(screen.getByRole('button', { name: /^Municipio/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Todos' }));
        expect(screen.queryByLabelText('Municipio: origen o alcance')).not.toBeInTheDocument();
        aplicar();
        expect(onApply.mock.calls.at(-1)[0]).not.toHaveProperty('alcance');
    });

    it('arranca con el valor de la URL, cuenta en el badge de Filtros y Limpiar lo quita', () => {
        const { onClear } = montar({ municipio: 'Floridablanca', alcance: 'solo' });
        expect(screen.getByLabelText('Municipio: origen o alcance')).toHaveValue('solo');
        // municipio + alcance
        expect(screen.getByRole('button', { name: /^Filtros/ })).toHaveTextContent('2');

        fireEvent.click(screen.getByRole('button', { name: 'Limpiar' }));
        expect(onClear).toHaveBeenCalled();
        expect(screen.queryByLabelText('Municipio: origen o alcance')).not.toBeInTheDocument();
    });

    it('un valor inválido de la URL se ignora', () => {
        montar({ municipio: 'Floridablanca', alcance: 'raro' });
        expect(screen.getByLabelText('Municipio: origen o alcance')).toHaveValue('');
    });
});

describe('Mapa Político: alcance político', () => {
    const lider = (id, nombre, extra = {}) => ({ id, nombre, tipo_registro: 'Líderes', municipio: 'Floridablanca', campaign_id: 'cd', cargo: 'Líder', ...extra });

    const montar = (props = {}) => render(
        <MapaPolitico
            data={[lider('l1', 'Ana Nativa'), lider('l2', 'Beto Alcance', { por_alcance: true, municipio_origen: 'Piedecuesta', municipio: 'Piedecuesta' })]}
            municipios={MUNICIPIOS}
            filters={{ municipio: 'm-flo' }}
            sectionCounts={{ 'Líderes': 2 }}
            sectionPaging={{ 'Líderes': { key: 'lideres', loaded: 2, total: 2 } }}
            sectionAlcance={{ 'Líderes': 1 }}
            {...props}
        />,
    );

    it('la sección cuenta solo el origen, dice cuántos entran por alcance y la fila lleva el badge (también en móvil: es la misma fila)', () => {
        montar();
        const cabecera = screen.getByRole('heading', { name: 'Líderes' }).closest('button');
        expect(within(cabecera).getByTitle('1 de este territorio, sin contar 1 por alcance político')).toHaveTextContent('1');
        expect(cabecera).toHaveTextContent('incluye 1 por alcance político');

        fireEvent.click(cabecera);
        expect(screen.getByText('Alcance político')).toBeInTheDocument();
        expect(screen.getByText('de Piedecuesta')).toBeInTheDocument();
        expect(screen.getByText('Ana Nativa').closest('div[class*="cursor-pointer"]')).not.toHaveTextContent('Alcance político');
    });

    it('sin alcance las secciones cuentan como siempre', () => {
        montar({ data: [lider('l1', 'Ana Nativa')], sectionAlcance: {}, sectionPaging: { 'Líderes': { key: 'lideres', loaded: 1, total: 1 } } });
        const cabecera = screen.getByRole('heading', { name: 'Líderes' }).closest('button');
        expect(cabecera).not.toHaveTextContent('alcance');
        expect(screen.queryByTitle(/sin contar/)).not.toBeInTheDocument();
    });

    it('la estrella de una fila por alcance es solo lectura (no hay botón para destacar)', () => {
        montar();
        fireEvent.click(screen.getByRole('heading', { name: 'Líderes' }).closest('button'));
        const fila2 = screen.getByText('Beto Alcance').closest('div[class*="cursor-pointer"]');
        expect(within(fila2).queryByTitle('Destacar')).not.toBeInTheDocument();
        expect(within(fila2).getByRole('img', { name: 'No destacado' })).toBeInTheDocument();
        const fila1 = screen.getByText('Ana Nativa').closest('div[class*="cursor-pointer"]');
        expect(within(fila1).getByTitle('Destacar')).toBeInTheDocument();
    });

    it('el selector de modo aparece con municipio, viaja en la URL y suma un chip; Limpiar lo quita', () => {
        montar();
        const select = screen.getByLabelText('Municipio: origen o alcance');
        fireEvent.change(select, { target: { value: 'solo' } });
        expect(routerMock.get).toHaveBeenLastCalledWith('/mapa-politico', expect.objectContaining({ municipio: 'm-flo', alcance: 'solo' }), expect.anything());

        cleanup();
        montar({ filters: { municipio: 'm-flo', alcance: 'solo' } });
        expect(screen.getByLabelText('Municipio: origen o alcance')).toHaveValue('solo');
        expect(screen.getByRole('button', { name: 'Quitar filtro Solo alcance político' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro Solo alcance político' }));
        expect(routerMock.get.mock.calls.at(-1)[1]).not.toHaveProperty('alcance');

        fireEvent.click(screen.getAllByRole('button', { name: 'Limpiar' })[0]);
        expect(routerMock.get).toHaveBeenLastCalledWith('/mapa-politico', {}, expect.anything());
    });

    it('sin municipio no hay selector de modo y quitar el municipio quita el alcance de la URL', () => {
        montar({ filters: {} });
        expect(screen.queryByLabelText('Municipio: origen o alcance')).not.toBeInTheDocument();

        cleanup();
        montar({ filters: { municipio: 'm-flo', alcance: 'origen' } });
        fireEvent.click(screen.getByRole('button', { name: 'Quitar filtro Floridablanca' }));
        expect(routerMock.get.mock.calls.at(-1)[1]).not.toHaveProperty('alcance');
        expect(routerMock.get.mock.calls.at(-1)[1]).not.toHaveProperty('municipio');
    });

    it('con resumen2027 pinta «Cupos 2027» arriba de la lista; sin la prop no pinta nada', () => {
        const resumen2027 = { alcance: { tipo: 'departamento', nombre: 'Santander' }, fuente: 'Cupos provisionales según Elecciones territoriales 2023', lineas: [{ clave: 'concejo', etiqueta: 'Concejo', unidad: 'candidatos', cupos: 18, tenemos: 5, faltan: 13, excedido: 0 }] };
        const { unmount } = montar({ resumen2027 });
        expect(screen.getByRole('region', { name: 'Cupos 2027' })).toHaveTextContent('Tenemos 5 de 18');
        unmount();
        montar();
        expect(screen.queryByRole('region', { name: 'Cupos 2027' })).not.toBeInTheDocument();
    });
});
