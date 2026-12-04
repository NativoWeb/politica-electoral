import { useState } from 'react';
import { Boton, IconoChevron, focoCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';
import { Avance, TarjetaConfirmados, TarjetaIndice } from '@/Components/CampanasElectorales/TarjetaAvance';
import { PuestosReferencia } from '@/Components/CampanasElectorales/ComparativoReferencia';
import { TEXTO_MENOS_DE_5, numero, porcentaje1, textoEstado, textoFueraDeMeta, textoSuma, tituloTerritorio } from '@/lib/campanas';

const tarjeta = 'h-full bg-panel border border-line rounded-lg p-4';
const etiqueta = 'text-sm font-semibold text-ink-soft';
const cifraGrande = 'mt-0.5 font-heading text-2xl font-bold tabular-nums text-ink';
const pie = 'mt-1.5 text-[13px] text-ink-soft tabular-nums';
const plural = (n, uno, varios) => `${numero(n ?? 0)} ${n === 1 ? uno : varios}`;
const esComuna = (t) => t.tipo === 'comuna' || t.tipo === 'corregimiento';

function Tarjeta({ titulo, className = '', children }) {
    return <section aria-label={titulo} className={`${tarjeta} ${className}`}>{children}</section>;
}

// The confirmed people of one territory (ADR-F7: counts only).
function ConfirmadosTerritorio({ t }) {
    return (
        <Tarjeta titulo="Confirmados">
            <p className={etiqueta}>Confirmados</p>
            <p className={cifraGrande}>{numero(t.confirmados.total)}</p>
            <p className={pie}>
                {t.confirmados.lideres > 0 ? <>de ellos <strong className="font-semibold text-ink">{plural(t.confirmados.lideres, 'líder', 'líderes')}</strong></> : 'Ningún líder confirmado'}
            </p>
        </Tarjeta>
    );
}

// Realised events and compromisos (events are registered by municipio: a comuna only has compromisos). Attendees only
// when the server sent them (who sees Eventos).
function Eventos({ datos, t }) {
    const fila = t ? datos.por_territorio?.[t.id] ?? {} : null;
    const realizados = t ? (esComuna(t) ? null : fila.eventos ?? 0) : datos.realizados ?? 0;
    const compromisos = t ? fila.compromisos ?? 0 : datos.compromisos?.total ?? 0;
    const asistentes = datos.ver_eventos ? (t ? fila.asistentes ?? 0 : datos.asistentes ?? 0) : null;
    return (
        <Tarjeta titulo="Eventos">
            <p className={etiqueta}>Eventos</p>
            {realizados === null
                ? <p className={cifraGrande}>{plural(compromisos, 'compromiso', 'compromisos')}</p>
                : <p className={cifraGrande}>{numero(realizados)}<span className="text-base font-normal text-ink-soft"> {realizados === 1 ? 'realizado' : 'realizados'}</span></p>}
            <p className={pie} data-linea="eventos">
                {[realizados !== null && plural(compromisos, 'compromiso', 'compromisos'), asistentes !== null && plural(asistentes, 'asistente', 'asistentes')].filter(Boolean).join(' · ')
                    || 'Los eventos se registran por municipio'}
            </p>
        </Tarjeta>
    );
}

function EstadoTerritorio({ t }) {
    return (
        <Tarjeta titulo="Estado">
            <p className={etiqueta}>Estado</p>
            <p className="mt-0.5 font-heading text-lg font-bold text-ink">{textoEstado(t)}</p>
            {t.motivo && <p className="mt-1.5 text-[13px] text-ink text-pretty">{t.motivo}: el color de sus comunas puede cambiar cuando haya más datos.</p>}
        </Tarjeta>
    );
}

// Counted over the territories of the list (the comunas of a city campaign, the municipios of a departmental one).
function EstadoTotal({ lista }) {
    const cuenta = (estado) => lista.filter(t => t.estado === estado).length;
    const territorios = { conMeta: lista.length - cuenta('sin_meta'), sinMeta: cuenta('sin_meta'), insuficientes: cuenta('insuficiente') };
    return (
        <Tarjeta titulo="Estado">
            <p className={etiqueta}>Estado de los territorios</p>
            <p className="mt-0.5 font-heading text-lg font-bold text-ink tabular-nums">{numero(territorios.conMeta)} con meta</p>
            <p className={pie}>
                {[territorios.sinMeta > 0 && `${numero(territorios.sinMeta)} sin meta`, territorios.insuficientes > 0 && `${numero(territorios.insuficientes)} con pocas fichas con comuna`]
                    .filter(Boolean).join(' · ') || 'Todos tienen meta'}
            </p>
        </Tarjeta>
    );
}

// The principal reference against what the campaign has: votaron, the share we have and the share the goal is (R3).
// c: {votaron, pctVotaron, metaPctVotaron, frase}; linea: the figures under it.
function Referencia({ referencia, c, linea, nota, sinDatos, puestos }) {
    return (
        <Tarjeta titulo="Elección de referencia" className="sm:col-span-2">
            <p className={etiqueta}>Referencia: {referencia.nombre}{nota && <span className="font-normal"> · {nota}</span>}</p>
            {sinDatos ? (
                <p className="mt-1 text-sm text-ink-soft">{sinDatos}</p>
            ) : (
                <>
                    <dl className="mt-1 grid grid-cols-3 gap-3">
                        <div><dt className="text-[13px] text-ink-soft">Votaron</dt><dd className="font-heading text-xl font-bold tabular-nums text-ink">{c.votaron === null ? '—' : numero(c.votaron)}</dd></div>
                        <div><dt className="text-[13px] text-ink-soft">Tenemos</dt><dd className="font-heading text-xl font-bold tabular-nums text-ink">{porcentaje1(c.pctVotaron)}</dd></div>
                        <div><dt className="text-[13px] text-ink-soft">La meta es</dt><dd className="font-heading text-xl font-bold tabular-nums text-ink">{porcentaje1(c.metaPctVotaron)}</dd></div>
                    </dl>
                    <p className="text-[12px] text-ink-soft">«Tenemos» y «La meta es» son % de los que votaron.</p>
                    {c.frase && <p className="mt-1.5 text-sm text-ink text-pretty tabular-nums">{c.frase}</p>}
                    {linea && <p className={pie}>{linea}</p>}
                </>
            )}
            {puestos}
        </Tarjeta>
    );
}

function lineaTotal(t) {
    return [
        t.habilitados !== null && `Habilitados ${numero(t.habilitados)}`,
        t.pctHombres !== null && `H ${porcentaje1(t.pctHombres)} · M ${porcentaje1(t.pctMujeres)}`,
        t.participacion !== null && (t.participacionTexto || `participación ${porcentaje1(t.participacion)}`),
    ].filter(Boolean).join(' · ');
}

function lineaTerritorio(r) {
    const v = r.valores;
    const partes = [
        v.puestos !== null && `${numero(v.puestos)} ${v.puestos === 1 ? 'puesto' : 'puestos'}`,
        v.mesas !== null && `${numero(v.mesas)} mesas`,
        v.habilitados !== null && `${numero(v.habilitados)} habilitados${v.hombres !== null && v.mujeres !== null ? ` (H ${numero(v.hombres)} · M ${numero(v.mujeres)})` : ''}`,
        r.comparativo.participacion !== null && (r.comparativo.participacionTexto || `participación ${porcentaje1(r.comparativo.participacion)}`),
    ].filter(Boolean).join(' · ');
    return r.calculado && r.suma ? `${partes} (${textoSuma(r.suma)})` : partes;
}

// por_origen only comes for comunas; null = 1 to 4 (hidden).
function textoPuesto(porOrigen) {
    if (!porOrigen || porOrigen.puesto === 0 || porOrigen.puesto === undefined) return '';
    return `Incluye ${porOrigen.puesto === null ? TEXTO_MENOS_DE_5 : numero(porOrigen.puesto)} por puesto de votación.`;
}

function PuestosDe({ campanaId, referencia, t }) {
    const [ver, setVer] = useState(false);
    return (
        <div className="mt-2">
            <button
                type="button"
                aria-expanded={ver}
                onClick={() => setVer(v => !v)}
                className={`inline-flex items-center gap-1.5 min-h-11 sm:min-h-8 px-1 text-sm font-semibold text-primary rounded-md hover:underline underline-offset-4 ${focoCls}`}
            >
                <IconoChevron abierto={ver} className="w-4 h-4" />
                {ver ? 'Ocultar puestos' : 'Ver puestos de votación'}
            </button>
            {ver && <div className="mt-1"><PuestosReferencia campanaId={campanaId} refId={referencia.id} unidad={t.id} compacto /></div>}
        </div>
    );
}

/**
 * The figures above the map: the whole campaign, or the territory chosen on the map or in the list (the columns the
 * old table had). The campaign's index only shows on the total.
 */
export default function ResumenTerritorio({ campanaId, tablero, territorio = null, territorios = [], eventos = null, onVerTodo }) {
    const { totales, referencia, porId } = tablero;
    const t = territorio;
    const titulo = t ? tituloTerritorio(t, porId) : 'Total de la campaña';
    const notas = t ? [textoFueraDeMeta(t), textoPuesto(t.porOrigen)].filter(Boolean) : [];
    const conEventos = !!eventos?.hay_eventos;

    let ref = null;
    if (referencia && !t) {
        const rt = referencia.tarjetas;
        ref = (
            <Referencia
                referencia={referencia}
                c={rt ? { votaron: rt.votaron, pctVotaron: rt.pctVotaron, metaPctVotaron: rt.meta === null ? null : rt.metaPctVotaron, frase: rt.frase } : null}
                linea={rt ? lineaTotal(rt) : ''}
                nota={rt?.nota}
                sinDatos={!rt || rt.conDatos === 0 ? 'Esta referencia aún no tiene cifras en tus territorios.' : ''}
            />
        );
    } else if (referencia && t) {
        const r = t.referencia;
        ref = (
            <Referencia
                referencia={referencia}
                c={r ? r.comparativo : null}
                linea={r?.valores ? lineaTerritorio(r) : ''}
                sinDatos={!r || !r.valores ? 'Sin cifras en este territorio.' : ''}
                puestos={<PuestosDe key={t.id} campanaId={campanaId} referencia={referencia} t={t} />}
            />
        );
    }

    return (
        <section aria-labelledby="resumen-titulo" data-resumen={t ? t.id : 'total'} className="space-y-3">
            <div className="flex flex-wrap items-end justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-xs font-semibold uppercase tracking-wider text-ink-soft">{t ? 'Territorio elegido' : tablero.campana.territorioResumen || 'Toda la campaña'}</p>
                    <h2 id="resumen-titulo" tabIndex={-1} className={`${tituloSeccionCls} break-words focus:outline-none`} aria-live="polite">{titulo}</h2>
                </div>
                {t && <Boton variante="secundario" onClick={onVerTodo}>Ver todo</Boton>}
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <Tarjeta titulo="Votantes registrados"><Avance titulo="Votantes registrados" medida={t ? t.votantes : totales.votantes} unidad="votantes" grande /></Tarjeta>
                <Tarjeta titulo="Líderes"><Avance titulo="Líderes" medida={t ? t.lideres : totales.lideres} unidad="lideres" grande /></Tarjeta>
                {t ? <ConfirmadosTerritorio t={t} /> : <TarjetaConfirmados confirmados={totales.confirmados} />}
                {t ? <EstadoTerritorio t={t} /> : <TarjetaIndice indice={totales.indice} totales={totales} />}
                {ref}
                {conEventos && <Eventos datos={eventos} t={t} />}
                {!t && territorios.length > 0 && <EstadoTotal lista={territorios} />}
            </div>
            {notas.length > 0 && <div className="space-y-0.5 text-sm text-ink text-pretty">{notas.map(n => <p key={n}>{n}</p>)}</div>}
        </section>
    );
}
