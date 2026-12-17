import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent } from '@testing-library/react';

const page = { props: {}, url: '/empresarios' };

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { reload: vi.fn(), visit: vi.fn(), on: vi.fn(() => () => {}) },
    Link: ({ href, children, className, 'aria-current': ariaCurrent, 'aria-label': ariaLabel, title }) => <a href={href} className={className} aria-current={ariaCurrent} aria-label={ariaLabel} title={title}>{children}</a>,
    useForm: () => ({ data: {}, setData: () => {}, post: () => {}, processing: false, errors: {} }),
}));
vi.mock('@/Components/OfflineManager', () => ({ OfflineIndicator: () => null, default: () => null }));
vi.mock('@/Components/Eventos/CompromisosCampana', () => ({ default: () => null, resetCampanaCache: () => {} }));
vi.mock('@/lib/logout', () => ({ logout: vi.fn() }));

import AppLayout from '@/Layouts/AppLayout';

const ALL = ['view.gobernador', 'view.mapa', 'view.votantes', 'view.eventos', 'view.empresarios', 'view.admin'];

describe('AppLayout mobile tab bar', () => {
    const original = globalThis.fetch;
    beforeEach(() => {
        page.url = '/empresarios';
        page.props = { auth: { user: { name: 'Ana', permissions: ALL, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true } }, visibleCampaigns: [] };
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('uses the short "Empresas" label and lets every tab shrink and wrap to two lines', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const tab = [...document.querySelectorAll('a')].find(a => a.getAttribute('href') === '/empresarios' && a.textContent.trim() === 'Empresas');
        expect(tab, 'mobile tab with the short label').toBeTruthy();
        expect(tab.className).toContain('min-w-0');
        expect(tab.querySelector('span.line-clamp-2')).toBeTruthy();
        // The desktop sidebar keeps the full name.
        expect(screen.getAllByText('Empresarios').length).toBeGreaterThan(0);
    });

    it('shows Flujos in the WhatsApp menu without changing its route', () => {
        page.props.features = { whatsapp: true };
        render(<AppLayout title="t">x</AppLayout>);

        const flowLink = [...document.querySelectorAll('a')]
            .find((link) => link.getAttribute('href') === '/admin/whatsapp');

        expect(flowLink).toHaveTextContent('Flujos');
        expect(flowLink.querySelector('svg')).toHaveClass('w-4', 'h-4', 'shrink-0');
    });
});

describe('AppLayout campaign wording and the "Campañas electorales" entry', () => {
    const original = globalThis.fetch;
    const user = (permissions) => ({ name: 'Ana', permissions, campaign: { id: 'cd', name: 'Centro Democrático' }, canEditElectoral: true });
    const electoralLinks = () => [...document.querySelectorAll('a')].filter(a => a.getAttribute('href') === '/campanas-electorales');

    beforeEach(() => {
        page.url = '/mapa-politico';
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('labels the header with the grupo político of the user', () => {
        page.props = { auth: { user: user(ALL) }, visibleCampaigns: [] };
        render(<AppLayout title="t">x</AppLayout>);
        expect(screen.getByTitle('Grupo político: Centro Democrático')).toHaveTextContent('Grupo político:Centro Democrático');
        expect(screen.queryByText(/Campaña:/)).not.toBeInTheDocument();
    });

    it('hides the entry when the features prop does not arrive or the module is off', () => {
        page.props = { auth: { user: user(['*']) }, visibleCampaigns: [] };
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(electoralLinks()).toHaveLength(0);
        unmount();

        page.props = { auth: { user: user(['*']) }, visibleCampaigns: [], features: { campanas: false } };
        render(<AppLayout title="t">x</AppLayout>);
        expect(electoralLinks()).toHaveLength(0);
    });

    it('shows the entry in the sidebar only with the module on and view.campanas or manage.campanas', () => {
        page.props = { auth: { user: user(ALL) }, visibleCampaigns: [], features: { campanas: true } };
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(electoralLinks()).toHaveLength(0);
        unmount();

        for (const perm of ['view.campanas', 'manage.campanas']) {
            page.props = { auth: { user: user([...ALL, perm]) }, visibleCampaigns: [], features: { campanas: true } };
            const view = render(<AppLayout title="t">x</AppLayout>);
            const links = electoralLinks();
            expect(links, perm).toHaveLength(1);
            expect(links[0]).toHaveTextContent('Campañas electorales');
            view.unmount();
        }
    });
});

describe('AppLayout "Auditoria" entry', () => {
    const original = globalThis.fetch;
    const auditLinks = () => [...document.querySelectorAll('a')].filter(a => a.getAttribute('href') === '/admin/auditoria');
    const as = (permissions, canEditElectoral = true) => {
        page.props = { auth: { user: { name: 'Ana', permissions, campaign: { id: 'cd', name: 'CD' }, canEditElectoral } }, visibleCampaigns: [] };
    };
    beforeEach(() => {
        page.url = '/mapa-politico';
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('is not in the menu for who opens the Admin page (it is a card there)', () => {
        as(['view.admin', 'audit.view']);
        render(<AppLayout title="t">x</AppLayout>);
        expect(auditLinks()).toHaveLength(0);
    });

    it('stays in the menu for an auditor without the Admin page', () => {
        as(['view.mapa', 'audit.view']);
        render(<AppLayout title="t">x</AppLayout>);
        expect(auditLinks().length).toBeGreaterThan(0);
    });

    it('stays for a grupo político admin whose Admin entry is only Usuarios', () => {
        as(['view.admin', 'manage.users', 'audit.view'], false);
        render(<AppLayout title="t">x</AppLayout>);
        expect(auditLinks().length).toBeGreaterThan(0);
    });
});

describe('AppLayout without the electoral results (auth.seesElectoralResults)', () => {
    const original = globalThis.fetch;
    const gobernadorLinks = () => [...document.querySelectorAll('a')].filter(a => a.getAttribute('href') === '/gobernador');
    const searchBoxes = () => document.querySelectorAll('input[type="text"]');
    const as = (seesElectoralResults) => {
        page.props = { auth: { user: { name: 'Ana', permissions: ALL, campaign: { id: 'x', name: 'Alejandro' }, canEditElectoral: false, seesElectoralResults } }, visibleCampaigns: [] };
    };
    beforeEach(() => {
        page.url = '/mapa-politico';
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('hides Gobernador and the search of candidates for a group without them', () => {
        as(false);
        render(<AppLayout title="t">x</AppLayout>);
        expect(gobernadorLinks()).toHaveLength(0);
        expect(searchBoxes()).toHaveLength(0);
        // The rest of the menu stays.
        expect([...document.querySelectorAll('a')].some(a => a.getAttribute('href') === '/mapa-politico')).toBe(true);
    });

    it('keeps Gobernador and the search for a group that sees them', () => {
        as(true);
        render(<AppLayout title="t">x</AppLayout>);
        expect(gobernadorLinks().length).toBeGreaterThan(0);
        expect(searchBoxes().length).toBeGreaterThan(0);
    });
});

describe('AppLayout "Reportes" entry (view.reportes)', () => {
    const original = globalThis.fetch;
    const reportLinks = () => [...document.querySelectorAll('a')].filter(a => a.getAttribute('href') === '/reportes');
    const exportTab = () => [...document.querySelectorAll('nav button')].find(b => b.textContent.trim() === 'Exportar');
    const as = (permissions) => {
        page.props = { auth: { user: { name: 'Ana', permissions, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true } }, visibleCampaigns: [] };
    };
    beforeEach(() => {
        page.url = '/mapa-politico';
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('is in the sidebar only with the permission', () => {
        as(['view.mapa']);
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(reportLinks()).toHaveLength(0);
        unmount();

        as(['view.mapa', 'view.reportes']);
        render(<AppLayout title="t">x</AppLayout>);
        expect(reportLinks()).toHaveLength(1);
        expect(reportLinks()[0]).toHaveTextContent('Reportes');
    });

    it('on a phone it is inside the Exportar sheet, which opens even where the screen has no export', () => {
        page.url = '/eventos';
        as(['view.eventos', 'view.reportes']);
        render(<AppLayout title="t">x</AppLayout>);
        // The sidebar one (desktop only, hidden by CSS on a phone) plus the one of the sheet.
        expect(reportLinks().length).toBe(1);
        fireEvent.click(exportTab());
        expect(reportLinks().length).toBe(2);
        expect(screen.queryByText('Excel')).not.toBeInTheDocument();
    });

    it('the sheet keeps Excel and PDF of the screen next to Reportes', () => {
        as(['view.mapa', 'view.reportes']);
        render(<AppLayout title="t">x</AppLayout>);
        fireEvent.click(exportTab());
        expect(screen.getByText('Excel')).toBeInTheDocument();
        expect(screen.getByText('PDF')).toBeInTheDocument();
        expect(reportLinks().length).toBe(2);
    });

    it('without the permission and without export there is no Exportar tab', () => {
        page.url = '/eventos';
        as(['view.eventos']);
        render(<AppLayout title="t">x</AppLayout>);
        expect(exportTab()).toBeUndefined();
    });
});

describe('AppLayout: submenú «2027» bajo Mapa Político', () => {
    const original = globalThis.fetch;
    const URL_2027 = '/mapa-politico?cargo=' + encodeURIComponent('Candidato Alcaldía 2027,Candidato Concejo 2027,Candidato Asamblea 2027,Candidato Edil 2027,Candidato Directorio 2027');
    const user = (permissions) => ({ name: 'Ana', permissions, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true });
    const sidebar = () => document.querySelector('aside');
    const item2027 = () => [...sidebar().querySelectorAll('a')].find(a => a.textContent.trim() === '2027' || a.getAttribute('aria-label') === '2027');
    const itemMapa = () => [...sidebar().querySelectorAll('a')].find(a => a.getAttribute('href') === '/mapa-politico');
    const tabsMovil = () => [...document.querySelector('nav[data-barra-inferior]').querySelectorAll('a')].map(a => a.textContent.trim());

    beforeEach(() => {
        window.localStorage.clear();
        page.props = { auth: { user: user(['view.mapa', 'view.votantes']) }, visibleCampaigns: [] };
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('con view.mapa aparece justo debajo de Mapa Político y lleva a la URL de los cargos 2027', () => {
        page.url = '/votantes';
        render(<AppLayout title="t">x</AppLayout>);
        const links = [...sidebar().querySelectorAll('a')];
        expect(links.indexOf(item2027())).toBe(links.indexOf(itemMapa()) + 1);
        expect(item2027().getAttribute('href')).toBe(URL_2027);
        expect(item2027().className).toContain('min-h-[44px]');
    });

    it('sin view.mapa no aparece', () => {
        page.url = '/votantes';
        page.props.auth.user = user(['view.votantes']);
        render(<AppLayout title="t">x</AppLayout>);
        expect(item2027()).toBeUndefined();
    });

    it('no entra a la barra inferior móvil: mismos tabs y orden', () => {
        page.url = '/votantes';
        render(<AppLayout title="t">x</AppLayout>);
        expect(tabsMovil()).toEqual(['Mapa', 'Votantes']);
        expect(document.querySelector('nav[data-barra-inferior]').textContent).not.toContain('2027');
    });

    it.each([
        ['/mapa-politico', 'mapa'],
        [URL_2027, '2027'],
        ['/mapa-politico?cargo=' + encodeURIComponent('Líder'), 'mapa'],
        ['/mapa-politico?cargo=' + encodeURIComponent('Líder,Candidato Alcaldía 2027'), 'mapa'],
        ['/mapa-politico?cargo=' + encodeURIComponent('candidato alcaldia 2027'), '2027'],
        ['/votantes', null],
    ])('activo excluyente en %s → %s', (url, activo) => {
        page.url = url;
        render(<AppLayout title="t">x</AppLayout>);
        expect(itemMapa().getAttribute('aria-current')).toBe(activo === 'mapa' ? 'page' : null);
        expect(item2027().getAttribute('aria-current')).toBe(activo === '2027' ? 'page' : null);
    });

    it('con el menú colapsado «2027» se ve como ícono propio y es el activo en su vista; Mapa del móvil sigue activa', () => {
        window.localStorage.setItem('sidebar-plegado', '1');
        page.url = URL_2027;
        render(<AppLayout title="t">x</AppLayout>);
        expect(item2027()).toBeDefined();
        expect(item2027().getAttribute('aria-current')).toBe('page');
        expect(itemMapa().getAttribute('aria-current')).toBeNull();
        const tabMapa = [...document.querySelector('nav[data-barra-inferior]').querySelectorAll('a')].find(a => a.textContent.trim() === 'Mapa');
        expect(tabMapa.className).toContain('text-[var(--color-accent)]');
    });
});

describe('AppLayout: submenú «2027» desplegable', () => {
    const original = globalThis.fetch;
    const URL_2027 = '/mapa-politico?cargo=' + encodeURIComponent('Candidato Alcaldía 2027,Candidato Concejo 2027,Candidato Asamblea 2027,Candidato Directorio 2027');
    const user = (permissions) => ({ name: 'Ana', permissions, campaign: { id: 'cd', name: 'CD' }, canEditElectoral: true });
    const chevron = () => document.querySelector('aside button[aria-controls]');
    const contenedor = () => document.getElementById('submenu-mapa-politico');
    const etiquetaMapa = () => [...document.querySelectorAll('aside a')].find(a => a.getAttribute('href') === '/mapa-politico');

    beforeEach(() => {
        window.localStorage.clear();
        page.url = '/mapa-politico';
        page.props = { auth: { user: user(['view.mapa', 'view.votantes']) }, visibleCampaigns: [] };
        globalThis.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: {} }) }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; vi.restoreAllMocks(); });

    it('plegado por defecto en la vista normal: aria-expanded=false y el submenú oculto', () => {
        render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toHaveAttribute('aria-expanded', 'false');
        expect(chevron()).toHaveAttribute('aria-label', 'Mostrar submenú de Mapa Politico');
        expect(contenedor()).toHaveAttribute('hidden');
        // The touch zone reaches 44 px high (pseudo-element) without making the row taller than the others.
        expect(chevron().className).toContain('before:-inset-y-1');
    });

    it('aria-controls apunta a un id que existe y contiene el ítem 2027', () => {
        render(<AppLayout title="t">x</AppLayout>);
        const id = chevron().getAttribute('aria-controls');
        expect(document.getElementById(id)).not.toBeNull();
        expect(document.getElementById(id).textContent).toContain('2027');
    });

    it('el chevron despliega y pliega (aria-expanded, visibilidad y etiqueta)', () => {
        render(<AppLayout title="t">x</AppLayout>);
        fireEvent.click(chevron());
        expect(chevron()).toHaveAttribute('aria-expanded', 'true');
        expect(chevron()).toHaveAttribute('aria-label', 'Ocultar submenú de Mapa Politico');
        expect(contenedor()).not.toHaveAttribute('hidden');
        fireEvent.click(chevron());
        expect(chevron()).toHaveAttribute('aria-expanded', 'false');
        expect(contenedor()).toHaveAttribute('hidden');
    });

    it('en la vista 2027 llega desplegado aunque la preferencia diga plegado, y no se pliega', () => {
        window.localStorage.setItem('submenu-mapa-abierto', '0');
        page.url = URL_2027;
        render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toHaveAttribute('aria-expanded', 'true');
        expect(contenedor()).not.toHaveAttribute('hidden');
        fireEvent.click(chevron());
        expect(chevron()).toHaveAttribute('aria-expanded', 'true');
        expect(window.localStorage.getItem('submenu-mapa-abierto')).toBe('0');
    });

    it('la preferencia se guarda y se recupera', () => {
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        fireEvent.click(chevron());
        expect(window.localStorage.getItem('submenu-mapa-abierto')).toBe('1');
        unmount();
        render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toHaveAttribute('aria-expanded', 'true');
    });

    it('un localStorage que lanza no rompe el menú', () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('bloqueado'); });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('bloqueado'); });
        render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(chevron());
        expect(chevron()).toHaveAttribute('aria-expanded', 'true');
    });

    it('sin view.mapa no hay chevron ni submenú; con el menú colapsado tampoco', () => {
        page.props.auth.user = user(['view.votantes']);
        const { unmount } = render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toBeNull();
        expect(contenedor()).toBeNull();
        unmount();

        page.props.auth.user = user(['view.mapa']);
        window.localStorage.setItem('sidebar-plegado', '1');
        render(<AppLayout title="t">x</AppLayout>);
        expect(chevron()).toBeNull();
        expect(contenedor()).toBeNull();
    });

    it('la etiqueta «Mapa Politico» sigue siendo un enlace a /mapa-politico, separado del chevron', () => {
        render(<AppLayout title="t">x</AppLayout>);
        expect(etiquetaMapa().getAttribute('href')).toBe('/mapa-politico');
        expect(etiquetaMapa()).toHaveTextContent('Mapa Politico');
        expect(etiquetaMapa().contains(chevron())).toBe(false);
        expect(chevron().tagName).toBe('BUTTON');
    });

    it('el activo sigue excluyente y la barra móvil no cambia', () => {
        page.url = URL_2027;
        render(<AppLayout title="t">x</AppLayout>);
        const hijo = [...document.querySelectorAll('aside a')].find(a => a.textContent.trim() === '2027');
        expect(hijo.getAttribute('aria-current')).toBe('page');
        expect(etiquetaMapa().getAttribute('aria-current')).toBeNull();
        expect([...document.querySelector('nav[data-barra-inferior]').querySelectorAll('a')].map(a => a.textContent.trim())).toEqual(['Mapa', 'Votantes']);
    });

    it('la fila de Mapa Politico lleva el fondo (enlace y chevron dentro) y la etiqueta no se parte', () => {
        page.url = '/mapa-politico';
        render(<AppLayout title="t">x</AppLayout>);
        const fila = chevron().parentElement;
        expect(fila.className).toContain('bg-white/15');
        expect(fila.contains(etiquetaMapa())).toBe(true);
        expect(etiquetaMapa().className).toContain('whitespace-nowrap');
        expect(etiquetaMapa().className).not.toContain('bg-white/15');
    });
});
