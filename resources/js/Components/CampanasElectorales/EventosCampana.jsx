import { useMemo } from 'react';
import { Link } from '@inertiajs/react';
import { numero } from '@/lib/campanas';
import useEventosCampana, { mensajeErrorEventos } from '@/lib/useEventosCampana';
import { formatShortDate } from '@/lib/eventos';
import { AvisoError, Boton, Girando, tarjetaCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';

// «Eventos» section of the campaign board (fase D): it reads GET /campanas-electorales/{id}/tablero/eventos, the answer
// the board already loaded (prop eventos, from useEventosCampana) or else its own request. Nothing is shown when the campaign has no associated events. Figures of people (totals, by territory and
// the comunas) only arrive for who sees Eventos (desglose_personas), exact; anybody else gets only events and
// compromisos, and a short note. The list and its links also need Eventos.

const ESTADOS_COMPROMISO = [
    ['pendiente', 'Pendientes'],
    ['en_curso', 'En curso'],
    ['cumplido', 'Cumplidos'],
    ['no_cumplido', 'No cumplidos'],
];

export const SIN_PERMISO_EVENTOS = 'Las cifras de asistentes las ve quien maneja Eventos.';

export const mensajeError = mensajeErrorEventos;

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

function Cifra({ etiqueta, valor, detalle }) {
    return (
        <div className={`${tarjetaCls} p-3`}>
            <p className="text-sm font-semibold text-ink-soft">{etiqueta}</p>
            <p className="mt-0.5 font-heading text-2xl font-bold text-ink tabular-nums">{numero(valor)}</p>
            {detalle && <p className="mt-0.5 text-[13px] text-ink-soft">{detalle}</p>}
        </div>
    );
}

export default function EventosCampana({ campanaId, eventos = null }) {
    const propio = useEventosCampana(eventos ? null : campanaId);
    const estado = eventos ?? propio;
    const { cargar } = estado;

    const d = estado.datos;
    const filas = useMemo(() => filasTerritorio(d?.por_territorio), [d]);
    const desglose = !!d?.desglose_personas;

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
            <div className={`grid grid-cols-2 gap-3 ${desglose ? 'lg:grid-cols-4' : ''}`}>
                <Cifra etiqueta="Eventos realizados" valor={d.realizados} detalle={d.proximos > 0 ? `Próximos: ${numero(d.proximos)}` : null} />
                {desglose && <Cifra etiqueta="Asistentes" valor={d.asistentes} detalle={`Personas distintas: ${numero(d.personas)}`} />}
                {desglose && <Cifra etiqueta="Asistentes nuevos" valor={d.nuevos} detalle={d.por_aprobar > 0 ? `Por aprobar: ${numero(d.por_aprobar)}` : 'Fichas creadas desde el evento'} />}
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
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Próximos</th>
                                {desglose && <th scope="col" className="px-3 py-2 font-semibold text-right">Asistentes</th>}
                                {desglose && <th scope="col" className="px-3 py-2 font-semibold text-right">Nuevos</th>}
                                <th scope="col" className="px-3 py-2 font-semibold text-right">Compromisos</th>
                            </tr>
                        </thead>
                        <tbody>
                            {filas.map(f => {
                                const comuna = f.municipio_id !== f.id;
                                return (
                                    <tr key={f.id} className="border-b border-line last:border-0">
                                        <th scope="row" className={`px-3 py-2 text-left ${comuna ? 'pl-7 font-normal text-ink-soft' : 'font-semibold text-ink'}`}>{f.nombre}</th>
                                        <td className="px-3 py-2 text-right tabular-nums">{f.eventos === null || f.eventos === undefined ? '—' : numero(f.eventos)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{f.proximos === null || f.proximos === undefined ? '—' : numero(f.proximos)}</td>
                                        {desglose && <td className="px-3 py-2 text-right tabular-nums">{numero(f.asistentes ?? 0)}</td>}
                                        {desglose && <td className="px-3 py-2 text-right tabular-nums">{numero(f.nuevos ?? 0)}</td>}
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
                                <span className="tabular-nums text-ink-soft">{numero(e.asistentes)} {e.asistentes === 1 ? 'asistente' : 'asistentes'}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <p className="text-[13px] text-ink-soft">{desglose ? d.nota : SIN_PERMISO_EVENTOS}</p>
        </section>
    );
}
