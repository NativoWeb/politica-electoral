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
                    <button key={f.id} type="button" data-testid={`poligono-${f.id}`} data-fill={s.fillColor} data-dash={s.dashArray ?? ''} data-tip-html={capa.tipHtml} title={capa.tip} onClick={() => manejadores.click?.()}>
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

import { celdaEventos } from '@/Components/CampanasElectorales/TablaTerritorios';
import Tablero from '@/Pages/CampanasElectorales/Tablero';
import Lista from '@/Pages/CampanasElectorales/Lista';
import Detalle from '@/Pages/CampanasElectorales/Detalle';
import { limpiarCacheMapa } from '@/Components/CampanasElectorales/MapaCalor';
import {
    BORDES, COLORES_DENSIDAD, COLORES_TRAMO, COLORES_VOTARON, fechaCorta, leyendaDe, normalizarTablero, ordenarTerritorios, pinturaDe, porcentaje1, textoFueraDeMeta, fichasDe,
    textoSemana, tramoDe,
} from '@/lib/campanas';
import { textoEventosTerritorio } from '@/lib/useEventosCampana';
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

const dibujar = async () => {
    render(<Tablero {...tableroData()} />);
    await screen.findByTestId(`poligono-${IDS.giron}`);
};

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
        expect(ordenarTerritorios([t.porId[IDS.giron], t.porId[IDS.lebrija]], 'indice').map(x => x.nombre)).toEqual(['Lebrija', 'Girón']);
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
    it('the three cards show the totals: N de M, %, what is missing, and the index', () => {
        render(<Tablero {...tableroData()} />);
        const votantes = screen.getByRole('region', { name: 'Votantes registrados' });
        expect(votantes).toHaveTextContent('270 de 300');
        expect(votantes).toHaveTextContent('90 %');
        expect(votantes).toHaveTextContent('Faltan 30 votantes');
        expect(votantes).toHaveTextContent('En total hay 375, contando los territorios sin meta.');
        const lideres = screen.getByRole('region', { name: 'Líderes' });
        expect(lideres).toHaveTextContent('5 de 14');
        expect(lideres).toHaveTextContent('36 %');
        expect(lideres).toHaveTextContent('Faltan 9 líderes');
        expect(screen.getByRole('region', { name: 'Índice de avance' })).toHaveTextContent('68 de 100');
        expect(screen.getByRole('status')).toHaveTextContent('Actualizado 10:05');
    });

    it('shows every warning the server sends, with its text', () => {
        render(<Tablero {...tableroData()} />);
        const avisos = within(screen.getByRole('list', { name: 'Avisos' })).getAllByRole('listitem');
        expect(avisos.map(a => a.dataset.aviso)).toEqual(['sin_metas', 'sin_lideres', 'cobertura_comuna']);
        expect(avisos[1]).toHaveTextContent('el índice llega como máximo a 60');
    });

    it('a territory name with markup stays plain text in the map tooltip', async () => {
        const malicioso = '<img src=x onerror=alert(1)>';
        const data = tableroData();
        data.territorios = data.territorios.map(t => (t.id === IDS.giron ? { ...t, nombre: malicioso } : t));
        render(<Tablero {...data} />);
        const poligono = await screen.findByTestId(`poligono-${IDS.giron}`);
        expect(poligono).toHaveAttribute('title', `${malicioso}: Índice 50 de 100`);
        expect(poligono.dataset.tipHtml).toContain('&lt;img');
        expect(poligono.dataset.tipHtml).not.toContain('<img');
    });

    it('paints every territory (never gray): the goal in blue, without a goal by density in violet with a dotted border; the legend counts what is drawn', async () => {
        await dibujar();
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-fill', COLORES_TRAMO[2]);
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[3]);
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('data-dash', BORDES.sin_dato.dashArray);
        expect(screen.getByTestId(`poligono-${IDS.piede}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[1]);
        expect(screen.getByTestId(`poligono-${IDS.flori}`)).toHaveAttribute('data-fill', '#ffffff');
        expect(screen.getByTestId(`poligono-${IDS.flori}`).dataset.dash).not.toBe('');
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('title', 'Girón: Índice 50 de 100');
        expect(screen.getByTestId(`poligono-${IDS.bga}`)).toHaveAttribute('title', 'Bucaramanga: 100 fichas (sin meta)');
        expect(document.body.innerHTML).not.toContain('#e5e7eb');

        const leyenda = screen.getByRole('list', { name: 'Leyenda del mapa' });
        const cuenta = (clave) => Number(leyenda.querySelector(`[data-leyenda="${clave}"] [aria-label]`)?.textContent ?? 0);
        expect(cuenta('t2')).toBe(2);
        expect(cuenta('d1') + cuenta('d3')).toBe(2);
        expect(leyenda).toHaveTextContent('Sin meta: color por cantidad de fichas');
        expect(leyenda.querySelector('[data-leyenda="d3"]')).toHaveTextContent('100 fichas');
        expect(cuenta('borde_sin_dato')).toBe(2);
        expect(cuenta('fuera')).toBe(1);
        const enCampana = ['t0', 't1', 't2', 't3', 't4', 'd0', 'd1', 'd2', 'd3', 'd4'].reduce((s, c) => s + cuenta(c), 0);
        expect(enCampana + cuenta('fuera')).toBe(GEO_MUNICIPIOS.features.length);

        fireEvent.click(screen.getByRole('button', { name: 'Votantes' }));
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-fill', COLORES_TRAMO[4]);
        expect(leyenda.querySelector('[data-leyenda="t4"]')).toHaveTextContent('Meta cumplida1');

        fireEvent.click(screen.getByRole('button', { name: 'Densidad' }));
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[4]);
        expect(screen.getByTestId(`poligono-${IDS.giron}`)).toHaveAttribute('data-fill', COLORES_DENSIDAD[2]);
        expect(screen.getByTestId(`poligono-${IDS.lebrija}`)).toHaveAttribute('title', 'Lebrija: 220 fichas');
        expect(screen.queryByRole('button', { name: '% de los que votaron' })).toBeNull();
    });

    it('says which territories have no polygon («Sin mapa: Bogota (2 fichas)») and cites the source', async () => {
        await dibujar();
        expect(screen.getByText('Sin mapa:').parentElement).toHaveTextContent('Sin mapa: Bogota (2 fichas)');
        expect(screen.getByText(/DANE, Marco Geoestadístico Nacional/)).toBeInTheDocument();
    });

    it('«Ver comunas de Bucaramanga» colours its comunas with a dashed border (few fichas with comuna) and the table follows', async () => {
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
        expect(screen.getByRole('heading', { name: /Comunas de Bucaramanga \(2\)/ })).toBeInTheDocument();
        expect(screen.getByText(/Área Metropolitana de Bucaramanga/)).toBeInTheDocument();

        fireEvent.click(screen.getAllByRole('button', { name: '← Volver a los municipios' })[0]);
        await screen.findByTestId(`poligono-${IDS.giron}`);
        expect(llamadas('municipios.geojson')).toHaveLength(1);
    });

    it('the same panel fills from the map, the ranking and the table, beside the map and without a dialog', async () => {
        await dibujar();
        expect(screen.getByText(/Toca una comuna o un municipio en el mapa/)).toBeInTheDocument();
        const abrirYLeer = async (accion) => {
            accion();
            const d = await screen.findByRole('region', { name: 'Girón' });
            await within(d).findByRole('table');
            const texto = d.textContent;
            expect(screen.queryByRole('dialog')).toBeNull();
            fireEvent.click(within(d).getByRole('button', { name: 'Cerrar el detalle' }));
            await waitFor(() => expect(screen.queryByRole('region', { name: 'Girón' })).toBeNull());
            return texto;
        };
        const desdeMapa = await abrirYLeer(() => fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`)));
        const ranking = screen.getByRole('region', { name: /Cómo va cada territorio/ });
        const desdeRanking = await abrirYLeer(() => fireEvent.click(within(ranking).getByRole('button', { name: /Girón/ })));
        const tabla = screen.getByRole('table', { name: 'Todos los territorios' });
        const desdeTabla = await abrirYLeer(() => fireEvent.click(within(tabla).getByRole('button', { name: 'Girón' })));
        expect(desdeMapa).toBe(desdeRanking);
        expect(desdeRanking).toBe(desdeTabla);
        expect(desdeMapa).toContain('50 de 100');
        expect(desdeMapa).toContain('Faltan 50 votantes');
        expect(llamadas(`/tablero/territorio/${IDS.giron}`)).toHaveLength(3);
    });

    it('the detail of a comuna says its reason, hides 1–4 por puesto and has too few fichas for weeks', async () => {
        await dibujar();
        fireEvent.click(screen.getByRole('button', { name: 'Ver comunas de Bucaramanga' }));
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.c01}`));
        const d = await screen.findByRole('region', { name: 'Comuna 1 - Norte' });
        expect(d).toHaveTextContent('Solo 50 de 100 fichas de Bucaramanga (50 %) tienen comuna');
        expect(d).toHaveTextContent('Incluye menos de 5 por puesto de votación.');
        expect(await within(d).findByText('Muy pocos registros para ver la evolución')).toBeInTheDocument();
        expect(d).toHaveTextContent('Estado: Pocas fichas con comuna');
        expect(d).toHaveTextContent('40 fichas en este territorio');
        // Tapping another comuna replaces the panel.
        fireEvent.click(screen.getByTestId(`poligono-${IDS.c02}`));
        expect(await screen.findByRole('region', { name: 'Comuna 2 - Nororiental' })).toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Comuna 1 - Norte' })).toBeNull();
    });

    it('from a municipio with comunas the detail offers «Ver comunas»', async () => {
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.bga}`));
        const d = await screen.findByRole('region', { name: 'Bucaramanga' });
        fireEvent.click(within(d).getByRole('button', { name: 'Ver comunas' }));
        expect(await screen.findByTestId(`poligono-${IDS.c01}`)).toBeInTheDocument();
        expect(screen.queryByRole('region', { name: 'Bucaramanga' })).toBeNull();
    });

    it('a GeoJSON error says so, keeps the table, and «Reintentar» draws the map', async () => {
        let falla = true;
        rutas['municipios.geojson'] = () => (falla ? json({ message: 'Server Error' }, 500) : geo(GEO_MUNICIPIOS));
        render(<Tablero {...tableroData()} />);
        const alerta = await screen.findByText('No pudimos cargar el mapa. La tabla de abajo tiene los mismos datos.');
        expect(alerta.closest('[role="alert"]')).not.toBeNull();
        expect(screen.getByRole('table', { name: 'Todos los territorios' })).toBeInTheDocument();
        expect(screen.queryByTestId(`poligono-${IDS.giron}`)).toBeNull();
        falla = false;
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByTestId(`poligono-${IDS.giron}`)).toBeInTheDocument();
        expect(llamadas('municipios.geojson')).toHaveLength(2);
    });

    it('a campaign of one territory has no map, only the sentence', () => {
        render(<Tablero {...tableroData({ mapa: { capa: null, con_comunas: [], sin_poligono: [], texto: 'Esta campaña es de un solo territorio: mira el avance arriba.' } })} />);
        expect(screen.getByText('Esta campaña es de un solo territorio: mira el avance arriba.')).toBeInTheDocument();
        expect(screen.queryByTestId('mapa')).toBeNull();
        expect(llamadas('geojson')).toHaveLength(0);
    });

    it('the table sorts by what is missing, index or name', () => {
        render(<Tablero {...tableroData()} />);
        const tabla = screen.getByRole('table', { name: 'Todos los territorios' });
        const nombres = () => within(tabla).getAllByRole('rowheader').map(r => r.textContent);
        expect(nombres()).toEqual(['Girón', 'Lebrija', 'Bogota', 'Bucaramanga', 'Piedecuesta']);
        const ordenar = screen.getByRole('group', { name: 'Ordenar:' });
        fireEvent.click(within(ordenar).getByRole('button', { name: 'Índice' }));
        expect(nombres().slice(0, 2)).toEqual(['Lebrija', 'Girón']);
        fireEvent.click(within(ordenar).getByRole('button', { name: 'Nombre' }));
        expect(nombres()).toEqual(['Bogota', 'Bucaramanga', 'Girón', 'Lebrija', 'Piedecuesta']);
    });

    it('a long list starts with 20 rows in the chosen order and one tap shows them all', () => {
        const muchos = Array.from({ length: 25 }, (_, i) => ({ ...PIEDE_BASE, id: `m${i}`, nombre: `Municipio ${String(i).padStart(2, '0')}` }));
        render(<Tablero {...tableroData({ territorios: muchos, ranking: { mejores: [], por_apoyar: [], una_lista: true }, mapa: { capa: null, con_comunas: [], sin_poligono: [] } })} />);
        const tabla = screen.getByRole('table', { name: 'Todos los territorios' });
        expect(within(tabla).getAllByRole('rowheader')).toHaveLength(20);
        expect(screen.getByRole('heading', { name: 'Todos los territorios (25)' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Ver los 25 territorios' }));
        expect(within(tabla).getAllByRole('rowheader')).toHaveLength(25);
        expect(screen.queryByRole('button', { name: /Ver los 25/ })).toBeNull();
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

    it('«Actualizar» asks again with ?actualizar=1 and replaces the numbers; a 429 is said in words', async () => {
        const nuevo = tableroData();
        nuevo.totales.votantes = { ...nuevo.totales.votantes, registrados_con_meta: 280, pct: 0.9333, falta: 20 };
        rutas['/tablero?actualizar=1'] = () => json({ success: true, data: nuevo });
        render(<Tablero {...tableroData()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        await waitFor(() => expect(screen.getByRole('region', { name: 'Votantes registrados' })).toHaveTextContent('280 de 300'));
        expect(llamadas('/tablero?actualizar=1')).toHaveLength(1);

        rutas['/tablero?actualizar=1'] = () => json({ success: false, message: 'Actualizaste el tablero varias veces seguidas. Espera un minuto y vuelve a intentarlo.' }, 429);
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        expect(await screen.findByText('Actualizaste el tablero varias veces seguidas. Espera un minuto y vuelve a intentarlo.', { selector: 'p' })).toBeInTheDocument();
        expect(screen.getByRole('region', { name: 'Votantes registrados' })).toHaveTextContent('280 de 300');
    });

    it('a territory the server no longer shows (404) says so inside the detail', async () => {
        rutas[`/tablero/territorio/${IDS.giron}`] = () => json({ success: false }, 404);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(await within(d).findByText('Este territorio ya no está en tu tablero.')).toBeInTheDocument();
        expect(within(d).getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
    });
});

describe('Correcciones del QA (2026-11-25)', () => {
    it('BUG-01: one is singular: «Falta 1 líder», «1 votante», in the cards, the table and the ranking', () => {
        const uno = { ...GIRON, votantes: { registrados: 99, meta: 100, meta_calculada: false, pct: 0.99, falta: 1 }, lideres: { registrados: 9, meta: 10, meta_calculada: false, pct: 0.9, falta: 1 } };
        const data = tableroData({ territorios: [uno], ranking: { mejores: [IDS.giron], por_apoyar: [], una_lista: true } });
        data.totales.lideres = { registrados: 9, registrados_con_meta: 9, meta: 10, meta_calculada: false, pct: 0.9, falta: 1 };
        render(<Tablero {...data} />);
        expect(screen.getByRole('region', { name: 'Líderes' })).toHaveTextContent('Falta 1 líder');
        expect(screen.getByRole('region', { name: 'Líderes' })).not.toHaveTextContent('líderes');
        const fila = within(screen.getByRole('table', { name: 'Todos los territorios' })).getByRole('rowheader', { name: 'Girón' }).closest('tr');
        expect(fila).toHaveTextContent('1 votante · 1 líder');
        expect(screen.getByRole('region', { name: /Cómo va cada territorio/ })).toHaveTextContent('falta 1 votante');
    });

    it('BUG-07: an expired session says to reload, never «tus cambios siguen en pantalla»', async () => {
        const sesion = 'Tu sesión venció. Recarga la página para volver a entrar.';
        rutas['/tablero?actualizar=1'] = () => json({ message: 'CSRF token mismatch.' }, 419);
        rutas['municipios.geojson'] = () => json({ message: 'Unauthenticated.' }, 401);
        rutas[`/tablero/territorio/${IDS.giron}`] = () => json({ message: 'Unauthenticated.' }, 401);
        render(<Tablero {...tableroData()} />);
        expect(await screen.findByText(sesion, { selector: '[role="alert"] p' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Actualizar' }));
        expect(await screen.findByText(sesion, { selector: 'p[role="alert"]' })).toBeInTheDocument();
        fireEvent.click(within(screen.getByRole('table', { name: 'Todos los territorios' })).getByRole('button', { name: 'Girón' }));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(await within(d).findByText(sesion)).toBeInTheDocument();
        expect(document.body).not.toHaveTextContent('tus cambios siguen en pantalla');
    });

    it('a municipio with goals in its comunas says what does not count for its goal, with k', async () => {
        const conMetas = { ...BGA, votantes: { registrados: 100, meta: 160, meta_calculada: false, pct: 0.625, falta: 60 }, estado: 'ok', indice: 63, tramo: { indice: 2, votantes: 2, lideres: null }, sin_comuna: 50, otras_comunas: null };
        rutas[`/tablero/territorio/${IDS.bga}`] = () => json({ success: true, data: detalleTerritorio(conMetas) });
        render(<Tablero {...tableroData({ territorios: [GIRON, conMetas, C01] })} />);
        fireEvent.click(within(screen.getByRole('table', { name: 'Todos los territorios' })).getByRole('button', { name: 'Bucaramanga' }));
        const d = await screen.findByRole('region', { name: 'Bucaramanga' });
        expect(d).toHaveTextContent('Además hay 50 fichas sin comuna y menos de 5 en comunas sin meta: no cuentan para la meta.');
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
        expect(screen.getByRole('region', { name: 'Votantes registrados' })).toHaveTextContent('Faltan 30 votantes');
        expect(within(screen.getByRole('table', { name: 'Todos los territorios' })).getByRole('rowheader', { name: 'Bucaramanga' }).closest('tr')).toHaveTextContent('30 votantes');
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
    it('the table becomes cards, the panel goes right under the map (no sheet, no dialog), every button is at least 44 px (min-h-11 / h-11 on a phone)', async () => {
        porPantalla(true);
        render(<Tablero {...tableroData()} />);
        expect(screen.queryByRole('table', { name: 'Todos los territorios' })).toBeNull();
        const tarjetas = within(screen.getByRole('list', { name: 'Todos los territorios' })).getAllByRole('listitem');
        expect(tarjetas).toHaveLength(5);
        expect(tarjetas[0]).toHaveTextContent('Votantes50 de 100 · 50 %');

        fireEvent.click(within(tarjetas[0]).getByRole('button', { name: 'Girón' }));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(screen.queryByRole('dialog')).toBeNull();
        const mapa = screen.getByRole('heading', { name: 'Mapa del avance' }).closest('section');
        expect(mapa.compareDocumentPosition(d) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(d.compareDocumentPosition(screen.getByRole('list', { name: 'Todos los territorios' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        await within(d).findByRole('table');

        const chicos = screen.getAllByRole('button').filter(b => !b.dataset.testid && !/(^|\s)(min-h-11|h-11)(\s|$)/.test(b.className));
        expect(chicos.map(b => b.textContent)).toEqual([]);
    });

    it('on a desktop the panel sits in the column beside the map, sticky', async () => {
        porPantalla(false);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(d).toHaveAttribute('data-panel', 'territorio');
        expect(d.parentElement.className).toContain('lg:col-span-4');
        expect(d.parentElement.className).toContain('lg:sticky');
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
        rutas[`/tablero/territorio/${IDS.giron}`] = () => json({ success: true, data: detalleTerritorio(tableroConReferencia().territorios[0]) });
        rutas['/referencias/bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb/puestos'] = () => json({ success: true, data: {
            unidad: { id: IDS.giron, nombre: 'Girón', tipo: 'municipality' }, nuestro: true,
            puestos: [{ id: 'p1', nombre: 'IE SAN JUAN', digitado: false, valores: { mesas: 10, habilitados: 2000, hombres: null, mujeres: null, votaron: 1000 },
                tenemos: { votantes: 3, lideres: 0 }, pct_votaron: 0.003, participacion: 0.5 }],
            no_cruza: [{ clave: 'sin_puesto', etiqueta: 'Sin puesto de votación', votantes: 40, lideres: 2 }],
            cobertura: { con_puesto: 10, fichas: 50, pct: 0.2 }, nota: 'Tenemos = fichas cuyo puesto…',
        } });
    };

    it('with a principal reference: the card with the sentence, the chip «% de los que votaron» and its teal palette', async () => {
        conRef();
        render(<Tablero {...tableroConReferencia()} />);
        const tarjeta = screen.getByRole('region', { name: 'Elección de referencia' });
        expect(tarjeta).toHaveTextContent('Referencia: Gobernación 2023 · en 1 de 5 municipios con datos');
        expect(tarjeta).toHaveTextContent('Votaron 1.000 · tenemos 50 → 5 % · meta 100 → 50 %');
        expect(tarjeta).toHaveTextContent('H 47,5 % · M 52,5 %');
        await screen.findByTestId(`poligono-${IDS.giron}`);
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

    it('the panel shows the reference of the territory and its puestos, exact for who has view.votantes', async () => {
        conRef();
        render(<Tablero {...tableroConReferencia()} />);
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(d).toHaveTextContent('Referencia · Gobernación 2023');
        expect(d).toHaveTextContent('12 puestos · 40 mesas · 2.000 habilitados (H 950 · M 1.050) · votaron 1.000 · participación 50 %');
        expect(d).toHaveTextContent('En Girón votaron 1.000; tenemos 50 votantes → 5 %; la meta es 100 → vamos en 50 %.');
        fireEvent.click(within(d).getByRole('button', { name: 'Ver puestos de votación' }));
        // The side panel is narrow: the puestos come as a list, never a seven-column table.
        const lista = await within(d).findByRole('list', { name: 'Puestos de votación' });
        expect(lista.className).not.toContain('sm:hidden');
        expect(within(d).getByRole('table', { name: 'Puestos de votación', hidden: true }).className).toMatch(/^hidden /);
        expect(within(lista).getByRole('listitem')).toHaveTextContent('IE SAN JUANMesas 10 · Habilitados 2.000 · Votaron 1.000Tenemos 3 · 0,3 % de votaron · Líderes 0');
        expect(d.querySelector('[data-balde="sin_puesto"]')).toHaveTextContent('Sin puesto de votación: 40');
        expect(d).toHaveTextContent('10 de 50 fichas del municipio (20 %) tienen puesto de votación escrito');
        expect(d.querySelector('[data-testid^="puestos-"]')).not.toHaveTextContent('menos de 5');
    });

    it('the chosen territory goes to the URL (?sel=) and a reload opens it again; an unknown one is dropped', async () => {
        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=${IDS.giron}`);
        render(<Tablero {...tableroData()} />);
        expect(await screen.findByRole('region', { name: 'Girón' })).toBeInTheDocument();
        fireEvent.click(await screen.findByTestId(`poligono-${IDS.lebrija}`));
        await screen.findByRole('region', { name: 'Lebrija' });
        expect(window.location.search).toBe(`?sel=${IDS.lebrija}`);
        fireEvent.click(within(screen.getByRole('region', { name: 'Lebrija' })).getByRole('button', { name: 'Cerrar el detalle' }));
        await waitFor(() => expect(window.location.search).toBe(''));
        cleanup();

        window.history.replaceState(null, '', `/campanas-electorales/${IDS.campana}/tablero?sel=99999999-9999-4999-8999-999999999999`);
        render(<Tablero {...tableroData()} />);
        expect(screen.getByText(/Toca una comuna o un municipio en el mapa/)).toBeInTheDocument();
        await waitFor(() => expect(window.location.search).toBe(''));
        window.history.replaceState(null, '', '/');
    });
});

describe('Correcciones del QA (2026-12-02)', () => {
    const eventos = (over = {}) => ({
        hay_eventos: true, realizados: 3, proximos: 0, ver_eventos: true, desglose_personas: true,
        por_territorio: {
            [IDS.giron]: { id: IDS.giron, nombre: 'Girón', tipo: 'municipality', municipio_id: IDS.giron, eventos: 2, proximos: 0, compromisos: 1, asistentes: 5, nuevos: 0 },
            [IDS.c01]: { id: IDS.c01, nombre: 'Comuna 1 - Norte', tipo: 'comuna', municipio_id: IDS.bga, eventos: null, proximos: null, compromisos: 3, asistentes: 1, nuevos: 0 },
        },
        ...over,
    });
    const sinVerEventos = () => eventos({
        ver_eventos: false, desglose_personas: false,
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
    const llamadaPanel = () => scroll.mock.contexts.findIndex(el => !!el.querySelector?.('[data-panel="territorio"]'));

    it('BUG-03: on a phone, choosing on the map brings the panel into view and focuses its title', async () => {
        porPantalla(true);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        await waitFor(() => expect(document.activeElement).toBe(within(d).getByRole('heading', { name: 'Girón' })));
        expect(llamadaPanel()).toBeGreaterThanOrEqual(0);
        expect(scroll.mock.calls[llamadaPanel()][0]).toEqual({ behavior: 'smooth', block: 'start' });
    });

    it('BUG-03: from the table on a phone too, without animation when the user reduced them', async () => {
        porPantalla(true);
        document.documentElement.setAttribute('data-a11y-animaciones', 'reducidas');
        render(<Tablero {...tableroData()} />);
        const tarjetas = within(screen.getByRole('list', { name: 'Todos los territorios' })).getAllByRole('listitem');
        fireEvent.click(within(tarjetas[0]).getByRole('button', { name: 'Girón' }));
        const d = await screen.findByRole('region', { name: 'Girón' });
        await waitFor(() => expect(document.activeElement).toBe(within(d).getByRole('heading', { name: 'Girón' })));
        expect(scroll.mock.calls[llamadaPanel()][0]).toEqual({ behavior: 'auto', block: 'start' });
    });

    it('BUG-03: on a desktop the map does not move the page (the panel is beside it) nor takes the focus', async () => {
        porPantalla(false);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        await new Promise(r => setTimeout(r, 20));
        expect(llamadaPanel()).toBe(-1);
        expect(document.activeElement).not.toBe(within(d).getByRole('heading', { name: 'Girón' }));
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
        const tarjeta = screen.getByRole('region', { name: 'Elección de referencia' });
        expect(tarjeta).toHaveTextContent('la meta es menos de 0,1 % de los que votaron');
        expect(tarjeta).not.toHaveTextContent('el menos de');
    });

    it('BUG-08: the panel says the events of its territory and the table counts events (not people)', async () => {
        rutas['/tablero/eventos'] = () => json({ success: true, data: eventos() });
        porPantalla(false);
        await dibujar();
        const tabla = screen.getByRole('table', { name: 'Todos los territorios' });
        await waitFor(() => expect(within(tabla).getAllByRole('columnheader').map(c => c.textContent)).toContain('Eventos'));
        const col = within(tabla).getAllByRole('columnheader').map(c => c.textContent).indexOf('Eventos');
        const celda = (nombre) => {
            const fila = within(tabla).getAllByRole('row').find(r => within(r).queryByRole('button', { name: nombre }));
            return within(fila).getAllByRole('cell')[col - 1].textContent;
        };
        expect(celda('Girón')).toBe('2');
        expect(celda('Lebrija')).toBe('0');

        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        expect(d.querySelector('[data-linea="eventos"]')).toHaveTextContent('Eventos: 2 realizados · 1 compromiso · 5 asistentes');
        expect(llamadas('/tablero/eventos')).toHaveLength(1);
    });

    it('BUG-10: a comuna row shows its compromisos in the «Eventos» column (events are by municipio)', () => {
        const datos = { por_territorio: { c1: { compromisos: 1 }, c2: { compromisos: 3 }, m1: { eventos: 2, compromisos: 1 } } };
        expect(celdaEventos(datos, { id: 'c1', tipo: 'comuna' })).toBe('1 compromiso');
        expect(celdaEventos(datos, { id: 'c2', tipo: 'corregimiento' })).toBe('3 compromisos');
        expect(celdaEventos(datos, { id: 'c9', tipo: 'comuna' })).toBe('—');
        expect(celdaEventos(datos, { id: 'm1', tipo: 'municipality' })).toBe('2');
    });

    it('BUG-08: without Eventos permission the panel has no attendees; without events nothing is added', async () => {
        rutas['/tablero/eventos'] = () => json({ success: true, data: sinVerEventos() });
        porPantalla(false);
        await dibujar();
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d = await screen.findByRole('region', { name: 'Girón' });
        await waitFor(() => expect(d.querySelector('[data-linea="eventos"]')).toHaveTextContent('Eventos: 2 realizados · 1 compromiso'));
        expect(d).not.toHaveTextContent('asistente');
        cleanup();

        rutas['/tablero/eventos'] = () => json({ success: true, data: { ...eventos(), hay_eventos: false, por_territorio: {} } });
        await dibujar();
        await waitFor(() => expect(llamadas('/tablero/eventos')).toHaveLength(2));
        fireEvent.click(screen.getByTestId(`poligono-${IDS.giron}`));
        const d2 = await screen.findByRole('region', { name: 'Girón' });
        expect(d2.querySelector('[data-linea="eventos"]')).toBeNull();
        expect(within(screen.getByRole('table', { name: 'Todos los territorios' })).getAllByRole('columnheader').map(c => c.textContent)).not.toContain('Eventos');
    });

    it('BUG-08/09: the panel line words singular and plural, and a comuna has no events of its own', () => {
        const d = eventos();
        expect(textoEventosTerritorio(d, { id: IDS.c01, tipo: 'comuna' })).toBe('Eventos: 3 compromisos · 1 asistente');
        expect(textoEventosTerritorio(d, { id: IDS.lebrija, tipo: 'municipality' })).toBe('Eventos: 0 realizados · 0 compromisos · 0 asistentes');
        expect(textoEventosTerritorio({ ...d, por_territorio: { x: { eventos: 1, compromisos: 1 } }, ver_eventos: false }, { id: 'x', tipo: 'municipality' }))
            .toBe('Eventos: 1 realizado · 1 compromiso');
        expect(textoEventosTerritorio(null, { id: IDS.giron })).toBeNull();
    });
});
