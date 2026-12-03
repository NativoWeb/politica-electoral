import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import EnlaceDescarga from '@/Components/EnlaceDescarga';
import {
    Boton, Estado, Girando, IconoAlerta, IconoChevron, IconoDescarga, LinkBoton, botonDescargaCls, focoCls, tactilCls, tarjetaCls, tituloPaginaCls,
    tituloSeccionCls,
} from '@/Components/CampanasElectorales/ui';
import { TarjetaAvance, TarjetaConfirmados, TarjetaIndice } from '@/Components/CampanasElectorales/TarjetaAvance';
import MapaCalor from '@/Components/CampanasElectorales/MapaCalor';
import RankingTerritorios from '@/Components/CampanasElectorales/RankingTerritorios';
import TablaTerritorios, { BotonPersonas } from '@/Components/CampanasElectorales/TablaTerritorios';
import GraficoSemanal from '@/Components/CampanasElectorales/GraficoSemanal';
import EventosCampana from '@/Components/CampanasElectorales/EventosCampana';
import DetalleTerritorio, { PanelVacio } from '@/Components/CampanasElectorales/DetalleTerritorio';
import PersonasTerritorio from '@/Components/CampanasElectorales/PersonasTerritorio';
import FichaPersona from '@/Components/Reportes/FichaPersona';
import { apiFetch, showGlobalToast } from '@/lib/api';
import { comportamientoScroll } from '@/lib/accesibilidad';
import useEventosCampana, { textoEventosTerritorio } from '@/lib/useEventosCampana';
import {
    BASE, TEXTO_RANKING, TEXTO_SIN_METAS, aplicarConfirmacion, estadoPersonasDe, etiquetaTramo, horaDe, mensajeTablero, normalizarTablero,
    numero, porcentaje1, queryPersonas, sinMetas, territorioElegidoDe, urlExportarTablero, verTablero,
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

// The territory of the side panel from the URL (?sel=), when the user still sees it.
function elegidoInicial(tablero) {
    const sel = typeof window === 'undefined' ? null : territorioElegidoDe(window.location.search);
    return sel && tablero.porId[sel] ? sel : null;
}

// R3 on the board: the principal reference against what the campaign has, in one line (totals of the territories with
// «votaron»).
function TarjetaReferencia({ referencia }) {
    const t = referencia.tarjetas;
    return (
        <section aria-label="Elección de referencia" className="h-full bg-panel border border-line rounded-lg px-4 py-3">
            <p className="text-sm text-ink">
                <span className="font-semibold">Referencia: {referencia.nombre}</span>
                {t?.nota && <span className="text-ink-soft"> · {t.nota}</span>}
            </p>
            {t && t.conDatos > 0 ? (
                <>
                    <p className="mt-0.5 text-[15px] font-semibold text-ink tabular-nums">{t.frase || 'Aún no hay cifras de cuántos votaron.'}</p>
                    <p className="text-[13px] text-ink-soft tabular-nums">
                        {[
                            t.habilitados !== null && `Habilitados ${numero(t.habilitados)}`,
                            t.pctHombres !== null && `H ${porcentaje1(t.pctHombres)} · M ${porcentaje1(t.pctMujeres)}`,
                            t.participacion !== null && (t.participacionTexto || `participación ${porcentaje1(t.participacion)}`),
                            t.meta !== null && `la meta es ${/^\d/.test(porcentaje1(t.metaPctVotaron)) ? 'el ' : ''}${porcentaje1(t.metaPctVotaron)} de los que votaron`,
                        ].filter(Boolean).join(' · ')}
                    </p>
                </>
            ) : (
                <p className="mt-0.5 text-[13px] text-ink-soft">Esta referencia aún no tiene cifras en tus territorios.</p>
            )}
        </section>
    );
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
                <p>Los colores del mapa van por tramos: {[0, 1, 2, 3].map(t => etiquetaTramo(t, 'votantes')).join(', ')} y {etiquetaTramo(4, 'votantes').toLowerCase()} (100 % o más). Un territorio sin meta se pinta en otro color según cuántas fichas tiene (5 tramos, de menos a más entre los territorios del mapa) y lleva borde punteado. Las comunas de un municipio con pocas fichas con comuna llevan borde discontinuo: su color puede cambiar cuando haya más datos.</p>
                <p>«% de los que votaron» compara las fichas registradas con los que votaron en la elección de referencia principal.</p>
                <p>Si la campaña solo tiene votos meta, la meta de votantes y la de líderes salen de los factores de la campaña.</p>
                <p>{TEXTO_RANKING} Para cuidar la privacidad, las cifras de 1 a 4 se muestran como «menos de 5».</p>
            </div>
        </details>
    );
}

