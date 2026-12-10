import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, within } from '@testing-library/react';
import { FUENTE_PERSONAS, jsonResponse } from './reportesFixtures';

// Same tiny Inertia as Reportes.test.jsx.
const { store, setUrl, router } = vi.hoisted(() => {
    const store = { url: '/reportes', props: {}, listeners: new Set() };
    store.snapshot = { url: store.url, props: store.props };
    const setUrl = (url) => { store.url = url; store.snapshot = { url, props: store.props }; store.listeners.forEach(l => l()); };
    const router = {
        push: vi.fn(({ url }) => setUrl(url)),
        replace: vi.fn(({ url }) => setUrl(url)),
        visit: vi.fn(),
        reload: vi.fn(),
        on: vi.fn(() => () => {}),
    };
    return { store, setUrl, router };
});

vi.mock('@inertiajs/react', async () => {
    const { useSyncExternalStore } = await import('react');
    return {
        usePage: () => useSyncExternalStore(
            (l) => { store.listeners.add(l); return () => store.listeners.delete(l); },
            () => store.snapshot,
        ),
        router,
        Head: () => null,
        Link: ({ href, children, ...rest }) => <a href={href} {...rest}>{children}</a>,
    };
});
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Components/PersonaPanel', () => ({
    default: ({ personId, onClose }) => (
        <div role="dialog" aria-label="Ficha mapa">
            <p>Ficha de {personId}</p>
            <button type="button" onClick={onClose}>Cerrar ficha</button>
        </div>
    ),
}));
vi.mock('@/Components/Empresarios/OrganizacionPanel', () => ({
    default: ({ orgId, soloVer, onClose }) => (
        <div role="dialog" aria-label="Organización">
            <p>Organización {orgId}{soloVer ? ' (solo ver)' : ''}</p>
            <button type="button" onClick={onClose}>Cerrar organización</button>
        </div>
    ),
}));

import ReportesIndex from '@/Pages/Reportes/Index';

// Alcance político (docs/alcance-politico.md): the catalog sends the filter and the two columns; the screen only renders them.
const FUENTE = {
    ...FUENTE_PERSONAS,
    filtros: FUENTE_PERSONAS.filtros.map((s, i) => (i !== 0 ? s : {
        ...s,
        filtros: [...s.filtros, {
            clave: 'alcance', etiqueta: 'Alcance político', tipo: 'chips', multiple: false, por_defecto: 'origen',
            ayuda: 'Personas de otros municipios que también aparecen en el que elijas. No cambia ningún conteo de otras pantallas.',
            opciones: [
                { valor: 'origen', etiqueta: 'De este municipio' }, { valor: 'ambos', etiqueta: 'Incluir alcance político' }, { valor: 'solo', etiqueta: 'Solo alcance político' },
            ],
        }],
    })),
    columnas: [
        ...FUENTE_PERSONAS.columnas,
        { clave: 'municipios_alcance', etiqueta: 'Municipios de alcance', grupo: 'Ubicación', sensible: false, siempre: false },
        { clave: 'por_alcance', etiqueta: 'Por alcance político', grupo: 'Ubicación', sensible: false, siempre: false },
    ],
};
const PROPS = { fuentes: [FUENTE], puedeDatosPersonales: false, topes: { excel: 50000, pdf: 500 } };

const query = () => new URLSearchParams(store.url.split('?')[1]);
const filtrosUrl = () => (query().get('f') ? JSON.parse(query().get('f')) : null);
const calls = (fragment) => globalThis.fetch.mock.calls.filter(([url]) => String(url).includes(fragment));
const bodyOf = (call) => JSON.parse(call[1].body);

function mockLista(filas) {
    globalThis.fetch = vi.fn((url) => {
        if (String(url).includes('/conteo')) return jsonResponse({ success: true, total: 3 });
        if (String(url).includes('/lista')) return jsonResponse({ success: true, total: filas.length, pagina: 1, por_pagina: 50, filas });
        return jsonResponse({}, 404);
    });
}

const original = globalThis.fetch;
beforeEach(() => {
    setUrl('/reportes');
    store.props = { auth: { user: { name: 'Ana', permissions: ['view.reportes', 'view.mapa', 'view.votantes'] } } };
    store.snapshot = { url: store.url, props: store.props };
    mockLista([]);
});
afterEach(() => { cleanup(); globalThis.fetch = original; });

