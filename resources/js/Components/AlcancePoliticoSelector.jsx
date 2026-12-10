import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { apiFetch, showGlobalToast } from '@/lib/api';
import { useAllMunicipios } from '@/lib/useAllMunicipios';
import { AYUDA_ALCANCE, mensajeErrorAlcance, mismosIds, textoFuera } from '@/lib/alcancePolitico';

const MAX_VISIBLES = 100;
const normaliza = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
const foco = 'focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)] focus-visible:ring-offset-1';
const tactil = 'min-h-11 sm:min-h-9';

const etiqueta = (m) => (m.provincia && !String(m.nombre).endsWith(`(${m.provincia})`) ? `${m.nombre} (${m.provincia})` : m.nombre);

// «Municipios de alcance político» of a ficha (PUT /votantes/{id}/alcance replaces the whole set). Chips of the chosen
// municipios (one tap removes), a searchable checklist to add more, one «Guardar alcance». Read-only when `editable` is
// false: the ficha is opened through its alcance or the user cannot write. Electo's assignments are shown apart.
export default function AlcancePoliticoSelector({
    liderId,
    origenId = null,
    origenNombre = '',
    alcance = [],
    asignacionesElecto = [],
    fueraDeTerritorio = 0,
    editable = false,
    disponible = true,
    asignables = null,
    municipios: pageMunicipios = [],
    onSaved,
    onMensaje = showGlobalToast,
}) {
    const uid = useId();
    const [draft, setDraft] = useState(alcance);
    const [abierto, setAbierto] = useState(false);
    const [filtro, setFiltro] = useState('');
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState('');
    const enviando = useRef(false);

    const claveAlcance = `${liderId}|${alcance.map(a => a.id).join(',')}`;
    useEffect(() => {
        setDraft(alcance);
        setError('');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [claveAlcance]);
    useEffect(() => { setAbierto(false); setFiltro(''); }, [liderId]);

    const todos = useAllMunicipios(pageMunicipios, editable && abierto);
    const elegidos = useMemo(() => new Set(draft.map(d => d.id)), [draft]);
    const sucio = !mismosIds(alcance, draft);

    const candidatos = useMemo(() => {
        const q = normaliza(filtro);
        return todos
            .filter(m => m.id !== origenId && (!origenNombre || m.name !== origenNombre))
            .filter(m => !asignables || asignables.includes(m.id))
            .filter(m => !q || normaliza(m.name).includes(q) || normaliza(m.provincia).includes(q));
    }, [todos, filtro, origenId, origenNombre, asignables]);
    const visibles = candidatos.slice(0, MAX_VISIBLES);

    function alternar(m) {
        setError('');
        setDraft(prev => (prev.some(d => d.id === m.id)
            ? prev.filter(d => d.id !== m.id)
            : [...prev, { id: m.id, nombre: m.name ?? m.nombre, provincia: m.provincia ?? null }]));
    }

    function usarElectoComoAlcance(a) {
        setError('');
        setDraft(prev => (prev.some(d => d.id === a.id) ? prev : [...prev, { id: a.id, nombre: a.nombre, provincia: a.provincia ?? null }]));
    }

    async function guardar() {
        if (enviando.current || !sucio) return;
        enviando.current = true;
        setGuardando(true);
        setError('');
        try {
            const r = await apiFetch(`/votantes/${liderId}/alcance`, { method: 'PUT', body: JSON.stringify({ municipios: draft.map(d => d.id) }) });
            const res = await r.json().catch(() => null);
            if (!r.ok || !res?.success) {
                const msg = mensajeErrorAlcance(r.status, res);
                setError(msg);
                onMensaje(msg, 'error');
                return;
            }
            setDraft(res.alcance_politico ?? draft);
            onMensaje(res.message || 'Alcance político guardado.');
            onSaved?.(res);
        } catch {
            const msg = 'Sin conexión: el alcance no se guardó. Intenta de nuevo.';
            setError(msg);
            onMensaje(msg, 'error');
        } finally {
            enviando.current = false;
            setGuardando(false);
        }
    }

    function descartar() {
        setDraft(alcance);
        setError('');
    }

    const electoPendientes = asignacionesElecto;
    const sinBusqueda = !filtro.trim();
    const titleId = `${uid}-t`;
    const errId = `${uid}-e`;

    // Switched off on the server: no alcance controls, only Electo's assignments (read-only) when there are any.
    if (!disponible) {
        return electoPendientes.length > 0 ? (
            <section aria-label="Asignaciones de Electo" className="space-y-1" data-testid="alcance-politico">
                <h5 className="text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">Asignaciones de Electo</h5>
                <ul className="space-y-1.5">
                    {electoPendientes.map(a => (
                        <li key={a.id} className="px-3 py-1.5 rounded-lg bg-gray-50 border border-gray-100 text-[13px] text-[var(--color-ink)] break-words">
                            {a.nombre}{a.provincia && <span className="text-[12px] text-[var(--color-ink-faint)] ml-1">({a.provincia})</span>}
                        </li>
                    ))}
                </ul>
            </section>
        ) : null;
    }

    return (
        <section aria-labelledby={titleId} className="space-y-3" data-testid="alcance-politico">
            <div>
                <h4 id={titleId} className="text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">Municipios de alcance político</h4>
                {editable && <p className="mt-1 text-[13px] text-[var(--color-ink-soft)]">{AYUDA_ALCANCE}</p>}
            </div>

            {draft.length > 0 ? (
                <ul aria-label="Municipios de alcance político elegidos" className="flex flex-wrap gap-2">
                    {draft.map(m => (
                        <li key={m.id} className={`inline-flex items-center gap-1 rounded-full bg-violet-100 text-violet-900 text-[14px] font-semibold ${tactil} ${editable ? 'pl-3 pr-1' : 'px-3'}`}>
                            <span className="break-words">{etiqueta(m)}</span>
                            {editable && (
                                <button
                                    type="button"
                                    onClick={() => alternar(m)}
                                    disabled={guardando}
                                    aria-label={`Quitar ${m.nombre}`}
                                    className={`w-11 h-11 sm:w-9 sm:h-9 flex items-center justify-center rounded-full hover:bg-violet-200 disabled:opacity-50 flex-shrink-0 ${foco}`}
                                >
                                    <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} aria-hidden="true" focusable="false"><path strokeLinecap="round" d="M6 18L18 6M6 6l12 12" /></svg>
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-[14px] text-[var(--color-ink-faint)]">Sin alcance político marcado.</p>
            )}

            {fueraDeTerritorio > 0 && (
                <p role="note" className="text-[13px] font-semibold text-[var(--color-ink-soft)]">{textoFuera(fueraDeTerritorio)}</p>
            )}

            {editable && (
                <div className="space-y-2">
                    <button
                        type="button"
                        onClick={() => setAbierto(v => !v)}
                        aria-expanded={abierto}
                        aria-controls={`${uid}-lista`}
                        className={`inline-flex items-center gap-2 px-3 ${tactil} border border-[var(--color-primary)] text-[var(--color-primary)] rounded-lg text-[13px] font-bold hover:bg-blue-50 ${foco}`}
                    >
                        <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" /></svg>
                        {abierto ? 'Cerrar lista de municipios' : 'Agregar municipio'}
                    </button>

                    {abierto && (
                        <div id={`${uid}-lista`} className="rounded-lg border border-[var(--color-line)] bg-white">
                            <div className="p-2 border-b border-[var(--color-line)]">
                                <label htmlFor={`${uid}-q`} className="sr-only">Buscar municipio</label>
                                <input
                                    id={`${uid}-q`}
                                    type="search"
                                    value={filtro}
                                    onChange={e => setFiltro(e.target.value)}
                                    placeholder="Buscar municipio"
                                    autoComplete="off"
                                    className={`w-full ${tactil} border border-[var(--color-line)] rounded-md px-3 text-[14px] text-[var(--color-ink)] ${foco}`}
                                />
                                <p className="mt-1 text-[12px] text-[var(--color-ink-faint)] tabular-nums" aria-live="polite">
                                    {draft.length === 1 ? '1 municipio elegido' : `${draft.length} municipios elegidos`}
                                </p>
                            </div>
                            <ul className="max-h-60 overflow-y-auto divide-y divide-[var(--color-line)]">
                                {visibles.map(m => (
                                    <li key={m.id}>
                                        <label className={`flex items-center gap-3 px-3 ${tactil} text-[14px] text-[var(--color-ink)] cursor-pointer hover:bg-gray-50`}>
                                            <input
                                                type="checkbox"
                                                checked={elegidos.has(m.id)}
                                                onChange={() => alternar(m)}
                                                disabled={guardando}
                                                className="w-5 h-5 rounded border-gray-300 text-[var(--color-primary)] focus:ring-[var(--color-primary)] flex-shrink-0"
                                            />
                                            <span className="break-words">{m.name}{m.provincia && !m.name.endsWith(`(${m.provincia})`) && <span className="text-[12px] text-[var(--color-ink-faint)] ml-1">({m.provincia})</span>}</span>
                                        </label>
                                    </li>
                                ))}
                                {visibles.length === 0 && <li className="px-3 py-3 text-[13px] text-[var(--color-ink-faint)]">{sinBusqueda ? 'No hay otros municipios en tu territorio.' : 'Ningún municipio se llama así.'}</li>}
                            </ul>
                            {candidatos.length > visibles.length && (
                                <p className="px-3 py-2 text-[12px] text-[var(--color-ink-faint)] border-t border-[var(--color-line)]">Mostrando {MAX_VISIBLES} de {candidatos.length}. Escribe para acotar.</p>
                            )}
                        </div>
                    )}

                    {error && <p id={errId} role="alert" className="text-[13px] font-semibold text-red-700">{error}</p>}

                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={guardar}
                            disabled={!sucio || guardando}
                            aria-describedby={error ? errId : undefined}
                            className={`px-4 ${tactil} bg-[var(--color-primary)] text-white rounded-lg text-[13px] font-bold hover:bg-[var(--color-primary-light)] disabled:opacity-50 disabled:cursor-not-allowed ${foco}`}
                        >
                            {guardando ? 'Guardando...' : 'Guardar alcance'}
                        </button>
                        {sucio && !guardando && (
                            <button type="button" onClick={descartar} className={`px-3 ${tactil} text-[13px] font-semibold text-[var(--color-ink-soft)] hover:text-[var(--color-ink)] ${foco}`}>
                                Descartar cambios
                            </button>
                        )}
                    </div>
                </div>
            )}

            {electoPendientes.length > 0 && (
                <div className="pt-2 border-t border-[var(--color-line)]">
                    <h5 className="text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">Asignaciones de Electo</h5>
                    <p className="mt-0.5 text-[12px] text-[var(--color-ink-faint)]">Vienen de Electo y no cuentan para listas ni filtros.</p>
                    <ul className="mt-2 space-y-1.5">
                        {electoPendientes.map(a => (
                            <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5 rounded-lg bg-gray-50 border border-gray-100">
                                <span className="text-[13px] text-[var(--color-ink)] min-w-0 break-words">
                                    {a.nombre}{a.provincia && <span className="text-[12px] text-[var(--color-ink-faint)] ml-1">({a.provincia})</span>}
                                </span>
                                {editable && (
                                    elegidos.has(a.id) ? (
                                        <span className="text-[12px] font-semibold text-violet-800">Marcado: falta guardar</span>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => usarElectoComoAlcance(a)}
                                            disabled={guardando}
                                            aria-label={`Usar ${a.nombre} como alcance`}
                                            className={`px-3 ${tactil} text-[12px] font-bold text-[var(--color-primary)] border border-[var(--color-primary)] rounded-lg hover:bg-blue-50 disabled:opacity-50 ${foco}`}
                                        >
                                            Usar como alcance
                                        </button>
                                    )
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}
