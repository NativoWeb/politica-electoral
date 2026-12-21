import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, within, cleanup } from '@testing-library/react';

const page = { props: {}, url: '/mapa-politico' };
vi.mock('@inertiajs/react', () => ({ usePage: () => page, router: { get: vi.fn(), reload: vi.fn(), visit: vi.fn() }, Head: () => null, Link: ({ children }) => children }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
const abrir = vi.hoisted(() => vi.fn());
vi.mock('@/Components/PersonaPanel', () => ({ default: ({ personId }) => { abrir(personId); return null; } }));
vi.mock('@/Components/CrearLiderModal', () => ({ default: () => null }));
vi.mock('@/lib/offlineDb', () => ({ downloadMunicipio: vi.fn(), downloadProvincia: vi.fn(), isDownloaded: vi.fn().mockResolvedValue(false), getAllOfflineData: vi.fn().mockResolvedValue(null) }));
import MapaPolitico from '@/Pages/MapaPolitico';

const CARGOS = ['Candidato Alcaldía 2027', 'Candidato Concejo 2027'];
const data = [
    { id: 'p1', nombre: 'Ana Ficticia', municipio: 'Girón', barrio: 'Centro', tipo_registro: 'Líderes, Directorio, Municipal', cargo: 'Candidato Alcaldía 2027', partido: 'Partido Z', telefono: '3001112233', votos: 0 },
    { id: 'p2', nombre: 'Beto Inventado', municipio: 'Lebrija', tipo_registro: 'Líderes', cargo: 'Candidato Concejo 2027', votos: 120 },
];
const montar = (cargo) => render(<MapaPolitico data={data} municipios={[]} filters={{ cargo }} cargosPorTipo={{ todos: CARGOS }} />);

describe('Vista 2027: lista compacta en tablet', () => {
    beforeEach(() => {
        page.props = { auth: { user: { campaign: { id: 'cd', name: 'CD' }, permissions: [] } }, visibleCampaigns: [{ id: 'cd', name: 'CD' }] };
        globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}')));
        window.matchMedia = window.matchMedia || (() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
        abrir.mockClear();
    });
    afterEach(cleanup);

    it('la tabla de 8 columnas solo aparece desde 1280 px y la lista compacta cubre la tablet', () => {
        montar(CARGOS.join(','));
        const lista = screen.getByRole('list', { name: 'Candidatos 2027' });
        expect(lista.parentElement.className).toContain('min-[1280px]:hidden');
        expect(document.querySelector('table').className).toContain('hidden');
        expect(document.querySelector('table').className).toContain('min-[1280px]:table');
    });

    it('cada persona muestra nombre, municipio · barrio, cargo, partido y teléfono; votos solo si existen', () => {
        montar(CARGOS.join(','));
        const [a, b] = within(screen.getByRole('list', { name: 'Candidatos 2027' })).getAllByRole('listitem');
        ['Ana Ficticia', 'Girón · Centro', 'Candidato Alcaldía 2027', 'Partido Z', '3001112233'].forEach(t => expect(a).toHaveTextContent(t));
        expect(a).not.toHaveTextContent('votos');
        expect(b).toHaveTextContent('120 votos');
        expect(b).toHaveTextContent('Lebrija');
    });

    it('los tipos se colapsan con «+N» a partir de 3', () => {
        montar(CARGOS.join(','));
        const [a, b] = within(screen.getByRole('list', { name: 'Candidatos 2027' })).getAllByRole('listitem');
        expect(a).toHaveTextContent('+1');
        expect(within(a).getByText('+1')).toHaveAttribute('title', 'Líderes, Directorio, Municipal');
        expect(b).not.toHaveTextContent('+');
    });

    it('tocar la fila abre la ficha y la estrella existe sin abrirla', () => {
        montar(CARGOS.join(','));
        const [a] = within(screen.getByRole('list', { name: 'Candidatos 2027' })).getAllByRole('listitem');
        fireEvent.click(within(a).getByRole('button', { name: /Ana Ficticia/ }));
        expect(abrir).toHaveBeenCalledWith('p1');
        expect(within(a).getAllByRole('button').length).toBeGreaterThan(1);
    });

    it('la vista normal no cambia: sin lista compacta y con la tabla siempre', () => {
        montar('Líder');
        expect(screen.queryByRole('list', { name: 'Candidatos 2027' })).not.toBeInTheDocument();
        expect(document.querySelector('table').className).not.toContain('hidden');
    });
});
