import { useEffect, useId, useRef, useState } from 'react';

export const SIN_PARTIDO = 'Sin partido';

const esMezcla = (nombre) => nombre.includes(',') || nombre.includes(' - ');

// Simple parties first, coalitions ("A, B") after them. A saved value missing from the catalog is kept
// as the first option so the ficha never shows "Sin partido" for someone who has a party.
export function opcionesPartido(partidos, actual) {
    const lista = [...new Set((partidos || []).filter(Boolean))];
    const simples = lista.filter(p => !esMezcla(p));
    const mezclas = lista.filter(esMezcla);
    const fueraDeLista = actual && !lista.includes(actual) ? actual : null;
    return { fueraDeLista, simples, mezclas };
}

const normalizar = (texto) => texto.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export default function PartidoSelect({ value, partidos, onChange, label = 'Partido', labelClassName = '', buttonClassName = '' }) {
    const id = useId();
    const listId = `${id}-lista`;
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [activo, setActivo] = useState(0);
    const buttonRef = useRef(null);
    const inputRef = useRef(null);
    const panelRef = useRef(null);
    const actual = value || '';
    const { fueraDeLista, simples, mezclas } = opcionesPartido(partidos, actual);

    const q = normalizar(search.trim());
    const coincide = (texto) => !q || normalizar(texto).includes(q);
    const items = [];
    if (coincide(SIN_PARTIDO)) items.push({ valor: '', texto: SIN_PARTIDO });
    if (fueraDeLista && coincide(fueraDeLista)) items.push({ valor: fueraDeLista, texto: `${fueraDeLista} (actual)` });
    simples.filter(coincide).forEach(p => items.push({ valor: p, texto: p }));
    const primeraMezcla = items.length;
    mezclas.filter(coincide).forEach(p => items.push({ valor: p, texto: p }));
    const optionId = (i) => `${id}-op-${i}`;
    const indiceActivo = Math.min(activo, Math.max(items.length - 1, 0));

    useEffect(() => {
        if (!open) return;
        inputRef.current?.focus();
        panelRef.current?.scrollIntoView?.({ block: 'nearest' });
    }, [open]);

    useEffect(() => {
        if (open) document.getElementById(optionId(indiceActivo))?.scrollIntoView?.({ block: 'nearest' });
    }, [open, indiceActivo]);

    function abrir() {
        setSearch('');
        setActivo(Math.max(0, (!actual ? 0 : (fueraDeLista ? 1 : 1 + [...simples, ...mezclas].indexOf(actual)))));
        setOpen(true);
    }

    function cerrar(devolverFoco = true) {
        setOpen(false);
        setSearch('');
        if (devolverFoco) buttonRef.current?.focus();
    }

    function elegir(item) {
        onChange(item.valor);
        cerrar();
    }

    function onKeyDown(e) {
        if (!open) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); abrir(); }
            return;
        }
        if (e.key === 'Escape') {
            // Only the list closes: the ficha (and what is typed in it) stays open.
            e.preventDefault();
            cerrar();
        } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (items.length) setActivo((indiceActivo + 1) % items.length);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (items.length) setActivo((indiceActivo - 1 + items.length) % items.length);
        } else if (e.key === 'Enter' && e.target === inputRef.current) {
            e.preventDefault();
            if (items[indiceActivo]) elegir(items[indiceActivo]);
        } else if (e.key === 'Tab') {
            cerrar(false);
        }
    }

    const optionCls = (activa, resaltada) => `w-full text-left px-4 min-h-[44px] py-2.5 text-[16px] border-b border-gray-100 cursor-pointer flex items-center ${resaltada ? 'bg-blue-100' : activa ? 'bg-blue-50' : 'hover:bg-gray-50'} ${activa ? 'font-bold text-[var(--color-primary)]' : 'text-[var(--color-ink)]'}`;

    return (
        <div className="relative" onKeyDown={onKeyDown}>
            <label htmlFor={id} className={labelClassName}>{label}</label>
            <button
                ref={buttonRef}
                id={id}
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                onClick={() => (open ? cerrar() : abrir())}
                className={`${buttonClassName} min-h-[48px] flex items-center justify-between gap-2 text-left bg-white`}
            >
                <span className={`truncate ${actual ? '' : 'text-gray-500'}`}>{actual || SIN_PARTIDO}</span>
                <svg aria-hidden="true" className={`w-4 h-4 text-gray-400 flex-shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
            </button>
            {open && (
                <>
                    <div aria-hidden="true" className="fixed inset-0 z-30" onClick={() => cerrar(false)} />
                    <div ref={panelRef} className="absolute top-full left-0 right-0 mt-1 bg-white rounded-xl shadow-2xl border border-[var(--color-line)] z-40 max-h-[340px] flex flex-col">
                        <div className="px-3 pt-3 pb-2 border-b border-[var(--color-line)]">
                            <input
                                ref={inputRef}
                                type="text"
                                role="combobox"
                                aria-expanded="true"
                                aria-controls={listId}
                                aria-autocomplete="list"
                                aria-activedescendant={items.length ? optionId(indiceActivo) : undefined}
                                value={search}
                                onChange={e => { setSearch(e.target.value); setActivo(0); }}
                                placeholder="Escribe para buscar un partido"
                                aria-label="Buscar partido"
                                className="w-full px-3 py-2.5 border border-[var(--color-line)] rounded-lg text-[16px] focus:outline-none focus:border-[var(--color-primary)]"
                            />
                        </div>
                        <div id={listId} role="listbox" aria-label={label} className="overflow-y-auto flex-1">
                            {items.map((item, i) => (
                                <div key={item.valor || SIN_PARTIDO}>
                                    {i === primeraMezcla && (
                                        <p role="presentation" className="px-4 py-2 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)] bg-gray-50 border-b border-gray-100">Coalición / varios</p>
                                    )}
                                    <div
                                        id={optionId(i)}
                                        role="option"
                                        aria-selected={actual === item.valor}
                                        onMouseDown={e => e.preventDefault()}
                                        onClick={() => elegir(item)}
                                        className={optionCls(actual === item.valor, i === indiceActivo)}
                                    >
                                        {item.texto}
                                    </div>
                                </div>
                            ))}
                            {items.length === 0 && <p className="px-4 py-3 text-[14px] text-[var(--color-ink-faint)]">Sin resultados</p>}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}
