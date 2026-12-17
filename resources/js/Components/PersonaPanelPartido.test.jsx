import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react';

const page = { props: {} };

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { reload: vi.fn() },
}));

vi.mock('@/lib/offlineDb', () => ({
    getOfflinePersona: vi.fn().mockResolvedValue(null),
    offlineUpdatePersona: vi.fn(),
    offlineCreateNexo: vi.fn(),
    offlineDeleteNexo: vi.fn(),
}));

import PersonaPanel from './PersonaPanel';

const CD = { id: 'cd', name: 'Grupo Prueba', whatsapp_enabled: true, is_subcampaign: false };
const PARTIDOS = ['PARTIDO ALFA', 'PARTIDO BETA', 'ALFA, BETA', 'GAMA - DELTA', 'PARTIDO OMEGA'];

function persona(extra = {}) {
    return {
        id: 'l1', source: 'lider', campaign_id: 'cd', nombre: 'Qpt Prueba', municipio: 'Girón', cargo: 'Líder', partido: 'PARTIDO BETA',
        nexos: [], contactos: [], info_politica: [], referidos: [], municipios_influencia: [], partidos: PARTIDOS, ...extra,
    };
}

function json(body, status = 200) {
    return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}

function mockFetch(record) {
    globalThis.fetch = vi.fn((url, options = {}) => {
        if ((options.method || 'GET') !== 'GET') return json({ success: true });
        if (url.includes('posibles-duplicados')) return json({ data: [] });
        return json(record);
    });
}

const puts = () => globalThis.fetch.mock.calls.filter(([, o = {}]) => o.method === 'PUT');
const abrirLista = () => fireEvent.click(screen.getByRole('button', { name: /Partido/ }));
const lista = () => within(screen.getByRole('listbox', { name: 'Partido' }));
const opciones = () => lista().queryAllByRole('option').map(o => o.textContent);