describe('Reportes: alcance político', () => {
    it('el filtro muestra «De este municipio» como predeterminado; elegir otro lo pone en la URL y lo resume; volver al predeterminado lo quita', () => {
        setUrl('/reportes?fuente=personas&paso=2');
        render(<ReportesIndex {...PROPS} />);
        const grupo = screen.getByRole('group', { name: 'Alcance político' });

        expect(within(grupo).getByRole('button', { name: 'De este municipio' })).toHaveAttribute('aria-pressed', 'true');
        expect(within(grupo).getAllByRole('button').map(b => b.textContent)).toEqual(['De este municipio', 'Incluir alcance político', 'Solo alcance político']);
        expect(grupo).toHaveTextContent('No cambia ningún conteo de otras pantallas.');

        fireEvent.click(within(grupo).getByRole('button', { name: 'Solo alcance político' }));
        expect(filtrosUrl()).toEqual({ alcance: 'solo' });
        expect(screen.getByRole('button', { name: 'Quitar Alcance político: Solo alcance político' })).toBeInTheDocument();

        fireEvent.click(within(grupo).getByRole('button', { name: 'Incluir alcance político' }));
        expect(filtrosUrl()).toEqual({ alcance: 'ambos' });

        fireEvent.click(within(grupo).getByRole('button', { name: 'De este municipio' }));
        expect(filtrosUrl()).toBeNull();
    });

    it('el conteo y la lista llevan el filtro alcance en el spec', async () => {
        const f = encodeURIComponent(JSON.stringify({ municipio: ['m-giron'], alcance: 'solo' }));
        setUrl(`/reportes?fuente=personas&paso=4&f=${f}&c=nombre,municipio,por_alcance`);
        mockLista([{ id: 'p1', editable: false, celdas: { nombre: 'Beto Alcance', municipio: 'Piedecuesta', por_alcance: 'Sí' } }]);
        render(<ReportesIndex {...PROPS} />);

        await waitFor(() => expect(calls('/reportes/personas/lista')).toHaveLength(1), { timeout: 1500 });
        expect(bodyOf(calls('/reportes/personas/lista')[0]).spec.filtros).toEqual({ municipio: ['m-giron'], alcance: 'solo' });
        expect((await screen.findAllByText('Beto Alcance')).length).toBeGreaterThan(0);
        expect(screen.getAllByText('Sí').length).toBeGreaterThan(0);
        expect(screen.queryByText(/agrega «Por alcance político»/)).not.toBeInTheDocument();
    });

    it('con alcance incluido y sin la columna «Por alcance político», avisa cómo ver cuáles son', async () => {
        const f = encodeURIComponent(JSON.stringify({ alcance: 'ambos' }));
        setUrl(`/reportes?fuente=personas&paso=4&f=${f}&c=nombre,municipio`);
        mockLista([{ id: 'p1', editable: true, celdas: { nombre: 'Ana Nativa', municipio: 'Girón' } }]);
        render(<ReportesIndex {...PROPS} />);

        expect(await screen.findByText(/agrega «Por alcance político» en «Cambiar datos»/)).toBeInTheDocument();
    });

    it('sin el filtro (origen) no hay aviso ni cambia nada de la lista', async () => {
        setUrl('/reportes?fuente=personas&paso=4&c=nombre,municipio');
        mockLista([{ id: 'p1', editable: true, celdas: { nombre: 'Ana Nativa', municipio: 'Girón' } }]);
        render(<ReportesIndex {...PROPS} />);

        expect((await screen.findAllByText('Ana Nativa')).length).toBeGreaterThan(0);
        expect(screen.queryByText(/alcance político/i)).not.toBeInTheDocument();
        expect(bodyOf(calls('/reportes/personas/lista')[0]).spec.filtros).toEqual({});
    });

    it('las columnas «Municipios de alcance» y «Por alcance político» se pueden elegir y no son sensibles', () => {
        setUrl('/reportes?fuente=personas&paso=3&c=nombre');
        render(<ReportesIndex {...PROPS} />);

        const porAlcance = screen.getByRole('checkbox', { name: 'Por alcance político' });
        const municipios = screen.getByRole('checkbox', { name: 'Municipios de alcance' });
        expect(porAlcance).toBeEnabled();
        expect(municipios).toBeEnabled();

        fireEvent.click(porAlcance);
        fireEvent.click(municipios);
        expect(query().get('c').split(',')).toEqual(expect.arrayContaining(['nombre', 'por_alcance', 'municipios_alcance']));
    });
});
