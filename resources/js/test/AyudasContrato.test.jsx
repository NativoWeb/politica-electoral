import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, cleanup, within } from '@testing-library/react';
import { ayuda, catalogos, contrato, listaOk, mockFetch, municipios, paginaProps, resp, seguimiento } from './ayudasFixtures';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => () => {}) },
    Head: () => null,
    usePage: () => ({ props: {}, url: '/ayudas' }),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));

import AyudasIndex from '@/Pages/Ayudas/Index';
import AyudaDetalle from '@/Components/Ayudas/AyudaDetalle';

// Keys only, recursively (an array counts as the shape of its first item).
const forma = v => {
    if (Array.isArray(v)) return v.length ? [forma(v[0])] : [];
    if (v && typeof v === 'object') return Object.fromEntries(Object.keys(v).sort().map(k => [k, forma(v[k])]));
    return typeof v === 'boolean' ? 'bool' : 'valor';
};

describe('Contrato compartido tests/Fixtures/ayudas-contrato.json', () => {
    it('las props de la página tienen las claves del contrato', () => {
        expect(forma(paginaProps())).toEqual(forma(contrato.pagina));
        expect(forma(municipios)).toEqual(forma(contrato.pagina.municipios));
        expect(forma(catalogos)).toEqual(forma(contrato.pagina.catalogos));
        expect(Object.keys(contrato.pagina).sort()).toEqual(['catalogos', 'filtros', 'municipios', 'permisos', 'territorio_limitado']);
    });

    it('el recurso, la lista, meta y resumen de los fixtures tienen las claves del contrato', () => {
        expect(forma(ayuda(1))).toEqual(forma(contrato.lista.data[0]));
        const l = listaOk([ayuda(1)]);
        expect(forma(l.meta)).toEqual(forma(contrato.lista.meta));
        expect(forma(l.resumen)).toEqual(forma(contrato.lista.resumen));
        expect(Object.keys(l).sort()).toEqual(Object.keys(contrato.lista).sort());
    });

    it('el detalle y los seguimientos tienen las claves del contrato', () => {
        expect(forma({ ...ayuda(1), seguimientos: [seguimiento('s1')] })).toEqual(forma(contrato.detalle.data));
        expect(forma(seguimiento('s1'))).toEqual(forma(contrato.detalle.data.seguimientos[0]));
    });
});

describe('Las pantallas leen el contrato tal cual lo manda el servidor', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('la página pinta municipios, lista y resumen del fixture compartido', async () => {
        mockFetch([['/ayudas/lista', () => resp(200, contrato.lista)]]);
        render(<AyudasIndex {...contrato.pagina} />);
        const lista = await screen.findByRole('list', { name: 'Ayudas' });
        expect(within(lista).getByText('Zzay Solicitante')).toBeInTheDocument();
        expect(within(lista).getAllByText('Municipio Zzay').length).toBeGreaterThan(0);
        expect(within(lista).getByText('01/12/2026')).toBeInTheDocument();
        expect(within(screen.getByLabelText('Municipio')).getByText('Municipio Zzay')).toBeInTheDocument();
        expect(screen.getByRole('region', { name: 'Por municipio' })).toHaveTextContent('Municipio Zzay');
    });

    it('el detalle pinta la ayuda y la bitácora del fixture compartido', async () => {
        mockFetch([[u => u === `/ayudas/${contrato.detalle.data.id}`, () => resp(200, contrato.detalle)]]);
        render(<AyudaDetalle ayudaId={contrato.detalle.data.id} puedeGestionar catalogos={contrato.pagina.catalogos} municipios={contrato.pagina.municipios} onClose={() => {}} />);
        const d = await screen.findByRole('dialog');
        expect(await within(d).findByText('Hospital Zzay')).toBeInTheDocument();
        const bit = within(d).getByRole('region', { name: 'Seguimiento de la ayuda' });
        expect(bit).toHaveTextContent('Nota inventada');
        expect(bit).toHaveTextContent('Usuario Zzay');
        expect(bit).toHaveTextContent('En trámite');
    });
});
