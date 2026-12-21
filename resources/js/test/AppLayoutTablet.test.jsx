import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, act } from '@testing-library/react';

const page = { props: {}, url: '/mapa-politico' };

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => () => {}) },
    Link: ({ href, children, prefetch, ...rest }) => <a href={href} {...rest}>{children}</a>,
    useForm: () => ({ data: {}, setData: () => {}, post: () => {}, processing: false, errors: {} }),
}));
vi.mock('@/Components/OfflineManager', () => ({ OfflineIndicator: () => null, default: () => null }));
vi.mock('@/Components/Eventos/CompromisosCampana', () => ({ default: () => null, resetCampanaCache: () => {} }));
vi.mock('@/lib/logout', () => ({ logout: vi.fn() }));

import AppLayout from '@/Layouts/AppLayout';

const PERMS = ['view.gobernador', 'view.mapa', 'view.votantes', 'view.eventos', 'view.empresarios', 'view.ayudas', 'view.reportes', 'view.admin'];
const aside = () => screen.getByRole('complementary', { name: 'Menú principal' });
const barra = () => document.querySelector('nav[data-barra-inferior]');

function conAncho(ancho) {
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: ancho });
}

describe('AppLayout: menú lateral desde 768 px (tablet) y barra inferior solo en celular', () => {
    const original = globalThis.fetch;
    const anchoOriginal = window.innerWidth;
    beforeEach(() => {
        window.localStorage.clear();
        page.url = '/mapa-politico';
        page.props = { auth: { user: { name: 'Ana', permissions: PERMS, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true } }, visibleCampaigns: [] };
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; conAncho(anchoOriginal); window.localStorage.clear(); });

    it('el menú lateral se muestra desde tablet (600 px) (display none por debajo)', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const cls = aside().className.split(/\s+/);
        expect(cls).toContain('hidden');
        expect(cls).toContain('tablet:flex');
        expect(cls).not.toContain('lg:flex');
        expect(cls).toContain('sticky');
    });

    it('la barra inferior se oculta desde tablet (600 px) con display none (no entra en el Tab) y sigue siendo la del celular', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const cls = barra().className.split(/\s+/);
        expect(cls).toContain('tablet:hidden');
        expect(cls).not.toContain('lg:hidden');
        expect(cls).toContain('fixed');
        const hrefs = [...barra().querySelectorAll('a')].map(a => a.getAttribute('href'));
        expect(hrefs).toEqual(['/gobernador', '/mapa-politico', '/votantes', '/eventos', '/empresarios', '/admin/territorio']);
        expect(hrefs).not.toContain('/ayudas');
        expect(hrefs).not.toContain('/reportes');
    });

    it('el menú lateral trae todos los ítems, también los que no entran en la barra del celular', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const hrefs = [...aside().querySelectorAll('a')].map(a => a.getAttribute('href'));
        expect(hrefs).toEqual(expect.arrayContaining(['/ayudas', '/reportes', '/admin/territorio']));
    });

    it('el contenido deja el espacio de la barra inferior solo en celular', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const main = document.querySelector('main');
        expect(main.className).toContain('pb-24');
        expect(main.className).toContain('tablet:pb-0');
        expect(main.className).not.toContain('lg:pb-0');
    });

    it('el encabezado: acciones de escritorio desde tablet (600 px), versión de celular hasta tablet, migas con el ancho del menú', () => {
        render(<AppLayout title="t" breadcrumb={[{ label: 'Inicio', href: '/' }, { label: 'Mapa' }]} />);
        const header = document.querySelector('header');
        expect(header.querySelector('.hidden.tablet\\:flex')).toBeTruthy();
        expect(header.querySelector('.tablet\\:hidden')).toBeTruthy();
        expect(header.querySelector('.lg\\:hidden')).toBeNull();
        const migas = [...header.querySelectorAll('div')].find(d => d.className.includes('tablet:pl-[calc(200px+1.5rem)]'));
        expect(migas).toBeTruthy();
    });

    it('en tablet (600-1023 px) el menú arranca plegado, con aria-label y title en cada ítem', () => {
        conAncho(820);
        render(<AppLayout title="t">x</AppLayout>);
        expect(aside().className).toContain('w-[64px]');
        aside().querySelectorAll('nav a').forEach(a => {
            expect(a.getAttribute('aria-label'), a.outerHTML.slice(0, 120)).toBeTruthy();
            expect(a.getAttribute('title')).toBeTruthy();
        });
        expect(screen.getByRole('button', { name: 'Mostrar el menú' })).toHaveAttribute('aria-expanded', 'false');
    });

    it('desde 1024 px arranca expandido', () => {
        conAncho(1024);
        render(<AppLayout title="t">x</AppLayout>);
        expect(aside().className).toContain('w-[200px]');
    });

    it('la preferencia guardada manda sobre el ancho', () => {
        conAncho(820);
        window.localStorage.setItem('sidebar-plegado', '0');
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(aside().className).toContain('w-[200px]');
        unmount();
        conAncho(1366);
        window.localStorage.setItem('sidebar-plegado', '1');
        render(<AppLayout title="t">x</AppLayout>);
        expect(aside().className).toContain('w-[64px]');
    });

    it('el botón de plegar guarda la elección y cambia el ancho', () => {
        conAncho(820);
        render(<AppLayout title="t">x</AppLayout>);
        fireEvent.click(screen.getByRole('button', { name: 'Mostrar el menú' }));
        expect(aside().className).toContain('w-[200px]');
        expect(window.localStorage.getItem('sidebar-plegado')).toBe('0');
    });

    it('los ítems del menú miden al menos 44 px y el ancho del menú llega al contenido como variable CSS', () => {
        render(<AppLayout title="t">x</AppLayout>);
        aside().querySelectorAll('nav a').forEach(a => expect(a.className).toContain('min-h-[44px]'));
        expect(document.querySelector('.min-h-screen').style.getPropertyValue('--menu-ancho')).toBe('200px');
    });

    it('el ítem activo sigue siendo Mapa (excluyente con 2027) y el submenú sigue plegado por defecto', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const mapa = [...aside().querySelectorAll('a')].find(a => a.getAttribute('href') === '/mapa-politico');
        expect(mapa).toHaveAttribute('aria-current', 'page');
        expect(aside().querySelector('button[aria-controls="submenu-mapa-politico"]')).toHaveAttribute('aria-expanded', 'false');
    });

    describe('«2027» con el menú plegado', () => {
        const URL_2027 = '/mapa-politico?cargo=' + encodeURIComponent('Candidato Alcaldía 2027,Candidato Concejo 2027');
        const links = () => [...aside().querySelectorAll('nav a')];
        const mapa = () => links().find(a => a.getAttribute('href') === '/mapa-politico');
        const item27 = () => links().find(a => a.getAttribute('aria-label') === '2027');

        beforeEach(() => window.localStorage.setItem('sidebar-plegado', '1'));

        it('es un ícono propio justo debajo de Mapa, con aria-label, title, 44 px y la URL de 2027', () => {
            render(<AppLayout title="t">x</AppLayout>);
            expect(item27()).toBeTruthy();
            expect(links().indexOf(item27())).toBe(links().indexOf(mapa()) + 1);
            expect(item27().getAttribute('title')).toBe('Mapa Político · 2027');
            expect(item27().getAttribute('href')).toContain('/mapa-politico?cargo=');
            expect(item27().className).toContain('min-h-[44px]');
            expect(item27().textContent.trim()).toBe('27');
            expect(aside().querySelector('button[aria-controls="submenu-mapa-politico"]')).toBeNull();
        });

        it('activo excluyente: Mapa en la vista normal, 2027 en la vista 2027', () => {
            page.url = '/mapa-politico';
            const { unmount } = render(<AppLayout title="t">x</AppLayout>);
            expect(mapa()).toHaveAttribute('aria-current', 'page');
            expect(item27()).not.toHaveAttribute('aria-current');
            unmount();
            page.url = URL_2027;
            render(<AppLayout title="t">x</AppLayout>);
            expect(item27()).toHaveAttribute('aria-current', 'page');
            expect(mapa()).not.toHaveAttribute('aria-current');
        });

        it('sin view.mapa no aparece', () => {
            page.props.auth.user.permissions = PERMS.filter(p => p !== 'view.mapa');
            render(<AppLayout title="t">x</AppLayout>);
            expect(item27()).toBeUndefined();
        });

        it('el celular no cambia: ni 2027 ni ítems de escritorio en la barra inferior', () => {
            render(<AppLayout title="t">x</AppLayout>);
            expect(barra().textContent).not.toContain('27');
            expect([...barra().querySelectorAll('a')].map(a => a.getAttribute('href'))).not.toContain(item27().getAttribute('href'));
        });
    });

    describe('cambio de ancho en vivo (girar la tablet)', () => {
        beforeEach(() => vi.useFakeTimers());
        afterEach(() => vi.useRealTimers());
        const girar = (ancho) => { conAncho(ancho); act(() => { window.dispatchEvent(new Event('resize')); vi.advanceTimersByTime(200); }); };

        it('sin preferencia guardada el menú sigue el ancho', () => {
            conAncho(820);
            render(<AppLayout title="t">x</AppLayout>);
            expect(aside().className).toContain('w-[64px]');
            girar(1180);
            expect(aside().className).toContain('w-[200px]');
            girar(800);
            expect(aside().className).toContain('w-[64px]');
        });

        it('con preferencia guardada nunca la pisa', () => {
            conAncho(820);
            window.localStorage.setItem('sidebar-plegado', '1');
            render(<AppLayout title="t">x</AppLayout>);
            girar(1366);
            expect(aside().className).toContain('w-[64px]');
        });

        it('si el usuario acaba de elegir, el giro tampoco lo cambia', () => {
            conAncho(820);
            render(<AppLayout title="t">x</AppLayout>);
            fireEvent.click(screen.getByRole('button', { name: 'Mostrar el menú' }));
            girar(700);
            expect(aside().className).toContain('w-[200px]');
        });
    });
});

describe('umbral de 600 px CSS', () => {
    it('el breakpoint tablet está definido en 600 px y las reglas de barras fijas arrancan ahí', async () => {
        const fs = await import('node:fs');
        const css = fs.readFileSync('resources/css/app.css', 'utf8');
        expect(css).toMatch(/--breakpoint-tablet:\s*600px/);
        expect(css).toMatch(/min-width:\s*600px\)\s*and\s*\(max-width:\s*1023\.98px\)/);
    });
});
