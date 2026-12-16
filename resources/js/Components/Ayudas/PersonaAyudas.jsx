import { useEffect, useState } from 'react';
import AyudaDetalle from '@/Components/Ayudas/AyudaDetalle';
import { ArrowDownTrayIcon, PaperAirplaneIcon, ArrowsRightLeftIcon } from '@heroicons/react/24/outline';
import EstadoChip, { Prioritaria } from '@/Components/Ayudas/EstadoChip';
import { failure, formatDate, request } from '@/lib/actas';

// What this ficha is in the ayuda: who asked for it, who got it, or both.
function rolEn(a, liderId) {
    const pidio = a.solicitante?.lider_id === liderId;
    const recibio = a.beneficiario?.lider_id === liderId;
    if (pidio && recibio) return { texto: 'Solicitó y recibió', Icono: ArrowsRightLeftIcon };
    if (recibio) return { texto: 'La recibió', Icono: ArrowDownTrayIcon };
    if (pidio) return { texto: 'La solicitó', Icono: PaperAirplaneIcon };
    return null;
}

// "Ayudas" of a ficha: the ayudas where this person is the solicitante or the beneficiario (read only).
// A refusal (403) hides the section without a word; any other failure is told.
export default function PersonaAyudas({ liderId, compact = false, onSinPermiso }) {
    const [state, setState] = useState({ loading: true, error: '', hidden: false, items: [] });
    const [abierta, setAbierta] = useState(null);

    useEffect(() => {
        if (!liderId) return undefined;
        let vivo = true;
        setState({ loading: true, error: '', hidden: false, items: [] });
        request(`/ayudas/persona/${liderId}`).then(res => {
            if (!vivo) return;
            if (res.status === 403) { setState({ loading: false, error: '', hidden: true, items: [] }); onSinPermiso?.(); }
            else if (res.ok) setState({ loading: false, error: '', hidden: false, items: res.body?.data ?? [] });
            else setState({ loading: false, error: failure(res, 'No se pudieron cargar las ayudas.'), hidden: false, items: [] });
        });
        return () => { vivo = false; };
    }, [liderId]);

    if (state.hidden) return null;
    const text = compact ? 'text-[14px]' : 'text-[16px]';

    return (
        <section aria-label="Ayudas de la persona" className="space-y-2 pt-2">
            <h3 className={`${text} font-extrabold text-[var(--color-ink)]`}>Ayudas</h3>
            {state.loading && <p role="status" className={`${text} text-[var(--color-ink-soft)]`}>Cargando ayudas…</p>}
            {state.error && <p role="alert" className={`${text} font-semibold text-red-700`}>{state.error}</p>}
            {!state.loading && !state.error && state.items.length === 0 && (
                <p className={`${text} text-[var(--color-ink-soft)]`}>Esta persona no tiene ayudas registradas.</p>
            )}
            {state.items.length > 0 && (
                <ul className="space-y-2">
                    {state.items.map(a => (
                        <li key={a.id}>
                            <button type="button" onClick={() => setAbierta(a.id)} className="w-full min-h-[44px] text-left p-3 rounded-xl border border-[var(--color-line)] bg-white hover:bg-blue-50">
                                <span className="flex flex-wrap items-center gap-2">
                                    <EstadoChip estado={a.estado} />
                                    {a.prioritaria && <Prioritaria conTexto />}
                                    {(() => { const r = rolEn(a, liderId); return r && (
                                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border border-[var(--color-primary)] text-[13px] font-bold text-[var(--color-primary)]">
                                            <r.Icono className="w-4 h-4" aria-hidden="true" />{r.texto}
                                        </span>
                                    ); })()}
                                </span>
                                <span className={`block ${text} font-semibold text-[var(--color-ink)] mt-1`}>{a.tipo?.etiqueta}</span>
                                <span className="block text-[13px] text-[var(--color-ink-soft)]">
                                    {[a.municipio?.nombre ?? 'Sin municipio', formatDate(a.fecha_solicitud) || 'Sin fecha', a.entidad?.etiqueta].filter(Boolean).join(' · ')}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {abierta && <AyudaDetalle ayudaId={abierta} puedeGestionar={false} onClose={() => setAbierta(null)} />}
        </section>
    );
}
