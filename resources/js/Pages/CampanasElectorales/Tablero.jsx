import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import EnlaceDescarga from '@/Components/EnlaceDescarga';
import {
    Boton, Estado, Girando, IconoAlerta, IconoChevron, IconoDescarga, LinkBoton, botonDescargaCls, focoCls, tactilCls, tarjetaCls, tituloPaginaCls,
    tituloSeccionCls,
} from '@/Components/CampanasElectorales/ui';
import MapaCalor from '@/Components/CampanasElectorales/MapaCalor';
import RankingTerritorios from '@/Components/CampanasElectorales/RankingTerritorios';
import ResumenTerritorio from '@/Components/CampanasElectorales/ResumenTerritorio';
import ListaTerritorios, { idFila } from '@/Components/CampanasElectorales/ListaTerritorios';
import GraficoSemanal from '@/Components/CampanasElectorales/GraficoSemanal';
import EventosCampana from '@/Components/CampanasElectorales/EventosCampana';
import PersonasTerritorio from '@/Components/CampanasElectorales/PersonasTerritorio';
import FichaPersona from '@/Components/Reportes/FichaPersona';
import { apiFetch, showGlobalToast } from '@/lib/api';
import { comportamientoScroll } from '@/lib/accesibilidad';
import { useEsMovil } from '@/lib/useMediaQuery';
import useEventosCampana from '@/lib/useEventosCampana';
import {
    BASE, TEXTO_RANKING, TEXTO_SIN_METAS, aplicarConfirmacion, estadoPersonasDe, etiquetaTramo, horaDe, mensajeTablero, normalizarTablero,
    queryPersonas, sinMetas, territorioElegidoDe, tituloTerritorio, urlExportarTablero, verTablero,
} from '@/lib/campanas';

const ES_COMUNA = (t) => t.tipo === 'comuna' || t.tipo === 'corregimiento';
const SIN_FILTROS = { tipo: '', estado: '', sinComuna: false, q: '', p: 1 };

// The open territory, its filters and the open ficha come from the URL (reload keeps them); what the user may not see
// is dropped.
function personasIniciales(tablero) {
    const e = typeof window === 'undefined' ? { ...SIN_FILTROS, t: null, ficha: null } : estadoPersonasDe(window.location.search);
    if (!tablero.puedeVerPersonas) return { ...SIN_FILTROS, t: null, ficha: null };
    return e.t && tablero.porId[e.t] ? e : { ...SIN_FILTROS, t: null, ficha: e.ficha };
}
const AVISOS_INFORMATIVOS = ['territorio_usuario', 'archivada'];

// The chosen territory from the URL (?sel=, or the one whose people are open), when the user still sees it.
function elegidoInicial(tablero, personas) {
    const sel = typeof window === 'undefined' ? null : territorioElegidoDe(window.location.search);
    if (sel && tablero.porId[sel]) return sel;
    return personas.t && tablero.porId[personas.t] ? personas.t : null;
}

const IconoInfo = ({ className = 'w-5 h-5' }) => (
    <svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2} className={className}>
        <circle cx="12" cy="12" r="9" /><path strokeLinecap="round" d="M12 11v5M12 8h.01" />
    </svg>
);

function Avisos({ avisos }) {
    if (!avisos.length) return null;
    return (
        <ul aria-label="Avisos" className="space-y-2">
            {avisos.map(a => {
                const info = AVISOS_INFORMATIVOS.includes(a.tipo);
                return (
                    <li key={`${a.tipo}:${a.texto}`} data-aviso={a.tipo} className={`flex items-start gap-2 p-3 rounded-md border text-sm text-ink ${info ? 'border-line-strong bg-panel' : 'border-accent bg-[#FFF8D6]'}`}>
                        {info ? <IconoInfo className="w-5 h-5 flex-shrink-0 text-ink-soft" /> : <IconoAlerta className="w-5 h-5 flex-shrink-0 text-ink" />}
                        <span className="text-pretty">{a.texto}</span>
                    </li>
                );
            })}
        </ul>
    );
}

