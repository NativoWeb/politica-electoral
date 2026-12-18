import { useMemo, useRef, useState } from 'react';
import ConfirmDialog from '@/Components/ConfirmDialog';
import PersonaBuscador from '@/Components/Ayudas/PersonaBuscador';
import MunicipioBuscador from '@/Components/MunicipioBuscador';
import CatalogoSelect from '@/Components/Ayudas/CatalogoSelect';
import { failure, request, serverMessage } from '@/lib/actas';
import { cargaUtil, esMismaPersona, formDesdeAyuda, formVacio, nuevoToken, sinPuntoFinal, textosTipo, validar } from '@/lib/ayudas';
import useDialogFocus from '@/lib/useDialogFocus';

const inputCls = 'w-full min-w-0 px-3 py-2.5 min-h-[44px] border border-[var(--color-line-strong)] rounded-lg text-[15px] bg-white focus:outline-none focus:border-[var(--color-primary)]';
const invalidCls = 'border-red-500 bg-red-50';

function Campo({ id, label, ayuda, error, obligatorio, children }) {
    return (
        <div>
            <label htmlFor={id} className="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1">
                {label}{obligatorio && <span className="text-red-700"> (obligatorio)</span>}
            </label>
            {children}
            {ayuda && !error && <p className="text-[13px] text-[var(--color-ink-soft)] mt-1">{ayuda}</p>}
            {error && <p id={`${id}-error`} role="alert" className="text-[13px] font-semibold text-red-700 mt-1">{error}</p>}
        </div>
    );
}

function Seccion({ titulo, children }) {
    return (
        <fieldset className="space-y-3 pt-1">
            <legend className="text-[16px] font-extrabold text-[var(--color-primary)] mb-1">{titulo}</legend>
            {children}
        </fieldset>
    );
}

const primerError = e => (Array.isArray(e) ? e[0] : e);

