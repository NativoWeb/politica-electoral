import { useEffect, useId, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api';

const inputCls = 'w-full min-w-0 px-3 py-2.5 min-h-[44px] border border-[var(--color-line-strong)] rounded-lg text-[15px] bg-white focus:outline-none focus:border-[var(--color-primary)]';

// Looks for a ficha already registered (same search as Mapa Político) and links it; the user may also just type.
export default function PersonaBuscador({ vinculada, onElegir, onQuitar, etiqueta = 'Buscar una persona ya registrada' }) {
    const uid = useId();
    const [q, setQ] = useState('');
    const [estado, setEstado] = useState('idle');
    const [resultados, setResultados] = useState([]);
    const timer = useRef(null);
    const seq = useRef(0);

    useEffect(() => () => clearTimeout(timer.current), []);

    function buscar(valor) {
        setQ(valor);
        clearTimeout(timer.current);
        seq.current += 1;
        const term = valor.trim();
        if (term.length < 2) { setEstado('idle'); setResultados([]); return; }
        setEstado('loading');
        const id = seq.current;
        timer.current = setTimeout(() => {
            apiFetch(`/mapa-politico/search-lideres?q=${encodeURIComponent(term)}`)
                .then(r => (r.ok ? r.json() : Promise.reject(r)))
                .then(res => { if (id === seq.current) { setResultados(res.data ?? []); setEstado('done'); } })
                .catch(() => { if (id === seq.current) setEstado('error'); });
        }, 300);
    }

    function elegir(p) {
        setQ(''); setResultados([]); setEstado('idle');
        onElegir(p);
    }

    if (vinculada) {
        return (
            <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 rounded-lg bg-blue-50 border border-blue-200 text-[14px]">
                <span><span className="font-bold text-[var(--color-primary)]">Ficha registrada:</span> {vinculada.nombre}</span>
                <button type="button" onClick={onQuitar} className="min-h-[44px] px-3 text-[14px] font-bold text-red-700 underline">Quitar vínculo</button>
            </div>
        );
    }

    return (
        <div>
            <label htmlFor={`${uid}-q`} className="block text-[14px] font-bold text-[var(--color-ink-soft)] mb-1">{etiqueta}</label>
            <input id={`${uid}-q`} className={inputCls} value={q} onChange={e => buscar(e.target.value)} placeholder="Nombre o cédula (opcional)" autoComplete="off" />
            {estado === 'loading' && <p role="status" className="text-[14px] text-[var(--color-ink-soft)] mt-1">Buscando…</p>}
            {estado === 'error' && <p role="alert" className="text-[14px] font-semibold text-red-700 mt-1">No se pudo buscar. Puede escribir los datos a mano.</p>}
            {estado === 'done' && resultados.length === 0 && <p className="text-[14px] text-[var(--color-ink-soft)] mt-1">No hay personas con ese dato. Puede escribir los datos a mano.</p>}
            {resultados.length > 0 && (
                <ul className="mt-1 border border-[var(--color-line)] rounded-lg divide-y divide-[var(--color-line)] bg-white">
                    {resultados.map(p => (
                        <li key={p.id}>
                            <button type="button" onClick={() => elegir(p)} className="w-full text-left px-3 py-2 min-h-[44px] hover:bg-blue-50">
                                <span className="block text-[15px] font-semibold text-[var(--color-ink)]">{p.nombre}</span>
                                <span className="block text-[13px] text-[var(--color-ink-soft)]">{[p.cedula, p.municipio, p.telefono].filter(Boolean).join(' · ')}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
