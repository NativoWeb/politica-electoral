import { AVISO_SOLO_LECTURA_ALCANCE } from '@/lib/alcancePolitico';

// The mark of a row that shows in a list only through its alcance político, with the municipio it belongs to.
export default function AlcanceBadge({ origen = '', className = '' }) {
    return (
        <span
            className={`inline-flex flex-wrap items-center gap-x-1.5 gap-y-0.5 ${className}`}
            title={origen ? `Aparece aquí por su alcance político. Su municipio de origen es ${origen}.` : 'Aparece aquí por su alcance político.'}
        >
            <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-violet-100 text-violet-900 text-[11px] font-bold leading-tight whitespace-nowrap">
                <svg className="w-3 h-3 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0zM15 11a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                Alcance político
            </span>
            {origen && <span className="text-[11px] text-[var(--color-ink-soft)]">de {origen}</span>}
        </span>
    );
}

// The ficha opened through its alcance: shown, never edited (same look as the other read-only notices).
export function ViaAlcanceNotice({ className = '' }) {
    return (
        <div role="note" className={`flex items-start gap-3 px-4 py-3 rounded-xl bg-violet-50 border border-violet-200 text-[14px] font-semibold text-violet-900 ${className}`}>
            <svg className="w-5 h-5 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
            <span>{AVISO_SOLO_LECTURA_ALCANCE}</span>
        </div>
    );
}
