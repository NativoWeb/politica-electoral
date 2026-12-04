// Lives outside Pages/: app.jsx bundles every Pages/**/*.jsx file into the app.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within, cleanup } from '@testing-library/react';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, prefetch: _p, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => ({ props: {}, url: '/' }),
    router: { on: vi.fn(() => () => {}), visit: vi.fn() },
}));
vi.mock('react-leaflet', () => ({ MapContainer: () => <div data-testid="mapa" />, useMap: () => ({ fitBounds: () => {} }), GeoJSON: () => null }));
vi.mock('recharts', () => {
    const Nada = () => null;
    return { ResponsiveContainer: ({ children }) => <div>{children}</div>, BarChart: () => <div />, Bar: Nada, CartesianGrid: Nada, Tooltip: Nada, XAxis: Nada, YAxis: Nada };
});
// The ficha itself is VotanteDetail (its own tests): here only who opens it and how it closes.
vi.mock('@/Components/Reportes/FichaPersona', () => ({
    default: ({ personId, puedeMapa, onClose, onSaved }) => (
        <div role="dialog" aria-label="Ficha de la persona" data-persona={personId} data-mapa={String(puedeMapa)}>
            <button type="button" onClick={onSaved}>Guardar ficha</button>
            <button type="button" onClick={onClose}>Cerrar ficha</button>
        </div>
    ),
}));

import Tablero from '@/Pages/CampanasElectorales/Tablero';
import { limpiarCacheMapa } from '@/Components/CampanasElectorales/MapaCalor';
import { aplicarConfirmacion, estadoPersonasDe, normalizarTablero, queryPersonas, textoConfirmo } from '@/lib/campanas';
import { GIRON, IDS, tableroData } from './tableroFixtures';

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const original = globalThis.fetch;
const originalMatchMedia = window.matchMedia;
const ANA = 'a0000000-0000-4000-8000-000000000001';
const LUIS = 'a0000000-0000-4000-8000-000000000002';

const persona = (id, nombre, over = {}) => ({
    id, nombre, cedula: '1098000001', celular: '310 555 0001', barrio: 'Centro', puesto_votacion: 'Colegio 1', es_lider: false,
    municipio: 'GIRÓN', tipo: 'Votantes', cargo: null, partido: null, destacado: false,
    confirmado: false, descripcion: null, confirmado_por_nombre: null, confirmado_at: null, version: 0, ...over,
});

let rutas;
let personas;
function servidor() {
    globalThis.fetch = vi.fn((url, opciones = {}) => {
        const u = String(url);
        const r = Object.keys(rutas).find(k => u.includes(k));
        if (!r) return json({ success: false }, 404);
        return rutas[r](u, opciones);
    });
}
const llamadas = (parte, metodo = 'GET') => globalThis.fetch.mock.calls.filter(([u, o]) => String(u).includes(parte) && (o?.method ?? 'GET') === metodo);

function conPersonas(over = {}) {
    const data = tableroData(over);
    data.can = { edit: true, ver_personas: true, confirmar: true, ...(over.can ?? {}) };
    data.totales.confirmados = { total: 3, fichas: 375, pct: 0.008, lideres: 1, lideres_fichas: 5 };
    data.territorios = data.territorios.map(t => ({ ...t, confirmados: { total: t.id === IDS.giron ? 3 : 0, lideres: t.id === IDS.giron ? 1 : 0 } }));
    return data;
}

beforeEach(() => {
    limpiarCacheMapa();
    window.history.replaceState(null, '', '/campanas-electorales/x/tablero');
    personas = [persona(ANA, 'Ana Pérez', { es_lider: true }), persona(LUIS, 'Luis Gómez', { confirmado: true, confirmado_por_nombre: 'Marta', confirmado_at: '2026-12-03T15:00:00+00:00', version: 2 })];
    rutas = {
        '.geojson': () => json({ type: 'FeatureCollection', features: [] }),
        [`/tablero/territorio/${IDS.giron}/personas`]: (u) => json({ success: true, data: personas, meta: { total: 60, page: Number(new URL(u, "http://x").searchParams.get("page") ?? 1), per_page: 25 }, can: { confirmar: true } }),
        [`/confirmaciones/${ANA}`]: (u, o) => json({
            success: true, cambio: true,
            data: { id: ANA, ...JSON.parse(o.body), confirmado: true, descripcion: null, confirmado_por_nombre: 'Yo', confirmado_at: '2026-12-09T15:00:00+00:00', version: 1 },
            conteos: { [IDS.giron]: { total: 4, lideres: 2 } },
        }),
        [`/votantes/${ANA}`]: () => json({ success: true, data: { id: ANA } }),
    };
    servidor();
});

