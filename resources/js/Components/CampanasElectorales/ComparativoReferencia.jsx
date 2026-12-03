import { useEffect, useState } from 'react';
import { Boton, Girando } from '@/Components/CampanasElectorales/ui';
import { mensajeTablero, numero, porcentaje1, textoSuma } from '@/lib/campanas';
import { verPuestosReferencia } from '@/lib/referencias';

// The reference election against what the campaign has (ADR-F6, R3 and R4): the cards of the Detalle, the line of
// figures of one territory with its sentence, and the puestos of a territory with «tenemos» (exact, only for who has
// view.votantes; the server leaves our figures out for anyone else).

const cifra = (v) => (v === null || v === undefined ? '—' : numero(v));

function Tarjeta({ titulo, valor, children }) {
    return (
        <section aria-label={titulo} className="bg-bg border border-line rounded-md p-3">
            <p className="text-[13px] font-semibold text-ink-soft">{titulo}</p>
            <p className="mt-0.5 font-heading text-xl font-bold tabular-nums text-ink">{valor}</p>
            <div className="mt-1 text-[13px] text-ink-soft tabular-nums space-y-0.5">{children}</div>
        </section>
    );
}

// Habilitados · Votaron · Tenemos · Meta: totals of the territories with data («en 12 de 87 municipios con datos»).
export function TarjetasReferencia({ tarjetas: t }) {
    if (!t) return null;
    if (t.conDatos === 0) return <p className="mt-2 text-sm text-ink-soft">Esta referencia aún no tiene cifras en tus territorios.</p>;
    return (
        <div className="mt-3">
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-2">
                <Tarjeta titulo="Habilitados" valor={cifra(t.habilitados)}>
                    {t.pctHombres !== null && <p>H {porcentaje1(t.pctHombres)} · M {porcentaje1(t.pctMujeres)}</p>}
                    {t.mesas !== null && <p>{numero(t.mesas)} mesas</p>}
                </Tarjeta>
                <Tarjeta titulo="Votaron" valor={cifra(t.votaron)}>
                    <p>{t.participacionTexto || `participación ${porcentaje1(t.participacion)}`}</p>
                </Tarjeta>
                <Tarjeta titulo="Tenemos" valor={numero(t.votantes)}>
                    <p>{porcentaje1(t.pctVotaron)} de los que votaron</p>
                    <p>{numero(t.lideres)} {t.lideres === 1 ? 'líder' : 'líderes'}</p>
                </Tarjeta>
                <Tarjeta titulo="Meta de votantes" valor={cifra(t.meta)}>
                    {t.meta !== null ? <><p>{porcentaje1(t.metaPctVotaron)} de los que votaron</p><p>vamos en {porcentaje1(t.avance)}</p></> : <p>sin meta donde hay «votaron»</p>}
                </Tarjeta>
            </div>
            {t.frase && <p className="mt-2 text-sm text-ink tabular-nums">{t.frase}</p>}
            {t.nota && <p className="text-[13px] text-ink-soft">Totales {t.nota}: solo se compara lo comparable.</p>}
        </div>
    );
}

// The figures of one territory and its sentence. r: referenciaTerritorioDe(...).
export function CifrasReferencia({ r, nombreReferencia = '' }) {
    if (!r || !r.valores) {
        return <p className="text-sm text-ink-soft">{nombreReferencia ? `${nombreReferencia}: sin cifras` : 'Sin cifras'} en este territorio.</p>;
    }
    const v = r.valores;
    const partes = [
        v.puestos !== null && `${numero(v.puestos)} ${v.puestos === 1 ? 'puesto' : 'puestos'}`,
        v.mesas !== null && `${numero(v.mesas)} mesas`,
        v.habilitados !== null && `${numero(v.habilitados)} habilitados${v.hombres !== null && v.mujeres !== null ? ` (H ${numero(v.hombres)} · M ${numero(v.mujeres)})` : ''}`,
        v.votaron !== null && `votaron ${numero(v.votaron)}`,
        r.comparativo.participacion !== null && (r.comparativo.participacionTexto || `participación ${porcentaje1(r.comparativo.participacion)}`),
    ].filter(Boolean);
    return (
        <div className="space-y-1">
            <p className={`text-[13px] tabular-nums ${r.calculado ? 'text-ink-soft' : 'text-ink'}`}>
                {partes.join(' · ')}
                {r.calculado && <span className="ml-1" title="Suma calculada: este territorio no tiene cifras propias">({textoSuma(r.suma)})</span>}
            </p>
            {r.comparativo.frase && <p className="text-sm text-ink text-pretty tabular-nums">{r.comparativo.frase}</p>}
        </div>
    );
}

