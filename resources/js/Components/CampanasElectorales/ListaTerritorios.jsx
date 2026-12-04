import { useMemo, useState } from 'react';
import { Chip, IconoBuscar, IconoChevron, Muestra, focoCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';
import { ORDENES, colorDe, numero, ordenarTerritorios, pinturaDe, sinTildes } from '@/lib/campanas';

// From this many rows the list offers a search box (a departmental campaign has 87 municipios).
const BUSCAR_DESDE = 8;

export const idFila = (id) => `territorio-${id}`;

function Fila({ t, etiqueta, nota, medida, elegido, abierto, puedeVerPersonas, onElegir, children }) {
    const pintura = pinturaDe(t, medida);
    return (
        <li id={idFila(t.id)} data-territorio={t.id} className="scroll-mt-4">
            <button
                type="button"
                onClick={() => onElegir(t)}
                aria-current={elegido ? 'true' : undefined}
                aria-expanded={puedeVerPersonas ? abierto : undefined}
                aria-controls={puedeVerPersonas && abierto ? `personas-${t.id}` : undefined}
                className={`w-full min-h-11 sm:min-h-10 flex items-center gap-2.5 px-2.5 py-1.5 rounded-md text-left transition-colors duration-150 ${focoCls} ${
                    elegido ? 'bg-primary/10 ring-1 ring-inset ring-primary' : 'hover:bg-bg'
                }`}
            >
                <Muestra clase={pintura.clase} color={colorDe(pintura)} borde={pintura.borde} className="w-3.5 h-3.5" />
                <span className="flex-1 min-w-0">
                    <span className={`block text-sm break-words ${elegido ? 'font-bold text-primary' : 'font-semibold text-ink'}`}>{etiqueta ?? t.nombre}</span>
                    {nota && <span className="block text-xs text-ink-soft">{nota}</span>}
                </span>
                {puedeVerPersonas && <IconoChevron className={`w-4 h-4 flex-shrink-0 text-ink-soft transition-transform duration-200 ${abierto ? 'rotate-180' : '-rotate-90'}`} />}
            </button>
            {children}
        </li>
    );
}

/**
 * The territories beside the map, by name only: choosing one fills the cards above the map, outlines it on the map
 * and opens its people (renderPersonas, under the row on a phone; on a desktop the page puts them under the map and
 * the row offers to go there). todo: the municipio itself («Todo Bucaramanga», with its fichas without comuna).
 */
export default function ListaTerritorios({
    territorios, todo = null, titulo, accion = null, medida, elegidoId = null, abiertoId = null, puedeVerPersonas = false, onElegir,
    renderPersonas = null, irAPersonas = null,
}) {
    const [orden, setOrden] = useState('falta');
    const [q, setQ] = useState('');
    const ordenadas = useMemo(() => ordenarTerritorios(territorios, orden), [territorios, orden]);
    const buscado = sinTildes(q.trim()).toLowerCase();
    // The chosen territory never hides behind the search.
    const filas = buscado ? ordenadas.filter(t => t.id === elegidoId || sinTildes(t.nombre).toLowerCase().includes(buscado)) : ordenadas;

    const debajo = (t) => {
        if (!puedeVerPersonas || abiertoId !== t.id) return null;
        if (renderPersonas) return <div className="mt-1 mb-2">{renderPersonas(t)}</div>;
        if (irAPersonas) {
            return (
                <button type="button" onClick={() => irAPersonas(t)} className={`ml-8 mb-1 min-h-8 inline-flex items-center gap-1 text-[13px] font-semibold text-primary underline underline-offset-4 rounded-sm ${focoCls}`}>
                    Ir a sus personas, debajo del mapa
                </button>
            );
        }
        return null;
    };
    const fila = (t, extra = {}) => (
        <Fila key={t.id} t={t} medida={medida} elegido={elegidoId === t.id} abierto={abiertoId === t.id} puedeVerPersonas={puedeVerPersonas} onElegir={onElegir} {...extra}>
            {debajo(t)}
        </Fila>
    );

    return (
        <section aria-labelledby="titulo-lista" className="bg-panel border border-line rounded-lg p-3 lg:p-4 flex flex-col lg:max-h-[640px]">
            <h2 id="titulo-lista" className={tituloSeccionCls}>{titulo} <span className="font-normal text-ink-soft">({numero(ordenadas.length)})</span></h2>
            {accion && <div className="mt-2">{accion}</div>}
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <div role="group" aria-labelledby="ordenar-por" className="flex flex-wrap items-center gap-1.5">
                    <span id="ordenar-por" className="text-[13px] text-ink-soft mr-0.5">Ordenar:</span>
                    {ORDENES.map(o => <Chip key={o.clave} activo={orden === o.clave} onClick={() => setOrden(o.clave)}>{o.etiqueta}</Chip>)}
                </div>
                {ordenadas.length >= BUSCAR_DESDE && (
                    <div className="relative w-full">
                        <IconoBuscar className="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-ink-soft pointer-events-none" />
                        <label htmlFor="buscar-territorio" className="sr-only">Buscar territorio</label>
                        <input
                            id="buscar-territorio"
                            type="search"
                            value={q}
                            maxLength={60}
                            onChange={e => setQ(e.target.value)}
                            placeholder="Buscar territorio…"
                            className={`w-full min-h-11 sm:min-h-9 pl-8 pr-3 text-sm text-ink rounded-md border border-line-strong bg-white ${focoCls}`}
                        />
                    </div>
                )}
            </div>
            <ul aria-label={titulo} className="mt-2 -mx-1 px-1 space-y-0.5 lg:overflow-y-auto lg:min-h-0">
                {todo && fila(todo, { etiqueta: `Todo ${todo.nombre}`, nota: 'También las fichas sin comuna' })}
                {filas.map(t => fila(t))}
            </ul>
            {filas.length === 0 && <p className="mt-2 text-sm text-ink-soft">{buscado ? 'Ningún territorio con ese nombre.' : 'No hay territorios para mostrar.'}</p>}
        </section>
    );
}
