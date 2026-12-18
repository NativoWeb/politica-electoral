import { useCallback, useEffect, useRef, useState } from 'react';
import { ArrowRightIcon, PencilSquareIcon, TrashIcon } from '@heroicons/react/24/outline';
import ConfirmDialog from '@/Components/ConfirmDialog';
import AyudaFormModal from '@/Components/Ayudas/AyudaFormModal';
import EstadoChip, { Prioritaria } from '@/Components/Ayudas/EstadoChip';
import { failure, formatDate, formatDateTime, request, serverMessage } from '@/lib/actas';
import { ESTADOS_ORDEN, ESTADO_ETIQUETA, esReapertura } from '@/lib/ayudas';
import useDialogFocus from '@/lib/useDialogFocus';

const inputCls = 'w-full min-w-0 px-3 py-2.5 min-h-[44px] border border-[var(--color-line-strong)] rounded-lg text-[15px] bg-white focus:outline-none focus:border-[var(--color-primary)]';
const btnSec = 'min-h-[44px] px-4 rounded-xl border-2 border-[var(--color-primary)] text-[var(--color-primary)] text-[15px] font-bold inline-flex items-center justify-center gap-2 disabled:opacity-60';
const btnPri = 'min-h-[44px] px-5 rounded-xl bg-[var(--color-primary)] text-white text-[15px] font-bold disabled:opacity-60';

function Dato({ etiqueta, children }) {
    const vacio = children === null || children === undefined || children === '';
    return (
        <div className="min-w-0">
            <dt className="text-[13px] font-bold text-[var(--color-ink-soft)] uppercase tracking-wide">{etiqueta}</dt>
            <dd className="text-[15px] text-[var(--color-ink)] break-words whitespace-pre-line">{vacio ? <span className="text-[var(--color-ink-soft)]">Sin dato</span> : children}</dd>
        </div>
    );
}

function Bloque({ titulo, children }) {
    return (
        <section className="space-y-2">
            <h3 className="text-[16px] font-extrabold text-[var(--color-primary)]">{titulo}</h3>
            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-3">{children}</dl>
        </section>
    );
}

const persona = p => [p?.nombre, p?.lider_id && p?.lider_nombre && p.lider_nombre !== p.nombre ? `(ficha: ${p.lider_nombre})` : null].filter(Boolean).join(' ');

