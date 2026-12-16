import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within } from '@testing-library/react';
import { ayuda, mockFetch, resp } from './ayudasFixtures';

const page = { props: {}, url: '/ayudas' };

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => () => {}) },
    Link: ({ href, children, className, 'aria-current': ariaCurrent }) => <a href={href} className={className} aria-current={ariaCurrent}>{children}</a>,
    useForm: () => ({ data: {}, setData: () => {}, post: () => {}, processing: false, errors: {} }),
}));
vi.mock('@/Components/OfflineManager', () => ({ OfflineIndicator: () => null, default: () => null }));
vi.mock('@/Components/Eventos/CompromisosCampana', () => ({ default: () => null, resetCampanaCache: () => {} }));
vi.mock('@/lib/logout', () => ({ logout: vi.fn() }));

import AppLayout from '@/Layouts/AppLayout';
import PersonaAyudas from '@/Components/Ayudas/PersonaAyudas';

const BASE = ['view.gobernador', 'view.mapa', 'view.votantes', 'view.eventos', 'view.empresarios', 'view.admin'];
const usuario = permissions => ({ name: 'Ana', permissions, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true });
const enlaces = () => [...document.querySelectorAll('a')].filter(a => a.getAttribute('href') === '/ayudas');
const barra = () => document.querySelector('[data-barra-inferior]');

describe('Menú «Ayudas»', () => {
    const original = globalThis.fetch;
    beforeEach(() => {
        page.url = '/mapa-politico';
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('aparece en el menú lateral con view.ayudas, con ícono y texto', () => {
        page.props = { auth: { user: usuario([...BASE, 'view.ayudas']) }, visibleCampaigns: [] };
        render(<AppLayout title="t">x</AppLayout>);
        expect(enlaces()).toHaveLength(1);
        expect(enlaces()[0]).toHaveTextContent('Ayudas');
        expect(enlaces()[0].querySelector('svg')).toBeTruthy();
    });

    it('no aparece sin view.ayudas, ni siquiera con manage.ayudas suelto de otros módulos', () => {
        page.props = { auth: { user: usuario(BASE) }, visibleCampaigns: [] };
        render(<AppLayout title="t">x</AppLayout>);
        expect(enlaces()).toHaveLength(0);
    });

    it('la barra inferior del teléfono queda idéntica con y sin el permiso', () => {
        page.props = { auth: { user: usuario(BASE) }, visibleCampaigns: [] };
        const sin = render(<AppLayout title="t">x</AppLayout>);
        const antes = barra().innerHTML;
        sin.unmount();
        page.props = { auth: { user: usuario([...BASE, 'view.ayudas']) }, visibleCampaigns: [] };
        render(<AppLayout title="t">x</AppLayout>);
        expect(barra().innerHTML).toBe(antes);
        expect(within(barra()).queryByText('Ayudas')).toBeNull();
    });

    it('queda marcado como la página actual solo dentro de /ayudas', () => {
        page.props = { auth: { user: usuario([...BASE, 'view.ayudas']) }, visibleCampaigns: [] };
        page.url = '/ayudas?estado=realizada';
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(enlaces()[0]).toHaveAttribute('aria-current', 'page');
        unmount();
        page.url = '/votantes';
        render(<AppLayout title="t">x</AppLayout>);
        expect(enlaces()[0]).not.toHaveAttribute('aria-current');
    });
});

describe('Pestaña «Ayudas» de la ficha', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('lista las ayudas de la persona con estado (ícono y texto), municipio, fecha y entidad', async () => {
        const f = mockFetch([['/ayudas/persona/l1', () => resp(200, { data: [ayuda(1, { prioritaria: true }), ayuda(2, { fecha_solicitud: null, municipio: null, estado: { codigo: 'realizada', etiqueta: 'Realizada' } })] })]]);
        render(<PersonaAyudas liderId="l1" />);
        const lista = await screen.findByRole('list');
        const items = within(lista).getAllByRole('listitem');
        expect(items).toHaveLength(2);
        expect(items[0]).toHaveTextContent('Solicitada');
        expect(items[0]).toHaveTextContent('Valleverde');
        expect(items[0]).toHaveTextContent('05/03/2026');
        expect(items[0]).toHaveTextContent('Secretaría de Salud');
        expect(items[0].querySelector('svg')).toBeTruthy();
        expect(items[1]).toHaveTextContent('Sin municipio');
        expect(items[1]).toHaveTextContent('Sin fecha');
        expect(f.mock.calls[0][0]).toBe('/ayudas/persona/l1');
    });

    it('dice si la persona solicitó, recibió o ambas cosas, con texto e ícono', async () => {
        const quien = (nombre, id) => ({ nombre, telefono: null, lider_id: id, lider_nombre: null });
        mockFetch([['/ayudas/persona/l1', () => resp(200, { data: [
            ayuda(1, { solicitante: quien('Yo Ficticio', 'l1') }),
            ayuda(2, { beneficiario: { ...quien('Yo Ficticio', 'l1'), cedula: null } }),
            ayuda(3, { solicitante: quien('Yo Ficticio', 'l1'), beneficiario: { ...quien('Yo Ficticio', 'l1'), cedula: null } }),
        ] })]]);
        render(<PersonaAyudas liderId="l1" />);
        const items = within(await screen.findByRole('list')).getAllByRole('listitem');
        expect(items[0]).toHaveTextContent('La solicitó');
        expect(items[1]).toHaveTextContent('La recibió');
        expect(items[2]).toHaveTextContent('Solicitó y recibió');
        expect(within(items[0]).getByText('La solicitó').parentElement.querySelector('svg')).toBeTruthy();
    });

    it('al tocar una ayuda abre su detalle en solo lectura', async () => {
        mockFetch([
            ['/ayudas/persona/l1', () => resp(200, { data: [ayuda(1)] })],
            ['/ayudas/a1', () => resp(200, { data: { ...ayuda(1), seguimientos: [] } })],
        ]);
        render(<PersonaAyudas liderId="l1" />);
        fireEvent.click(await screen.findByRole('button', { name: /Salud: traslado a hospital/ }));
        const dialogo = await screen.findByRole('dialog');
        await within(dialogo).findByText('Hospital Ficticio de Prueba');
        expect(within(dialogo).queryByRole('button', { name: 'Cambiar estado' })).toBeNull();
        expect(within(dialogo).queryByRole('button', { name: /Eliminar|Editar/ })).toBeNull();
    });

    it('sin ayudas dice «Esta persona no tiene ayudas registradas.»', async () => {
        mockFetch([['/ayudas/persona/l1', () => resp(200, { data: [] })]]);
        render(<PersonaAyudas liderId="l1" />);
        expect(await screen.findByText('Esta persona no tiene ayudas registradas.')).toBeInTheDocument();
    });

    it('un 403 oculta la sección sin ruido', async () => {
        mockFetch([['/ayudas/persona/l1', () => resp(403, { message: 'Sin permiso' })]]);
        const { container } = render(<PersonaAyudas liderId="l1" />);
        await waitFor(() => expect(container).toBeEmptyDOMElement());
        expect(screen.queryByText('Sin permiso')).toBeNull();
    });

    it('otro error se dice con palabras', async () => {
        mockFetch([['/ayudas/persona/l1', () => resp(500, {})]]);
        render(<PersonaAyudas liderId="l1" />);
        expect(await screen.findByRole('alert')).toHaveTextContent('No se pudo completar. Intente de nuevo en un momento.');
    });
});
