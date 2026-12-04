// Lives outside Pages/: app.jsx bundles every Pages/**/*.jsx file into the app.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within, cleanup, act } from '@testing-library/react';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
// The events section has its own tests (CampanasEventos.test.jsx); here it renders nothing.
vi.mock('@/Components/CampanasElectorales/EventosCampana', () => ({ default: () => null }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, prefetch: _p, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => ({ props: {}, url: '/' }),
    router: { on: vi.fn(() => () => {}), visit: vi.fn() },
}));
// Leaflet draws SVG paths jsdom cannot measure: each polygon becomes a button that carries its paint and tooltip.
vi.mock('react-leaflet', () => ({
    MapContainer: ({ children }) => <div data-testid="mapa">{children}</div>,
    useMap: () => ({ fitBounds: () => {} }),
    GeoJSON: ({ data, style, onEachFeature }) => (
        <div>
            {data.features.map(f => {
                const manejadores = {};
                const capa = { tip: '', tipHtml: '', bindTooltip(t) { capa.tip = typeof t === 'string' ? t : t.textContent; capa.tipHtml = typeof t === 'string' ? t : t.innerHTML; }, on(h) { Object.assign(manejadores, h); } };
                onEachFeature(f, capa);
                const s = style(f);
                return (
                    <button key={f.id} type="button" data-testid={`poligono-${f.id}`} data-fill={s.fillColor} data-dash={s.dashArray ?? ''} data-weight={s.weight} data-tip-html={capa.tipHtml} title={capa.tip} onClick={() => manejadores.click?.()}>
                        {f.properties.nombre}
                    </button>
                );
            })}
        </div>
    ),
}));
vi.mock('recharts', () => {
    const Nada = () => null;
    return {
        ResponsiveContainer: ({ children }) => <div>{children}</div>,
        BarChart: ({ children }) => <div data-testid="grafico">{children}</div>,
        Bar: ({ children }) => <div>{children}</div>,
        CartesianGrid: Nada, LabelList: Nada, Tooltip: Nada, XAxis: Nada, YAxis: Nada,
    };
});

