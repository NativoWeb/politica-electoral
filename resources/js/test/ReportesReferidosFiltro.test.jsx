import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, act, cleanup } from '@testing-library/react';
import { FUENTE_PERSONAS, filasDe, jsonResponse } from './reportesFixtures';

// A tiny Inertia: the page URL lives in a store that router.push/replace update, as the real client visits do.
const { store, setUrl, router } = vi.hoisted(() => {
    const store = { url: '/reportes', props: {}, listeners: new Set() };
    store.snapshot = { url: store.url, props: store.props };
    const setUrl = (url) => { store.url = url; store.snapshot = { url, props: store.props }; store.listeners.forEach(l => l()); };
    const router = {
        push: vi.fn(({ url }) => setUrl(url)),
        replace: vi.fn(({ url }) => setUrl(url)),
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
vi.mock('@/Components/PersonaPanel', () => ({ default: () => null }));
vi.mock('@/Components/VotanteDetail', () => ({ default: () => null }));

import ReportesIndex from '@/Pages/Reportes/Index';
import { limpiarFiltros, normalizarFuente, normalizarRango, textoCantidad, validarRango } from '@/lib/reportes';

// «Cantidad de personas referidas» (docs/reportes.md): a range of whole numbers next to «Referente» and
// «Tienen personas referidas». Synthetic source in the shape the backend sends.
const FUENTE_REF = {
    ...FUENTE_PERSONAS,
    filtros: [
        ...FUENTE_PERSONAS.filtros,
        {
            clave: 'quien_los_trajo', etiqueta: '¿Quién los trajo?', abierto: false, filtros: [
                { clave: 'tiene_referidos', etiqueta: 'Tienen personas referidas', tipo: 'casilla', multiple: false },
                {
                    clave: 'referidos', etiqueta: 'Cantidad de personas referidas', tipo: 'rango', multiple: false,
                    ayuda: 'Pon 10 para ver a quienes refirieron 10 personas o más.', unidad: 'personas referidas', maximo: 100000,
                },
            ],
        },
    ],
};
const PAGE_PROPS = { fuentes: [FUENTE_REF], puedeDatosPersonales: false, topes: { excel: 50000, pdf: 500 } };
const FUENTE = normalizarFuente(FUENTE_REF);

const calls = (fragment) => globalThis.fetch.mock.calls.filter(([url]) => String(url).includes(fragment));
const bodyOf = (call) => JSON.parse(call[1].body);
const filtrosDeUrl = () => new URLSearchParams(store.url.split('?')[1]).get('f');

const original = globalThis.fetch;
beforeEach(() => {
    setUrl('/reportes?fuente=personas&paso=2');
    store.props = { auth: { user: { name: 'Ana', permissions: ['view.reportes', 'view.mapa', 'view.votantes'] } } };
    store.snapshot = { url: store.url, props: store.props };
    router.push.mockClear();
    router.replace.mockClear();
});
afterEach(() => { cleanup(); globalThis.fetch = original; });

function mockApi(conteo = () => jsonResponse({ success: true, total: 42 })) {
    globalThis.fetch = vi.fn((url, options = {}) => {
        if (String(url).includes('/conteo')) return conteo(url, options);
        if (String(url).includes('/lista')) return jsonResponse({ success: true, total: 3, pagina: 1, por_pagina: 50, filas: filasDe(3) });
        return jsonResponse({}, 404);
    });
}

function abrir() {
    render(<ReportesIndex {...PAGE_PROPS} />);
    fireEvent.click(screen.getByRole('button', { name: /¿Quién los trajo\?/ }));
    return { desde: screen.getByLabelText('Desde (mínimo)'), hasta: screen.getByLabelText('Hasta (opcional)') };
}

describe('lib/reportes: cantidad de referidos', () => {
    it('reads the filter as a count (maximo) and not as years', () => {
        const f = FUENTE.filtros.find(x => x.clave === 'referidos');
        expect(f.tipo).toBe('rango');
        expect(f.maximo).toBe(100000);
        expect(f.rangos).toEqual([]);
        expect(FUENTE.filtros.find(x => x.clave === 'edad').maximo).toBeNull();
    });

    it('validates whole numbers 0..maximo and desde <= hasta; desde 0 is no minimum', () => {
        expect(validarRango('10', '', 100000)).toEqual({ rango: { desde: 10, hasta: null } });
        expect(validarRango('5000', '', 100000)).toEqual({ rango: { desde: 5000, hasta: null } });
        expect(validarRango('0', '', 100000)).toEqual({ rango: { desde: null, hasta: null } });
        expect(validarRango('', '0', 100000)).toEqual({ rango: { desde: null, hasta: 0 } });
        expect(validarRango('abc', '', 100000)).toEqual({ error: 'Escribe números enteros, por ejemplo 10.' });
        expect(validarRango('1.5', '', 100000)).toEqual({ error: 'Escribe números enteros, por ejemplo 10.' });
        expect(validarRango('100001', '', 100000).error).toMatch(/^Escribe un número entre 0 y 100.000\.$/);
        expect(validarRango('10', '5', 100000)).toEqual({ error: '«Desde» no puede ser mayor que «Hasta».' });
        // The age keeps its own words and its limit of 120.
        expect(validarRango('', '121')).toEqual({ error: 'Escribe una edad entre 0 y 120.' });
    });

    it('a saved filter keeps its numbers (above 120) and drops the wrong ones', () => {
        expect(limpiarFiltros({ referidos: { desde: 500, hasta: null } }, FUENTE)).toEqual({ referidos: { desde: 500, hasta: null } });
        expect(limpiarFiltros({ referidos: { desde: 0, hasta: null } }, FUENTE)).toEqual({});
        expect(limpiarFiltros({ referidos: { desde: 'x', hasta: -3 } }, FUENTE)).toEqual({});
        expect(normalizarRango({ desde: 7, hasta: 3 }, 100000)).toEqual({ desde: null, hasta: null });
    });

    it('says it in words, the same as the Excel header', () => {
        const u = 'personas referidas';
        expect(textoCantidad({ desde: 10, hasta: null }, u)).toBe('10 o más personas referidas');
        expect(textoCantidad({ desde: 5, hasta: 9 }, u)).toBe('De 5 a 9 personas referidas');
        expect(textoCantidad({ desde: null, hasta: 3 }, u)).toBe('Hasta 3 personas referidas');
        expect(textoCantidad({ desde: null, hasta: 1 }, u)).toBe('Hasta 1 persona referida');
        expect(textoCantidad({ desde: null, hasta: 0 }, u)).toBe('Sin personas referidas');
        expect(textoCantidad({ desde: 4, hasta: 4 }, u)).toBe('Exactamente 4 personas referidas');
    });
});

describe('Reportes: filtro «Cantidad de personas referidas»', () => {
    it('shows next to «Tienen personas referidas» with two numeric boxes, a clear label and its help', () => {
        mockApi();
        const { desde, hasta } = abrir();
        expect(screen.getByRole('group', { name: 'Cantidad de personas referidas' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Tienen personas referidas' })).toBeInTheDocument();
        for (const caja of [desde, hasta]) {
            expect(caja).toHaveAttribute('inputmode', 'numeric');
            expect(caja.className).toMatch(/min-h-11/);
        }
        expect(screen.getByText('Pon 10 para ver a quienes refirieron 10 personas o más.')).toBeInTheDocument();
        expect(filtrosDeUrl()).toBeNull();
    });

    it('typing 10 filters «10 o más», shows its chip, and the chip and «Quitar todos» remove it', () => {
        mockApi();
        const { desde } = abrir();
        fireEvent.change(desde, { target: { value: '10' } });
        expect(JSON.parse(filtrosDeUrl())).toEqual({ referidos: { desde: 10, hasta: null } });
        fireEvent.click(screen.getByRole('button', { name: 'Quitar 10 o más personas referidas' }));
        expect(filtrosDeUrl()).toBeNull();
        expect(desde).toHaveValue('');

        fireEvent.change(desde, { target: { value: '3' } });
        fireEvent.change(screen.getByLabelText('Hasta (opcional)'), { target: { value: '9' } });
        expect(screen.getByRole('button', { name: 'Quitar De 3 a 9 personas referidas' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Quitar todos los filtros' }));
        expect(filtrosDeUrl()).toBeNull();
        expect(desde).toHaveValue('');
        expect(screen.getByLabelText('Hasta (opcional)')).toHaveValue('');
    });

    it('«hasta» 0 alone means nobody referred; the checkbox keeps working next to it (both apply)', () => {
        mockApi();
        const { hasta } = abrir();
        fireEvent.change(hasta, { target: { value: '0' } });
        expect(JSON.parse(filtrosDeUrl())).toEqual({ referidos: { desde: null, hasta: 0 } });
        expect(screen.getByRole('button', { name: 'Quitar Sin personas referidas' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Tienen personas referidas' }));
        expect(JSON.parse(filtrosDeUrl())).toEqual({ referidos: { desde: null, hasta: 0 }, tiene_referidos: true });
    });

    it('an invalid pair says why, keeps what was typed and filters nothing (no count with half a filter)', async () => {
        mockApi();
        const { desde, hasta } = abrir();
        fireEvent.change(desde, { target: { value: '10' } });
        fireEvent.change(hasta, { target: { value: '5' } });
        expect(screen.getByRole('alert')).toHaveTextContent('«Desde» no puede ser mayor que «Hasta».');
        expect(screen.getByRole('alert')).toHaveTextContent('Mientras tanto no se filtra por cantidad de personas referidas.');
        expect(desde).toHaveAttribute('aria-invalid', 'true');
        expect(desde).toHaveValue('10');
        expect(filtrosDeUrl()).toBeNull();

        fireEvent.change(hasta, { target: { value: '' } });
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        fireEvent.change(desde, { target: { value: 'diez' } });
        expect(screen.getByRole('alert')).toHaveTextContent('Escribe números enteros, por ejemplo 10.');
        expect(filtrosDeUrl()).toBeNull();
        await new Promise(r => setTimeout(r, 600));
        expect(calls('/conteo').every(c => !('referidos' in bodyOf(c).spec.filtros))).toBe(true);
    });

    it('counts once after the pause, with the final numbers', async () => {
        mockApi();
        const { desde } = abrir();
        fireEvent.change(desde, { target: { value: '1' } });
        fireEvent.change(desde, { target: { value: '10' } });
        await waitFor(() => expect(calls('/conteo').length).toBe(1), { timeout: 1500 });
        expect(bodyOf(calls('/conteo')[0]).spec.filtros).toEqual({ referidos: { desde: 10, hasta: null } });
        expect(await screen.findByText('42')).toBeInTheDocument();
    });

    it('a late answer of an older count never replaces the newer one', async () => {
        const pendientes = [];
        mockApi((url, options) => new Promise((resolve) => { pendientes.push({ resolve, filtros: JSON.parse(options.body).spec.filtros }); }));
        const { desde } = abrir();
        fireEvent.change(desde, { target: { value: '10' } });
        await waitFor(() => expect(pendientes.length).toBe(1), { timeout: 1500 });
        fireEvent.change(desde, { target: { value: '11' } });
        await waitFor(() => expect(pendientes.length).toBe(2), { timeout: 1500 });
        expect(pendientes[1].filtros).toEqual({ referidos: { desde: 11, hasta: null } });

        await act(async () => { pendientes[1].resolve(jsonResponse({ success: true, total: 222 })); });
        expect(await screen.findByText('222')).toBeInTheDocument();
        await act(async () => { pendientes[0].resolve(jsonResponse({ success: true, total: 111 })); });
        expect(screen.queryByText('111')).not.toBeInTheDocument();
        expect(screen.getByText('222')).toBeInTheDocument();
    });
});