// The campaign's dashboard. The first data comes in the page props; «Actualizar» asks for it again (?actualizar=1).
export default function CampanaTablero(props) {
    const datosProps = props.tablero ?? props.data ?? props;
    const [tablero, setTablero] = useState(() => normalizarTablero(datosProps));
    const [medida, setMedida] = useState('indice');
    const [municipioComunas, setMunicipioComunas] = useState(null);
    const [elegidoId, setElegidoId] = useState(() => elegidoInicial(tablero));
    const panelRef = useRef(null);
    const [actualizando, setActualizando] = useState(false);
    const [error, setError] = useState('');
    const [personas, setPersonas] = useState(() => personasIniciales(tablero));
    const [recargaPersonas, setRecargaPersonas] = useState(0);
    const mapaRef = useRef(null);
    const pidiendo = useRef(false);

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
        recargarEventosRef.current?.();
    }, [pTablero, pData, pTerritorios, pTotales, pCampana, pGenerado]);

    const { campana, territorios, porId, mapa, totales } = tablero;
    const id = campana.id;
    // The events of the campaign (fase D), once for the section, the panel and the table.
    const eventos = useEventosCampana(sinMetas(tablero) ? null : id);
    const recargarEventos = eventos.cargar;
    recargarEventosRef.current = recargarEventos;
    // Without a reference there is no «% de los que votaron» to paint.
    const medidaVista = medida === 'votaron' && !tablero.referencia ? 'indice' : medida;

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

    const conComunas = useMemo(() => new Set(mapa.conComunas.map(c => c.id)), [mapa.conComunas]);
    const puedeVerComunas = useCallback((t) => mapa.capa === 'municipios' && t.tipo === 'municipality' && (conComunas.has(t.id) || !!hijosDe[t.id]?.length), [mapa.capa, conComunas, hijosDe]);

    const enTabla = useMemo(() => {
        if (municipioComunas) return hijosDe[municipioComunas.id] ?? [];
        if (mapa.capa === 'comunas') {
            const comunas = territorios.filter(ES_COMUNA);
            if (comunas.length) return comunas;
        }
        return territorios.filter(t => !t.padreId || !porId[t.padreId]);
    }, [municipioComunas, mapa.capa, territorios, porId, hijosDe]);

    const usaPuestos = territorios.some(t => t.porOrigen && t.porOrigen.puesto !== 0);

    const verComunas = useCallback((municipio) => {
        setElegidoId(null);
        setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null }));
        setMunicipioComunas({ id: municipio.id, nombre: municipio.nombre, codigo: municipio.codigo || mapa.conComunas.find(c => c.id === municipio.id)?.codigo });
        setTimeout(() => mapaRef.current?.scrollIntoView?.({ behavior: comportamientoScroll(), block: 'start' }), 0);
    }, [mapa.conComunas]);

    // The URL follows the people list and the panel without a request (reload and «Volver» land in the same place).
    useEffect(() => {
        const url = `${window.location.pathname}${queryPersonas(personas, elegidoId)}`;
        if (url !== `${window.location.pathname}${window.location.search}`) window.history.replaceState(window.history.state, '', url);
    }, [personas, elegidoId]);

    // A comuna chosen from the URL in a departmental board shows the comunas of its municipio on the map.
    useEffect(() => {
        const t = elegidoId ? porId[elegidoId] : null;
        if (t && t.padreId && porId[t.padreId] && mapa.capa === 'municipios') {
            const padre = porId[t.padreId];
            setMunicipioComunas(m => m ?? { id: padre.id, nombre: padre.nombre, codigo: padre.codigo });
        }
    }, []);

    // The panel may be out of sight: bring it in. On a desktop it sits beside the map (only the ranking and the table
    // need it); on a phone it is under the map and the legend, so every choice scrolls to it and focuses its title.
    const elegir = useCallback((unitId, desdeMapa = false) => {
        setElegidoId(unitId);
        const movil = typeof window !== 'undefined' && !!window.matchMedia?.('(max-width: 1023px)')?.matches;
        if (desdeMapa && !movil) return;
        setTimeout(() => {
            const panel = panelRef.current;
            if (!panel) return;
            panel.scrollIntoView?.({ behavior: comportamientoScroll(), block: movil ? 'start' : 'nearest' });
            if (movil) panel.querySelector('[data-panel="territorio"] h2')?.focus({ preventScroll: true });
        }, 0);
    }, []);

    // Opened from the URL: a comuna shows the comunas of its municipio, and the row scrolls into view.
    const abiertoAlCargar = useRef(personas.t);
    useEffect(() => {
        const t = abiertoAlCargar.current ? porId[abiertoAlCargar.current] : null;
        if (!t) return;
        if (t.padreId && porId[t.padreId] && mapa.capa === 'municipios') {
            const padre = porId[t.padreId];
            setMunicipioComunas({ id: padre.id, nombre: padre.nombre, codigo: padre.codigo });
        }
        setTimeout(() => document.getElementById(`personas-${t.id}`)?.scrollIntoView?.({ block: 'start' }), 0);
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

    const abrirPersonas = useCallback((unitId) => setPersonas(e => ({ ...e, ...SIN_FILTROS, t: unitId })), []);
    // «Ver personas» from the panel: opens its row in the table (the comunas of its municipio first) and goes there.
    const verPersonasDe = useCallback((t) => {
        if (t.padreId && porId[t.padreId] && mapa.capa === 'municipios' && municipioComunas?.id !== t.padreId) {
            const padre = porId[t.padreId];
            setMunicipioComunas({ id: padre.id, nombre: padre.nombre, codigo: padre.codigo });
        } else if (!t.padreId && municipioComunas && t.id !== municipioComunas.id) {
            setMunicipioComunas(null);
        }
        abrirPersonas(t.id);
        setTimeout(() => document.getElementById(`personas-${t.id}`)?.scrollIntoView?.({ behavior: comportamientoScroll(), block: 'start' }), 50);
    }, [porId, mapa.capa, municipioComunas, abrirPersonas]);
    const cambiarFiltros = useCallback((cambio) => setPersonas(e => ({ ...e, ...cambio })), []);
    const alConfirmar = useCallback((antes, despues, conteos) => setTablero(tb => aplicarConfirmacion(tb, antes, despues, conteos)), []);
    const abrirFicha = useCallback((liderId) => setPersonas(e => ({ ...e, ficha: liderId })), []);

    // The comunas layer lists comunas only: the municipio itself (with its fichas without comuna) gets its own row.
    const municipioDeCapa = mapa.capa === 'comunas' ? porId[mapa.conComunas[0]?.id] ?? null : null;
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

    const elegido = elegidoId ? porId[elegidoId] : null;
    const vacio = sinMetas(tablero);
    const hora = horaDe(tablero.generadoAt);
    const nombre = campana.nombre || 'Campaña electoral';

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
                        <div className="sm:grid sm:grid-cols-2 lg:grid-cols-4 gap-4 space-y-4 sm:space-y-0 lg:col-span-12">
                            <TarjetaAvance titulo="Votantes registrados" medida={totales.votantes} unidad="votantes" />
                            <TarjetaAvance titulo="Líderes" medida={totales.lideres} unidad="lideres" />
                            <TarjetaConfirmados confirmados={totales.confirmados} />
                            <TarjetaIndice indice={totales.indice} totales={totales} />
                        </div>
                        {tablero.referencia && <div className="lg:col-span-12"><TarjetaReferencia referencia={tablero.referencia} /></div>}

                        <div ref={mapaRef} className="lg:col-span-8 scroll-mt-4">
                            <MapaCalor
                                tablero={tablero}
                                medida={medidaVista}
                                onMedida={setMedida}
                                municipioComunas={municipioComunas}
                                onVerComunas={verComunas}
                                onVolverMunicipios={() => { setMunicipioComunas(null); setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null })); }}
                                onElegir={(unitId) => elegir(unitId, true)}
                                elegidoId={elegidoId}
                                usaPuestos={usaPuestos}
                            />
                        </div>
                        <div ref={panelRef} className="lg:col-span-4 lg:sticky lg:top-4 lg:self-start lg:max-h-[calc(100dvh-2rem)] lg:overflow-y-auto scroll-mt-4">
                            {elegido ? (
                                <DetalleTerritorio
                                    key={elegido.id}
                                    campanaId={id}
                                    territorio={elegido}
                                    referencia={tablero.referencia}
                                    tieneComunas={puedeVerComunas(elegido)}
                                    pocosRegistros={tablero.pocosRegistros}
                                    puedeVerPersonas={tablero.puedeVerPersonas}
                                    lineaEventos={textoEventosTerritorio(eventos.datos, elegido)}
                                    onVerComunas={verComunas}
                                    onVerPersonas={verPersonasDe}
                                    onCerrar={() => setElegidoId(null)}
                                />
                            ) : <PanelVacio />}
                        </div>
                        <div className="lg:col-span-12"><RankingTerritorios tablero={tablero} onElegir={elegir} /></div>

                        {tablero.puedeVerPersonas && municipioDeCapa && (
                            <section aria-label={`Personas de todo ${municipioDeCapa.nombre}`} className="lg:col-span-12 bg-panel border border-line rounded-lg p-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-sm text-ink">
                                        <span className="font-semibold">Todo {municipioDeCapa.nombre}</span>
                                        <span className="text-ink-soft tabular-nums"> · {municipioDeCapa.confirmados.total.toLocaleString('es-CO')} confirmados · también las fichas sin comuna</span>
                                    </p>
                                    <BotonPersonas t={municipioDeCapa} abierto={personas.t === municipioDeCapa.id} onAbrir={abrirPersonas} />
                                </div>
                                {personas.t === municipioDeCapa.id && <div className="mt-2">{renderPersonas(municipioDeCapa)}</div>}
                            </section>
                        )}

                        <div className="lg:col-span-12">
                            <TablaTerritorios
                                territorios={enTabla}
                                titulo={municipioComunas ? `Comunas de ${municipioComunas.nombre}` : 'Todos los territorios'}
                                onElegir={elegir}
                                accion={municipioComunas ? <Boton variante="secundario" onClick={() => { setMunicipioComunas(null); setPersonas(e => ({ ...e, ...SIN_FILTROS, t: null })); }}>← Volver a los municipios</Boton> : null}
                                puedeVerPersonas={tablero.puedeVerPersonas}
                                eventos={eventos.datos?.hay_eventos ? eventos.datos : null}
                                abierto={personas.t}
                                onAbrir={abrirPersonas}
                                renderPersonas={renderPersonas}
                            />
                        </div>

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