// One ayuda with its bitácora. With permission: change its estado, add a seguimiento, edit or delete. Without it, read only.
export default function AyudaDetalle({ ayudaId, puedeGestionar = false, catalogos = null, municipios = [], territorioLimitado = false, onCatalogoCreado, onClose, onChanged, onDeleted }) {
    const ref = useRef(null);
    const [ayuda, setAyuda] = useState(null);
    const [error, setError] = useState('');
    const [aviso, setAviso] = useState('');
    const [busy, setBusy] = useState(false);
    const [panel, setPanel] = useState(null);
    const [estado, setEstado] = useState('');
    const [nota, setNota] = useState('');
    const [errorPanel, setErrorPanel] = useState('');
    const [editando, setEditando] = useState(false);
    const [borrando, setBorrando] = useState(false);
    useDialogFocus(ref);

    const cargar = useCallback(async () => {
        const res = await request(`/ayudas/${ayudaId}`);
        if (res.ok) { setAyuda(res.body?.data ?? null); setError(''); } else setError(failure(res, 'No se pudo abrir la ayuda.'));
        return res.ok;
    }, [ayudaId]);

    useEffect(() => {
        let vivo = true;
        request(`/ayudas/${ayudaId}`).then(res => {
            if (!vivo) return;
            if (res.ok) setAyuda(res.body?.data ?? null); else setError(failure(res, 'No se pudo abrir la ayuda.'));
        });
        return () => { vivo = false; };
    }, [ayudaId]);

    const gestiona = puedeGestionar && ayuda?.puede_editar !== false;
    const estadosOpciones = catalogos?.estados?.length ? catalogos.estados : ESTADOS_ORDEN.map(codigo => ({ codigo, etiqueta: ESTADO_ETIQUETA[codigo] }));

    function abrirPanel(cual) {
        setPanel(cual); setNota(''); setErrorPanel(''); setAviso('');
        if (cual === 'estado') setEstado(ayuda.estado.codigo);
    }

    async function cambiarEstado(e) {
        e.preventDefault();
        if (busy) return;
        const reabre = esReapertura(ayuda.estado.codigo, estado);
        if (estado === ayuda.estado.codigo) { setErrorPanel('Elija un estado distinto del actual.'); return; }
        if (reabre && !nota.trim()) { setErrorPanel('Para reabrir una ayuda escriba una nota que explique por qué.'); return; }
        setBusy(true);
        setErrorPanel('');
        const res = await request(`/ayudas/${ayuda.id}/estado`, { method: 'PUT', json: { estado, ...(nota.trim() ? { nota: nota.trim() } : {}) } });
        if (!res.ok) { setBusy(false); setErrorPanel(failure(res, 'No se pudo cambiar el estado.')); return; }
        await cargar();
        setBusy(false);
        setPanel(null);
        setAviso('Estado actualizado.');
        onChanged?.();
    }

    async function agregarSeguimiento(e) {
        e.preventDefault();
        if (busy) return;
        if (!nota.trim()) { setErrorPanel('Escriba la nota del seguimiento.'); return; }
        setBusy(true);
        setErrorPanel('');
        const res = await request(`/ayudas/${ayuda.id}/seguimientos`, { method: 'POST', json: { nota: nota.trim() } });
        if (!res.ok) { setBusy(false); setErrorPanel(res.status === 422 ? serverMessage(res.body, 'Revise la nota.') : failure(res, 'No se pudo guardar el seguimiento.')); return; }
        await cargar();
        setBusy(false);
        setPanel(null);
        setAviso('Seguimiento agregado.');
        onChanged?.();
    }

    async function eliminar() {
        setBorrando(false);
        if (busy) return;
        setBusy(true);
        const res = await request(`/ayudas/${ayuda.id}`, { method: 'DELETE' });
        setBusy(false);
        if (!res.ok) { setAviso(''); setError(failure(res, 'No se pudo eliminar la ayuda.')); return; }
        onDeleted?.(ayuda.id);
    }

    if (editando && ayuda) {
        return (
            <AyudaFormModal
                ayuda={ayuda}
                catalogos={catalogos ?? {}}
                municipios={municipios}
                territorioLimitado={territorioLimitado}
                onCatalogoCreado={onCatalogoCreado}
                onClose={() => setEditando(false)}
                onSaved={async () => { setEditando(false); await cargar(); setAviso('Cambios guardados.'); onChanged?.(); }}
            />
        );
    }

    const reabre = panel === 'estado' && ayuda && esReapertura(ayuda.estado.codigo, estado);

    return (
        <>
            <div className="fixed inset-0 bg-black/50 z-[60]" onClick={onClose} />
            <div className="fixed inset-0 z-[60] flex items-center justify-center p-0 sm:p-4 pointer-events-none">
                <div ref={ref} role="dialog" aria-modal="true" aria-labelledby="ayuda-detalle-titulo" onKeyDown={e => { if (e.key === 'Escape') { e.preventDefault(); if (!borrando) onClose(); } }}
                    className="pointer-events-auto bg-white sm:rounded-2xl shadow-2xl w-full max-w-[680px] h-full sm:h-auto max-h-[100dvh] sm:max-h-[94vh] flex flex-col">
                    <div className="px-5 pt-4 pb-3 border-b border-[var(--color-line)] flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            <h2 id="ayuda-detalle-titulo" className="text-[20px] font-extrabold text-[var(--color-ink)]">{ayuda ? ayuda.tipo?.etiqueta : 'Ayuda'}</h2>
                            {ayuda && (
                                <div className="flex flex-wrap items-center gap-2 mt-1">
                                    <EstadoChip estado={ayuda.estado} />
                                    {ayuda.prioritaria && <Prioritaria conTexto />}
                                </div>
                            )}
                        </div>
                        <button type="button" onClick={onClose} className="min-w-[44px] min-h-[44px] rounded-lg border border-[var(--color-line)] text-[15px] font-bold" aria-label="Cerrar">✕</button>
                    </div>

                    <div className="flex-1 overflow-y-auto px-5 py-4 space-y-5">
                        {!ayuda && !error && <p role="status" className="text-[15px] text-[var(--color-ink-soft)]">Cargando…</p>}
                        {error && <p role="alert" className="px-3 py-2 rounded-lg bg-red-50 border border-red-200 text-[15px] font-semibold text-red-800">{error}</p>}
                        {aviso && <p role="status" className="px-3 py-2 rounded-lg bg-emerald-50 border border-emerald-200 text-[15px] font-semibold text-emerald-900">{aviso}</p>}

                        {ayuda && (
                            <>
                                <Bloque titulo="Qué se necesita">
                                    <Dato etiqueta="Tipo de ayuda">{ayuda.tipo?.etiqueta}</Dato>
                                    <Dato etiqueta="Entidad que la gestiona">{ayuda.entidad?.etiqueta}</Dato>
                                    <Dato etiqueta="Detalle de la entidad">{ayuda.entidad_detalle}</Dato>
                                    <Dato etiqueta="Descripción">{ayuda.descripcion}</Dato>
                                </Bloque>
                                <Bloque titulo="Quién la solicita">
                                    <Dato etiqueta="Nombre">{persona(ayuda.solicitante)}</Dato>
                                    <Dato etiqueta="Teléfono">{ayuda.solicitante?.telefono}</Dato>
                                </Bloque>
                                <Bloque titulo="Para quién es la ayuda">
                                    <Dato etiqueta="Nombre">{persona(ayuda.beneficiario)}</Dato>
                                    <Dato etiqueta="Cédula">{ayuda.beneficiario?.cedula}</Dato>
                                    <Dato etiqueta="Teléfono">{ayuda.beneficiario?.telefono}</Dato>
                                </Bloque>
                                <Bloque titulo="Dónde">
                                    <Dato etiqueta="Municipio">{ayuda.municipio ? [ayuda.municipio.nombre, ayuda.municipio.provincia].filter(Boolean).join(' · ') : 'Sin municipio'}</Dato>
                                </Bloque>
                                <Bloque titulo="Gestión">
                                    <Dato etiqueta="Fecha de la solicitud">{formatDate(ayuda.fecha_solicitud) || 'Sin fecha'}</Dato>
                                    <Dato etiqueta="Fecha de cierre">{formatDate(ayuda.fecha_cierre)}</Dato>
                                    <div className="sm:col-span-2"><Dato etiqueta="Detalle">{ayuda.detalle}</Dato></div>
                                    <Dato etiqueta="Registrada por">{ayuda.creada_por}</Dato>
                                    <Dato etiqueta="Registrada el">{formatDateTime(ayuda.creada_en)}</Dato>
                                </Bloque>

                                {gestiona && (
                                    <div className="space-y-3">
                                        <div className="flex flex-wrap gap-2">
                                            <button type="button" className={btnSec} onClick={() => abrirPanel('estado')} aria-expanded={panel === 'estado'}>Cambiar estado</button>
                                            <button type="button" className={btnSec} onClick={() => abrirPanel('seguimiento')} aria-expanded={panel === 'seguimiento'}>Agregar seguimiento</button>
                                        </div>
                                        {panel === 'estado' && (
                                            <form onSubmit={cambiarEstado} noValidate className="p-3 rounded-xl border border-[var(--color-line)] bg-gray-50 space-y-3">
                                                <div>
                                                    <label htmlFor="ayuda-nuevo-estado" className="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1">Nuevo estado</label>
                                                    <select id="ayuda-nuevo-estado" className={inputCls} value={estado} onChange={e => { setEstado(e.target.value); setErrorPanel(''); }}>
                                                        {estadosOpciones.map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                                                    </select>
                                                </div>
                                                <div>
                                                    <label htmlFor="ayuda-nota-estado" className="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1">
                                                        Nota{reabre ? ' (obligatoria para reabrir)' : ' (opcional)'}
                                                    </label>
                                                    <textarea id="ayuda-nota-estado" rows={3} className={inputCls} value={nota} maxLength={2000} onChange={e => { setNota(e.target.value); setErrorPanel(''); }} />
                                                    {reabre && <p className="text-[13px] text-[var(--color-ink-soft)] mt-1">Reabrir exige una nota: cuente por qué vuelve a abrirse.</p>}
                                                </div>
                                                {errorPanel && <p role="alert" className="text-[14px] font-semibold text-red-700">{errorPanel}</p>}
                                                <div className="flex flex-wrap gap-2">
                                                    <button type="submit" className={btnPri} disabled={busy}>{busy ? 'Guardando…' : 'Guardar estado'}</button>
                                                    <button type="button" className={btnSec} onClick={() => setPanel(null)}>Cancelar</button>
                                                </div>
                                            </form>
                                        )}
                                        {panel === 'seguimiento' && (
                                            <form onSubmit={agregarSeguimiento} noValidate className="p-3 rounded-xl border border-[var(--color-line)] bg-gray-50 space-y-3">
                                                <div>
                                                    <label htmlFor="ayuda-nota-seguimiento" className="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1">Nota del seguimiento</label>
                                                    <textarea id="ayuda-nota-seguimiento" rows={3} className={inputCls} value={nota} maxLength={2000} onChange={e => { setNota(e.target.value); setErrorPanel(''); }} placeholder="Ej.: Se llamó a la entidad y quedaron de responder." />
                                                </div>
                                                {errorPanel && <p role="alert" className="text-[14px] font-semibold text-red-700">{errorPanel}</p>}
                                                <div className="flex flex-wrap gap-2">
                                                    <button type="submit" className={btnPri} disabled={busy}>{busy ? 'Guardando…' : 'Guardar seguimiento'}</button>
                                                    <button type="button" className={btnSec} onClick={() => setPanel(null)}>Cancelar</button>
                                                </div>
                                            </form>
                                        )}
                                    </div>
                                )}

                                <section className="space-y-2" aria-label="Seguimiento de la ayuda">
                                    <h3 className="text-[16px] font-extrabold text-[var(--color-primary)]">Seguimiento</h3>
                                    {(ayuda.seguimientos ?? []).length === 0 && <p className="text-[15px] text-[var(--color-ink-soft)]">Todavía no hay seguimiento anotado.</p>}
                                    <ol className="space-y-2">
                                        {(ayuda.seguimientos ?? []).map(s => (
                                            <li key={s.id} className="p-3 rounded-xl border border-[var(--color-line)] bg-white">
                                                <p className="text-[13px] text-[var(--color-ink-soft)]">{formatDateTime(s.creada_en)}{s.usuario ? ` · ${s.usuario}` : ''}</p>
                                                {s.estado_nuevo && (
                                                    <p className="flex flex-wrap items-center gap-2 mt-1">
                                                        {s.estado_anterior && <EstadoChip estado={s.estado_anterior} />}
                                                        {s.estado_anterior && <ArrowRightIcon className="w-4 h-4 text-[var(--color-ink-soft)]" aria-label="cambió a" />}
                                                        <EstadoChip estado={s.estado_nuevo} />
                                                    </p>
                                                )}
                                                {s.nota && <p className="text-[15px] text-[var(--color-ink)] mt-1 whitespace-pre-line break-words">{s.nota}</p>}
                                            </li>
                                        ))}
                                    </ol>
                                </section>
                            </>
                        )}
                    </div>

                    {gestiona && (
                        <div className="px-5 py-3 border-t border-[var(--color-line)] flex flex-wrap gap-2 justify-between bg-white">
                            <button type="button" className={`${btnSec} border-red-600 text-red-700`} onClick={() => setBorrando(true)} disabled={busy}>
                                <TrashIcon className="w-5 h-5" aria-hidden="true" />Eliminar
                            </button>
                            <button type="button" className={btnPri} onClick={() => setEditando(true)} disabled={busy || !catalogos}>
                                <span className="inline-flex items-center gap-2"><PencilSquareIcon className="w-5 h-5" aria-hidden="true" />Editar</span>
                            </button>
                        </div>
                    )}
                </div>
            </div>
            {borrando && (
                <ConfirmDialog
                    danger
                    title="¿Eliminar esta ayuda?"
                    message="Se ocultará de las listas; el historial se conserva."
                    confirmLabel="Sí, eliminar"
                    cancelLabel="No, volver"
                    onCancel={() => setBorrando(false)}
                    onConfirm={eliminar}
                />
            )}
        </>
    );
}
