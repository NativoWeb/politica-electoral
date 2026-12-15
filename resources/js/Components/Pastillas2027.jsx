import { CARGOS_2027, PASTILLAS_2027, pastillaActiva } from '@/lib/vista2027';

// «Todos · Alcaldía · Concejo · …» of the 2027 view: one tap leaves only that cargo (or all five again). The same
// filter as the Cargo list, for who does not find it.
export default function Pastillas2027({ cargos, onElegir }) {
    const activa = pastillaActiva(cargos);
    const opciones = [{ clave: 'todos', etiqueta: 'Todos', lista: CARGOS_2027 }, ...PASTILLAS_2027.map(p => ({ ...p, lista: [p.cargo] }))];

    return (
        <div role="group" aria-label="Ver candidatos 2027 por cargo" className="flex flex-wrap items-center gap-2">
            <span className="text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mr-1">Ver:</span>
            {opciones.map(o => {
                const marcada = activa === o.clave;
                return (
                    <button
                        key={o.clave}
                        type="button"
                        aria-pressed={marcada}
                        onClick={() => onElegir(o.lista)}
                        className={`inline-flex items-center gap-1.5 min-h-[44px] px-4 rounded-full border-2 text-[14px] font-bold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)] focus-visible:ring-offset-2 ${
                            marcada ? 'bg-[var(--color-primary)] border-[var(--color-primary)] text-white' : 'bg-white border-[var(--color-line-strong)] text-[var(--color-ink)] hover:border-[var(--color-primary)]'
                        }`}
                    >
                        {marcada && <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>}
                        {o.etiqueta}
                    </button>
                );
            })}
        </div>
    );
}