import Tablero from '@/Pages/CampanasElectorales/Tablero';
import Lista from '@/Pages/CampanasElectorales/Lista';
import Detalle from '@/Pages/CampanasElectorales/Detalle';
import { limpiarCacheMapa } from '@/Components/CampanasElectorales/MapaCalor';
import {
    BORDES, COLORES_DENSIDAD, COLORES_TRAMO, COLORES_VOTARON, MEDIDAS, ORDENES, fechaCorta, leyendaDe, normalizarTablero, ordenarTerritorios, pinturaDe, porcentaje1,
    textoFueraDeMeta, fichasDe, textoSemana, tituloTerritorio, tramoDe,
} from '@/lib/campanas';
import {
    BGA, C01, GEO_COMUNAS_BGA, GEO_MUNICIPIOS, GIRON, IDS, LEBRIJA, PIEDE as PIEDE_BASE, campanaRaw, detalleTerritorio, tableroConReferencia, tableroData,
} from './tableroFixtures';

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const geo = (body) => Promise.resolve(new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/geo+json' } }));
const llamadas = (parte) => globalThis.fetch.mock.calls.filter(([u]) => String(u).includes(parte));

let rutas;
const original = globalThis.fetch;
const originalMatchMedia = window.matchMedia;

function servidor() {
    globalThis.fetch = vi.fn((url) => {
        const u = String(url);
        const r = Object.keys(rutas).find(k => u.includes(k));
        if (!r) return json({ success: false }, 404);
        return rutas[r](u);
    });
}

function porPantalla(movil) {
    window.matchMedia = vi.fn((q) => ({
        matches: movil && /max-width: 1023px|pointer: coarse/.test(q),
        media: q, addEventListener: () => {}, removeEventListener: () => {},
    }));
}

beforeEach(() => {
    // The board keeps the panel's territory in the URL (?sel=): every test starts clean.
    window.history.replaceState(null, '', '/');
    limpiarCacheMapa();
    window.matchMedia = originalMatchMedia;
    rutas = {
        'municipios.geojson': () => geo(GEO_MUNICIPIOS),
        'comunas.geojson?municipio=68001': () => geo(GEO_COMUNAS_BGA),
        [`/tablero/territorio/${IDS.giron}`]: () => json({ success: true, data: detalleTerritorio(GIRON) }),
        [`/tablero/territorio/${IDS.lebrija}`]: () => json({ success: true, data: detalleTerritorio(LEBRIJA) }),
        [`/tablero/territorio/${IDS.c01}`]: () => json({ success: true, data: detalleTerritorio(C01) }),
        [`/tablero/territorio/${IDS.bga}`]: () => json({ success: true, data: detalleTerritorio(BGA, { comunas: [IDS.c01, IDS.c02] }) }),
    };
    servidor();
});

afterEach(() => {
    cleanup();
    globalThis.fetch = original;
    window.matchMedia = originalMatchMedia;
    document.getElementById('global-offline-toast')?.remove();
    vi.restoreAllMocks();
});

const dibujar = async (data = tableroData()) => {
    render(<Tablero {...data} />);
    await screen.findByTestId(`poligono-${IDS.giron}`);
};
const resumen = () => document.querySelector('[data-resumen]');
const tarjeta = (nombre) => within(resumen()).getByRole('region', { name: nombre });
const lista = (nombre = 'Territorios') => screen.getByRole('list', { name: nombre });
const enLista = (nombre, l = 'Territorios') => within(lista(l)).getByRole('button', { name: nombre });
const nombresLista = (l = 'Territorios') => within(lista(l)).getAllByRole('listitem').map(li => li.querySelector('button').textContent);
const tituloResumen = () => within(resumen()).getByRole('heading', { level: 2 }).textContent;

/* ── lib ── */

describe('normalizarTablero (the contract in one place)', () => {
    it('reads the totals counting only territories with a goal, and the ranking as one list', () => {
        const t = normalizarTablero(tableroData());
        expect(t.totales.votantes).toMatchObject({ registrados: 375, conMeta: 270, meta: 300, pct: 0.9, falta: 30, metaCalculada: true });
        expect(t.totales.indice).toBe(68);
        expect(t.ranking).toMatchObject({ mejores: [IDS.lebrija, IDS.giron], porApoyar: [], unaLista: true });
        expect(t.mapa.sinPoligono).toEqual(['Bogota (2 fichas)']);
        expect(t.puedeEditar).toBe(true);
    });

    it('a ranking id the user does not see (another territory) is dropped, and pct is null without a goal', () => {
        const t = normalizarTablero(tableroData({ ranking: { mejores: ['otro', IDS.giron], por_apoyar: [] } }));
        expect(t.ranking.mejores).toEqual([IDS.giron]);
        expect(t.porId[IDS.bga].votantes).toMatchObject({ meta: null, pct: null, falta: null });
    });

    it('tramos: 0–24, 25–49, 50–74, 75–99, 100 or more; null stays null', () => {
        expect([0, 24, 25, 49, 50, 74, 75, 99, 100, 140, null].map(tramoDe)).toEqual([0, 0, 1, 1, 2, 2, 3, 3, 4, 4, null]);
    });

    it('paint (A1): always a colour; the goal where there is one, density with a dotted border where not, low coverage dashed', () => {
        const t = normalizarTablero(tableroData());
        expect(pinturaDe(t.porId[IDS.c01], 'indice')).toEqual({ clase: 'tramo', tramo: 1, borde: 'cobertura' });
        expect(pinturaDe(t.porId[IDS.c02], 'indice')).toEqual({ clase: 'densidad', tramo: 2, borde: 'cobertura' });
        expect(pinturaDe(t.porId[IDS.bga], 'indice')).toEqual({ clase: 'densidad', tramo: 3, borde: 'sin_dato' });
        expect(pinturaDe(t.porId[IDS.lebrija], 'lideres')).toEqual({ clase: 'tramo', tramo: 0, borde: null });
        expect(pinturaDe(t.porId[IDS.lebrija], 'densidad')).toEqual({ clase: 'densidad', tramo: 4, borde: null });
        expect(pinturaDe(t.porId[IDS.giron], 'votaron')).toEqual({ clase: 'densidad', tramo: 2, borde: 'sin_dato' });
        expect(pinturaDe(undefined, 'indice').clase).toBe('fuera');
        const conRef = normalizarTablero(tableroConReferencia());
        expect(pinturaDe(conRef.porId[IDS.giron], 'votaron')).toEqual({ clase: 'votaron', tramo: 1, borde: null });
    });

    it('the legend counts each drawn territory once: the goal scale always, density with its real ranges, the borders', () => {
        const t = normalizarTablero(tableroData());
        const opciones = { capa: 'municipios', densidad: t.mapa.densidad };
        const l = leyendaDe([t.porId[IDS.giron], t.porId[IDS.lebrija], t.porId[IDS.bga], t.porId[IDS.piede]], 'votantes', opciones);
        expect(l.map(sec => sec.clave)).toEqual(['tramo', 'densidad', 'bordes']);
        expect(l[0].entradas.map(e => [e.clave, e.cuantos])).toEqual([['t0', 0], ['t1', 0], ['t2', 1], ['t3', 0], ['t4', 1]]);
        expect(l[1].titulo).toBe('Sin meta: color por cantidad de fichas');
        expect(l[1].entradas.map(e => [e.clave, e.etiqueta, e.cuantos])).toEqual([['d1', '3 fichas', 1], ['d3', '100 fichas', 1]]);
        expect(l[2].entradas.map(e => [e.clave, e.cuantos])).toEqual([['borde_sin_dato', 2]]);
        const d = leyendaDe([t.porId[IDS.giron], t.porId[IDS.lebrija]], 'densidad', opciones);
        expect(d.map(sec => sec.clave)).toEqual(['densidad']);
        expect(d[0].entradas.map(e => e.clave)).toEqual(['d0', 'd1', 'd2', 'd3', 'd4']);
    });

    it('«Lo que falta» puts the most missing voters first and the ones without a goal last', () => {
        const t = normalizarTablero(tableroData());
        expect(ordenarTerritorios([t.porId[IDS.bga], t.porId[IDS.lebrija], t.porId[IDS.giron]], 'falta').map(x => x.nombre)).toEqual(['Girón', 'Lebrija', 'Bucaramanga']);
        expect(ordenarTerritorios([t.porId[IDS.lebrija], t.porId[IDS.giron]], 'nombre').map(x => x.nombre)).toEqual(['Girón', 'Lebrija']);
        expect(ORDENES.map(o => o.clave)).toEqual(['falta', 'nombre']);
    });

    it('the map is coloured by votantes, líderes or «% de los que votaron», never by the index; a comuna titles with its municipio', () => {
        expect(MEDIDAS.map(m => m.clave)).toEqual(['votantes', 'lideres', 'votaron']);
        const t = normalizarTablero(tableroData());
        expect(tituloTerritorio(t.porId[IDS.c01], t.porId)).toBe('Bucaramanga · Comuna 1 - Norte');
        expect(tituloTerritorio(t.porId[IDS.giron], t.porId)).toBe('Girón');
    });

    it('a week reads «Semana del 16 nov: 812 fichas nuevas»; a hidden count reads «menos de 5»', () => {
        expect(textoSemana({ inicio: '2026-11-16', confirmados: 812 })).toBe('Semana del 16 nov: 812 confirmados');
        expect(textoSemana({ inicio: '2026-11-16', confirmados: 1 })).toBe('Semana del 16 nov: 1 confirmado');
        expect(textoSemana({ inicio: '2026-11-16', confirmados: null })).toBe('Semana del 16 nov: menos de 5 confirmados');
        expect(fechaCorta('2025-09-22', true)).toBe('22 sep 2025');
    });
});

/* ── The screen ── */

describe('Tablero de la campaña', () => {
    it('without a choice the cards show the campaign total: N de M, %, what is missing, confirmados, the index and the states', () => {
        render(<Tablero {...tableroData()} />);
        expect(tituloResumen()).toBe('Total de la campaña');
        expect(within(resumen()).queryByRole('button', { name: 'Ver todo' })).toBeNull();
        const votantes = tarjeta('Votantes registrados');
        expect(votantes).toHaveTextContent('270 de 300');
        expect(votantes).toHaveTextContent('90 %');
        expect(votantes).toHaveTextContent('Faltan 30 votantes');
        expect(votantes).toHaveTextContent('En total hay 375, contando los territorios sin meta.');
        const lideres = tarjeta('Líderes');
        expect(lideres).toHaveTextContent('5 de 14');
        expect(lideres).toHaveTextContent('36 %');
        expect(lideres).toHaveTextContent('Faltan 9 líderes');
        expect(tarjeta('Índice de avance')).toHaveTextContent('68 de 100');
        expect(tarjeta('Estado')).toHaveTextContent('2 con meta3 sin meta');
        expect(screen.getByRole('status')).toHaveTextContent('Actualizado 10:05');
        // The old table of every territory is gone: the list beside the map has the names only.
        expect(screen.queryByRole('table', { name: 'Todos los territorios' })).toBeNull();
    });

    it('shows every warning the server sends, with its text', () => {
        render(<Tablero {...tableroData()} />);
        const avisos = within(screen.getByRole('list', { name: 'Avisos' })).getAllByRole('listitem');
        expect(avisos.map(a => a.dataset.aviso)).toEqual(['sin_metas', 'sin_lideres', 'cobertura_comuna']);
        expect(avisos[1]).toHaveTextContent('el índice llega como máximo a 60');
    });

    it('a territory name with markup stays plain text in the map tooltip and in the list', async () => {
        const malicioso = '<img src=x onerror=alert(1)>';
        const data = tableroData();
        data.territorios = data.territorios.map(t => (t.id === IDS.giron ? { ...t, nombre: malicioso } : t));
        render(<Tablero {...data} />);
        const poligono = await screen.findByTestId(`poligono-${IDS.giron}`);
        expect(poligono).toHaveAttribute('title', `${malicioso}: 50 de 100 votantes (50 %)`);
        expect(poligono.dataset.tipHtml).toContain('&lt;img');
        expect(poligono.dataset.tipHtml).not.toContain('<img');
        expect(enLista(malicioso)).toBeInTheDocument();
        expect(document.querySelector('img[src="x"]')).toBeNull();
    });

    it('the map is painted by votantes by default (never the index): goal in blue, without a goal by density with a dotted border; the legend counts what is drawn', async () => {
        await dibujar();
        const chips = within(screen.getByRole('group', { name: 'Colorear por:' })).getAllByRole('button').map(b => b.textContent);
        expect(chips).toEqual(['Votantes', 'Líderes']);
        expect(screen.getByRole('button', { name: 'Votantes' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-fill', COLORES_TRAMO[2]);
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-fill', COLORES_TRAMO[4]);
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[3]);
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('data-dash', BORDES.sin_dato.dashArray);
        expect(screen.getByTestId(`poligono-${IDS.piede}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[1]);
        expect(screen.getByTestId(`poligono-${IDS.flori}`)).toHaveAttribute('data-fill', '#ffffff');
        expect(screen.getByTestId(`poligono-${IDS.flori}`).dataset.dash).not.toBe('');
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('title', 'Girón: 50 de 100 votantes (50 %)');
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('title', 'Bucaramanga: 100 fichas (sin meta)');
        expect(document.body.innerHTML).not.toContain('#e5e7eb');

        const leyenda = screen.getByRole('list', { name: 'Leyenda del mapa' });
        const cuenta = (clave) => Number(leyenda.querySelector(`[data-leyenda="${clave}"] [aria-label]`)?.textContent ?? 0);
        expect(leyenda).toHaveTextContent('Votantes: % de la meta');
        expect(leyenda.querySelector('[data-leyenda="t4"]')).toHaveTextContent('Meta cumplida1');
        expect(cuenta('t2')).toBe(1);
        expect(cuenta('d1') + cuenta('d3')).toBe(2);
        expect(leyenda).toHaveTextContent('Sin meta: color por cantidad de fichas');
        expect(leyenda.querySelector('[data-leyenda="d3"]')).toHaveTextContent('100 fichas');
        expect(cuenta('borde_sin_dato')).toBe(2);
        expect(cuenta('fuera')).toBe(1);
        const enCampana = ['t0', 't1', 't2', 't3', 't4', 'd0', 'd1', 'd2', 'd3', 'd4'].reduce((s, c) => s + cuenta(c), 0);
        expect(enCampana + cuenta('fuera')).toBe(GEO_MUNICIPIOS.features.length);

        fireEvent.click(screen.getByRole('button', { name: 'Líderes' }));
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-fill', COLORES_TRAMO[0]);
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('title', 'Lebrija: 0 de 4 líderes (0 %)');
        expect(leyenda).toHaveTextContent('Líderes: % de la meta');
        const mapa = screen.getByRole('heading', { name: 'Mapa del avance' }).closest('section');
        expect(mapa).not.toHaveTextContent('Índice');
        expect(screen.queryByRole('button', { name: 'Índice' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Densidad' })).toBeNull();
        expect(screen.queryByRole('button', { name: '% de los que votaron' })).toBeNull();
    });

    it('says which territories have no polygon («Sin mapa: Bogota (2 fichas)») and cites the source', async () => {
        await dibujar();
        expect(screen.getByText('Sin mapa:').parentElement).toHaveTextContent('Sin mapa: Bogota (2 fichas)');
        expect(screen.getByText(/DANE, Marco Geoestadístico Nacional/)).toBeInTheDocument();
    });

    it('«Ver comunas de Bucaramanga» colours its comunas and the list follows with «Todo Bucaramanga» first', async () => {
        await dibujar();
        fireEvent.click(screen.getByRole('button', { name: 'Ver comunas de Bucaramanga' }));
        const c01 = await screen.findByTestId(`poligono-${IDS.c01}`);
        expect(c01).toHaveAttribute('data-fill', COLORES_TRAMO[1]);
        expect(c01).toHaveAttribute('data-dash', BORDES.cobertura.dashArray);
        expect(screen.getByTestId(`poligono-${IDS.c02}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[2]);
        expect(screen.getByTestId(`poligono-${IDS.c02}`)).toHaveAttribute('title', 'Comuna 2 - Nororiental: 10 fichas (sin meta) · pocas fichas con comuna');
        expect(llamadas('comunas.geojson?municipio=68001')).toHaveLength(1);
        const leyenda = screen.getByRole('list', { name: 'Leyenda del mapa' });
        expect(leyenda.querySelector('[data-leyenda="borde_cobertura"]')).toHaveTextContent('2');
        expect(leyenda.querySelector('[data-leyenda="d2"]')).toHaveTextContent('10 fichas');
        expect(screen.getByRole('heading', { name: 'Comunas de Bucaramanga (2)' })).toBeInTheDocument();
        expect(nombresLista('Comunas de Bucaramanga')).toEqual(['Todo BucaramangaTambién las fichas sin comuna', 'Comuna 1 - Norte', 'Comuna 2 - Nororiental']);
        expect(screen.getByText(/Área Metropolitana de Bucaramanga/)).toBeInTheDocument();

        fireEvent.click(enLista('Comuna 1 - Norte', 'Comunas de Bucaramanga'));
        expect(tituloResumen()).toBe('Bucaramanga · Comuna 1 - Norte');
        // Back to the municipios: a chosen comuna is no longer on screen, so the cards go back to the total.
        fireEvent.click(screen.getAllByRole('button', { name: '← Volver a los municipios' })[0]);
        await screen.findByTestId(`poligono-${IDS.giron}`);
        expect(tituloResumen()).toBe('Total de la campaña');
        expect(llamadas('municipios.geojson')).toHaveLength(1);
    });

    it('the map, the ranking and the list choose the same territory: the cards show its columns, the map outlines it, no dialog and no extra request', async () => {
        await dibujar();
        const elegirYLeer = (accion) => {
            accion();
            expect(tituloResumen()).toBe('Girón');
            expect(screen.queryByRole('dialog')).toBeNull();
            expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-weight', '3');
            expect(enLista('Girón')).toHaveAttribute('aria-current', 'true');
            const texto = resumen().textContent;
            fireEvent.click(within(resumen()).getByRole('button', { name: 'Ver todo' }));
            expect(tituloResumen()).toBe('Total de la campaña');
            expect(enLista('Girón')).not.toHaveAttribute('aria-current');
            return texto;
        };
        const desdeMapa = elegirYLeer(() => fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`)));
        const ranking = screen.getByRole('region', { name: /Cómo va cada territorio/ });
        const desdeRanking = elegirYLeer(() => fireEvent.click(within(ranking).getByRole('button', { name: /Girón/ })));
        const desdeLista = elegirYLeer(() => fireEvent.click(enLista('Girón')));
        expect(desdeMapa).toBe(desdeRanking);
        expect(desdeRanking).toBe(desdeLista);
        expect(desdeMapa).toContain('50 de 100');
        expect(desdeMapa).toContain('Faltan 50 votantes');
        expect(desdeMapa).toContain('5 de 10');
        expect(desdeMapa).toContain('Faltan 5 líderes');
        expect(desdeMapa).toContain('Con meta');
        // The campaign's index stays on the total: never on a territory.
        fireEvent.click(enLista('Girón'));
        expect(within(resumen()).queryByRole('region', { name: 'Índice de avance' })).toBeNull();
        expect(resumen()).not.toHaveTextContent('Índice');
        expect(llamadas('/tablero/territorio/')).toHaveLength(0);
    });

    it('a comuna in the cards says its municipio, its reason, «Pocas fichas con comuna» and hides 1–4 por puesto', async () => {
        await dibujar();
        fireEvent.click(screen.getByRole('button', { name: 'Ver comunas de Bucaramanga' }));
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.c01}`));
        expect(tituloResumen()).toBe('Bucaramanga · Comuna 1 - Norte');
        expect(tarjeta('Estado')).toHaveTextContent('Pocas fichas con comuna');
        expect(tarjeta('Estado')).toHaveTextContent('Solo 50 de 100 fichas de Bucaramanga (50 %) tienen comuna');
        expect(resumen()).toHaveTextContent('Incluye menos de 5 por puesto de votación.');
        expect(tarjeta('Votantes registrados')).toHaveTextContent('40 de 100');
        expect(tarjeta('Líderes')).toHaveTextContent('Sin meta');
        // Tapping another comuna replaces the figures.
        fireEvent.click(screen.getByTestId(`poligono-${IDS.c02}`));
        expect(tituloResumen()).toBe('Bucaramanga · Comuna 2 - Nororiental');
        expect(tarjeta('Estado')).toHaveTextContent('Sin meta');
    });

    it('a comuna chosen from the URL in a departmental board opens the comunas of its municipio', async () => {
        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=${IDS.c01}`);
        render(<Tablero {...tableroData()} />);
        expect(await screen.findByTestId(`poligono-${IDS.c01}`)).toBeInTheDocument();
        expect(enLista('Comuna 1 - Norte', 'Comunas de Bucaramanga')).toHaveAttribute('aria-current', 'true');
        expect(tituloResumen()).toBe('Bucaramanga · Comuna 1 - Norte');
    });

    it('a GeoJSON error says so, keeps the list, and «Reintentar» draws the map', async () => {
        let falla = true;
        rutas['municipios.geojson'] = () => (falla ? json({ message: 'Server Error' }, 500) : geo(GEO_MUNICIPIOS));
        render(<Tablero {...tableroData()} />);
        const alerta = await screen.findByText('No pudimos cargar el mapa. Elige un territorio en la lista para ver sus datos.');
        expect(alerta.closest('[role="alert"]')).not.toBeNull();
        expect(lista()).toBeInTheDocument();
        fireEvent.click(enLista('Lebrija'));
        expect(tituloResumen()).toBe('Lebrija');
        expect(screen.queryByTestId(`poligono-${IDS.giron}`)).toBeNull();
        falla = false;
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByTestId(`poligono-${IDS.giron}`)).toBeInTheDocument();
        expect(llamadas('municipios.geojson')).toHaveLength(2);
    });

    it('a campaign of one territory has no map, only the sentence, and its territory in the list', () => {
        render(<Tablero {...tableroData({ territorios: [GIRON], mapa: { capa: null, con_comunas: [], sin_poligono: [], texto: 'Esta campaña es de un solo territorio: mira el avance arriba.' } })} />);
        expect(screen.getByText('Esta campaña es de un solo territorio: mira el avance arriba.')).toBeInTheDocument();
        expect(screen.queryByTestId('mapa')).toBeNull();
        expect(llamadas('geojson')).toHaveLength(0);
        expect(nombresLista()).toEqual(['Girón']);
    });

    it('the list sorts by what is missing or by name (no index)', () => {
        render(<Tablero {...tableroData()} />);
        expect(nombresLista()).toEqual(['Girón', 'Lebrija', 'Bogota', 'Bucaramanga', 'Piedecuesta']);
        const ordenar = screen.getByRole('group', { name: 'Ordenar:' });
        expect(within(ordenar).getAllByRole('button').map(b => b.textContent)).toEqual(['Lo que falta', 'Nombre']);
        fireEvent.click(within(ordenar).getByRole('button', { name: 'Nombre' }));
        expect(nombresLista()).toEqual(['Bogota', 'Bucaramanga', 'Girón', 'Lebrija', 'Piedecuesta']);
        expect(screen.getByRole('heading', { name: 'Territorios (5)' })).toBeInTheDocument();
        // Five rows need no search box.
        expect(screen.queryByRole('searchbox', { name: 'Buscar territorio' })).toBeNull();
    });

    it('a long list is whole and searchable without accents; the chosen territory never hides behind the search', () => {
        const muchos = Array.from({ length: 25 }, (_, i) => ({ ...PIEDE_BASE, id: `m${i}`, nombre: `Municipio ${String(i).padStart(2, '0')}` }));
        muchos[3] = { ...muchos[3], nombre: 'Málaga' };
        render(<Tablero {...tableroData({ territorios: muchos, ranking: { mejores: [], por_apoyar: [], una_lista: true }, mapa: { capa: null, con_comunas: [], sin_poligono: [] } })} />);
        expect(nombresLista()).toHaveLength(25);
        expect(screen.getByRole('heading', { name: 'Territorios (25)' })).toBeInTheDocument();
        fireEvent.click(enLista('Municipio 10'));
        const buscar = screen.getByRole('searchbox', { name: 'Buscar territorio' });
        fireEvent.change(buscar, { target: { value: 'malaga' } });
        expect(nombresLista()).toEqual(['Málaga', 'Municipio 10']);
        fireEvent.change(buscar, { target: { value: 'zzz' } });
        expect(nombresLista()).toEqual(['Municipio 10']);
        fireEvent.click(within(resumen()).getByRole('button', { name: 'Ver todo' }));
        expect(screen.queryAllByRole('listitem').filter(li => li.closest('[aria-label="Territorios"]'))).toHaveLength(0);
        expect(screen.getByText('Ningún territorio con ese nombre.')).toBeInTheDocument();
    });

    it('the weekly chart counts confirmations in force: weeks as text, «menos de 5» and the pace', () => {
        render(<Tablero {...tableroData()} />);
        const s = screen.getByRole('region', { name: 'Confirmados por semana' });
        expect(s).toHaveTextContent('Faltan 49 semanas para el 31 oct 2027: hay que confirmar 1 por semana. Las últimas 4 semanas: 150 por semana.');
        expect(s).toHaveTextContent('si alguien deja de estar confirmado, sale de su semana');
        expect(s).not.toHaveTextContent('carga inicial');
        const filas = within(within(s).getByRole('table')).getAllByRole('row').slice(1).map(r => r.textContent);
        expect(filas).toEqual(['2 nov 2026812', '9 nov 2026120', '16 nov 2026menos de 5']);
    });

    it('a campaign without confirmations says so instead of an empty chart', () => {
        const data = tableroData();
        data.evolucion = { ...data.evolucion, hay_confirmados: false, semanas: [{ inicio: '2026-11-23', confirmados: 0 }], ritmo_necesario: null };
        render(<Tablero {...data} />);
        const s = screen.getByRole('region', { name: 'Confirmados por semana' });
        expect(s).toHaveTextContent('Aún no hay confirmados.');
        expect(within(s).queryByRole('table')).toBeNull();
    });

    it('without goals: the empty state, and «Ir a las metas» only for who can edit', () => {
        const vacio = {
            totales: {
                votantes: { registrados: 375, registrados_con_meta: 0, meta: null, meta_calculada: false, pct: null, falta: null },
                lideres: { registrados: 0, registrados_con_meta: 0, meta: null, meta_calculada: false, pct: null, falta: null },
                indice: null, territorios: { total: 5, con_meta: 0, sin_meta: 5, insuficientes: 0 },
            },
            avisos: [], ranking: { mejores: [], por_apoyar: [], una_lista: true },
        };
        const { unmount } = render(<Tablero {...tableroData({ ...vacio, can: { edit: true } })} />);
        expect(screen.getByText('Esta campaña aún no tiene metas. Escríbelas en la campaña para ver el avance.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a las metas' })).toHaveAttribute('href', `/campanas-electorales/${IDS.campana}`);
        expect(screen.queryByTestId('mapa')).toBeNull();
        expect(screen.queryByText('Descargar Excel')).toBeNull();
        unmount();
        render(<Tablero {...tableroData({ ...vacio, can: { edit: false } })} />);
        expect(screen.getByText('Esta campaña aún no tiene metas. Escríbelas en la campaña para ver el avance.')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Ir a las metas' })).toBeNull();
    });

    it('a download is a GET to the export URL, and a second tap while it is prepared sends nothing', async () => {
        let soltar;
        rutas['/tablero/exportar.xlsx'] = () => new Promise(r => { soltar = () => r(new Response(JSON.stringify({ message: 'Pediste varias descargas seguidas. Espera un minuto.' }), { status: 429, headers: { 'Content-Type': 'application/json' } })); });
        render(<Tablero {...tableroData()} />);
        const enlace = screen.getByRole('link', { name: 'Descargar Excel' });
        expect(enlace).toHaveAttribute('href', `/campanas-electorales/${IDS.campana}/tablero/exportar.xlsx`);
        expect(screen.getByRole('link', { name: 'Descargar PDF' })).toHaveAttribute('href', `/campanas-electorales/${IDS.campana}/tablero/exportar.pdf`);
        fireEvent.click(enlace);
        await waitFor(() => expect(enlace).toHaveAttribute('aria-busy', 'true'));
        fireEvent.click(enlace);
        expect(llamadas('/tablero/exportar.xlsx')).toHaveLength(1);
        expect(llamadas('/tablero/exportar.xlsx')[0][1]?.method ?? 'GET').toBe('GET');
        await act(async () => { soltar(); });
        await waitFor(() => expect(document.getElementById('global-offline-toast')).toHaveTextContent('Pediste varias descargas seguidas. Espera un minuto.'));
        expect(enlace).not.toHaveAttribute('aria-busy');
    });

    it('«Actualizar» asks again with ?actualizar=1 and replaces the numbers, also of the chosen territory; a 429 is said in words', async () => {
        const nuevo = tableroData();
        nuevo.totales.votantes = { ...nuevo.totales.votantes, registrados_con_meta: 280, pct: 0.9333, falta: 20 };
        nuevo.territorios = nuevo.territorios.map(t => (t.id === IDS.giron ? { ...t, votantes: { ...t.votantes, registrados: 60, pct: 0.6, falta: 40 } } : t));
        rutas['/tablero?actualizar=1'] = () => json({ success: true, data: nuevo });
        render(<Tablero {...tableroData()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        await waitFor(() => expect(tarjeta('Votantes registrados')).toHaveTextContent('280 de 300'));
        expect(llamadas('/tablero?actualizar=1')).toHaveLength(1);
        fireEvent.click(enLista('Girón'));
        expect(tarjeta('Votantes registrados')).toHaveTextContent('60 de 100');

        rutas['/tablero?actualizar=1'] = () => json({ success: false, message: 'Actualizaste el tablero varias veces seguidas. Espera un minuto y vuelve a intentarlo.' }, 429);
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        expect(await screen.findByText('Actualizaste el tablero varias veces seguidas. Espera un minuto y vuelve a intentarlo.', { selector: 'p' })).toBeInTheDocument();
        expect(tarjeta('Votantes registrados')).toHaveTextContent('60 de 100');
    });
});

describe('Correcciones del QA (2026-11-25)', () => {
    it('BUG-01: one is singular: «Falta 1 líder», «1 votante», in the cards and the ranking', () => {
        const uno = { ...GIRON, votantes: { registrados: 99, meta: 100, meta_calculada: false, pct: 0.99, falta: 1 }, lideres: { registrados: 9, meta: 10, meta_calculada: false, pct: 0.9, falta: 1 } };
        const data = tableroData({ territorios: [uno], ranking: { mejores: [IDS.giron], por_apoyar: [], una_lista: true } });
        data.totales.lideres = { registrados: 9, registrados_con_meta: 9, meta: 10, meta_calculada: false, pct: 0.9, falta: 1 };
        render(<Tablero {...data} />);
        expect(tarjeta('Líderes')).toHaveTextContent('Falta 1 líder');
        expect(tarjeta('Líderes')).not.toHaveTextContent('líderes');
        fireEvent.click(enLista('Girón'));
        expect(tarjeta('Votantes registrados')).toHaveTextContent('Falta 1 votante');
        expect(tarjeta('Líderes')).toHaveTextContent('Falta 1 líder');
        expect(screen.getByRole('region', { name: /Cómo va cada territorio/ })).toHaveTextContent('falta 1 votante');
    });

    it('BUG-07: an expired session says to reload, never «tus cambios siguen en pantalla»', async () => {
        const sesion = 'Tu sesión venció. Recarga la página para volver a entrar.';
        rutas['/tablero?actualizar=1'] = () => json({ message: 'CSRF token mismatch.' }, 419);
        rutas['municipios.geojson'] = () => json({ message: 'Unauthenticated.' }, 401);
        render(<Tablero {...tableroData()} />);
        expect(await screen.findByText(sesion, { selector: '[role="alert"] p' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        expect(await screen.findByText(sesion, { selector: 'p[role="alert"]' })).toBeInTheDocument();
        expect(document.body).not.toHaveTextContent('tus cambios siguen en pantalla');
    });

    it('a municipio with goals in its comunas says what does not count for its goal, with k', () => {
        const conMetas = { ...BGA, votantes: { registrados: 100, meta: 160, meta_calculada: false, pct: 0.625, falta: 60 }, estado: 'ok', indice: 63, tramo: { indice: 2, votantes: 2, lideres: null }, sin_comuna: 50, otras_comunas: null };
        render(<Tablero {...tableroData({ territorios: [GIRON, conMetas, C01] })} />);
        fireEvent.click(enLista('Bucaramanga'));
        expect(resumen()).toHaveTextContent('Además hay 50 fichas sin comuna y menos de 5 en comunas sin meta: no cuentan para la meta.');
    });

    it('the sentence leaves out a part that is 0, and says nothing when nothing was sent', () => {
        const t = normalizarTablero(tableroData({ territorios: [{ ...BGA, sin_comuna: 0, otras_comunas: 1 }, GIRON] }));
        expect(textoFueraDeMeta(t.porId[IDS.bga])).toBe('Además hay 1 ficha en comunas sin meta: no cuentan para la meta.');
        expect(textoFueraDeMeta(t.porId[IDS.giron])).toBe('');
        const objeto = normalizarTablero(tableroData({ territorios: [{ ...BGA, sin_comuna: { votantes: 12, lideres: 0 }, otras_comunas: 0 }] }));
        expect(textoFueraDeMeta(objeto.porId[IDS.bga])).toBe('Además hay 12 fichas sin comuna: no cuentan para la meta.');
    });
});

describe('Contrato F5-9 / F5-10', () => {
    it('falta is always the server sum by territory, never meta − registrados (comuna goals)', () => {
        // Meta 60, registrados 80: meta − registrados would be 0, but one comuna is 30 behind and the server says falta 30.
        const bga = { ...BGA, votantes: { registrados: 80, meta: 60, meta_calculada: false, pct: 1.3333, falta: 30 }, estado: 'ok', indice: 50, tramo: { indice: 2, votantes: 4, lideres: null }, sin_comuna: 12, otras_comunas: 3 };
        const data = tableroData({ territorios: [bga] });
        data.totales.votantes = { registrados: 95, registrados_con_meta: 80, meta: 60, meta_calculada: false, pct: 1.3333, falta: 30 };
        const t = normalizarTablero(data);
        expect(t.porId[IDS.bga].votantes.falta).toBe(30);
        expect(t.totales.votantes.falta).toBe(30);
        expect(normalizarTablero(tableroData({ territorios: [{ ...GIRON, votantes: { registrados: 50, meta: 100, pct: 0.5 } }] })).porId[IDS.giron].votantes.falta).toBeNull();
        render(<Tablero {...data} />);
        expect(tarjeta('Votantes registrados')).toHaveTextContent('Faltan 30 votantes');
        fireEvent.click(enLista('Bucaramanga'));
        expect(tarjeta('Votantes registrados')).toHaveTextContent('Faltan 30 votantes');
    });

    it('every ficha of a municipio is registrados + sin_comuna + otras_comunas (null when one is hidden)', () => {
        const t = normalizarTablero(tableroData({ territorios: [{ ...BGA, sin_comuna: 12, otras_comunas: 3 }, { ...PIEDE_BASE, sin_comuna: null, otras_comunas: 0 }, GIRON] }));
        expect(fichasDe(t.porId[IDS.bga])).toBe(115);
        expect(fichasDe(t.porId[IDS.piede])).toBeNull();
        expect(fichasDe(t.porId[IDS.giron])).toBe(50);
        const sin = normalizarTablero(tableroData({ territorios: [{ ...BGA, sin_comuna: 12, otras_comunas: 3 }], mapa: { capa: 'municipios', con_comunas: [], sin_poligono: ['Bucaramanga'] } }));
        expect(sin.mapa.sinPoligono).toEqual(['Bucaramanga (115 fichas)']);
    });

    it('with the goal met the pace shows the server text', () => {
        const data = tableroData();
        data.evolucion.ritmo_necesario = { semanas: 49, por_semana: 0, texto: 'Ya están confirmados tantos votantes como pide la meta.' };
        render(<Tablero {...data} />);
        expect(screen.getByRole('region', { name: 'Confirmados por semana' })).toHaveTextContent('Ya están confirmados tantos votantes como pide la meta.');
        expect(screen.queryByText(/hay que confirmar 0/)).toBeNull();
    });

    it('Detalle F4: a hidden puesto count (null) reads «incluye menos de 5»; an absent one says nothing', () => {
        const comuna = (id, puesto) => ({ id, nombre: `Comuna ${id}`, tipo: 'comuna', codigo: `68001-${id}`, padre_id: null, meta: null, editable: true, sugerencia: null, sin_sugerencia: null, avance: { votantes: 10, lideres: 0 }, ...(puesto === undefined ? {} : { avance_por_origen: { auto: 1, texto: 0, direccion: 0, puesto, manual: 0 } }) });
        render(<Detalle campana={campanaRaw()} can={{ edit: false, archive: false, reactivate: false, plantilla: false }} soloLectura={null} sugerencias={{ disponible: true }} filas={[comuna('c1', null), comuna('c2', undefined), comuna('c3', 7)]} totales={{}} />);
        expect(screen.getByText('incluye menos de 5 por puesto de votación')).toBeInTheDocument();
        expect(screen.getByText('incluye 7 por puesto de votación')).toBeInTheDocument();
        expect(screen.getAllByText(/por puesto de votación$/)).toHaveLength(2);
    });
});

describe('Tablero en el teléfono', () => {
    it('cards, then the map, then the list (no table, no dialog); every button is at least 44 px (min-h-11 / h-11 on a phone)', async () => {
        porPantalla(true);
        await dibujar();
        const mapa = screen.getByRole('heading', { name: 'Mapa del avance' }).closest('section');
        expect(resumen().compareDocumentPosition(mapa) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(mapa.compareDocumentPosition(lista()) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(screen.queryByRole('table', { name: 'Todos los territorios' })).toBeNull();
        fireEvent.click(enLista('Girón'));
        expect(tituloResumen()).toBe('Girón');
        expect(screen.queryByRole('dialog')).toBeNull();

        const chicos = screen.getAllByRole('button').filter(b => !b.dataset.testid && !/(^|\s)(min-h-11|h-11)(\s|$)/.test(b.className));
        expect(chicos.map(b => b.textContent)).toEqual([]);
    });

    it('on a desktop the list sits in the column beside the map and scrolls inside it', async () => {
        porPantalla(false);
        await dibujar();
        const mapa = screen.getByRole('heading', { name: 'Mapa del avance' }).closest('section');
        expect(mapa.parentElement.className).toContain('lg:col-span-8');
        const seccion = screen.getByRole('heading', { name: 'Territorios (5)' }).closest('section');
        expect(seccion.parentElement.className).toContain('lg:col-span-4');
        expect(seccion.className).toContain('lg:max-h-');
        expect(lista().className).toContain('lg:overflow-y-auto');
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-dash', '');
    });
});

describe('Entradas al tablero', () => {
    it('the list has no «Ver tablero»: the card opens the campaign', () => {
        render(<Lista campanas={[campanaRaw()]} can={{ manage: true }} filtros={{ archivadas: false }} />);
        expect(screen.queryByRole('link', { name: /Ver tablero/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Gobernación 2027/ })).toHaveAttribute('href', `/campanas-electorales/${IDS.campana}`);
    });

    it('the campaign detail has «Ver tablero», also read-only', () => {
        render(<Detalle campana={campanaRaw()} can={{ edit: false, archive: false, reactivate: false, plantilla: false }} soloLectura={null} sugerencias={{ disponible: true }} filas={[]} totales={{}} />);
        expect(screen.getByRole('link', { name: 'Ver tablero' })).toHaveAttribute('href', `/campanas-electorales/${IDS.campana}/tablero`);
    });
});

describe('Fases A y R3 en el tablero', () => {
    const conRef = () => {
        rutas['/referencias/bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb/puestos'] = () => json({ success: true, data: {
            unidad: { id: IDS.giron, nombre: 'Girón', tipo: 'municipality' }, nuestro: true,
            puestos: [{ id: 'p1', nombre: 'IE SAN JUAN', digitado: false, valores: { mesas: 10, habilitados: 2000, hombres: null, mujeres: null, votaron: 1000 },
                tenemos: { votantes: 3, lideres: 0 }, pct_votaron: 0.003, participacion: 0.5 }],
            no_cruza: [{ clave: 'sin_puesto', etiqueta: 'Sin puesto de votación', votantes: 40, lideres: 2 }],
            cobertura: { con_puesto: 10, fichas: 50, pct: 0.2 }, nota: 'Tenemos = fichas cuyo puesto…',
        } });
    };

    it('with a principal reference: the total card compares votaron, what we have and the goal; the chip «% de los que votaron» and its teal palette', async () => {
        conRef();
        render(<Tablero {...tableroConReferencia()} />);
        const ref = tarjeta('Elección de referencia');
        expect(ref).toHaveTextContent('Referencia: Gobernación 2023 · en 1 de 5 municipios con datos');
        expect(ref).toHaveTextContent('Votaron1.000Tenemos5 %La meta es10 %');
        expect(ref).toHaveTextContent('Votaron 1.000 · tenemos 50 → 5 % · meta 100 → 50 %');
        expect(ref).toHaveTextContent('H 47,5 % · M 52,5 %');
        await screen.findByTestId(`poligono-${IDS.giron}`);
        expect(within(screen.getByRole('group', { name: 'Colorear por:' })).getAllByRole('button').map(b => b.textContent)).toEqual(['Votantes', 'Líderes', '% de los que votaron']);
        fireEvent.click(screen.getByRole('button', { name: '% de los que votaron' }));
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-fill', COLORES_VOTARON[1]);
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('title', 'Girón: 5 % de los que votaron');
        // Lebrija has no «votaron»: by density with a dotted border, never gray.
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[4]);
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-dash', BORDES.sin_dato.dashArray);
        const leyenda = screen.getByRole('list', { name: 'Leyenda del mapa' });
        expect(leyenda.querySelector('[data-leyenda="v1"]')).toHaveTextContent('5 a 9 %1');
        expect(leyenda).toHaveTextContent('Sin dato de votaron: color por cantidad de fichas');
    });

    it('a chosen territory shows its own reference and its puestos, exact for who has view.votantes', async () => {
        conRef();
        render(<Tablero {...tableroConReferencia()} />);
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.giron}`));
        const ref = tarjeta('Elección de referencia');
        expect(ref).toHaveTextContent('Referencia: Gobernación 2023');
        expect(ref).toHaveTextContent('Votaron1.000Tenemos5 %La meta es10 %');
        expect(ref).toHaveTextContent('12 puestos · 40 mesas · 2.000 habilitados (H 950 · M 1.050) · participación 50 %');
        expect(ref).toHaveTextContent('En Girón votaron 1.000; tenemos 50 votantes → 5 %; la meta es 100 → vamos en 50 %.');
        fireEvent.click(within(ref).getByRole('button', { name: 'Ver puestos de votación' }));
        const lista = await within(ref).findByRole('list', { name: 'Puestos de votación' });
        expect(within(lista).getByRole('listitem')).toHaveTextContent('IE SAN JUANMesas 10 · Habilitados 2.000 · Votaron 1.000Tenemos 3 · 0,3 % de votaron · Líderes 0');
        expect(ref.querySelector('[data-balde="sin_puesto"]')).toHaveTextContent('Sin puesto de votación: 40');
        expect(ref).toHaveTextContent('10 de 50 fichas del municipio (20 %) tienen puesto de votación escrito');

        fireEvent.click(enLista('Lebrija'));
        expect(tarjeta('Elección de referencia')).toHaveTextContent('Sin cifras en este territorio.');
        expect(within(tarjeta('Elección de referencia')).queryByRole('list', { name: 'Puestos de votación' })).toBeNull();
    });

    it('the chosen territory goes to the URL (?sel=) and a reload chooses it again; «Ver todo» clears it; an unknown one is dropped', async () => {
        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=${IDS.giron}`);
        render(<Tablero {...tableroData()} />);
        expect(tituloResumen()).toBe('Girón');
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.lebrija}`));
        expect(tituloResumen()).toBe('Lebrija');
        expect(window.location.search).toBe(`?sel=${IDS.lebrija}`);
        fireEvent.click(within(resumen()).getByRole('button', { name: 'Ver todo' }));
        await waitFor(() => expect(window.location.search).toBe(''));
        await waitFor(() => expect(document.activeElement).toBe(within(resumen()).getByRole('heading', { name: 'Total de la campaña' })));
        cleanup();

        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=99999999-9999-4999-8999-999999999999`);
        render(<Tablero {...tableroData()} />);
        expect(tituloResumen()).toBe('Total de la campaña');
        await waitFor(() => expect(window.location.search).toBe(''));
        window.history.replaceState(null, '', '/');
    });
});

describe('Correcciones del QA (2026-12-02)', () => {
    const eventos = (over = {}) => ({
        hay_eventos: true, realizados: 3, proximos: 0, ver_eventos: true, desglose_personas: true, asistentes: 6, compromisos: { total: 4 },
        por_territorio: {
            [IDS.giron]: { id: IDS.giron, nombre: 'Girón', tipo: 'municipality', municipio_id: IDS.giron, eventos: 2, proximos: 0, compromisos: 1, asistentes: 5, nuevos: 0 },
            [IDS.lebrija]: { id: IDS.lebrija, nombre: 'Lebrija', tipo: 'municipality', municipio_id: IDS.lebrija, eventos: 1, proximos: 0, compromisos: 0, asistentes: 1, nuevos: 0 },
            [IDS.c01]: { id: IDS.c01, nombre: 'Comuna 1 - Norte', tipo: 'comuna', municipio_id: IDS.bga, eventos: null, proximos: null, compromisos: 3, asistentes: 1, nuevos: 0 },
        },
        ...over,
    });
    const sinVerEventos = () => eventos({
        ver_eventos: false, desglose_personas: false, asistentes: undefined,
        por_territorio: { [IDS.giron]: { id: IDS.giron, nombre: 'Girón', tipo: 'municipality', municipio_id: IDS.giron, eventos: 2, proximos: 0, compromisos: 1 } },
    });
    let scroll;
    beforeEach(() => {
        scroll = vi.fn();
        Element.prototype.scrollIntoView = scroll;
    });
    afterEach(() => {
        delete Element.prototype.scrollIntoView;
        document.documentElement.removeAttribute('data-a11y-animaciones');
    });
    const llamadaFila = (id) => scroll.mock.contexts.findIndex(el => el.id === `territorio-${id}`);

    it('BUG-03: on a phone, choosing on the map brings its row of the list into view and focuses it (the cards are above)', async () => {
        porPantalla(true);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        await waitFor(() => expect(document.activeElement).toBe(enLista('Girón')));
        expect(llamadaFila(IDS.giron)).toBeGreaterThanOrEqual(0);
        expect(scroll.mock.calls[llamadaFila(IDS.giron)][0]).toEqual({ behavior: 'smooth', block: 'start' });
    });

    it('BUG-03: from the ranking on a phone too, without animation when the user reduced them', async () => {
        porPantalla(true);
        document.documentElement.setAttribute('data-a11y-animaciones', 'reducidas');
        render(<Tablero {...tableroData()} />);
        fireEvent.click(within(screen.getByRole('region', { name: /Cómo va cada territorio/ })).getByRole('button', { name: /Girón/ }));
        await waitFor(() => expect(document.activeElement).toBe(enLista('Girón')));
        expect(scroll.mock.calls[llamadaFila(IDS.giron)][0]).toEqual({ behavior: 'auto', block: 'start' });
    });

    it('BUG-03: on a desktop the map only brings the row into view inside the list (nearest) and keeps the focus', async () => {
        porPantalla(false);
        await dibujar();
        const antes = document.activeElement;
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        await waitFor(() => expect(llamadaFila(IDS.giron)).toBeGreaterThanOrEqual(0));
        expect(scroll.mock.calls[llamadaFila(IDS.giron)][0]).toEqual({ behavior: 'smooth', block: 'nearest' });
        expect(document.activeElement).toBe(antes);
        // Choosing in the list itself does not move anything.
        scroll.mockClear();
        fireEvent.click(enLista('Lebrija'));
        await new Promise(r => setTimeout(r, 20));
        expect(scroll).not.toHaveBeenCalled();
    });

    it('BUG-05: a share above 0 and below 0,05 % reads «menos de 0,1 %», never «0 %»', () => {
        expect(porcentaje1(0.0003)).toBe('menos de 0,1 %');
        expect(porcentaje1(0.000004)).toBe('menos de 0,1 %');
        expect(porcentaje1(0)).toBe('0 %');
        expect(porcentaje1(0.087)).toBe('8,7 %');
        expect(porcentaje1(null)).toBe('—');
    });

    it('BUG-05: the reference card never says «el menos de 0,1 %»', () => {
        const datos = tableroConReferencia();
        const ref = datos.tablero?.referencia ?? datos.referencia;
        ref.tarjetas = { ...ref.tarjetas, meta_pct_votaron: 0.0002 };
        render(<Tablero {...datos} />);
        const tarjetaRef = tarjeta('Elección de referencia');
        expect(tarjetaRef).toHaveTextContent('La meta esmenos de 0,1 %');
        expect(tarjetaRef).not.toHaveTextContent('el menos de');
    });

    it('BUG-08: the events card says realised events and compromisos of the campaign and of the chosen territory, with attendees for who sees Eventos', async () => {
        rutas['/tablero/eventos'] = () => json({ success: true, data: eventos() });
        render(<Tablero {...tableroData()} />);
        await waitFor(() => expect(tarjeta('Eventos')).toHaveTextContent('3 realizados'));
        expect(tarjeta('Eventos').querySelector('[data-linea="eventos"]')).toHaveTextContent('4 compromisos · 6 asistentes');
        fireEvent.click(enLista('Girón'));
        expect(tarjeta('Eventos')).toHaveTextContent('2 realizados');
        expect(tarjeta('Eventos').querySelector('[data-linea="eventos"]')).toHaveTextContent('1 compromiso · 5 asistentes');
        fireEvent.click(enLista('Lebrija'));
        expect(tarjeta('Eventos')).toHaveTextContent('1 realizado');
        expect(tarjeta('Eventos').querySelector('[data-linea="eventos"]')).toHaveTextContent('0 compromisos · 1 asistente');
        expect(llamadas('/tablero/eventos')).toHaveLength(1);
    });

    it('BUG-10: a comuna has no events of its own: its card shows its compromisos', async () => {
        rutas['/tablero/eventos'] = () => json({ success: true, data: eventos() });
        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=${IDS.c01}`);
        render(<Tablero {...tableroData()} />);
        await waitFor(() => expect(tarjeta('Eventos')).toHaveTextContent('3 compromisos'));
        expect(tarjeta('Eventos')).not.toHaveTextContent('realizado');
        expect(tarjeta('Eventos').querySelector('[data-linea="eventos"]')).toHaveTextContent('1 asistente');
    });

    it('BUG-08: without Eventos permission there are no attendees; without events there is no card', async () => {
        rutas['/tablero/eventos'] = () => json({ success: true, data: sinVerEventos() });
        render(<Tablero {...tableroData()} />);
        await waitFor(() => expect(tarjeta('Eventos')).toHaveTextContent('3 realizados'));
        fireEvent.click(enLista('Girón'));
        expect(tarjeta('Eventos').querySelector('[data-linea="eventos"]')).toHaveTextContent('1 compromiso');
        expect(resumen()).not.toHaveTextContent('asistente');
        cleanup();

        rutas['/tablero/eventos'] = () => json({ success: true, data: { ...eventos(), hay_eventos: false, por_territorio: {} } });
        render(<Tablero {...tableroData()} />);
        await waitFor(() => expect(llamadas('/tablero/eventos')).toHaveLength(2));
        fireEvent.click(enLista('Girón'));
        expect(within(resumen()).queryByRole('region', { name: 'Eventos' })).toBeNull();
    });
});