// Guided capture of one ayuda (create or edit). The request_token is made once when the form opens and reused in every retry.
export default function AyudaFormModal({ ayuda = null, catalogos = {}, municipios = [], territorioLimitado = false, onClose, onSaved, onCatalogoCreado }) {
    const editando = !!ayuda;
    const ref = useRef(null);
    const token = useRef(nuevoToken());
    const enviando = useRef(false);
    const guardarRef = useRef(null);
    const inicial = useRef(null);
    if (inicial.current === null) inicial.current = JSON.stringify(ayuda ? formDesdeAyuda(ayuda) : formVacio());
    const [form, setForm] = useState(() => (ayuda ? formDesdeAyuda(ayuda) : formVacio()));
    const [saliendo, setSaliendo] = useState(false);
    const limitado = territorioLimitado === true;
    const [errores, setErrores] = useState({});
    const [aviso, setAviso] = useState('');
    const [busy, setBusy] = useState(false);
    const [duplicado, setDuplicado] = useState(null);
    const [vinculos, setVinculos] = useState({
        solicitante: ayuda?.solicitante?.lider_id ? { nombre: ayuda.solicitante.lider_nombre || ayuda.solicitante.nombre } : null,
        beneficiario: ayuda?.beneficiario?.lider_id ? { nombre: ayuda.beneficiario.lider_nombre || ayuda.beneficiario.nombre } : null,
    });
    // «La ayuda es para la misma persona que la solicita»: the beneficiario mirrors the solicitante while it is ticked.
    // Opening an ayuda never changes what is saved: the box only starts ticked, the sync runs on the user's edits.
    const [mismo, setMismo] = useState(() => !!ayuda && esMismaPersona(ayuda));
    const [cedulaSol, setCedulaSol] = useState('');
    // The catalogs of the page plus what is created from here (added before «Otra/Otro»); the page learns of it too.
    const [listas, setListas] = useState({ tipos: catalogos.tipos ?? [], entidades: catalogos.entidades ?? [] });
    const agregarItem = clase => item => {
        setListas(l => (l[clase].some(i => i.codigo === item.codigo) ? l : { ...l, [clase]: [...l[clase], item] }));
        onCatalogoCreado?.(clase, item);
    };
    useDialogFocus(ref);

    // The confirmation dialogs hand the focus back to the form, so the next Escape still reaches it.
    const volverAlForm = () => setTimeout(() => guardarRef.current?.focus(), 0);

    // Closing with something typed and not saved asks first.
    const pedirSalir = () => (JSON.stringify(form) === inicial.current ? onClose() : setSaliendo(true));

    const tipoElegido = useMemo(() => listas.tipos.find(t => t.codigo === form.tipo), [listas.tipos, form.tipo]);
    const t = textosTipo(tipoElegido);

    const set = (campo, valor) => {
        // Another name is no longer the linked ficha's: the link goes, the rest stays.
        const sueltaVinculo = campo === 'beneficiario_nombre' && !mismo && form.beneficiario_lider_id && valor !== (vinculos.beneficiario?.nombre ?? form.beneficiario_nombre);
        if (sueltaVinculo) setVinculos(v => ({ ...v, beneficiario: null }));
        setForm(f => ({ ...f, [campo]: valor, ...(sueltaVinculo ? { beneficiario_lider_id: null } : {}), ...(mismo && campo === 'solicitante_nombre' ? { beneficiario_nombre: valor } : {}), ...(mismo && campo === 'solicitante_telefono' ? { beneficiario_telefono: valor } : {}) }));
        if (errores[campo]) setErrores(e => { const n = { ...e }; delete n[campo]; return n; });
    };
    const err = campo => primerError(errores[campo]);
    const attrs = campo => ({ 'aria-invalid': err(campo) ? true : undefined, 'aria-describedby': err(campo) ? `ayuda-${campo}-error` : undefined });

    function enfocarPrimero(lista) {
        const orden = ['solicitante_nombre', 'geographic_unit_id', 'tipo', 'beneficiario_nombre', 'beneficiario_cedula', 'fecha_solicitud'];
        const campo = orden.find(c => lista[c]) ?? Object.keys(lista)[0];
        if (campo) document.getElementById(`ayuda-${campo}`)?.focus();
    }

    async function enviar(confirmar = false) {
        if (enviando.current) return;
        const locales = validar(form, { municipioObligatorio: limitado });
        if (Object.keys(locales).length > 0) {
            setErrores(locales);
            setAviso('Revise los campos marcados.');
            enfocarPrimero(locales);
            return;
        }
        enviando.current = true;
        setBusy(true);
        setAviso('');
        setErrores({});
        const carga = cargaUtil(form, token.current, { incluirEstado: !editando });
        if (confirmar) carga.confirmar_duplicado = true;
        const res = editando
            ? await request(`/ayudas/${ayuda.id}`, { method: 'PUT', json: carga })
            : await request('/ayudas', { method: 'POST', json: carga });
        enviando.current = false;
        setBusy(false);
        if (res.ok) { onSaved?.(res.body?.data ?? null); return; }
        if (res.status === 409 && res.body?.duplicado) { setDuplicado(res.body); return; }
        if (res.status === 422 && res.body?.errors) {
            const errs = { ...res.body.errors };
            if (errs.municipio_id) { errs.geographic_unit_id = errs.municipio_id; delete errs.municipio_id; }
            setErrores(errs);
            setAviso(serverMessage(res.body, 'Revise los datos del formulario.'));
            enfocarPrimero(errs);
            return;
        }
        setAviso(failure(res, 'No se pudo guardar la ayuda.'));
    }

    // With the box ticked the beneficiario is an exact copy of the solicitante, empty values included.
    const copiaDe = (f, cedula) => ({
        beneficiario_nombre: f.solicitante_nombre,
        beneficiario_telefono: f.solicitante_telefono,
        beneficiario_cedula: cedula,
        beneficiario_lider_id: f.solicitante_lider_id || null,
    });

    function elegirPersona(rol, p) {
        const copia = rol === 'solicitante' && mismo;
        setVinculos(v => ({ ...v, [rol]: { nombre: p.nombre }, ...(copia ? { beneficiario: { nombre: p.nombre } } : {}) }));
        if (rol === 'solicitante') setCedulaSol(p.cedula ?? '');
        setForm(f => {
            if (rol !== 'solicitante') return { ...f, beneficiario_nombre: p.nombre ?? '', beneficiario_cedula: p.cedula ?? f.beneficiario_cedula, beneficiario_telefono: p.telefono ?? f.beneficiario_telefono, beneficiario_lider_id: p.id };
            const nuevo = { ...f, solicitante_nombre: p.nombre ?? '', solicitante_telefono: p.telefono ?? f.solicitante_telefono, solicitante_lider_id: p.id };
            return copia ? { ...nuevo, ...copiaDe(nuevo, p.cedula ?? '') } : nuevo;
        });
        setErrores(e => { const n = { ...e }; delete n[`${rol}_nombre`]; return n; });
    }

    function quitarVinculo(rol) {
        const copia = rol === 'solicitante' && mismo;
        setVinculos(v => ({ ...v, [rol]: null, ...(copia ? { beneficiario: null } : {}) }));
        if (rol === 'solicitante') setCedulaSol('');
        setForm(f => {
            const nuevo = { ...f, [`${rol}_lider_id`]: null };
            return copia ? { ...nuevo, ...copiaDe(nuevo, '') } : nuevo;
        });
    }

    // Ticking copies the solicitante exactly (the registered-person link too); unticking leaves the copied values editable.
    function marcarMismo(marcado) {
        setMismo(marcado);
        if (!marcado) return;
        setForm(f => ({ ...f, ...copiaDe(f, cedulaSol) }));
        setVinculos(v => ({ ...v, beneficiario: v.solicitante }));
        setErrores(e => { const n = { ...e }; delete n.beneficiario_nombre; return n; });
    }

    return (
        <>
            <div className="fixed inset-0 bg-black/50 z-[60]" onClick={pedirSalir} />
            <div className="fixed inset-0 z-[60] flex items-center justify-center p-0 sm:p-4 pointer-events-none">
                <div ref={ref} role="dialog" aria-modal="true" aria-labelledby="ayuda-form-titulo" onKeyDown={e => { if (e.key === 'Escape') { e.preventDefault(); if (!duplicado && !saliendo) pedirSalir(); } }}
                    className="pointer-events-auto bg-white sm:rounded-2xl shadow-2xl w-full max-w-[680px] h-full sm:h-auto max-h-[100dvh] sm:max-h-[94vh] flex flex-col">
                    <div className="px-5 pt-4 pb-3 border-b border-[var(--color-line)] flex items-start justify-between gap-3">
                        <div>
                            <h2 id="ayuda-form-titulo" className="text-[20px] font-extrabold text-[var(--color-ink)]">{editando ? 'Editar ayuda' : 'Nueva ayuda'}</h2>
                            <p className="text-[14px] text-[var(--color-ink-soft)]">Responda en orden. Solo el tipo y el nombre de quien solicita son obligatorios.</p>
                        </div>
                        <button type="button" onClick={pedirSalir} className="min-w-[44px] min-h-[44px] rounded-lg border border-[var(--color-line)] text-[15px] font-bold" aria-label="Cerrar">✕</button>
                    </div>

                    <form noValidate onSubmit={e => { e.preventDefault(); enviar(false); }} className="flex-1 min-h-0 flex flex-col">
                        <div className="flex-1 overflow-y-auto px-5 py-4 space-y-6">
                            {aviso && <p role="alert" className="px-3 py-2 rounded-lg bg-red-50 border border-red-200 text-[15px] font-semibold text-red-800">{aviso}</p>}

                            <Seccion titulo="1. Quién la solicita">
                                <PersonaBuscador vinculada={vinculos.solicitante} onElegir={p => elegirPersona('solicitante', p)} onQuitar={() => quitarVinculo('solicitante')} />
                                <Campo id="ayuda-solicitante_nombre" label={t.solicitante} obligatorio error={err('solicitante_nombre')}>
                                    <input id="ayuda-solicitante_nombre" className={`${inputCls} ${err('solicitante_nombre') ? invalidCls : ''}`} value={form.solicitante_nombre} maxLength={200} onChange={e => set('solicitante_nombre', e.target.value)} {...attrs('solicitante_nombre')} />
                                </Campo>
                                <Campo id="ayuda-solicitante_telefono" label="Teléfono de quien solicita" error={err('solicitante_telefono')}>
                                    <input id="ayuda-solicitante_telefono" type="tel" inputMode="tel" className={inputCls} value={form.solicitante_telefono} maxLength={20} onChange={e => set('solicitante_telefono', e.target.value)} {...attrs('solicitante_telefono')} />
                                </Campo>
                                <MunicipioBuscador
                                    id="ayuda-geographic_unit_id"
                                    label="Municipio"
                                    obligatorio={limitado}
                                    labelClassName="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1"
                                    municipios={municipios}
                                    value={form.geographic_unit_id}
                                    onChange={id => set('geographic_unit_id', id ?? '')}
                                    primera={limitado ? null : 'Sin municipio'}
                                    placeholder="Seleccionar municipio"
                                    ayuda={limitado ? 'Un solo municipio por ayuda. Su territorio es limitado: debe elegir uno de sus municipios.' : 'Un solo municipio por ayuda. Si no lo sabe, déjelo sin elegir.'}
                                    error={err('geographic_unit_id')}
                                />
                            </Seccion>

                            <Seccion titulo="2. Qué se necesita">
                                <Campo id="ayuda-tipo" label="Tipo de ayuda" obligatorio error={err('tipo')}>
                                    <CatalogoSelect
                                        id="ayuda-tipo"
                                        clase="tipos"
                                        items={listas.tipos}
                                        value={form.tipo}
                                        onChange={v => set('tipo', v)}
                                        onNuevo={agregarItem('tipos')}
                                        vacio={<option value="">Elija una opción</option>}
                                        selectClassName={`${inputCls} ${err('tipo') ? invalidCls : ''}`}
                                        selectProps={attrs('tipo')}
                                    />
                                </Campo>
                                <Campo id="ayuda-entidad" label="Entidad que la gestiona" error={err('entidad')}>
                                    <CatalogoSelect
                                        id="ayuda-entidad"
                                        clase="entidades"
                                        items={listas.entidades}
                                        value={form.entidad}
                                        onChange={v => set('entidad', v)}
                                        onNuevo={agregarItem('entidades')}
                                        vacio={<option value="">Aún no se sabe</option>}
                                    />
                                </Campo>
                                <Campo id="ayuda-entidad_detalle" label={t.entidadDetalle} ayuda={t.entidadDetalleAyuda} error={err('entidad_detalle')}>
                                    <input id="ayuda-entidad_detalle" className={inputCls} value={form.entidad_detalle} maxLength={200} onChange={e => set('entidad_detalle', e.target.value)} {...attrs('entidad_detalle')} />
                                </Campo>
                                <Campo id="ayuda-descripcion" label={`${t.descripcion} (en pocas palabras)`} error={err('descripcion')}>
                                    <textarea id="ayuda-descripcion" rows={2} className={inputCls} value={form.descripcion} maxLength={300} onChange={e => set('descripcion', e.target.value)} {...attrs('descripcion')} />
                                </Campo>
                                <label className="flex items-center gap-3 min-h-[44px] text-[15px] font-semibold text-[var(--color-ink)]">
                                    <input type="checkbox" className="w-5 h-5" checked={form.prioritaria} onChange={e => set('prioritaria', e.target.checked)} />
                                    Es una ayuda prioritaria (urgente)
                                </label>
                            </Seccion>

                            <Seccion titulo="3. Para quién es la ayuda">
                                <label className="flex items-center gap-3 min-h-[44px] text-[15px] font-semibold text-[var(--color-ink)] cursor-pointer">
                                    <input id="ayuda-mismo" type="checkbox" className="w-5 h-5" checked={mismo} onChange={e => marcarMismo(e.target.checked)} />
                                    La ayuda es para la misma persona que la solicita
                                </label>
                                {mismo
                                    ? <p className="text-[13px] text-[var(--color-ink-soft)]">Se usan los datos de quien solicita. Si cambia esos datos, aquí cambian también.{vinculos.beneficiario ? ` Ficha registrada: ${vinculos.beneficiario.nombre}.` : ''}</p>
                                    : <PersonaBuscador etiqueta="Buscar a quien recibe la ayuda, si ya está registrada" vinculada={vinculos.beneficiario} onElegir={p => elegirPersona('beneficiario', p)} onQuitar={() => quitarVinculo('beneficiario')} />}
                                <Campo id="ayuda-beneficiario_nombre" label={t.beneficiario} error={err('beneficiario_nombre')}>
                                    <input id="ayuda-beneficiario_nombre" className={`${inputCls} ${mismo ? 'bg-gray-100 text-[var(--color-ink-soft)]' : ''}`} value={form.beneficiario_nombre} maxLength={200} readOnly={mismo} onChange={e => set('beneficiario_nombre', e.target.value)} {...attrs('beneficiario_nombre')} />
                                </Campo>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <Campo id="ayuda-beneficiario_cedula" label="Cédula" error={err('beneficiario_cedula')}>
                                        <input id="ayuda-beneficiario_cedula" inputMode="numeric" className={`${inputCls} ${mismo ? 'bg-gray-100 text-[var(--color-ink-soft)]' : ''}`} value={form.beneficiario_cedula} maxLength={15} readOnly={mismo} onChange={e => set('beneficiario_cedula', e.target.value)} {...attrs('beneficiario_cedula')} />
                                    </Campo>
                                    <Campo id="ayuda-beneficiario_telefono" label="Teléfono" error={err('beneficiario_telefono')}>
                                        <input id="ayuda-beneficiario_telefono" type="tel" inputMode="tel" className={`${inputCls} ${mismo ? 'bg-gray-100 text-[var(--color-ink-soft)]' : ''}`} value={form.beneficiario_telefono} maxLength={20} readOnly={mismo} onChange={e => set('beneficiario_telefono', e.target.value)} {...attrs('beneficiario_telefono')} />
                                    </Campo>
                                </div>
                            </Seccion>

                            <Seccion titulo="4. Gestión">
                                {!editando ? (
                                    <Campo id="ayuda-estado" label="Estado" error={err('estado')}>
                                        <select id="ayuda-estado" className={inputCls} value={form.estado} onChange={e => set('estado', e.target.value)}>
                                            {(catalogos.estados ?? []).map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                                        </select>
                                    </Campo>
                                ) : (
                                    <p className="text-[14px] text-[var(--color-ink-soft)]">Para cambiar el estado use el botón «Cambiar estado» del detalle: así queda anotado en el seguimiento.</p>
                                )}
                                <Campo id="ayuda-fecha_solicitud" label="Fecha de la solicitud" ayuda="Opcional. Si no la sabe, déjela vacía." error={err('fecha_solicitud')}>
                                    <input id="ayuda-fecha_solicitud" type="date" className={inputCls} value={form.fecha_solicitud} onChange={e => set('fecha_solicitud', e.target.value)} {...attrs('fecha_solicitud')} />
                                </Campo>
                                <Campo id="ayuda-detalle" label={t.detalle} ayuda={t.detalleAyuda} error={err('detalle')}>
                                    <textarea id="ayuda-detalle" rows={4} className={inputCls} value={form.detalle} maxLength={4000} placeholder={t.detallePlaceholder} onChange={e => set('detalle', e.target.value)} {...attrs('detalle')} />
                                </Campo>
                            </Seccion>
                        </div>

                        <div className="px-5 py-3 border-t border-[var(--color-line)] flex flex-col-reverse sm:flex-row sm:justify-end gap-2 bg-white">
                            <button type="button" onClick={pedirSalir} className="min-h-[48px] px-5 rounded-xl border-2 border-gray-300 text-[16px] font-bold text-[var(--color-ink-soft)]">Cancelar</button>
                            <button ref={guardarRef} type="submit" disabled={busy} className="min-h-[48px] px-6 rounded-xl bg-[var(--color-primary)] text-white text-[16px] font-bold disabled:opacity-60">
                                {busy ? 'Guardando…' : 'Guardar'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            {saliendo && (
                <ConfirmDialog
                    danger
                    title="¿Salir sin guardar?"
                    message="Lo que escribió no se ha guardado y se perderá."
                    confirmLabel="Salir"
                    cancelLabel="Cancelar"
                    onCancel={() => { setSaliendo(false); volverAlForm(); }}
                    onConfirm={onClose}
                />
            )}
            {duplicado && (
                <ConfirmDialog
                    title="Ya hay una ayuda abierta para esta persona"
                    message={duplicado.message && sinPuntoFinal(duplicado.message) !== sinPuntoFinal('Ya hay una ayuda abierta para esta persona') ? duplicado.message : '¿Desea guardar esta ayuda de todos modos?'}
                    confirmLabel="Guardar de todos modos"
                    cancelLabel="Cancelar"
                    onCancel={() => { setDuplicado(null); volverAlForm(); }}
                    onConfirm={() => { setDuplicado(null); enviar(true); }}
                />
            )}
        </>
    );
}