// The puestos of a comuna (or of a municipio: its puestos without comuna and what does not cross), asked when shown.
// compacto: always the card list (the board's side panel is too narrow for seven columns).
export function PuestosReferencia({ campanaId, refId, unidad, compacto = false }) {
    const [estado, setEstado] = useState({ cargando: true, error: '', data: null });
    const [intento, setIntento] = useState(0);
    useEffect(() => {
        const ctrl = new AbortController();
        setEstado({ cargando: true, error: '', data: null });
        verPuestosReferencia(campanaId, refId, unidad, { signal: ctrl.signal }).then(res => {
            if (ctrl.signal.aborted) return;
            setEstado(res.ok
                ? { cargando: false, error: '', data: res }
                : { cargando: false, error: res.status === 404 ? 'Este territorio ya no está en tu campaña.' : mensajeTablero(res, 'No pudimos cargar los puestos.'), data: null });
        }).catch(() => { /* aborted */ });
        return () => ctrl.abort();
    }, [campanaId, refId, unidad, intento]);

    if (estado.cargando) return <p className="flex items-center gap-2 text-sm text-ink-soft"><Girando className="w-4 h-4" />Cargando puestos…</p>;
    if (estado.error) {
        return (
            <div role="alert" className="flex flex-wrap items-center gap-2 text-sm text-ink">
                <span>{estado.error}</span>
                <Boton variante="secundario" className="sm:min-h-8 px-3 text-[13px]" onClick={() => setIntento(i => i + 1)}>Reintentar</Boton>
            </div>
        );
    }
    const { nuestro, puestos, noCruza, cobertura, nota } = estado.data;
    return (
        <div className="space-y-2" data-testid={`puestos-${unidad}`}>
            {puestos.length === 0 ? (
                <p className="text-sm text-ink-soft">No hay puestos de votación en la lista para este territorio.</p>
            ) : (
                <>
                    <table aria-label="Puestos de votación" className={`${compacto ? 'hidden' : 'hidden sm:table'} w-full text-[13px] tabular-nums`}>
                        <thead>
                            <tr className="text-left text-xs uppercase tracking-wider text-ink-soft border-b border-line">
                                <th scope="col" className="py-1.5 pr-2 font-bold">Puesto</th>
                                <th scope="col" className="py-1.5 px-2 font-bold text-right">Mesas</th>
                                <th scope="col" className="py-1.5 px-2 font-bold text-right">Habilitados</th>
                                <th scope="col" className="py-1.5 px-2 font-bold text-right">Votaron</th>
                                {nuestro && <>
                                    <th scope="col" className="py-1.5 px-2 font-bold text-right">Tenemos</th>
                                    <th scope="col" className="py-1.5 px-2 font-bold text-right">% de votaron</th>
                                    <th scope="col" className="py-1.5 pl-2 font-bold text-right">Líderes</th>
                                </>}
                            </tr>
                        </thead>
                        <tbody>
                            {puestos.map(p => (
                                <tr key={p.id} className="border-b border-line last:border-0">
                                    <th scope="row" className="py-1.5 pr-2 text-left font-normal text-ink break-words">{p.nombre}{p.digitado && <span className="ml-1 text-xs text-ink-soft">(agregado por el equipo)</span>}{p.sinSuma && <span className="ml-1 text-xs text-ink-soft">(sin comuna: no suma en ninguna comuna)</span>}</th>
                                    <td className="py-1.5 px-2 text-right">{cifra(p.valores.mesas)}</td>
                                    <td className="py-1.5 px-2 text-right">{cifra(p.valores.habilitados)}</td>
                                    <td className="py-1.5 px-2 text-right">{cifra(p.valores.votaron)}</td>
                                    {nuestro && <>
                                        <td className="py-1.5 px-2 text-right font-semibold">{cifra(p.votantes)}</td>
                                        <td className="py-1.5 px-2 text-right">{porcentaje1(p.pctVotaron)}</td>
                                        <td className="py-1.5 pl-2 text-right">{cifra(p.lideres)}</td>
                                    </>}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <ul aria-label="Puestos de votación" className={`${compacto ? '' : 'sm:hidden'} space-y-1.5`}>
                        {puestos.map(p => (
                            <li key={p.id} className="p-2 rounded-md bg-bg text-[13px] tabular-nums">
                                <p className="font-semibold text-ink break-words">{p.nombre}{p.sinSuma && <span className="ml-1 text-xs font-normal text-ink-soft">(sin comuna: no suma en ninguna comuna)</span>}</p>
                                <p className="text-ink-soft">Mesas {cifra(p.valores.mesas)} · Habilitados {cifra(p.valores.habilitados)} · Votaron {cifra(p.valores.votaron)}</p>
                                {nuestro && <p className="text-ink">Tenemos {cifra(p.votantes)} · {porcentaje1(p.pctVotaron)} de votaron · Líderes {cifra(p.lideres)}</p>}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {noCruza && (
                <div>
                    <p className="text-[13px] font-semibold text-ink">Fichas del municipio que no se cruzan con un puesto</p>
                    <ul className="mt-0.5 text-[13px] text-ink tabular-nums">
                        {noCruza.map(b => <li key={b.clave} data-balde={b.clave}>{b.etiqueta}: {cifra(b.votantes)}</li>)}
                    </ul>
                </div>
            )}
            {cobertura && (
                <p className="text-[13px] text-ink-soft tabular-nums">
                    {`${numero(cobertura.conPuesto)} de ${numero(cobertura.fichas)} fichas del municipio (${porcentaje1(cobertura.pct)}) tienen puesto de votación escrito: «Tenemos» por puesto solo cuenta esas.`}
                </p>
            )}
            {nota && <p role={nuestro ? undefined : 'note'} className={`text-xs text-pretty ${nuestro ? 'text-ink-soft' : 'text-ink font-semibold'}`}>{nota}</p>}
        </div>
    );
}
