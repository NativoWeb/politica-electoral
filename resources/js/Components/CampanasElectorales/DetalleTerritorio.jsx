import { useEffect, useId, useState } from 'react';
import { Boton, Girando, IconoChevron, IconoX, focoCls } from '@/Components/CampanasElectorales/ui';
import { Avance } from '@/Components/CampanasElectorales/TarjetaAvance';
import { MiniSemanas } from '@/Components/CampanasElectorales/GraficoSemanal';
import { CifrasReferencia, PuestosReferencia } from '@/Components/CampanasElectorales/ComparativoReferencia';
import { MINIMO_EVOLUCION, TEXTO_MENOS_DE_5, TEXTO_POCOS, cuantos, fichasDe, mensajeTablero, numero, textoEstado, textoFueraDeMeta, verTerritorioTablero } from '@/lib/campanas';

const TIPOS = { municipality: 'Municipio', comuna: 'Comuna', corregimiento: 'Corregimiento' };

// por_origen only exists for comunas; null puesto = 1 to 4 (hidden). The detail's por_puesto_texto wins when it comes.
function TextoPuesto({ porOrigen, texto }) {
    if (texto) return <p className="text-sm text-ink">{texto.replace(/\.$/, '')}.</p>;
    if (!porOrigen || porOrigen.puesto === 0) return null;
    return <p className="text-sm text-ink">Incluye {porOrigen.puesto === null ? TEXTO_MENOS_DE_5 : numero(porOrigen.puesto)} por puesto de votación.</p>;
}

function Semanas({ estado, pocos, onReintentar }) {
    if (pocos) return <p className="text-sm text-ink-soft">{estado.pocosTexto || TEXTO_POCOS}</p>;
    if (estado.cargando) return <p className="flex items-center gap-2 text-sm text-ink-soft"><Girando className="w-4 h-4" />Cargando semanas…</p>;
    if (estado.error) {
        return (
            <div role="alert" className="space-y-2">
                <p className="text-sm text-ink">{estado.error}</p>
                <Boton variante="secundario" onClick={onReintentar}>Reintentar</Boton>
            </div>
        );
    }
    if (!estado.semanas.length) return <p className="text-sm text-ink-soft">{estado.pocosTexto || TEXTO_POCOS}</p>;
    return <MiniSemanas semanas={estado.semanas} />;
}

const SIN_DETALLE = { semanas: [], pocos: null, pocosTexto: '', porPuestoTexto: '' };

// The detail request: the weeks of the territory and the texts the server words (por puesto, pocos registros).
function useDetalle(campanaId, unitId) {
    const [estado, setEstado] = useState({ cargando: true, error: '', ...SIN_DETALLE });
    const [intento, setIntento] = useState(0);
    useEffect(() => {
        const ctrl = new AbortController();
        setEstado(e => ({ ...e, cargando: true, error: '' }));
        verTerritorioTablero(campanaId, unitId, { signal: ctrl.signal }).then(res => {
            if (ctrl.signal.aborted) return;
            setEstado(res.ok
                ? { cargando: false, error: '', semanas: res.semanas, pocos: res.pocosRegistros, pocosTexto: res.pocosTexto, porPuestoTexto: res.porPuestoTexto }
                : { cargando: false, error: res.status === 404 ? 'Este territorio ya no está en tu tablero.' : mensajeTablero(res, 'No pudimos cargar las semanas.'), ...SIN_DETALLE });
        }).catch(() => { /* aborted: another territory was chosen */ });
        return () => ctrl.abort();
    }, [campanaId, unitId, intento]);
    return [estado, () => setIntento(i => i + 1)];
}

function Bloque({ titulo, children }) {
    return (
        <div className="space-y-2">
            <h3 className="text-xs font-bold uppercase tracking-wider text-ink-soft">{titulo}</h3>
            {children}
        </div>
    );
}

// Nothing chosen yet: the panel says how to fill it.
export function PanelVacio() {
    return (
        <section aria-label="Datos del territorio" className="bg-panel border border-dashed border-line-strong rounded-lg p-4">
            <p className="text-sm text-ink-soft">Toca una comuna o un municipio en el mapa, el ranking o la tabla para ver sus datos aquí.</p>
        </section>
    );
}