function ComoSeCalcula({ formula }) {
    return (
        <details className={`group ${tarjetaCls}`}>
            <summary className={`${tactilCls} px-4 flex items-center justify-between gap-3 cursor-pointer list-none text-sm font-semibold text-ink rounded-lg ${focoCls}`}>
                Cómo se calcula
                <IconoChevron className="w-4 h-4 group-open:rotate-180 transition-transform duration-200" />
            </summary>
            <div className="px-4 pb-4 space-y-2 text-sm text-ink text-pretty">
                <p>{formula}</p>
                <p>Los colores del mapa van por tramos: {[0, 1, 2, 3].map(t => etiquetaTramo(t)).join(', ')} y {etiquetaTramo(4).toLowerCase()} (100 % o más). Un territorio sin meta se pinta en otro color según cuántas fichas tiene (5 tramos, de menos a más entre los territorios del mapa) y lleva borde punteado. Las comunas de un municipio con pocas fichas con comuna llevan borde discontinuo: su color puede cambiar cuando haya más datos.</p>
                <p>El mapa se colorea por votantes o por líderes (avance contra la meta) o, si hay elección de referencia, por «% de los que votaron», que compara las fichas registradas con los que votaron en la elección de referencia principal.</p>
                <p>Si la campaña solo tiene votos meta, la meta de votantes y la de líderes salen de los factores de la campaña.</p>
                <p>{TEXTO_RANKING} Para cuidar la privacidad, las cifras de 1 a 4 se muestran como «menos de 5».</p>
            </div>
        </details>
    );
}

