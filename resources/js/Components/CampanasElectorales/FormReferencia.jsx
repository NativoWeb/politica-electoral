import { useRef, useState } from 'react';
import { AvisoError, Boton, Dialogo, ErrorCampo, Girando, ayudaCls, campoCls, etiquetaCls } from '@/Components/CampanasElectorales/ui';
import {
    ANIO_REF_MAX, ANIO_REF_MIN, crearReferencia, cuerpoReferencia, editarReferencia, erroresReferencia, formularioReferencia,
    mensajeDe, validarFormularioReferencia,
} from '@/lib/referencias';

// Create or edit the header of an elección de referencia. onGuardada gets the server data ({referencias, referencia}).
export default function FormReferencia({ campanaId, referencia = null, onCerrar, onGuardada }) {
    const [f, setF] = useState(() => formularioReferencia(referencia));
    const [errores, setErrores] = useState({});
    const [enviando, setEnviando] = useState(false);
    const bloqueo = useRef(false);
    const editando = !!referencia;
    const id = (c) => `ref-${c}`;

    const cambiar = (campo) => (e) => {
        const valor = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
        setF(x => ({ ...x, [campo]: valor }));
        setErrores(x => ({ ...x, [campo]: undefined, general: undefined }));
    };

    async function guardar(e) {
        e?.preventDefault();
        if (bloqueo.current) return;
        const locales = validarFormularioReferencia(f);
        if (Object.keys(locales).length) { setErrores(locales); return; }
        bloqueo.current = true;
        setEnviando(true);
        const cuerpo = cuerpoReferencia(f);
        // Unmarking «principal» is never sent: another one is marked instead.
        if (editando && referencia.principal) delete cuerpo.es_principal;
        const res = editando ? await editarReferencia(campanaId, referencia.id, cuerpo) : await crearReferencia(campanaId, cuerpo);
        bloqueo.current = false;
        setEnviando(false);
        if (res.ok) { onGuardada?.(res.body?.data ?? null, res.body?.message); return; }
        const errs = res.status === 422 ? erroresReferencia(res.body) : {};
        setErrores(Object.keys(errs).length ? errs : { general: mensajeDe(res, 'No pudimos guardar la referencia. Intenta de nuevo.') });
    }

    const campo = (c, etiqueta, props = {}, ayuda = null) => (
        <div>
            <label htmlFor={id(c)} className={etiquetaCls}>{etiqueta}</label>
            <input id={id(c)} value={f[c]} onChange={cambiar(c)} aria-invalid={!!errores[c] || undefined}
                aria-describedby={errores[c] ? `${id(c)}-e` : undefined} className={`mt-1 ${campoCls}`} {...props} />
            {ayuda && <p className={ayudaCls}>{ayuda}</p>}
            <ErrorCampo id={`${id(c)}-e`}>{errores[c]}</ErrorCampo>
        </div>
    );

    return (
        <Dialogo
            titulo={editando ? 'Editar elección de referencia' : 'Agregar elección de referencia'}
            onVolver={() => !enviando && onCerrar()}
            acciones={<>
                <Boton onClick={guardar} disabled={enviando} aria-busy={enviando || undefined}>
                    {enviando ? <><Girando className="w-4 h-4" />Guardando…</> : (editando ? 'Guardar cambios' : 'Agregar')}
                </Boton>
                <Boton variante="secundario" onClick={onCerrar} disabled={enviando}>Cancelar</Boton>
            </>}
        >
            <form onSubmit={guardar} noValidate className="space-y-3">
                {errores.general && <AvisoError>{errores.general}</AvisoError>}
                {campo('nombre', 'Nombre', { maxLength: 120, autoComplete: 'off', autoFocus: true }, 'Por ejemplo «Alcaldía 2023» o «Atípica 2025».')}
                <div className="grid grid-cols-2 gap-3">
                    {campo('anio', 'Año', { inputMode: 'numeric', maxLength: 4, autoComplete: 'off', placeholder: `${ANIO_REF_MIN}–${ANIO_REF_MAX}` })}
                    {campo('fecha', 'Fecha (opcional)', { type: 'date' })}
                </div>
                {campo('fuente', 'Fuente (opcional)', { maxLength: 300, autoComplete: 'off' }, 'De dónde salieron los datos.')}
                {editando && referencia.principal ? (
                    <p className="text-[13px] text-ink-soft">Es la referencia principal. Para cambiarla, marca otra como principal.</p>
                ) : (
                    <label className="flex items-center gap-2 text-sm text-ink">
                        <input type="checkbox" checked={f.principal} onChange={cambiar('principal')} className="w-4 h-4" />
                        Usarla como referencia principal
                    </label>
                )}
                <ErrorCampo id={`${id('principal')}-e`}>{errores.principal}</ErrorCampo>
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden="true" />
            </form>
        </Dialogo>
    );
}
