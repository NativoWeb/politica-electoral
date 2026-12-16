import { ArrowPathIcon, CheckCircleIcon, ClockIcon, StarIcon, XCircleIcon } from '@heroicons/react/24/solid';
import { ESTADO_CLASES, ESTADO_ETIQUETA } from '@/lib/ayudas';

const ICONOS = { solicitada: ClockIcon, en_tramite: ArrowPathIcon, realizada: CheckCircleIcon, no_concedida: XCircleIcon };

// Estado with icon and text: color is never the only signal.
export default function EstadoChip({ estado, etiqueta, numero, className = '' }) {
    const codigo = estado?.codigo ?? estado;
    const Icono = ICONOS[codigo] ?? ClockIcon;
    const texto = etiqueta ?? estado?.etiqueta ?? ESTADO_ETIQUETA[codigo] ?? codigo;
    return (
        <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[13px] font-bold whitespace-nowrap ${ESTADO_CLASES[codigo] ?? ESTADO_CLASES.solicitada} ${className}`}>
            <Icono className="w-4 h-4 shrink-0" aria-hidden="true" />
            {numero !== undefined && <span className="tabular-nums">{numero}</span>}
            <span>{texto}</span>
        </span>
    );
}

export function Prioritaria({ conTexto = false }) {
    return (
        <span className="inline-flex items-center gap-1 text-amber-800 font-bold text-[13px]" title="Ayuda prioritaria">
            <StarIcon className="w-4 h-4 text-amber-500" aria-hidden="true" />
            <span className={conTexto === true ? '' : conTexto === 'responsivo' ? 'lg:sr-only' : 'sr-only'}>Prioritaria</span>
        </span>
    );
}