// What one territory carries (A2), in a fixed panel beside the map on a desktop and right under it on a phone: the
// goal, what the campaign has, the principal reference with its puestos (R3, R4) and the weeks. Choosing another
// territory replaces it; «Cerrar» empties it.
export default function DetalleTerritorio({
    campanaId, territorio, referencia = null, tieneComunas = false, pocosRegistros = MINIMO_EVOLUCION, puedeVerPersonas = false,
    lineaEventos = null, onVerComunas, onVerPersonas, onCerrar,
}) {
    const id = useId();
    const t = territorio;
    const tipo = TIPOS[t.tipo] ?? 'Territorio';
    const [detalle, reintentar] = useDetalle(campanaId, t.id);
    const [verPuestos, setVerPuestos] = useState(false);
    const pocos = detalle.pocos ?? (fichasDe(t) ?? 0) < pocosRegistros;
    const textoFuera = textoFueraDeMeta(t);

    return (
        <section aria-labelledby={`${id}-t`} data-panel="territorio" className="bg-panel border border-line rounded-lg">
            <div className="px-4 pt-3 pb-3 border-b border-line flex items-start gap-2">
                <div className="flex-1 min-w-0">
                    <p className="text-xs font-semibold uppercase tracking-wider text-ink-soft">{tipo}</p>
                    <h2 id={`${id}-t`} tabIndex={-1} className="font-heading text-lg font-bold text-ink break-words scroll-mt-4 focus:outline-none">{t.nombre}</h2>
                </div>
                <button type="button" onClick={onCerrar} aria-label="Cerrar el detalle" className={`flex-shrink-0 w-11 h-11 sm:w-9 sm:h-9 inline-flex items-center justify-center rounded-md text-ink hover:bg-bg ${focoCls}`}>
                    <IconoX className="w-5 h-5" />
                </button>
            </div>

            <div className="px-4 py-3 space-y-4">
                {t.motivo && <p role="note" className="p-2.5 rounded-md border border-[#b45309] bg-[#FFF8D6] text-[13px] text-ink">{t.motivo}: el color de sus comunas puede cambiar cuando haya más datos.</p>}

                <Bloque titulo="Meta">
                    <div className="flex items-center gap-3 p-2.5 rounded-md bg-bg">
                        <p className="font-heading text-2xl font-bold text-primary tabular-nums">{t.indice === null ? '—' : numero(t.indice)}</p>
                        <div>
                            <p className="text-sm font-semibold text-ink">{t.indice === null ? 'Sin índice' : 'de 100 en el índice'}</p>
                            <p className="text-[13px] text-ink-soft">Estado: {textoEstado(t)}</p>
                        </div>
                    </div>
                    <Avance titulo="Votantes registrados" medida={t.votantes} unidad="votantes" />
                    {textoFuera && <p className="text-sm text-ink text-pretty">{textoFuera}</p>}
                    <Avance titulo="Líderes" medida={t.lideres} unidad="lideres" />
                </Bloque>

                <Bloque titulo="Lo nuestro">
                    <p className="text-sm text-ink tabular-nums">
                        <span className="font-semibold">{cuantos(t.fichas, 'fichas')}</span>
                        <span className="text-ink-soft"> en este territorio</span>
                    </p>
                    <p className="text-sm text-ink tabular-nums">
                        <span className="font-semibold">Confirmados:</span> {numero(t.confirmados.total)}
                        {t.confirmados.lideres > 0 && <span className="text-ink-soft"> · {numero(t.confirmados.lideres)} {t.confirmados.lideres === 1 ? 'líder' : 'líderes'}</span>}
                    </p>
                    <TextoPuesto porOrigen={t.porOrigen} texto={detalle.porPuestoTexto} />
                    {lineaEventos && <p className="text-sm text-ink tabular-nums" data-linea="eventos">{lineaEventos}</p>}
                </Bloque>

                {referencia && (
                    <Bloque titulo={`Referencia · ${referencia.nombre}`}>
                        <CifrasReferencia r={t.referencia} nombreReferencia={referencia.nombre} />
                        <button
                            type="button"
                            aria-expanded={verPuestos}
                            onClick={() => setVerPuestos(v => !v)}
                            className={`inline-flex items-center gap-1.5 min-h-11 sm:min-h-8 px-1 text-sm font-semibold text-primary rounded-md hover:underline underline-offset-4 ${focoCls}`}
                        >
                            <IconoChevron abierto={verPuestos} className="w-4 h-4" />
                            {verPuestos ? 'Ocultar puestos' : 'Ver puestos de votación'}
                        </button>
                        {verPuestos && <PuestosReferencia campanaId={campanaId} refId={referencia.id} unidad={t.id} compacto />}
                    </Bloque>
                )}

                <Bloque titulo="Confirmados por semana">
                    <Semanas estado={detalle} pocos={pocos} onReintentar={reintentar} />
                </Bloque>

                {(tieneComunas || puedeVerPersonas) && (
                    <div className="flex flex-col sm:flex-row lg:flex-col xl:flex-row gap-2">
                        {tieneComunas && <Boton onClick={() => onVerComunas(t)}>Ver comunas</Boton>}
                        {puedeVerPersonas && <Boton variante="secundario" onClick={() => onVerPersonas(t)}>Ver personas</Boton>}
                    </div>
                )}
            </div>
        </section>
    );
}
