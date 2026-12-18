import { useEffect, useId, useRef, useState } from 'react';
import { failure, request } from '@/lib/actas';
import { esOtraOpcion, normalizarNombre } from '@/lib/ayudas';

const TEXTOS = {
    entidades: {
        campo: 'Escriba el nombre de la entidad',
        creada: 'Entidad creada',
        sinPermiso: 'No tiene permiso para crear entidades nuevas',
    },
    tipos: {
        campo: 'Escriba el nombre del tipo de ayuda',
        creada: 'Tipo de ayuda creado',
        sinPermiso: 'No tiene permiso para crear tipos de ayuda nuevos',
    },
};

const inputCls = 'w-full min-w-0 px-3 py-2.5 min-h-[44px] border border-[var(--color-line-strong)] rounded-lg text-[15px] bg-white focus:outline-none focus:border-[var(--color-primary)]';

// A catalog select whose «Otra/Otro» option creates the item right there. The server refuses an equivalent one (409 with
// the existing item, which is then used): a typed name is also compared in the browser, only as a live hint.
export default function CatalogoSelect({ id, value, onChange, items = [], clase, vacio, onNuevo, selectClassName = inputCls, selectProps = {} }) {
    const textos = TEXTOS[clase];
    const campoId = useId();
    const selectRef = useRef(null);
    const campoRef = useRef(null);
    const enviando = useRef(false);
    const [creando, setCreando] = useState(false);
    const [nombre, setNombre] = useState('');
    const [error, setError] = useState('');
    const [aviso, setAviso] = useState('');
    const [busy, setBusy] = useState(false);

    const otra = items.find(esOtraOpcion);
    const normales = items.filter(i => !esOtraOpcion(i));
    const normalizado = normalizarNombre(nombre);
    const existente = normalizado ? normales.find(i => normalizarNombre(i.etiqueta) === normalizado) : null;

    useEffect(() => {
        if (creando) campoRef.current?.focus();
    }, [creando]);

    function volverAlSelect() {
        setTimeout(() => selectRef.current?.focus(), 0);
    }

    function cancelar() {
        setCreando(false);
        setNombre('');
        setError('');
        volverAlSelect();
    }

    function elegir(codigo) {
        setAviso('');
        if (otra && codigo === otra.codigo) {
            setCreando(true);
            setError('');
            return;
        }
        setCreando(false);
        onChange(codigo);
    }

    function usarExistente(item, mensaje) {
        onChange(item.codigo);
        setCreando(false);
        setNombre('');
        setError('');
        setAviso(mensaje);
        volverAlSelect();
    }

    async function crear() {
        if (enviando.current) return;
        const limpio = nombre.trim();
        if (!limpio) { setError('Escriba el nombre antes de crearlo.'); campoRef.current?.focus(); return; }
        if (existente) { usarExistente(existente, `Ya existe «${existente.etiqueta}». Se usó la existente.`); return; }
        enviando.current = true;
        setBusy(true);
        setError('');
        const res = await request(`/ayudas/catalogos/${clase}`, { method: 'POST', json: { nombre: limpio } });
        enviando.current = false;
        setBusy(false);
        const aItem = it => ({ codigo: it.clave ?? it.codigo, etiqueta: it.etiqueta });
        if (res.status === 201 && res.body?.item) {
            const item = aItem(res.body.item);
            onNuevo?.(item);
            usarExistente(item, `${textos.creada}: ${item.etiqueta}`);
            return;
        }
        if (res.status === 409 && res.body?.existente) {
            const item = aItem(res.body.existente);
            if (res.body.inactivo) {
                setError(res.body.message || `«${item.etiqueta}» ya existe, pero está inactiva.`);
                campoRef.current?.focus();
                return;
            }
            if (!items.some(i => i.codigo === item.codigo)) onNuevo?.(item);
            usarExistente(item, `Ya existe «${item.etiqueta}». Se usó la existente.`);
            return;
        }
        if (res.status === 422) {
            setError(res.body?.errors?.nombre?.[0] ?? res.body?.message ?? 'Revise el nombre.');
            campoRef.current?.focus();
            return;
        }
        if (res.status === 403) {
            setError(textos.sinPermiso);
            return;
        }
        setError(failure(res, 'No se pudo crear. Intente de nuevo.'));
    }

    function teclas(e) {
        if (e.key === 'Enter') { e.preventDefault(); crear(); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cancelar(); }
    }

    return (
        <>
            <select
                ref={selectRef}
                id={id}
                className={selectClassName}
                value={creando && otra ? otra.codigo : value}
                onChange={e => elegir(e.target.value)}
                {...selectProps}
            >
                {vacio}
                {normales.map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                {otra && <option value={otra.codigo}>{otra.etiqueta}</option>}
            </select>
            {creando && (
                <div className="mt-2 p-3 rounded-lg border border-[var(--color-line)] bg-gray-50 space-y-2">
                    <label htmlFor={campoId} className="block text-[14px] font-bold text-[var(--color-ink-soft)]">{textos.campo}</label>
                    <input
                        ref={campoRef}
                        id={campoId}
                        className={`${inputCls} ${error ? 'border-red-500 bg-red-50' : ''}`}
                        value={nombre}
                        maxLength={120}
                        onChange={e => { setNombre(e.target.value); setError(''); }}
                        onKeyDown={teclas}
                        aria-invalid={error ? true : undefined}
                        aria-describedby={`${campoId}-estado`}
                    />
                    <div id={`${campoId}-estado`}>
                        {existente && <p role="status" className="text-[14px] font-semibold text-[var(--color-primary)]">Ya existe: {existente.etiqueta}</p>}
                        {error && <p role="alert" className="text-[14px] font-semibold text-red-700">{error}</p>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={crear} disabled={busy} className="min-h-[44px] px-4 rounded-lg bg-[var(--color-primary)] text-white text-[15px] font-bold disabled:opacity-60">
                            {busy ? 'Creando…' : existente ? 'Usar la existente' : 'Crear y usar'}
                        </button>
                        <button type="button" onClick={cancelar} className="min-h-[44px] px-4 rounded-lg border-2 border-[var(--color-line-strong)] text-[15px] font-bold text-[var(--color-ink-soft)]">Cancelar</button>
                    </div>
                </div>
            )}
            <p role="status" aria-live="polite" className={aviso ? 'text-[14px] font-semibold text-emerald-800 mt-1' : 'sr-only'}>{aviso}</p>
        </>
    );
}