// The campaign's dashboard. The first data comes in the page props; «Actualizar» asks for it again (?actualizar=1).
// Cards above (the campaign, or the chosen territory); the map with the list of territories beside it; the people of
// the chosen territory under its row on a phone and under the map on a desktop.
export default function CampanaTablero(props) {
    const datosProps = props.tablero ?? props.data ?? props;
    const [tablero, setTablero] = useState(() => normalizarTablero(datosProps));
    const [medida, setMedida] = useState('votantes');
    const [municipioComunas, setMunicipioComunas] = useState(null);
    const [personas, setPersonas] = useState(() => personasIniciales(tablero));
    const [elegidoId, setElegidoId] = useState(() => elegidoInicial(tablero, personas));
    const [actualizando, setActualizando] = useState(false);
    const [error, setError] = useState('');
    const [recargaPersonas, setRecargaPersonas] = useState(0);
    const pidiendo = useRef(false);
    const movil = useEsMovil();

    // New page props (the group selector reloaded the page): they replace what is on screen, events included.
    const recargarEventosRef = useRef(null);
    const primeraVez = useRef(true);
    const ultimos = useRef(datosProps);
    ultimos.current = datosProps;
    const { tablero: pTablero, data: pData, territorios: pTerritorios, totales: pTotales, campana: pCampana, generado_at: pGenerado } = props;
    useEffect(() => {
        if (primeraVez.current) { primeraVez.current = false; return; }
        setTablero(normalizarTablero(ultimos.current));
        setMunicipioComunas(null);
        setElegidoId(null);
        setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null }));
        recargarEventosRef.current?.();
    }, [pTablero, pData, pTerritorios, pTotales, pCampana, pGenerado]);

    const { campana, territorios, porId, mapa } = tablero;
    const id = campana.id;
    // The events of the campaign (fase D), once for the section and the cards.
    const eventos = useEventosCampana(sinMetas(tablero) ? null : id);
    const recargarEventos = eventos.cargar;
    recargarEventosRef.current = recargarEventos;
    // Without a reference there is no «% de los que votaron» to paint.
    const medidaVista = medida === 'votaron' && !tablero.referencia ? 'votantes' : medida;

    const actualizar = useCallback(async () => {
        if (pidiendo.current) return;
        pidiendo.current = true;
        setActualizando(true);
        setError('');
        const res = await verTablero(id, { actualizar: true });
        pidiendo.current = false;
        setActualizando(false);
        if (res.ok) {
            setTablero(res.tablero);
            recargarEventos();
            showGlobalToast('Tablero actualizado');
        } else {
            const texto = mensajeTablero(res, 'No pudimos actualizar el tablero. Intenta de nuevo.');
            setError(texto);
            showGlobalToast(texto, 'error');
        }
    }, [id, recargarEventos]);

    const hijosDe = useMemo(() => {
        const m = {};
        territorios.forEach(t => { if (t.padreId && porId[t.padreId]) (m[t.padreId] ??= []).push(t); });
        return m;
    }, [territorios, porId]);

    const enLista = useMemo(() => {
        if (municipioComunas) return hijosDe[municipioComunas.id] ?? [];
        if (mapa.capa === 'comunas') {
            const comunas = territorios.filter(ES_COMUNA);
            if (comunas.length) return comunas;
        }
        return territorios.filter(t => !t.padreId || !porId[t.padreId]);
    }, [municipioComunas, mapa.capa, territorios, porId, hijosDe]);
    // The comunas list also has the municipio itself, with its fichas without comuna («Todo Bucaramanga»).
    const municipioDeLista = municipioComunas
        ? porId[municipioComunas.id] ?? null
        : (mapa.capa === 'comunas' ? porId[mapa.conComunas[0]?.id] ?? null : null);

    const usaPuestos = territorios.some(t => t.porOrigen && t.porOrigen.puesto !== 0);
    const padreDe = useCallback((t) => (t?.padreId ? porId[t.padreId] ?? null : null), [porId]);
    const comunasDe = (m) => ({ id: m.id, nombre: m.nombre, codigo: m.codigo || mapa.conComunas.find(c => c.id === m.id)?.codigo });

    const verComunas = useCallback((municipio) => {
        setElegidoId(null);
        setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null }));
        setMunicipioComunas({ id: municipio.id, nombre: municipio.nombre, codigo: municipio.codigo || mapa.conComunas.find(c => c.id === municipio.id)?.codigo });
    }, [mapa.conComunas]);

    const volverMunicipios = useCallback(() => {
        setMunicipioComunas(null);
        if (padreDe(porId[elegidoId])) {
            setElegidoId(null);
            setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null }));
        }
    }, [elegidoId, porId, padreDe]);

    // The URL follows the chosen territory, its people and the ficha without a request (reload and «Volver» land in
    // the same place).
    useEffect(() => {
        const url = `${window.location.pathname}${queryPersonas(personas, elegidoId)}`;
        if (url !== `${window.location.pathname}${window.location.search}`) window.history.replaceState(window.history.state, '', url);
    }, [personas, elegidoId]);

    // Chosen from the URL: a comuna of a departmental board shows the comunas of its municipio; its row (and on a
    // phone its people) comes into view.
    useEffect(() => {
        const t = elegidoId ? porId[elegidoId] : null;
        if (!t) return;
        const padre = padreDe(t);
        if (padre && mapa.capa === 'municipios') setMunicipioComunas(m => m ?? comunasDe(padre));
        const destino = personas.t ? `personas-${personas.t}` : idFila(t.id);
        setTimeout(() => document.getElementById(destino)?.scrollIntoView?.({ block: 'start' }), 0);
    }, []);

    // A ficha in the URL that the user may no longer open is dropped instead of showing an error.
    useEffect(() => {
        const ficha = personas.ficha;
        if (!ficha) return undefined;
        let vivo = true;
        apiFetch(`/votantes/${ficha}`).then(res => {
            if (vivo && !res.ok) setPersonas(e => (e.ficha === ficha ? { ...e, ficha: null } : e));
        }).catch(() => {});
        return () => { vivo = false; };
    }, []);

    /**
     * Choosing a territory (the list, the map or the ranking): it fills the cards, is outlined on the map and opens
     * its people. In the list, tapping the chosen row again folds or unfolds its people. From the map or the ranking
     * the row comes into view (on a phone it takes the focus: the cards are above the map).
     */
    const elegir = useCallback((unitId, origen = 'lista') => {
        const t = porId[unitId];
        if (!t) return;
        const padre = padreDe(t);
        if (padre && mapa.capa === 'municipios' && municipioComunas?.id !== padre.id) setMunicipioComunas(comunasDe(padre));
        else if (!padre && municipioComunas && t.id !== municipioComunas.id) setMunicipioComunas(null);
        const yaElegido = elegidoId === unitId;
        setElegidoId(unitId);
        if (tablero.puedeVerPersonas) {
            setPersonas(e => {
                if (origen === 'lista' && yaElegido) return { ...e, ...SIN_FILTROS, t: e.t === unitId ? null : unitId };
                return e.t === unitId ? e : { ...e, ...SIN_FILTROS, t: unitId };
            });
        }
        if (origen === 'lista') return;
        setTimeout(() => {
            const fila = document.getElementById(idFila(unitId));
            if (!fila) return;
            fila.scrollIntoView?.({ behavior: comportamientoScroll(), block: movil ? 'start' : 'nearest' });
            if (movil) fila.querySelector('button')?.focus({ preventScroll: true });
        }, 0);
    }, [porId, padreDe, mapa.capa, municipioComunas, elegidoId, tablero.puedeVerPersonas, movil]);

    const resumenRef = useRef(null);
    const verTodo = useCallback(() => {
        setElegidoId(null);
        setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null }));
        setTimeout(() => resumenRef.current?.querySelector('#resumen-titulo')?.focus({ preventScroll: true }), 0);
    }, []);

    const irAPersonas = useCallback((t) => {
        const destino = document.getElementById(`titulo-personas-${t.id}`);
        destino?.scrollIntoView?.({ behavior: comportamientoScroll(), block: 'start' });
        destino?.focus({ preventScroll: true });
    }, []);

    const cambiarFiltros = useCallback((cambio) => setPersonas(e => ({ ...e, ...cambio })), []);
    const alConfirmar = useCallback((antes, despues, conteos) => setTablero(tb => aplicarConfirmacion(tb, antes, despues, conteos)), []);
    const abrirFicha = useCallback((liderId) => setPersonas(e => ({ ...e, ficha: liderId })), []);

    const renderPersonas = (t) => (
        <PersonasTerritorio
            campanaId={id}
            territorio={t}
            conComunas={t.tipo === 'municipality' && !!t.cobertura}
            filtros={personas}
            onFiltros={cambiarFiltros}
            puedeConfirmar={tablero.puedeConfirmar}
            recarga={recargaPersonas}
            onCambio={alConfirmar}
            onAbrirFicha={abrirFicha}
        />
    );

    const elegido = elegidoId ? porId[elegidoId] ?? null : null;
    const abierto = tablero.puedeVerPersonas && personas.t ? porId[personas.t] ?? null : null;
    const vacio = sinMetas(tablero);
    const hora = horaDe(tablero.generadoAt);
    const nombre = campana.nombre || 'Campaña electoral';
    const tituloLista = municipioComunas ? `Comunas de ${municipioComunas.nombre}` : (mapa.capa === 'comunas' ? 'Comunas' : 'Territorios');

    return (
        <AppLayout title={`Tablero · ${nombre}`}>
            <Head title={`Tablero · ${nombre}`} />
            <div className="max-w-7xl mx-auto px-4 lg:px-6 pt-4 lg:pt-6 pb-10 text-[15px] text-ink">
                <LinkBoton variante="secundario" href={`${BASE}/${id}`} className="-ml-2 px-2 text-[13px] border-transparent">← Volver a la campaña</LinkBoton>

                <header className="mt-2 flex flex-col lg:flex-row lg:items-end lg:justify-between gap-3">
                    <div className="min-w-0">
                        <p className="text-xs font-semibold uppercase tracking-wider text-ink-soft">Tablero</p>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className={tituloPaginaCls}>{nombre}</h1>
                            <Estado archivada={campana.archivada} />
                        </div>
                        <p className="mt-1 text-[13px] text-ink-soft">
                            {[`${campana.cargoEtiqueta} ${campana.anio ?? ''}`.trim(), campana.partidoNombre, campana.territorioResumen].filter(Boolean).join(' · ')}
                        </p>
                    </div>
                    <div className="flex flex-col sm:flex-row sm:flex-wrap sm:items-center gap-2">
                        <p className="text-xs text-ink-soft tabular-nums sm:order-last" role="status">{hora ? `Actualizado ${hora}` : ''}</p>
                        <Boton variante="secundario" onClick={actualizar} disabled={actualizando} aria-busy={actualizando || undefined}>
                            {actualizando ? <><Girando className="w-4 h-4" />Actualizando…</> : 'Actualizar'}
                        </Boton>
                        {!vacio && (
                            <>
                                <EnlaceDescarga href={urlExportarTablero(id, 'xlsx')} nombre={`Tablero ${nombre}`} className={botonDescargaCls}><IconoDescarga className="w-4 h-4" />Descargar Excel</EnlaceDescarga>
                                <EnlaceDescarga href={urlExportarTablero(id, 'pdf')} nombre={`Tablero ${nombre}`} className={botonDescargaCls}><IconoDescarga className="w-4 h-4" />Descargar PDF</EnlaceDescarga>
                            </>
                        )}
                    </div>
                </header>

                {error && <p role="alert" className="mt-3 flex items-start gap-2 p-3 rounded-md border border-danger bg-danger-light text-sm font-semibold"><IconoAlerta className="w-5 h-5 flex-shrink-0 text-danger" />{error}</p>}

                <div className="mt-4"><Avisos avisos={tablero.avisos} /></div>

                {vacio ? (
                    <section className={`mt-4 p-5 ${tarjetaCls}`}>
                        <h2 className={tituloSeccionCls}>Aún no hay metas</h2>
                        <p className="mt-1 text-sm text-ink text-pretty">{TEXTO_SIN_METAS}</p>
                        {tablero.puedeEditar && <LinkBoton href={`${BASE}/${id}`} className="mt-3 w-full sm:w-auto">Ir a las metas</LinkBoton>}
                    </section>
                ) : (
                    <div className="mt-4 grid grid-cols-1 lg:grid-cols-12 gap-4">
                        <div ref={resumenRef} className="lg:col-span-12 min-w-0">
                            <ResumenTerritorio campanaId={id} tablero={tablero} territorio={elegido} territorios={enLista} eventos={eventos.datos} onVerTodo={verTodo} />
                        </div>

                        <div className="lg:col-span-8 min-w-0">
                            <MapaCalor
                                tablero={tablero}
                                medida={medidaVista}
                                onMedida={setMedida}
                                municipioComunas={municipioComunas}
                                onVerComunas={verComunas}
                                onVolverMunicipios={volverMunicipios}
                                onElegir={(unitId) => elegir(unitId, 'mapa')}
                                elegidoId={elegidoId}
                                usaPuestos={usaPuestos}
                            />
                        </div>
                        <div className="lg:col-span-4 min-w-0">
                            <ListaTerritorios
                                territorios={enLista}
                                todo={municipioDeLista}
                                titulo={tituloLista}
                                accion={municipioComunas ? <Boton variante="secundario" className="w-full" onClick={volverMunicipios}>← Volver a los municipios</Boton> : null}
                                medida={medidaVista}
                                elegidoId={elegidoId}
                                abiertoId={abierto?.id ?? null}
                                puedeVerPersonas={tablero.puedeVerPersonas}
                                onElegir={(t) => elegir(t.id, 'lista')}
                                renderPersonas={movil ? renderPersonas : null}
                                irAPersonas={movil ? null : irAPersonas}
                            />
                        </div>

                        {abierto && !movil && (
                            <section aria-labelledby={`titulo-personas-${abierto.id}`} className="lg:col-span-12 min-w-0 bg-panel border border-line rounded-lg p-4">
                                <h2 id={`titulo-personas-${abierto.id}`} tabIndex={-1} className={`${tituloSeccionCls} scroll-mt-4 focus:outline-none`}>
                                    Personas de {abierto.padreId ? tituloTerritorio(abierto, porId) : (abierto.id === municipioDeLista?.id ? `todo ${abierto.nombre}` : abierto.nombre)}
                                </h2>
                                <div className="mt-2">{renderPersonas(abierto)}</div>
                            </section>
                        )}

                        <div className="lg:col-span-12"><RankingTerritorios tablero={tablero} onElegir={(unitId) => elegir(unitId, 'ranking')} /></div>
                        <div className="lg:col-span-12"><GraficoSemanal evolucion={tablero.evolucion} fechaEleccion={campana.fecha} /></div>
                        {/* Events linked to this campaign (Eventos form); it renders nothing while there are none. */}
                        <div className="lg:col-span-12 empty:hidden"><EventosCampana campanaId={id} eventos={eventos} /></div>
                    </div>
                )}

                <div className="mt-4"><ComoSeCalcula formula={tablero.formula} /></div>
            </div>

            {personas.ficha && tablero.puedeVerPersonas && (
                <FichaPersona
                    key={personas.ficha}
                    personId={personas.ficha}
                    puedeMapa={false}
                    onClose={() => setPersonas(e => ({ ...e, ficha: null }))}
                    onSaved={() => setRecargaPersonas(n => n + 1)}
                />
            )}
        </AppLayout>
    );
}
