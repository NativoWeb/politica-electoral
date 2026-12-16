import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, cleanup } from '@testing-library/react';
import { ayuda, resp } from './ayudasFixtures';

const page = { props: {} };
vi.mock('@inertiajs/react', () => ({ usePage: () => page, router: { reload: vi.fn() } }));
vi.mock('@/lib/offlineDb', () => ({
    getOfflinePersona: vi.fn().mockResolvedValue(null),
    offlineUpdatePersona: vi.fn(), offlineCreateNexo: vi.fn(), offlineDeleteNexo: vi.fn(),
}));

import PersonaPanel from '@/Components/PersonaPanel';
import VotanteDetail from '@/Components/VotanteDetail';

const CD = { id: 'cd', name: 'Centro Democrático', whatsapp_enabled: true, is_subcampaign: false };
const persona = (extra = {}) => ({
    id: 'l1', source: 'lider', campaign_id: 'cd', nombre: 'Beto Muestra', municipio: 'Valleverde', cargo: 'Líder',
    nexos: [], contactos: [], info_politica: [], referidos: [], municipios_influencia: [], partidos: [], ...extra,
});

function json(body, status = 200) {
    return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}
function mockServidor(ficha, ayudas = () => json({ data: [ayuda(1)] })) {
    globalThis.fetch = vi.fn((url) => {
        const u = String(url);
        if (u.startsWith('/ayudas/persona/')) return ayudas();
        if (u.includes('posibles-duplicados')) return json({ data: [] });
        return json(ficha);
    });
}
const pedidoAyudas = () => globalThis.fetch.mock.calls.filter(([u]) => String(u).startsWith('/ayudas/persona/'));

describe('Ayudas en la ficha de Mapa Político (PersonaPanel)', () => {
    const original = globalThis.fetch;
    beforeEach(() => { Element.prototype.scrollIntoView = vi.fn(); });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('con view.ayudas muestra la pestaña «Ayudas» con la lista de la persona', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.ayudas'] } }, visibleCampaigns: [] };
        mockServidor(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Ayudas' }));
        expect(await screen.findByText('Salud: traslado a hospital')).toBeInTheDocument();
        expect(pedidoAyudas()[0][0]).toBe('/ayudas/persona/l1');
    });

    it('sin view.ayudas no hay pestaña ni se pide nada', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.mapa'] } }, visibleCampaigns: [] };
        mockServidor(persona());
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        await screen.findByText('Beto Muestra');
        expect(screen.queryByRole('button', { name: 'Ayudas' })).toBeNull();
        expect(pedidoAyudas()).toHaveLength(0);
    });

    it('una ficha abierta por alcance político (solo lectura) también muestra la pestaña, sin botón de crear', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.ayudas', 'manage.ayudas'] } }, visibleCampaigns: [] };
        mockServidor(persona({ via_alcance: true }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Ayudas' }));
        expect(await screen.findByText('Salud: traslado a hospital')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Nueva ayuda/ })).toBeNull();
    });

    it('un 403 al cargar quita la pestaña en silencio', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.ayudas'] } }, visibleCampaigns: [] };
        mockServidor(persona(), () => Promise.resolve(resp(403, {})));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Ayudas' }));
        await vi.waitFor(() => expect(screen.queryByRole('button', { name: 'Ayudas' })).toBeNull());
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('la persona sin ayudas muestra el mensaje vacío', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.ayudas'] } }, visibleCampaigns: [] };
        mockServidor(persona(), () => json({ data: [] }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Ayudas' }));
        expect(await screen.findByText('Esta persona no tiene ayudas registradas.')).toBeInTheDocument();
    });
});

describe('Ayudas en la ficha de Votantes (VotanteDetail)', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    const montar = (permissions, data = persona()) => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions } }, visibleCampaigns: [] };
        mockServidor(data);
        render(<VotanteDetail data={data} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={[]} showToast={vi.fn()} />);
    };

    it('con view.ayudas muestra la sección «Ayudas» y carga la lista al abrirla', async () => {
        montar(['view.ayudas']);
        expect(pedidoAyudas()).toHaveLength(0);
        fireEvent.click(screen.getByRole('button', { name: /Ayudas/i }));
        expect(await screen.findByText('Salud: traslado a hospital')).toBeInTheDocument();
        expect(pedidoAyudas()[0][0]).toBe('/ayudas/persona/l1');
    });

    it('sin view.ayudas no aparece la sección', () => {
        montar(['view.votantes']);
        expect(screen.queryByRole('button', { name: /^Ayudas$/i })).toBeNull();
    });

    it('un 403 al cargar oculta el contenido de la sección en silencio', async () => {
        page.props = { auth: { user: { campaign: CD, canWrite: true, permissions: ['view.ayudas'] } }, visibleCampaigns: [] };
        mockServidor(persona(), () => Promise.resolve(resp(403, {})));
        render(<VotanteDetail data={persona()} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={[]} showToast={vi.fn()} />);
        fireEvent.click(screen.getByRole('button', { name: /Ayudas/i }));
        await vi.waitFor(() => expect(pedidoAyudas()).toHaveLength(1));
        await vi.waitFor(() => expect(screen.queryByRole('button', { name: /Ayudas/i })).toBeNull());
        expect(screen.queryByRole('alert')).toBeNull();
    });
});