afterEach(() => {
    cleanup();
    globalThis.fetch = original;
    window.matchMedia = originalMatchMedia;
    window.history.replaceState(null, '', '/');
    vi.restoreAllMocks();
});

const filaDe = (nombre) => screen.getByRole('button', { name: nombre }).closest('[data-persona]');
const lista = () => screen.getByRole('list', { name: 'Territorios' });
const enLista = (nombre) => within(lista()).getByRole('button', { name: nombre });
const tarjeta = (nombre) => within(document.querySelector('[data-resumen]')).getByRole('region', { name: nombre });
const telefonoMovil = () => {
    window.matchMedia = vi.fn((q) => ({ matches: /max-width: 1023px/.test(q), media: q, addEventListener: () => {}, removeEventListener: () => {} }));
};

describe('Personas del tablero (ADR-F7)', () => {
    it('without view.votantes a territory only fills the cards: no people, no list asked', () => {
        const data = conPersonas({ can: { ver_personas: false, confirmar: false } });
        render(<Tablero {...data} />);
        expect(enLista('Girón')).not.toHaveAttribute('aria-expanded');
        fireEvent.click(enLista('Girón'));
        expect(screen.getByRole('heading', { name: 'Girón', level: 2 })).toBeInTheDocument();
        expect(tarjeta('Confirmados')).toHaveTextContent('3');
        expect(screen.queryByRole('table', { name: /Personas de/ })).toBeNull();
        expect(llamadas('/personas')).toHaveLength(0);
        expect(window.location.search).toBe(`?sel=${IDS.giron}`);
        fireEvent.click(screen.getByRole('button', { name: 'Ver todo' }));
        expect(tarjeta('Confirmados')).toHaveTextContent('3 de 375 fichas');
    });

    it('choosing a territory in the list opens its people under the map, in the URL; marking one moves its card and the total', async () => {
        render(<Tablero {...conPersonas()} />);
        expect(tarjeta('Confirmados')).toHaveTextContent('Líderes confirmados 1 de 5');
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        expect(enLista('Girón')).toHaveAttribute('aria-expanded', 'true');
        expect(enLista('Girón')).toHaveAttribute('aria-current', 'true');
        expect(enLista('Girón')).toHaveAttribute('aria-controls', `personas-${IDS.giron}`);
        expect(screen.getByRole('heading', { name: 'Personas de Girón' })).toBeInTheDocument();
        expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}`);
        expect(screen.getByText('60 personas')).toBeInTheDocument();
        expect(within(filaDe('Luis Gómez')).getByText('Confirmó Marta · 3 dic')).toBeInTheDocument();
        expect(within(filaDe('Ana Pérez')).getByRole('link', { name: '310 555 0001' })).toHaveAttribute('href', 'tel:3105550001');
        expect(tarjeta('Confirmados')).toHaveTextContent('3de ellos 1 líder');

        fireEvent.click(within(filaDe('Ana Pérez')).getByRole('checkbox', { name: 'Confirmado: Ana Pérez' }));
        await waitFor(() => expect(tarjeta('Confirmados')).toHaveTextContent('4de ellos 2 líderes'));
        const put = llamadas(`/confirmaciones/${ANA}`, 'PUT');
        expect(put).toHaveLength(1);
        expect(JSON.parse(put[0][1].body)).toEqual({ confirmado: true, version: 0 });
        expect(within(filaDe('Ana Pérez')).getByRole('checkbox')).toBeChecked();
        expect(within(filaDe('Ana Pérez')).getByText('Confirmó Yo · 9 dic')).toBeInTheDocument();
        expect(within(filaDe('Ana Pérez')).getByText('C.C. 1098000001')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Ver todo' }));
        expect(tarjeta('Confirmados')).toHaveTextContent('4 de 375 fichas');
        expect(tarjeta('Confirmados')).toHaveTextContent('Líderes confirmados 2 de 5');
        expect(window.location.search).toBe('');
    });

    it('the people table has the columns of the Mapa Político plus Confirmado and Nota, with the star and WhatsApp', async () => {
        personas[0] = { ...personas[0], cargo: 'Líder comunal', partido: 'CENTRO DEMOCRÁTICO', destacado: true, tipo: 'Líderes' };
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const tabla = screen.getByRole('table', { name: 'Personas de Girón' });
        expect(within(tabla).getAllByRole('columnheader').map(c => c.textContent)).toEqual(['ConfirmadoConf.', 'Nombre', 'Municipio', 'Barrio/Vereda', 'Tipo', 'Cargo', 'Partido', 'Teléfono', 'Nota']);
        const celdas = within(filaDe('Ana Pérez')).getAllByRole('cell').map(c => c.textContent);
        expect(celdas.slice(2, 7)).toEqual(['GIRÓN', 'CentroColegio 1', 'Líderes', 'Líder comunal', 'CENTRO DEMOCRÁTICO']);
        expect(within(filaDe('Ana Pérez')).getByRole('img', { name: 'Destacado' })).toBeInTheDocument();
        expect(within(filaDe('Luis Gómez')).queryByRole('img', { name: 'Destacado' })).toBeNull();
        expect(within(filaDe('Luis Gómez')).getAllByRole('cell').map(c => c.textContent).slice(5, 7)).toEqual(['—', '—']);
        expect(within(filaDe('Ana Pérez')).getByRole('link', { name: 'WhatsApp a Ana Pérez' })).toHaveAttribute('href', 'https://wa.me/573105550001');
        expect(within(filaDe('Ana Pérez')).getByRole('link', { name: 'WhatsApp a Ana Pérez' })).toHaveAttribute('rel', 'noopener noreferrer');
        // The table scrolls inside its own box, never the page.
        expect(tabla.parentElement.className).toMatch(/\boverflow-x-auto\b/);
    });

    it('a phone without enough digits has no WhatsApp; without a phone it says so', async () => {
        personas[0] = { ...personas[0], celular: '123' };
        personas[1] = { ...personas[1], celular: null };
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        expect(within(filaDe('Ana Pérez')).queryByRole('link', { name: /WhatsApp/ })).toBeNull();
        expect(within(filaDe('Luis Gómez')).getByText('Sin celular')).toBeInTheDocument();
    });

    it('tapping the chosen row folds its people and tapping again unfolds them; another territory replaces them', async () => {
        rutas[`/tablero/territorio/${IDS.lebrija}/personas`] = () => json({ success: true, data: [persona(LUIS, 'Luis Gómez')], meta: { total: 1, page: 1, per_page: 25 }, can: { confirmar: true } });
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        fireEvent.click(enLista('Girón'));
        expect(screen.queryByRole('table', { name: 'Personas de Girón' })).toBeNull();
        expect(enLista('Girón')).toHaveAttribute('aria-expanded', 'false');
        expect(enLista('Girón')).toHaveAttribute('aria-current', 'true');
        expect(window.location.search).toBe(`?sel=${IDS.giron}`);
        fireEvent.click(enLista('Girón'));
        expect(await screen.findByRole('table', { name: 'Personas de Girón' })).toBeInTheDocument();
        fireEvent.click(enLista('Lebrija'));
        expect(await screen.findByRole('table', { name: 'Personas de Lebrija' })).toBeInTheDocument();
        expect(screen.queryByRole('table', { name: 'Personas de Girón' })).toBeNull();
        expect(enLista('Girón')).not.toHaveAttribute('aria-current');
        expect(screen.getByRole('heading', { name: 'Lebrija', level: 2 })).toBeInTheDocument();
    });

    it('a double click sends one PUT and a 409 says another operator changed it and reloads the list', async () => {
        let soltar;
        rutas[`/confirmaciones/${ANA}`] = () => new Promise(r => { soltar = () => r(new Response(JSON.stringify({ success: false, message: 'Otra persona cambió esta fila hace un momento: revisa antes de guardar.' }), { status: 409, headers: { 'Content-Type': 'application/json' } })); });
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const casilla = within(filaDe('Ana Pérez')).getByRole('checkbox');
        fireEvent.click(casilla);
        fireEvent.click(casilla);
        expect(llamadas(`/confirmaciones/${ANA}`, 'PUT')).toHaveLength(1);
        const antes = llamadas('/personas').length;
        soltar();
        expect(await within(filaDe('Ana Pérez')).findByRole('alert')).toHaveTextContent('Otra persona cambió esta fila');
        await waitFor(() => expect(llamadas('/personas').length).toBe(antes + 1));
        expect(tarjeta('Confirmados')).toHaveTextContent('3de ellos 1 líder');
    });

    it('without write.data the boxes and descriptions are disabled and it says so', async () => {
        rutas[`/tablero/territorio/${IDS.giron}/personas`] = () => json({ success: true, data: personas, meta: { total: 2, page: 1, per_page: 25 }, can: { confirmar: false } });
        render(<Tablero {...conPersonas({ can: { confirmar: false } })} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        expect(within(filaDe('Ana Pérez')).getByRole('checkbox')).toBeDisabled();
        expect(within(filaDe('Ana Pérez')).getByRole('textbox')).toBeDisabled();
        expect(screen.getByText(/Solo consulta/)).toBeInTheDocument();
    });

    it('the description is saved on Enter, only when it changed', async () => {
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const campo = within(filaDe('Ana Pérez')).getByRole('textbox', { name: 'Descripción de Ana Pérez' });
        fireEvent.blur(campo);
        expect(llamadas(`/confirmaciones/${ANA}`, 'PUT')).toHaveLength(0);
        fireEvent.change(campo, { target: { value: '  Llamar   mañana ' } });
        fireEvent.keyDown(campo, { key: 'Enter' });
        await waitFor(() => expect(llamadas(`/confirmaciones/${ANA}`, 'PUT')).toHaveLength(1));
        expect(JSON.parse(llamadas(`/confirmaciones/${ANA}`, 'PUT')[0][1].body)).toEqual({ descripcion: 'Llamar mañana', version: 0 });
    });

    it('writing the description and then clicking the box saves both, one after the other, without a 409', async () => {
        let fila = { confirmado: false, descripcion: null, version: 0 };
        const soltar = [];
        rutas[`/confirmaciones/${ANA}`] = (u, o) => new Promise(r => soltar.push(() => {
            const b = JSON.parse(o.body);
            if (b.version !== fila.version) {
                r(new Response(JSON.stringify({ success: false, message: 'Otra persona cambió esta fila hace un momento: revisa antes de guardar.' }), { status: 409, headers: { 'Content-Type': 'application/json' } }));
                return;
            }
            fila = { ...fila, ...('confirmado' in b ? { confirmado: b.confirmado } : {}), ...('descripcion' in b ? { descripcion: b.descripcion } : {}), version: fila.version + 1 };
            r(new Response(JSON.stringify({ success: true, cambio: true, data: { id: ANA, ...fila, confirmado_por_nombre: fila.confirmado ? 'Yo' : null, confirmado_at: fila.confirmado ? '2026-12-09T15:00:00+00:00' : null }, conteos: {} }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        }));
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const campo = within(filaDe('Ana Pérez')).getByRole('textbox', { name: 'Descripción de Ana Pérez' });
        const casilla = within(filaDe('Ana Pérez')).getByRole('checkbox');
        fireEvent.change(campo, { target: { value: 'Va con la familia' } });
        // Clicking the box blurs the field first: the description goes out, and the box must not be lost meanwhile.
        fireEvent.blur(campo);
        expect(casilla).toBeEnabled();
        fireEvent.click(casilla);
        expect(casilla).toBeChecked();
        expect(llamadas(`/confirmaciones/${ANA}`, 'PUT')).toHaveLength(1);
        soltar.shift()();
        await waitFor(() => expect(llamadas(`/confirmaciones/${ANA}`, 'PUT')).toHaveLength(2));
        soltar.shift()();
        await waitFor(() => expect(within(filaDe('Ana Pérez')).getByText('Confirmó Yo · 9 dic')).toBeInTheDocument());
        const cuerpos = llamadas(`/confirmaciones/${ANA}`, 'PUT').map(([, o]) => JSON.parse(o.body));
        expect(cuerpos).toEqual([{ descripcion: 'Va con la familia', version: 0 }, { confirmado: true, version: 1 }]);
        expect(fila).toEqual({ confirmado: true, descripcion: 'Va con la familia', version: 2 });
        expect(casilla).toBeChecked();
        expect(campo).toHaveValue('Va con la familia');
        expect(within(filaDe('Ana Pérez')).queryByRole('alert')).toBeNull();
    });

    it('filters and pages go to the server and to the URL; the name opens the ficha and closing it keeps the place', async () => {
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        fireEvent.click(within(document.getElementById(`personas-${IDS.giron}`)).getByRole('button', { name: 'Líderes' }));
        await waitFor(() => expect(screen.getByRole('button', { name: 'Siguiente' })).toBeEnabled());
        fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }));
        await waitFor(() => expect(llamadas('/personas').some(([u]) => String(u).includes('tipo=lideres') && String(u).includes('page=2'))).toBe(true));
        expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}&tipo=lideres&p=2`);

        fireEvent.click(await screen.findByRole('button', { name: 'Ana Pérez' }));
        const ficha = screen.getByRole('dialog', { name: 'Ficha de la persona' });
        expect(ficha).toHaveAttribute('data-persona', ANA);
        expect(ficha).toHaveAttribute('data-mapa', 'false');
        expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}&tipo=lideres&p=2&ficha=${ANA}`);
        const antes = llamadas('/personas').length;
        fireEvent.click(screen.getByRole('button', { name: 'Guardar ficha' }));
        await waitFor(() => expect(llamadas('/personas').length).toBe(antes + 1));
        fireEvent.click(screen.getByRole('button', { name: 'Cerrar ficha' }));
        expect(screen.queryByRole('dialog', { name: 'Ficha de la persona' })).toBeNull();
        expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}&tipo=lideres&p=2`);
        expect(screen.getByText('Página 2 de 3')).toBeInTheDocument();
    });

    it('a reload with the URL opens the same territory, filters, page and ficha; a ficha it cannot open is dropped', async () => {
        window.history.replaceState(null, '', `/campanas-electorales/x/tablero?t=${IDS.giron}&estado=sin_confirmar&p=2&ficha=${ANA}`);
        const { unmount } = render(<Tablero {...conPersonas()} />);
        await screen.findByRole('button', { name: 'Ana Pérez' });
        expect(llamadas('/personas')[0][0]).toContain('estado=sin_confirmar');
        expect(llamadas('/personas')[0][0]).toContain('page=2');
        expect(screen.getByRole('dialog', { name: 'Ficha de la persona' })).toBeInTheDocument();
        // An old link with only ?t= also chooses the territory (cards and list).
        expect(screen.getByRole('heading', { name: 'Girón', level: 2 })).toBeInTheDocument();
        expect(enLista('Girón')).toHaveAttribute('aria-current', 'true');
        unmount();

        rutas[`/votantes/${ANA}`] = () => json({ success: false }, 404);
        window.history.replaceState(null, '', `/campanas-electorales/x/tablero?sel=${IDS.giron}&t=${IDS.giron}&ficha=${ANA}`);
        render(<Tablero {...conPersonas()} />);
        await waitFor(() => expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}`));
        expect(screen.queryByRole('dialog', { name: 'Ficha de la persona' })).toBeNull();
    });

    it('the comunas list starts with «Todo Bucaramanga»: its people include the fichas without comuna', async () => {
        rutas[`/tablero/territorio/${IDS.bga}/personas`] = () => json({ success: true, data: personas, meta: { total: 2, page: 1, per_page: 25 }, can: { confirmar: true } });
        const data = conPersonas();
        data.mapa = { ...data.mapa, capa: 'comunas', con_comunas: [{ id: IDS.bga, codigo: '68001', nombre: 'Bucaramanga' }] };
        render(<Tablero {...data} />);
        const comunas = screen.getByRole('list', { name: 'Comunas' });
        const filas = within(comunas).getAllByRole('listitem').map(li => li.querySelector('button').textContent);
        expect(filas).toEqual(['Todo BucaramangaTambién las fichas sin comuna', 'Comuna 1 - Norte', 'Comuna 2 - Nororiental']);
        fireEvent.click(within(comunas).getByRole('button', { name: /Todo Bucaramanga/ }));
        const seccion = await screen.findByRole('region', { name: 'Personas de todo Bucaramanga' });
        await within(seccion).findByRole('button', { name: 'Ana Pérez' });
        fireEvent.click(within(seccion).getByRole('button', { name: 'Sin comuna' }));
        await waitFor(() => expect(llamadas(`/tablero/territorio/${IDS.bga}/personas`).some(([u]) => String(u).includes('sin_comuna=1'))).toBe(true));
        expect(window.location.search).toBe(`?sel=${IDS.bga}&t=${IDS.bga}&sin_comuna=1`);
        // A comuna says its municipio in the cards' title.
        fireEvent.click(within(comunas).getByRole('button', { name: 'Comuna 1 - Norte' }));
        expect(screen.getByRole('heading', { name: 'Bucaramanga · Comuna 1 - Norte', level: 2 })).toBeInTheDocument();
    });

    it('on a desktop «Ir a sus personas» under the chosen row takes the focus to the people under the map', async () => {
        Element.prototype.scrollIntoView = vi.fn();
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        fireEvent.click(within(lista()).getByRole('button', { name: 'Ir a sus personas, debajo del mapa' }));
        expect(document.activeElement).toBe(screen.getByRole('heading', { name: 'Personas de Girón' }));
        delete Element.prototype.scrollIntoView;
    });

    it('on a phone the people open under their row in the list, as cards like the Mapa Político (no table)', async () => {
        telefonoMovil();
        personas[0] = { ...personas[0], descripcion: 'Va con la familia', partido: 'CENTRO DEMOCRÁTICO', destacado: true, tipo: 'Líderes', cargo: 'Coordinadora' };
        rutas = { [`/confirmaciones/${ANA}/historial`]: () => json({ success: true, data: [] }), ...rutas };
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const filaGiron = document.getElementById(`territorio-${IDS.giron}`);
        expect(within(filaGiron).getByRole('list', { name: 'Personas de Girón' })).toBeInTheDocument();
        expect(screen.queryByRole('table', { name: 'Personas de Girón' })).toBeNull();
        expect(screen.queryByRole('heading', { name: 'Personas de Girón' })).toBeNull();
        const fila = filaDe('Ana Pérez');
        expect(fila.tagName).toBe('LI');
        expect(fila.querySelector('[data-linea="lugar"]')).toHaveTextContent('GIRÓN · CENTRO DEMOCRÁTICO');
        expect(fila.querySelector('[data-linea="contacto"]')).toHaveTextContent('310 555 0001 · Centro · Colegio 1');
        expect(fila.querySelector('[data-linea="contacto"]').className).toMatch(/\btruncate\b/);
        expect(within(fila).getByRole('img', { name: 'Destacado' })).toBeInTheDocument();
        expect(within(fila).getByText('Líderes')).toBeInTheDocument();
        expect(within(fila).getByText('Coordinadora')).toBeInTheDocument();
        expect(within(fila).getByRole('link', { name: 'WhatsApp a Ana Pérez' }).className).toMatch(/\bw-11\b/);
        expect(within(fila).queryByRole('textbox')).toBeNull();
        expect(within(fila).getByText('«Va con la familia»')).toBeInTheDocument();
        fireEvent.click(within(fila).getByRole('button', { name: 'Nota/Historial' }));
        expect(within(fila).getByRole('textbox', { name: 'Descripción de Ana Pérez' })).toHaveValue('Va con la familia');
        expect(within(fila).getByRole('button', { name: 'Ocultar nota' })).toHaveAttribute('aria-expanded', 'true');
        await waitFor(() => expect(llamadas(`/confirmaciones/${ANA}/historial`)).toHaveLength(1));
        const caja = within(fila).getByRole('checkbox').closest('label');
        expect(caja.className).toMatch(/\bw-11\b/);
        expect(caja.className).toMatch(/\bh-11\b/);
    });

    it('the history shows only what stands today: who confirmed and the current note with who wrote it', async () => {
        telefonoMovil();
        personas[0] = { ...personas[0], descripcion: 'Va con la familia' };
        rutas = { [`/confirmaciones/${ANA}/historial`]: () => json({ success: true, data: {
            confirmado: true, confirmado_por: 'Operadora Uno', confirmado_at: '2026-12-03T14:00:00Z',
            descripcion: 'Va con la familia', descripcion_por: 'Operadora Dos', descripcion_at: '2026-12-04T15:00:00Z',
        } }), ...rutas };
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        await screen.findByRole('button', { name: 'Ana Pérez' });
        const fila = filaDe('Ana Pérez');
        fireEvent.click(within(fila).getByRole('button', { name: 'Nota/Historial' }));
        await within(fila).findByText(/Operadora Uno marcó Confirmado/);
        expect(within(fila).getByText(/Operadora Dos escribió: «Va con la familia»/)).toBeInTheDocument();
        expect(within(fila).queryByText(/borró/)).toBeNull();
    });

    it('a page past the end from the URL lands on the last page the server answers', async () => {
        rutas[`/tablero/territorio/${IDS.giron}/personas`] = () => json({ success: true, data: personas, meta: { total: 30, page: 2, per_page: 25 }, can: { confirmar: true } });
        window.history.replaceState(null, '', `/campanas-electorales/x/tablero?sel=${IDS.giron}&t=${IDS.giron}&p=99`);
        render(<Tablero {...conPersonas()} />);
        await screen.findByRole('button', { name: 'Ana Pérez' });
        expect(llamadas('/personas')[0][0]).toContain('page=99');
        await waitFor(() => expect(window.location.search).toBe(`?sel=${IDS.giron}&t=${IDS.giron}&p=2`));
        expect(screen.getByText('Página 2 de 2')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Siguiente' })).toBeDisabled();
    });

    it('a failed list says so with «Reintentar», inside the people box', async () => {
        let falla = true;
        rutas[`/tablero/territorio/${IDS.giron}/personas`] = () => (falla ? json({ message: 'Server Error' }, 500) : json({ success: true, data: personas, meta: { total: 2, page: 1, per_page: 25 }, can: { confirmar: true } }));
        render(<Tablero {...conPersonas()} />);
        fireEvent.click(enLista('Girón'));
        const caja = document.getElementById(`personas-${IDS.giron}`);
        expect(await within(caja).findByRole('alert')).toHaveTextContent('No pudimos cargar las personas.');
        falla = false;
        fireEvent.click(within(caja).getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByRole('button', { name: 'Ana Pérez' })).toBeInTheDocument();
    });
});

describe('Contrato de personas (lib)', () => {
    it('reads and writes the URL state, dropping what is not valid', () => {
        expect(estadoPersonasDe(`?t=${IDS.giron}&tipo=x&estado=confirmados&p=-3&q=ana&ficha=nope`))
            .toEqual({ t: IDS.giron, tipo: '', estado: 'confirmados', sinComuna: false, q: 'ana', p: 1, ficha: null });
        expect(queryPersonas({ t: IDS.giron, tipo: 'lideres', estado: '', sinComuna: true, q: '', p: 3, ficha: null }))
            .toBe(`?t=${IDS.giron}&tipo=lideres&sin_comuna=1&p=3`);
        expect(queryPersonas({ t: null, tipo: 'lideres', estado: '', sinComuna: false, q: 'x', p: 4, ficha: null })).toBe('');
    });

    it('applies one change to the board: the territory counts from the server and the totals by the delta', () => {
        const data = conPersonas();
        const t = normalizarTablero(data);
        const despues = aplicarConfirmacion(t, { confirmado: true, esLider: true }, { confirmado: false }, { [IDS.giron]: { total: 2, lideres: 0 } });
        expect(despues.porId[IDS.giron].confirmados).toEqual({ total: 2, lideres: 0 });
        expect(despues.totales.confirmados.total).toBe(2);
        expect(despues.totales.confirmados.lideres).toBe(0);
        expect(t.totales.confirmados.total).toBe(3);
        expect(GIRON.confirmados).toBeUndefined();
    });

    it('«Confirmó Ana · 3 dic» in Bogotá time, nothing when not confirmed', () => {
        expect(textoConfirmo({ confirmado: true, confirmadoPor: 'Ana', confirmadoAt: '2026-12-04T03:00:00+00:00' })).toBe('Confirmó Ana · 3 dic');
        expect(textoConfirmo({ confirmado: false, confirmadoPor: 'Ana', confirmadoAt: null })).toBe('');
    });
});
