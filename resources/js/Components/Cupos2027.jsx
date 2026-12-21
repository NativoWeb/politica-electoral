import ProgressRing from '@/Components/ProgressRing';
import { PASTILLAS_2027, esProvisional, estadoCupos, lineasVisibles, pastillaActiva, textoAnillo } from '@/lib/vista2027';

const fmt = (n) => Number(n ?? 0).toLocaleString('es-CO');
// One row from md up (768 px): as many columns as cards, three at most.
const COLUMNAS = { 1: 'md:grid-cols-1', 2: 'md:grid-cols-2', 3: 'md:grid-cols-3' };
const plural = (n, uno, varios) => `${fmt(n)} ${n === 1 ? uno : varios}`;

const CHIPS = {
    faltan: { cls: 'bg-amber-100 text-amber-900', ring: '#B45309', icono: 'M12 8v4m0 4h.01M10.3 3.9L2.4 17.5A2 2 0 004.1 20.5h15.8a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z' },
    completo: { cls: 'bg-emerald-100 text-emerald-900', ring: '#15803D', icono: 'M5 13l4 4L19 7' },
    excede: { cls: 'bg-blue-100 text-blue-900', ring: '#003B71', icono: 'M12 4v16m8-8H4' },
    sinTope: { cls: 'bg-gray-100 text-gray-800', ring: '#003B71', icono: 'M5 12h14' },
    sinDato: { cls: 'bg-gray-100 text-gray-800', ring: '#6B7280', icono: 'M8.2 9a4 4 0 117.6 1.5c-.7 1.1-2.1 1.6-2.7 2.5M12 17h.01' },
    parcial: { cls: 'bg-gray-100 text-gray-800', ring: '#6B7280', icono: 'M17.7 16.7L13.4 20.9a2 2 0 01-2.8 0l-4.3-4.2a8 8 0 1111.4 0zM15 11a3 3 0 11-6 0 3 3 0 016 0z' },
};

