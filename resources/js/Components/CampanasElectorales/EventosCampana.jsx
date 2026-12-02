import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { apiFetch } from '@/lib/api';
import { TEXTO_MENOS_DE_5, numero } from '@/lib/campanas';
import { formatShortDate } from '@/lib/eventos';
import { AvisoError, Boton, Girando, tarjetaCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';

// «Eventos» section of the campaign board (fase D), ready to mount: it loads GET /campanas-electorales/{id}/tablero/eventos
// on its own. Nothing is shown when the campaign has no associated events. Attendee figures by territory may come as
// null (1 to 4, or hidden so that it cannot be worked out by subtraction), and so may the totals of people; the list and its links only arrive for who sees Eventos.

const ESTADOS_COMPROMISO = [
    ['pendiente', 'Pendientes'],
    ['en_curso', 'En curso'],
    ['cumplido', 'Cumplidos'],
    ['no_cumplido', 'No cumplidos'],
];

export const TEXTO_RESERVADO = 'reservado';

export const AYUDA_RESERVADO = 'Se oculta para que no se pueda deducir una cifra pequeña';

// A people figure: the number, «menos de 5» (null, 1 to 4) or «reservado» (null by the secondary suppression: it is 5
// or more, hidden so that a small one cannot be worked out by subtraction).
export function Personas({ valor, reservado = false }) {
    if (valor === null || valor === undefined) {
        return reservado
            ? <span title={AYUDA_RESERVADO} className="underline decoration-dotted underline-offset-2 cursor-help">{TEXTO_RESERVADO}</span>
            : TEXTO_MENOS_DE_5;
    }

    return numero(valor);
}

export function cifraPersonas(n) {
    return n === null || n === undefined ? TEXTO_MENOS_DE_5 : numero(n);
}

export function mensajeError(status) {
    if (status === 403) return 'No tienes permiso para ver las estadísticas de eventos de esta campaña.';
    if (status === 404) return 'La campaña no existe o no está en tu grupo político ni en tu territorio.';
    if (status === 0) return 'No hay conexión con el servidor. Intenta de nuevo.';

    return 'No se pudieron cargar los eventos de la campaña. Intenta de nuevo.';
}

// Municipios first by attendees, each followed by its comunas.
export function filasTerritorio(porTerritorio = {}) {
    const filas = Object.values(porTerritorio);
    const peso = f => (f.asistentes ?? 0) * 1000 + (f.eventos ?? 0);
    const municipios = filas.filter(f => f.municipio_id === f.id).sort((a, b) => peso(b) - peso(a) || a.nombre.localeCompare(b.nombre, 'es'));
    const out = [];
    for (const m of municipios) {
        out.push(m);
        out.push(...filas.filter(f => f.municipio_id === m.id && f.id !== m.id).sort((a, b) => a.nombre.localeCompare(b.nombre, 'es')));
    }
    out.push(...filas.filter(f => f.municipio_id !== f.id && !municipios.some(m => m.id === f.municipio_id)));

    return out;
}

function Cifra({ etiqueta, valor, detalle, personas = false, reservado = false }) {
    return (
        <div className={`${tarjetaCls} p-3`}>
            <p className="text-sm font-semibold text-ink-soft">{etiqueta}</p>
            <p className="mt-0.5 font-heading text-2xl font-bold text-ink tabular-nums">{personas ? <Personas valor={valor} reservado={reservado} /> : numero(valor)}</p>
            {detalle && <p className="mt-0.5 text-[13px] text-ink-soft">{detalle}</p>}
        </div>
    );
}

export default function EventosCampana({ campanaId }) {
    const [estado, setEstado] = useState({ cargando: true, error: null, datos: null });

    const cargar = useCallback(async () => {
        setEstado(e => ({ ...e, cargando: true, error: null }));
        try {
            const res = await apiFetch(`/campanas-electorales/${campanaId}/tablero/eventos`);
            const body = await res.json().catch(() => null);
            if (!res.ok || !body?.success) {
                setEstado({ cargando: false, error: mensajeError(res.status), datos: null });
                return;
            }
            setEstado({ cargando: false, error: null, datos: body.data });
        } catch {
            setEstado({ cargando: false, error: mensajeError(0), datos: null });
        }
    }, [campanaId]);

    useEffect(() => { cargar(); }, [cargar]);

    const d = estado.datos;
    const filas = useMemo(() => filasTerritorio(d?.por_territorio), [d]);

    if (estado.cargando && !d) {
        return <p className="flex items-center gap-2 text-sm text-ink-soft" role="status"><Girando className="w-4 h-4" /> Cargando eventos…</p>;
    }
    if (estado.error) {
        return (
            <AvisoError accion={<Boton variante="secundario" onClick={cargar} disabled={estado.cargando}>Reintentar</Boton>}>
                {estado.error}
            </AvisoError>
        );
    }
    if (!d?.hay_eventos) return null;

    return (
        <section aria-labelledby="eventos-campana-titulo" className="space-y-3">
            <h2 id="eventos-campana-titulo" className={tituloSeccionCls}>Eventos</h2>
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <Cifra etiqueta="Eventos realizados" valor={d.realizados} detalle={d.proximos > 0 ? `Próximos: ${numero(d.proximos)}` : null} />
                <Cifra etiqueta="Asistentes" personas reservado={!!d.reservados?.asistentes} valor={d.asistentes} detalle={`Personas distintas: ${cifraPersonas(d.personas)}`} />
                <Cifra etiqueta="Asistentes nuevos" personas reservado={!!d.reservados?.nuevos} valor={d.nuevos} detalle={d.por_aprobar !== 0 ? `Por aprobar: ${cifraPersonas(d.por_aprobar)}` : 'Fichas creadas desde el evento'} />
                <Cifra etiqueta="Compromisos" valor={d.compromisos?.total ?? 0}
                    detalle={ESTADOS_COMPROMISO.filter(([k]) => d.compromisos?.[k] > 0).map(([k, l]) => `${l}: ${numero(d.compromisos[k])}`).join(' · ') || null} />
            </div>

            {filas.length > 0 && (
                <div className={`${tarjetaCls} overflow-x-auto`}>
                    <table className="w-full text-sm">
                        <caption className="sr-only">Eventos por territorio</caption>
                        <thead>
                            <tr className="text-left text-ink-soft border-b border-line">
                                <th scope="col" className="px-3 py-2 font-semibold">Territorio</th>
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Eventos</th>
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Asistentes</th>
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Nuevos</th>
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Compromisos</th>
                            </tr>
                        </thead>
                        <tbody>
                            {filas.map(f => {
                                const comuna = f.municipio_id !== f.id;
                                return (
                                    <tr key={f.id} className="border-b border-line last:border-0">
                                        <th scope="row" className={`px-3 py-2 text-left ${comuna ? 'pl-7 font-normal text-ink-soft' : 'font-semibold text-ink'}`}>{f.nombre}</th>
                                        <td className="px-3 py-2 text-right tabular-nums">{f.eventos === null ? '—' : numero(f.eventos)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums"><Personas valor={f.asistentes} reservado={f.asistentes_reservado} /></td>
                                        <td className="px-3 py-2 text-right tabular-nums"><Personas valor={f.nuevos} reservado={f.nuevos_reservado} /></td>
                                        <td className="px-3 py-2 text-right tabular-nums">{numero(f.compromisos)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            {Array.isArray(d.lista) && d.lista.length > 0 && (
                <div className={`${tarjetaCls} p-3`}>
                    <h3 className="text-sm font-semibold text-ink">Eventos asociados{d.lista.length >= d.lista_max ? ` (los ${d.lista_max} más recientes)` : ''}</h3>
                    <ul className="mt-2 divide-y divide-line">
                        {d.lista.map(e => (
                            <li key={e.id} className="py-2 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-sm">
                                <span>
                                    <Link href={`/eventos/${e.id}`} className="font-semibold text-primary underline underline-offset-2">{e.nombre}</Link>
                                    <span className="text-ink-soft">{[e.municipio, formatShortDate(e.fecha), e.realizado ? null : 'próximo'].filter(Boolean).map(v => ` · ${v}`).join('')}</span>
                                </span>
                                <span className="tabular-nums text-ink-soft">{numero(e.asistentes)} asistentes</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <p className="text-[13px] text-ink-soft">{d.nota}</p>
        </section>
    );
}