describe('PersonaPanel partido', () => {
    const originalFetch = globalThis.fetch;

    beforeEach(() => {
        page.props = { auth: { user: { campaign: CD, canWrite: true } }, visibleCampaigns: [CD] };
        Element.prototype.scrollIntoView = vi.fn();
    });

    afterEach(() => {
        globalThis.fetch = originalFetch;
    });

    it('shows the partido in Básicos and in the header without opening any other tab', async () => {
        mockFetch(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);

        expect(await screen.findByText('Girón · Líder · PARTIDO BETA')).toBeInTheDocument();
        expect(screen.getByText('Partido').nextElementSibling).toHaveTextContent('PARTIDO BETA');
    });

    it('says "Sin partido" when the ficha has none', async () => {
        mockFetch(persona({ partido: null }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);

        await screen.findByText('Qpt Prueba');
        expect(screen.getByText('Partido').nextElementSibling).toHaveTextContent('Sin partido');
        expect(screen.getByText('Girón · Líder')).toBeInTheDocument();
    });

    it('offers the selector in Básicos when editing and shares the value with Política', async () => {
        mockFetch(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));

        abrirLista();
        fireEvent.click(lista().getByRole('option', { name: 'PARTIDO OMEGA' }));
        expect(screen.getByRole('button', { name: /Partido/ })).toHaveTextContent('PARTIDO OMEGA');

        fireEvent.click(screen.getByRole('button', { name: /Politica/i }));
        expect(screen.getByRole('button', { name: /Partido/ })).toHaveTextContent('PARTIDO OMEGA');

        abrirLista();
        fireEvent.click(lista().getByRole('option', { name: 'PARTIDO ALFA' }));
        fireEvent.click(screen.getByRole('button', { name: /Basicos/i }));
        expect(screen.getByRole('button', { name: /Partido/ })).toHaveTextContent('PARTIDO ALFA');
    });

    it('sends the chosen partido when saving', async () => {
        mockFetch(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
        abrirLista();
        fireEvent.click(lista().getByRole('option', { name: 'PARTIDO OMEGA' }));
        fireEvent.click(screen.getByRole('button', { name: /Guardar/ }));

        await waitFor(() => expect(puts()).toHaveLength(1));
        expect(JSON.parse(puts()[0][1].body).partido).toBe('PARTIDO OMEGA');
    });

    it('sends an empty partido only when the user picks "Sin partido"', async () => {
        mockFetch(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
        abrirLista();
        fireEvent.click(lista().getByRole('option', { name: 'Sin partido' }));
        fireEvent.click(screen.getByRole('button', { name: /Guardar/ }));

        await waitFor(() => expect(puts()).toHaveLength(1));
        expect(JSON.parse(puts()[0][1].body).partido).toBe('');
    });

    it('keeps a saved partido that is not in the catalog: shown as "(actual)" and not lost on save', async () => {
        mockFetch(persona({ partido: 'PARTIDO SIN TILDE' }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));

        expect(screen.getByRole('button', { name: /Partido/ })).toHaveTextContent('PARTIDO SIN TILDE');
        abrirLista();
        expect(opciones().slice(0, 2)).toEqual(['Sin partido', 'PARTIDO SIN TILDE (actual)']);
        expect(lista().getByRole('option', { name: 'PARTIDO SIN TILDE (actual)' })).toHaveAttribute('aria-selected', 'true');

        fireEvent.click(lista().getByRole('option', { name: 'PARTIDO SIN TILDE (actual)' }));
        fireEvent.click(screen.getByRole('button', { name: /Guardar/ }));
        await waitFor(() => expect(puts()).toHaveLength(1));
        expect(JSON.parse(puts()[0][1].body).partido).toBe('PARTIDO SIN TILDE');
    });

    it('saving without touching the partido does not erase it', async () => {
        mockFetch(persona({ partido: 'PARTIDO SIN TILDE' }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: /Guardar/ }));

        await waitFor(() => expect(puts()).toHaveLength(1));
        expect(JSON.parse(puts()[0][1].body).partido).toBe('PARTIDO SIN TILDE');
    });

    it('lists simple parties first and coalitions under a separator', async () => {
        mockFetch(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
        abrirLista();

        expect(opciones()).toEqual(['Sin partido', 'PARTIDO ALFA', 'PARTIDO BETA', 'PARTIDO OMEGA', 'ALFA, BETA', 'GAMA - DELTA']);
        const separador = screen.getByText('Coalición / varios');
        expect(separador.compareDocumentPosition(lista().getByRole('option', { name: 'ALFA, BETA' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(separador.compareDocumentPosition(lista().getByRole('option', { name: 'PARTIDO OMEGA' })) & Node.DOCUMENT_POSITION_PRECEDING).toBeTruthy();
    });

    it('filters the list as the user types, ignoring accents and case', async () => {
        mockFetch(persona({ partidos: [...PARTIDOS, 'CENTRO DEMOCRÀTICO'] }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
        abrirLista();

        fireEvent.change(screen.getByLabelText('Buscar partido'), { target: { value: 'democratico' } });
        expect(opciones()).toEqual(['CENTRO DEMOCRÀTICO']);

        fireEvent.change(screen.getByLabelText('Buscar partido'), { target: { value: 'omeg' } });
        expect(opciones()).toEqual(['PARTIDO OMEGA']);

        fireEvent.change(screen.getByLabelText('Buscar partido'), { target: { value: 'zzz' } });
        expect(lista().queryAllByRole('option')).toHaveLength(0);
        expect(screen.getByText('Sin resultados')).toBeInTheDocument();
    });

    it('stays read-only without write permission and via alcance político', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: false } }, visibleCampaigns: [CD] };
        mockFetch(persona());
        const { unmount } = render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        await screen.findByText('Qpt Prueba');
        expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Partido/ })).not.toBeInTheDocument();
        expect(screen.getByText('Partido').nextElementSibling).toHaveTextContent('PARTIDO BETA');
        unmount();

        page.props = { auth: { user: { campaign: CD, canWrite: true } }, visibleCampaigns: [CD] };
        mockFetch(persona({ via_alcance: true }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        await screen.findByText('Qpt Prueba');
        expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Partido/ })).not.toBeInTheDocument();
    });

    describe('teclado', () => {
        const boton = () => screen.getByRole('button', { name: /Partido/ });
        const buscador = () => screen.getByLabelText('Buscar partido');
        const tecla = (el, key) => fireEvent.keyDown(el, { key });
        async function editar(onClose = vi.fn()) {
            mockFetch(persona());
            render(<PersonaPanel personId="l1" onClose={onClose} />);
            fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
            return onClose;
        }

        it('opening moves the focus to the search box and wires aria-expanded / aria-controls', async () => {
            await editar();
            expect(boton()).toHaveAttribute('aria-expanded', 'false');
            abrirLista();
            expect(buscador()).toHaveFocus();
            expect(boton()).toHaveAttribute('aria-expanded', 'true');
            expect(boton()).toHaveAttribute('aria-controls', lista().getByRole('option', { name: 'Sin partido' }).closest('[role="listbox"]').id);
            expect(lista().getByRole('option', { name: 'PARTIDO BETA' })).toHaveAttribute('aria-selected', 'true');
            expect(lista().getByRole('option', { name: 'PARTIDO ALFA' })).toHaveAttribute('aria-selected', 'false');
        });

        it('arrows move the highlight (aria-activedescendant) and Enter picks it, returning the focus to the button', async () => {
            await editar();
            abrirLista();
            // opens on the current value (PARTIDO BETA, third option)
            const activo = () => document.getElementById(buscador().getAttribute('aria-activedescendant'));
            expect(activo()).toHaveTextContent('PARTIDO BETA');
            tecla(buscador(), 'ArrowDown');
            expect(activo()).toHaveTextContent('PARTIDO OMEGA');
            tecla(buscador(), 'ArrowDown');
            expect(activo()).toHaveTextContent('ALFA, BETA');
            tecla(buscador(), 'ArrowUp');
            tecla(buscador(), 'Enter');

            expect(boton()).toHaveTextContent('PARTIDO OMEGA');
            expect(boton()).toHaveFocus();
            expect(screen.queryByLabelText('Buscar partido')).not.toBeInTheDocument();
            fireEvent.click(screen.getByRole('button', { name: /Guardar/ }));
            await waitFor(() => expect(puts()).toHaveLength(1));
            expect(JSON.parse(puts()[0][1].body).partido).toBe('PARTIDO OMEGA');
        });

        it('typing filters ignoring accents and Enter picks the first match', async () => {
            await editar();
            abrirLista();
            fireEvent.change(buscador(), { target: { value: 'omég' } });
            tecla(buscador(), 'Enter');
            expect(boton()).toHaveTextContent('PARTIDO OMEGA');
        });

        it('ArrowDown on the closed button opens the list', async () => {
            await editar();
            boton().focus();
            tecla(boton(), 'ArrowDown');
            expect(buscador()).toHaveFocus();
        });

        it('Escape with the list open closes only the list, keeps the ficha and the edits, and focuses the button', async () => {
            const onClose = await editar();
            abrirLista();
            tecla(buscador(), 'Escape');

            expect(onClose).not.toHaveBeenCalled();
            expect(screen.queryByLabelText('Buscar partido')).not.toBeInTheDocument();
            expect(boton()).toHaveFocus();
            expect(boton()).toHaveAttribute('aria-expanded', 'false');
            expect(screen.getByRole('button', { name: /Guardar/ })).toBeInTheDocument();
        });

        it('Escape with the list closed still closes the ficha', async () => {
            const onClose = await editar();
            boton().focus();
            tecla(boton(), 'Escape');
            expect(onClose).toHaveBeenCalledTimes(1);
        });

        it('Tab closes the list without picking anything', async () => {
            await editar();
            abrirLista();
            tecla(buscador(), 'Tab');
            expect(screen.queryByLabelText('Buscar partido')).not.toBeInTheDocument();
            expect(boton()).toHaveTextContent('PARTIDO BETA');
        });

        it('a partido outside the catalog is still highlighted and selected with the keyboard', async () => {
            mockFetch(persona({ partido: 'PARTIDO SIN TILDE' }));
            render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
            fireEvent.click(await screen.findByRole('button', { name: 'Editar' }));
            abrirLista();
            expect(document.getElementById(buscador().getAttribute('aria-activedescendant'))).toHaveTextContent('PARTIDO SIN TILDE (actual)');
            tecla(buscador(), 'Enter');
            expect(boton()).toHaveTextContent('PARTIDO SIN TILDE');
        });
    });
});
