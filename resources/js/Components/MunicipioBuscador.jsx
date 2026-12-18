import { useEffect, useId, useRef, useState } from 'react';

const normalizar = (texto) => String(texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export const TODOS_LOS_MUNICIPIOS = 'Todos los municipios';

// Municipio filter with a search box: type to narrow the list (no accents, no capitals), arrows move, Enter chooses,
// Escape closes only the list. «Todos los municipios» is the first option and clears the filter.
// Other uses (the ayuda form): `primera` is the first option's text («Sin municipio»), or null for no first option (the
// municipio is then required); `placeholder` shows while nothing is chosen; `labelClassName`, `ayuda` and `error` fit the
// control into a form, with `id` as the id of the button (the form focuses it on an error).
export default function MunicipioBuscador({
    municipios = [], value, onChange, label = 'Municipio', className = '', id: idProp,
    primera = TODOS_LOS_MUNICIPIOS, placeholder, labelClassName, ayuda, error, obligatorio = false,
}) {
    const idAuto = useId();
    const id = idProp ?? idAuto;
    const listId = `${id}-lista`;
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [activo, setActivo] = useState(0);
    const buttonRef = useRef(null);
    const inputRef = useRef(null);
    const panelRef = useRef(null);

    const todos = [...(primera ? [{ valor: '', texto: primera }] : []), ...[...municipios].map(m => ({ valor: m.id, texto: m.name ?? m.nombre })).sort((a, b) => String(a.texto).localeCompare(String(b.texto), 'es'))];
    const q = normalizar(search.trim());
    const items = todos.filter(o => !q || normalizar(o.texto).includes(q));
    const indiceActivo = Math.min(activo, Math.max(items.length - 1, 0));
    const actual = value ? (() => { const m = municipios.find(x => x.id === value); return m ? (m.name ?? m.nombre) : 'Municipio elegido'; })() : '';
    const optionId = (i) => `${id}-op-${i}`;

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
        setActivo(Math.max(0, todos.findIndex(o => o.valor === (value || ''))));
        setOpen(true);
    }

    function cerrar(devolverFoco = true) {
        setOpen(false);
        setSearch('');
        if (devolverFoco) buttonRef.current?.focus();
    }

    function elegir(item) {
        onChange(item.valor || undefined);
        cerrar();
    }

    function onKeyDown(e) {
        if (!open) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); abrir(); }
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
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

    return (
        <div className={`relative ${className}`} onKeyDown={onKeyDown}>
            <label htmlFor={id} className={labelClassName ?? "block text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mb-1"}>{label}{obligatorio && <span className="text-red-700"> (obligatorio)</span>}</label>
            <button
                ref={buttonRef}
                id={id}
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : undefined}
                onClick={() => (open ? cerrar() : abrir())}
                className={`w-full min-h-[44px] px-4 flex items-center justify-between gap-2 text-left bg-white border ${error ? 'border-red-500 bg-red-50' : 'border-[var(--color-line-strong)]'} rounded-lg text-[15px] font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)] focus-visible:ring-offset-2 hover:border-[var(--color-primary)]`}
            >
                <span className={`truncate ${actual ? 'text-[var(--color-primary)] font-bold' : 'text-[var(--color-ink-soft)]'}`}>{actual || placeholder || primera || TODOS_LOS_MUNICIPIOS}</span>
                <svg aria-hidden="true" className={`w-4 h-4 text-[var(--color-ink-soft)] flex-shrink-0 transition-transform motion-reduce:transition-none ${open ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
            </button>
            {ayuda && !error && <p className="text-[13px] text-[var(--color-ink-soft)] mt-1">{ayuda}</p>}
            {error && <p id={`${id}-error`} role="alert" className="text-[13px] font-semibold text-red-700 mt-1">{error}</p>}
            {open && (
                <>
                    <div aria-hidden="true" className="fixed inset-0 z-30" onClick={() => cerrar(false)} />
                    <div ref={panelRef} className="absolute top-full left-0 right-0 mt-1 bg-white rounded-xl shadow-2xl border border-[var(--color-line)] z-40 max-h-[360px] flex flex-col">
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
                                placeholder="Escribe para buscar un municipio"
                                aria-label="Buscar municipio"
                                className="w-full min-h-[48px] px-3 border border-[var(--color-line)] rounded-lg text-[16px] focus:outline-none focus:border-[var(--color-primary)]"
                            />
                        </div>
                        <div id={listId} role="listbox" aria-label={label} className="overflow-y-auto flex-1">
                            {items.map((item, i) => {
                                const elegida = (value || '') === item.valor;
                                return (
                                    <div
                                        key={item.valor || 'todos'}
                                        id={optionId(i)}
                                        role="option"
                                        aria-selected={elegida}
                                        onMouseDown={e => e.preventDefault()}
                                        onClick={() => elegir(item)}
                                        className={`w-full text-left px-4 min-h-[48px] py-2.5 text-[16px] border-b border-gray-100 cursor-pointer flex items-center gap-2 ${i === indiceActivo ? 'bg-blue-100' : elegida ? 'bg-blue-50' : 'hover:bg-gray-50'} ${elegida ? 'font-bold text-[var(--color-primary)]' : 'text-[var(--color-ink)]'}`}
                                    >
                                        {elegida && <svg className="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3} aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>}
                                        {item.texto}
                                    </div>
                                );
                            })}
                            {items.length === 0 && <p className="px-4 py-3 text-[15px] text-[var(--color-ink-soft)]">Sin resultados</p>}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}
