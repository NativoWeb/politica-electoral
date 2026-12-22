import { CARGOS_2027, PASTILLAS_2027, pastillaActiva } from '@/lib/vista2027';

// «Ver: Todos | Alcaldía | Concejo | …» of the 2027 view, one joined bar: one tap leaves only that cargo (or all five
// again). The same filter as the Cargo list. The thin separators are the container showing through a 1 px gap; the
// container clips the corners, so only the ends are rounded. On a phone the bar is a grid of 3 columns x 2 rows.
export default function Pastillas2027({ cargos, onElegir, className = '' }) {
    const activa = pastillaActiva(cargos);
    const opciones = [{ clave: 'todos', etiqueta: 'Todos', lista: CARGOS_2027 }, ...PASTILLAS_2027.map(p => ({ ...p, lista: [p.cargo] }))];

    return (
        <div className={`min-w-0 ${className}`}>
            <span aria-hidden="true" className="block mb-1 text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)]">Ver</span>
            <div
                role="group"
                aria-label="Ver"
                className="grid grid-cols-3 sm:inline-flex gap-px rounded-lg overflow-hidden border border-[var(--color-line-strong)] bg-[var(--color-line-strong)] w-full sm:w-fit max-w-full"
            >
                {opciones.map(o => {
                    const marcada = activa === o.clave;
                    return (
                        <button
                            key={o.clave}
                            type="button"
                            aria-pressed={marcada}
                            onClick={() => onElegir(o.lista)}
                            className={`inline-flex items-center justify-center gap-1.5 min-h-[44px] px-3 md:px-2.5 lg:px-4 text-[15px] font-semibold whitespace-nowrap transition-colors motion-reduce:transition-none focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--color-primary)] ${
                                marcada ? 'bg-[var(--color-primary)] text-white' : 'bg-white text-[var(--color-ink)] hover:bg-blue-50'
                            }`}
                        >
                            {marcada && <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>}
                            {o.etiqueta}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