function Chip({ tipo, children }) {
    const c = CHIPS[tipo];
    return (
        <span className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[12px] font-bold ${c.cls}`}>
            <svg className="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d={c.icono} /></svg>
            {children}
        </span>
    );
}

function TarjetaCupos({ linea, incompletos = 0, onElegir = null, soloEste = false }) {
    const pastilla = PASTILLAS_2027.find(p => p.clave === linea.clave);
    const est = estadoCupos(linea);
    const alcaldia = linea.clave === 'alcaldia';
    // The ámbito goes in small lowercase text: «(DEPARTAMENTO)» in capitals does not fit a narrow card.
    const etiqueta = <>{linea.etiqueta}{linea.ambito && <>{' '}<span className="normal-case tracking-normal text-[11px] font-semibold [overflow-wrap:anywhere]">({linea.ambito})</span></>}</>;
    const sinDato = est.tipo === 'sinDato';
    const parcial = est.tipo === 'parcial';
    const grande = sinDato ? 'Sin dato de cupos'
        : parcial ? `Tenemos ${fmt(linea.tenemos)} en tu territorio`
            : alcaldia ? `${linea.cupos === 1 ? 'Municipio' : 'Municipios'} con candidato: ${fmt(linea.tenemos)} de ${fmt(linea.cupos)}` : `Tenemos ${fmt(linea.tenemos)} de ${fmt(linea.cupos)}`;

    // Compact card (the three of a row must fit a tablet beside the side menu): ring and name/chip on top, the big sentence
    // with a fluid size under them, then the thin bar.
    return (
        <li className={`relative bg-white rounded-xl border p-2.5 md:p-3 flex flex-col gap-1.5 md:gap-2 min-w-0 ${soloEste ? 'border-[var(--color-primary)] ring-1 ring-[var(--color-primary)]' : 'border-[var(--color-line)]'} ${onElegir && pastilla ? 'hover:border-[var(--color-primary)]' : ''}`} data-linea={linea.clave}>
            {onElegir && pastilla && (
                <button
                    type="button"
                    onClick={() => onElegir([pastilla.cargo])}
                    aria-pressed={soloEste}
                    aria-label={`Ver solo candidatos de ${pastilla.etiqueta}`}
                    className="absolute inset-0 z-10 rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)] focus-visible:ring-offset-2"
                />
            )}
            <div className="flex items-center gap-3">
                {!sinDato && (
                    <div role="img" aria-label={textoAnillo(linea)} className="flex-shrink-0">
                        <ProgressRing value={parcial ? 100 : est.pct} size={52} stroke={5} textSize={14} color={CHIPS[est.tipo].ring} text={parcial ? fmt(linea.tenemos) : `${Math.round(est.pct)}%`} />
                    </div>
                )}
                <div className="min-w-0 flex flex-wrap items-center md:flex-col md:items-start gap-x-2 gap-y-1">
                    <h3 className="text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)] leading-tight [overflow-wrap:anywhere]">{etiqueta}</h3>
                    <Chip tipo={est.tipo}>{est.chip}</Chip>
                </div>
            </div>
            <div>
                <p className="text-[clamp(15px,1.8vw,17px)] font-extrabold text-[var(--color-ink)] leading-tight">{grande}</p>
                {alcaldia && !sinDato && linea.candidatos != null && <p className="text-[13px] text-[var(--color-ink-soft)]">{plural(linea.candidatos, 'candidato', 'candidatos')}</p>}
                {parcial && <p className="text-[13px] text-[var(--color-ink-soft)]">Cupos del departamento: {fmt(linea.cupos)}</p>}
                {sinDato && <p className="text-[13px] text-[var(--color-ink-soft)]">{plural(linea.tenemos, 'candidato', 'candidatos')}</p>}
            </div>
            {!sinDato && !parcial && (
                <div className="h-1.5 rounded-full bg-[var(--color-line)] overflow-hidden" aria-hidden="true">
                    <div className="h-full rounded-full motion-safe:transition-[width] motion-safe:duration-500" style={{ width: `${est.pct}%`, backgroundColor: CHIPS[est.tipo].ring }} />
                </div>
            )}
            {linea.sin_cupo_candidatos > 0 && (
                <p className="text-[12px] text-[var(--color-ink-soft)] leading-snug">
                    Además hay {plural(linea.sin_cupo_candidatos, 'candidato', 'candidatos')}{incompletos > 0 ? ` en ${plural(incompletos, 'municipio', 'municipios')}` : ''} sin dato de cupos (no se cuentan arriba).
                </p>
            )}
        </li>
    );
}

// «Cupos 2027» of the Mapa Político 2027 view: how many of the allowed cupos the grupo político already covers with
// candidates (resumen2027 of the server). Nothing is drawn without it. The note takes `fuente` as the server sends it.
export default function Cupos2027({ resumen, onElegirCargo = null, cargosActivos = [] }) {
    const activa = pastillaActiva(cargosActivos);
    if (!resumen) return null;
    // Only the lines of the selected cargos; the server always sends the five.
    const lineas = lineasVisibles(resumen.lineas ?? [], cargosActivos);
    const sinTope = lineas.filter(l => estadoCupos(l).tipo === 'sinTope');
    const conCupos = lineas.filter(l => estadoCupos(l).tipo !== 'sinTope');
    const vacio = lineas.length > 0 && lineas.every(l => !l.tenemos);
    // The server says it (`provisional`); without the flag (an older payload) it is read from the text of `fuente`.
    const provisional = resumen.provisional ?? esProvisional(resumen.fuente);
    const insignia = 'px-2 py-0.5 rounded-full border border-[var(--color-line-strong)] bg-white text-[11px] font-bold uppercase tracking-wide text-[var(--color-ink-soft)]';

    return (
        <section aria-label="Cupos 2027" className="bg-[var(--color-bg)] rounded-2xl border border-[var(--color-line)] p-3 md:p-4">
            <header>
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-[17px] md:text-[18px] font-extrabold text-[var(--color-primary)]" style={{ fontFamily: 'var(--font-heading)' }}>Cupos 2027 · {resumen.alcance?.nombre}</h2>
                    {provisional && <span className={insignia}>Provisional</span>}
                    {resumen.provisional === false && <span className={insignia}>Oficial</span>}
                </div>
                <p className="hidden sm:block text-[13px] text-[var(--color-ink-soft)]">Cuántos de los cupos tenemos cubiertos con candidatos</p>
            </header>

            {vacio && <p role="status" className="mt-3 text-[14px] font-semibold text-[var(--color-ink-soft)]">Aún no hay candidatos 2027 en este territorio.</p>}

            {conCupos.length > 0 && (
                <ul className={`mt-2 grid grid-cols-1 ${COLUMNAS[Math.min(conCupos.length, 3)]} gap-2 md:gap-3`}>
                    {conCupos.map(l => <TarjetaCupos key={l.clave} linea={l} incompletos={resumen.incompletos} onElegir={onElegirCargo} soloEste={activa === l.clave} />)}
                </ul>
            )}

            {sinTope.length > 0 && (
                <ul className="mt-2 flex flex-wrap gap-x-5 gap-y-1" aria-label="Cargos sin tope">
                    {sinTope.map(l => (
                        <li key={l.clave} className="flex flex-wrap items-center gap-2 text-[14px] text-[var(--color-ink)]">
                            <span className="font-bold">{l.etiqueta}:</span>
                            <span>{plural(l.tenemos, 'candidato', 'candidatos')}</span>
                            <Chip tipo="sinTope">Sin tope definido</Chip>
                        </li>
                    ))}
                </ul>
            )}

            <p className="mt-2 text-[12px] text-[var(--color-ink-soft)] leading-snug">
                {resumen.fuente}. Se actualiza con los candidatos 2027 y los filtros de territorio.
                {resumen.incompletos > 0 && lineas.some(l => l.clave === 'alcaldia' || l.clave === 'concejo') && ` ${plural(resumen.incompletos, 'municipio sin dato de cupos', 'municipios sin dato de cupos')}.`}
            </p>
        </section>
    );
}
