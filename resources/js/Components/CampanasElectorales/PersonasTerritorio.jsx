import { useEffect, useId, useRef, useState } from 'react';
import { useEsMovil } from '@/lib/useMediaQuery';
import { Boton, Chip, Girando, IconoBuscar, focoCls } from '@/Components/CampanasElectorales/ui';
import { TIPO_COLORS } from '@/lib/mapaPoliticoConstants';
import {
    DESCRIPCION_MAX, ESTADOS_CONFIRMACION, TIPOS_PERSONA, guardarConfirmacion, mensajeConfirmacion, mensajeTablero, numero, textoConfirmo,
    textoFecha, verHistorialPersona, verPersonas,
} from '@/lib/campanas';

const ESPERA_BUSQUEDA = 350;

const iniciales = (nombre) => (nombre || '?').split(/\s+/).filter(Boolean).map(w => w[0]).join('').slice(0, 2).toUpperCase();

// The star of the Mapa Político, read only here: it is changed from the ficha or the Mapa Político.
function Estrella() {
    return (
        <span role="img" aria-label="Destacado" title="Destacado" className="flex-shrink-0">
            <svg aria-hidden="true" className="w-4 h-4 text-amber-400" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></svg>
        </span>
    );
}

// The WhatsApp button of the Mapa Político table (Colombian numbers: 57 + the number).
function WhatsApp({ numero: tel, nombre, grande = false }) {
    const digitos = tel.replace(/\D/g, '').replace(/^57(?=\d{10}$)/, '');
    if (digitos.length < 7) return null;
    return (
        <a
            href={`https://wa.me/57${digitos}`}
            target="_blank"
            rel="noopener noreferrer"
            aria-label={`WhatsApp a ${nombre}`}
            className={`${grande ? 'w-11 h-11' : 'w-6 h-6'} flex-shrink-0 inline-flex items-center justify-center rounded-full ${focoCls}`}
        >
            <span className={`${grande ? 'w-8 h-8' : 'w-6 h-6'} bg-[#25D366] rounded-full flex items-center justify-center`}>
                <svg aria-hidden="true" className="w-3.5 h-3.5 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z" /></svg>
            </span>
        </a>
    );
}

function Historial({ campanaId, persona }) {
    const [estado, setEstado] = useState({ cargando: true, error: '', cambios: [] });
    useEffect(() => {
        let vivo = true;
        verHistorialPersona(campanaId, persona.id).then(res => {
            if (!vivo) return;
            setEstado(res.ok ? { cargando: false, error: '', cambios: res.cambios } : { cargando: false, error: mensajeTablero(res, 'No pudimos cargar el historial.'), cambios: [] });
        });
        return () => { vivo = false; };
    }, [campanaId, persona.id, persona.version]);

    if (estado.cargando) return <p className="flex items-center gap-2 text-[13px] text-ink-soft"><Girando className="w-4 h-4" />Cargando historial…</p>;
    if (estado.error) return <p role="alert" className="text-[13px] text-danger">{estado.error}</p>;
    if (!estado.cambios.length) return <p className="text-[13px] text-ink-soft">Sin cambios en esta campaña.</p>;
    return (
        <ul className="space-y-1 text-[13px] text-ink">
            {estado.cambios.map(c => {
                const partes = [];
                if (c.antes.confirmado !== c.despues.confirmado) partes.push(c.despues.confirmado ? 'marcó Confirmado' : 'quitó Confirmado');
                if (c.antes.descripcion !== c.despues.descripcion) partes.push(c.despues.descripcion ? `descripción: «${c.despues.descripcion}»` : 'borró la descripción');
                return <li key={c.id}><span className="text-ink-soft tabular-nums">{textoFecha(c.fecha)}</span> · {c.usuario || 'Alguien'} {partes.join(' y ')}</li>;
            })}
        </ul>
    );
}

const COLUMNAS = ['Nombre', 'Municipio', 'Barrio/Vereda', 'Tipo', 'Cargo', 'Partido', 'Teléfono', 'Nota'];

// One person: the box, the description (saved on leaving the field or with Enter) and who confirmed.
function FilaPersona({ campanaId, persona, movil, puedeConfirmar, onCambio, onAbrirFicha, onConflicto }) {
    const id = useId();
    const [p, setP] = useState(persona);
    const [descripcion, setDescripcion] = useState(persona.descripcion);
    const [casilla, setCasilla] = useState(persona.confirmado);
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState('');
    const [verHistorial, setVerHistorial] = useState(false);
    const [plegado, setPlegado] = useState(true);
    const guardandoRef = useRef(false);
    // The last saved row (its version is what the next PUT sends) and what was asked while a save was running.
    const guardada = useRef(persona);
    const pendiente = useRef(null);

    useEffect(() => {
        guardada.current = persona;
        setP(persona);
        setDescripcion(persona.descripcion);
        setCasilla(persona.confirmado);
    }, [persona]);

    // One PUT at a time: a change asked meanwhile (the box clicked right after writing the description) waits and goes
    // next with the new version, instead of being lost or answered with a 409.
    const guardar = async (cambios) => {
        if (guardandoRef.current) {
            pendiente.current = { ...pendiente.current, ...cambios };
            return;
        }
        guardandoRef.current = true;
        setGuardando(true);
        setError('');
        let enviar = cambios;
        while (enviar) {
            const base = guardada.current;
            const res = await guardarConfirmacion(campanaId, base.id, enviar, base.version);
            if (!res.ok) {
                pendiente.current = null;
                setCasilla(base.confirmado);
                setDescripcion(base.descripcion);
                setError(mensajeConfirmacion(res));
                if (res.status === 409) onConflicto();
                break;
            }
            const { confirmado, descripcion: d, confirmadoPor, confirmadoAt, version } = res.persona;
            const nueva = { ...base, confirmado, descripcion: d, confirmadoPor, confirmadoAt, version };
            onCambio(base, nueva, res.conteos);
            guardada.current = nueva;
            setP(nueva);
            enviar = pendiente.current;
            pendiente.current = null;
            if (!enviar || !('descripcion' in enviar)) setDescripcion(d);
            if (!enviar || !('confirmado' in enviar)) setCasilla(confirmado);
        }
        guardandoRef.current = false;
        setGuardando(false);
    };

    const alMarcar = () => {
        const marcado = !casilla;
        setCasilla(marcado);
        guardar({ confirmado: marcado });
    };

    const guardarDescripcion = () => {
        const limpia = descripcion.trim().replace(/\s+/g, ' ');
        if (limpia === (pendiente.current?.descripcion ?? guardada.current.descripcion)) return;
        guardar({ descripcion: limpia || null });
    };

    const confirmo = textoConfirmo(p);

    const casillaCtl = (
        <label htmlFor={`${id}-c`} className="flex-shrink-0 w-11 h-11 lg:w-8 lg:h-8 inline-flex items-center justify-center cursor-pointer">
            <input
                id={`${id}-c`}
                type="checkbox"
                checked={casilla}
                disabled={!puedeConfirmar}
                onChange={alMarcar}
                aria-describedby={confirmo ? `${id}-q` : undefined}
                className="w-6 h-6 lg:w-5 lg:h-5 rounded border-line-strong text-primary accent-[#003B71] disabled:opacity-50 cursor-pointer disabled:cursor-not-allowed"
            />
            <span className="sr-only">Confirmado: {p.nombre}</span>
        </label>
    );
    const nombreCtl = (
        <button type="button" onClick={() => onAbrirFicha(p.id)} className={`text-left font-bold text-primary uppercase hover:underline underline-offset-2 break-words rounded-sm ${focoCls}`}>
            {p.nombre}
        </button>
    );
    const estrella = p.destacado && <Estrella />;
    const chipLider = p.esLider && <span className="inline-flex px-1.5 py-0.5 rounded border border-primary bg-white text-[10px] font-bold uppercase tracking-wide text-primary">Líder</span>;
    const chipTipo = p.tipo && <span className={`inline-flex px-2 py-0.5 rounded text-[10px] font-bold ${TIPO_COLORS[p.tipo] ?? 'bg-gray-100 text-gray-600'}`}>{p.tipo}</span>;
    const telefono = p.celular
        ? <a href={`tel:${p.celular.replace(/[^\d+]/g, '')}`} className={`font-semibold text-primary tabular-nums rounded-sm hover:underline underline-offset-2 ${focoCls}`}>{p.celular}</a>
        : <span className="text-ink-soft">Sin celular</span>;
    const campoDescripcion = (
        <>
            <label htmlFor={`${id}-d`} className="sr-only">Descripción de {p.nombre}</label>
            <input
                id={`${id}-d`}
                type="text"
                value={descripcion}
                maxLength={DESCRIPCION_MAX}
                disabled={!puedeConfirmar}
                placeholder={puedeConfirmar ? 'Nota…' : ''}
                onChange={e => setDescripcion(e.target.value)}
                onBlur={guardarDescripcion}
                onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); guardarDescripcion(); } }}
                className={`w-full min-h-11 lg:min-h-8 px-2.5 text-[13px] text-ink rounded-md border border-line-strong bg-white disabled:bg-bg disabled:text-ink-soft ${focoCls}`}
            />
        </>
    );
    const estadoGuardado = (
        <>
            {guardando && <span className="inline-flex items-center gap-1"><Girando className="w-3 h-3" />Guardando…</span>}
            {!guardando && confirmo && <span id={`${id}-q`}>{confirmo}</span>}
        </>
    );
    const avisoError = error ? <p role="alert" className="mt-0.5 text-[13px] font-semibold text-danger">{error}</p> : null;

    // Phone: a card like the Mapa Político's (initials, name, municipio · partido), with the box, the phone with its
    // WhatsApp, and «Nota/Historial», which unfolds the description and the history.
    if (movil) {
        const lugar = [p.barrio, p.puesto].filter(Boolean).join(' · ');
        return (
            <li data-persona={p.id} className="py-2">
                <div className="flex items-center gap-2 min-w-0">
                    {casillaCtl}
                    <span aria-hidden="true" className="w-9 h-9 rounded-full bg-primary text-white text-[12px] font-bold flex items-center justify-center flex-shrink-0">{iniciales(p.nombre)}</span>
                    <div className="min-w-0 flex-1">
                        <p className="flex items-center gap-1.5 min-w-0 text-[14px]">
                            {estrella}
                            <span className="min-w-0 truncate">{nombreCtl}</span>
                            {chipLider}
                        </p>
                        <p data-linea="lugar" className="text-[12px] text-ink-soft truncate">
                            {[p.municipio, p.partido].filter(Boolean).join(' · ') || (p.cedula ? `C.C. ${p.cedula}` : '')}
                        </p>
                        <p data-linea="contacto" className="text-[13px] text-ink truncate">{telefono}{lugar && <span className="text-ink-soft"> · {lugar}</span>}</p>
                    </div>
                    {p.celular && <WhatsApp numero={p.celular} nombre={p.nombre} grande />}
                </div>
                <div className="pl-24 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[12px] text-ink-soft">
                    {chipTipo}
                    {p.cargo && <span>{p.cargo}</span>}
                    {estadoGuardado}
                    {p.descripcion && plegado && <span className="min-w-0 max-w-full truncate text-ink">«{p.descripcion}»</span>}
                    <button type="button" onClick={() => setPlegado(v => !v)} aria-expanded={!plegado} className={`min-h-11 px-1 underline underline-offset-2 rounded-sm ${focoCls}`}>
                        {plegado ? 'Nota/Historial' : 'Ocultar nota'}
                    </button>
                </div>
                {avisoError && <div className="pl-24">{avisoError}</div>}
                {!plegado && (
                    <div className="pl-24 mt-1 space-y-1">
                        {campoDescripcion}
                        <div className="p-2 rounded-md bg-bg"><Historial campanaId={campanaId} persona={p} /></div>
                    </div>
                )}
            </li>
        );
    }

    // Desktop: a row of the Mapa Político table plus the campaign's columns (Confirmado, Nota).
    const celda = 'px-3 py-2 align-top';
    return (
        <tr data-persona={p.id} className={`border-b border-line last:border-0 hover:bg-blue-50/50 transition-colors ${casilla ? 'bg-good-light/40' : ''}`}>
            <td className="pl-2 pr-1 py-1 align-top">{casillaCtl}</td>
            <td className={`${celda} min-w-[220px]`}>
                <div className="flex items-center gap-1.5 min-h-8">
                    {estrella}
                    {nombreCtl}
                    {chipLider}
                </div>
                {p.cedula && <p className="text-[11px] text-ink-soft tabular-nums">C.C. {p.cedula}</p>}
            </td>
            <td className={`${celda} text-ink-soft`}>{p.municipio || '—'}</td>
            <td className={`${celda} text-ink-soft text-[12px]`}>
                {p.barrio || '—'}
                {p.puesto && <p className="text-[11px] text-ink-soft">{p.puesto}</p>}
            </td>
            <td className={celda}>{chipTipo || '—'}</td>
            <td className={`${celda} text-ink-soft text-[12px]`}>{p.cargo || '—'}</td>
            <td className={`${celda} text-ink-soft`}>{p.partido || '—'}</td>
            <td className={`${celda} whitespace-nowrap`}>
                <span className="inline-flex items-center gap-1.5 min-h-8 text-[12px]">{telefono}{p.celular && <WhatsApp numero={p.celular} nombre={p.nombre} />}</span>
            </td>
            <td className={`${celda} min-w-[220px]`}>
                {campoDescripcion}
                <p className="mt-0.5 flex flex-wrap items-center gap-x-2 text-[12px] text-ink-soft">
                    {estadoGuardado}
                    <button type="button" onClick={() => setVerHistorial(v => !v)} aria-expanded={verHistorial} className={`min-h-8 underline underline-offset-2 rounded-sm ${focoCls}`}>
                        {verHistorial ? 'Ocultar historial' : 'Historial'}
                    </button>
                </p>
                {avisoError}
                {verHistorial && <div className="mt-1 p-2 rounded-md bg-bg"><Historial campanaId={campanaId} persona={p} /></div>}
            </td>
        </tr>
    );
}

// The people of one territory of the board (ADR-F7): filters, search, 25 per page and the «Confirmado» box.
// filtros: {tipo, estado, sinComuna, q, p}, kept by the page in the URL.
export default function PersonasTerritorio({ campanaId, territorio, conComunas = false, filtros, onFiltros, puedeConfirmar, recarga = 0, onCambio, onAbrirFicha }) {
    const [texto, setTexto] = useState(filtros.q);
    const [estado, setEstado] = useState({ cargando: true, error: '', personas: [], total: 0, porPagina: 25, puedeConfirmar: false });
    const [conflictos, setConflictos] = useState(0);
    const movil = useEsMovil();

    useEffect(() => {
        if (texto === filtros.q) return undefined;
        const t = setTimeout(() => onFiltros({ q: texto, p: 1 }), ESPERA_BUSQUEDA);
        return () => clearTimeout(t);
    }, [texto, filtros.q, onFiltros]);

    useEffect(() => {
        const ctrl = new AbortController();
        setEstado(e => ({ ...e, cargando: true, error: '' }));
        verPersonas(campanaId, territorio.id, filtros, { signal: ctrl.signal }).then(res => {
            if (ctrl.signal.aborted) return;
            if (res.ok && res.pagina !== filtros.p) onFiltros({ p: res.pagina });
            setEstado(res.ok
                ? { cargando: false, error: '', personas: res.personas, total: res.total, porPagina: res.porPagina, puedeConfirmar: res.puedeConfirmar }
                : { cargando: false, error: res.status === 404 ? 'Este territorio ya no está en tu tablero.' : mensajeTablero(res, 'No pudimos cargar las personas.'), personas: [], total: 0, porPagina: 25, puedeConfirmar: false });
        }).catch(() => { /* aborted */ });
        return () => ctrl.abort();
    }, [campanaId, territorio.id, filtros.tipo, filtros.estado, filtros.sinComuna, filtros.q, filtros.p, recarga, conflictos]);

    const paginas = Math.max(1, Math.ceil(estado.total / estado.porPagina));
    const confirma = puedeConfirmar && estado.puedeConfirmar;
    const filas = estado.personas.map(p => (
        <FilaPersona
            key={p.id}
            campanaId={campanaId}
            persona={p}
            movil={movil}
            puedeConfirmar={confirma}
            onCambio={onCambio}
            onAbrirFicha={onAbrirFicha}
            onConflicto={() => setConflictos(n => n + 1)}
        />
    ));

    return (
        <div id={`personas-${territorio.id}`} className="scroll-mt-4 p-3 sm:p-4 rounded-md border border-line bg-bg/60">
            <div className="flex flex-col xl:flex-row xl:items-center gap-2 xl:gap-3">
                <div role="group" aria-label="Tipo de persona" className="flex flex-wrap gap-1.5">
                    {TIPOS_PERSONA.map(o => <Chip key={o.clave || 'todos'} activo={filtros.tipo === o.clave} onClick={() => onFiltros({ tipo: o.clave, p: 1 })}>{o.etiqueta}</Chip>)}
                </div>
                <div role="group" aria-label="Confirmación" className="flex flex-wrap gap-1.5">
                    {ESTADOS_CONFIRMACION.map(o => <Chip key={o.clave || 'todos'} activo={filtros.estado === o.clave} onClick={() => onFiltros({ estado: o.clave, p: 1 })}>{o.etiqueta}</Chip>)}
                    {conComunas && <Chip activo={filtros.sinComuna} onClick={() => onFiltros({ sinComuna: !filtros.sinComuna, p: 1 })}>Sin comuna</Chip>}
                </div>
                <div className="relative flex-1 min-w-0 xl:max-w-xs">
                    <IconoBuscar className="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-ink-soft pointer-events-none" />
                    <label htmlFor={`buscar-${territorio.id}`} className="sr-only">Buscar por nombre o cédula en {territorio.nombre}</label>
                    <input
                        id={`buscar-${territorio.id}`}
                        type="search"
                        value={texto}
                        maxLength={100}
                        onChange={e => setTexto(e.target.value)}
                        placeholder="Nombre o cédula…"
                        className={`w-full min-h-11 sm:min-h-9 pl-8 pr-3 text-sm text-ink rounded-md border border-line-strong bg-white ${focoCls}`}
                    />
                </div>
                <p className="text-[13px] text-ink-soft tabular-nums xl:ml-auto" role="status">
                    {estado.cargando ? 'Cargando…' : `${numero(estado.total)} ${estado.total === 1 ? 'persona' : 'personas'}`}
                </p>
            </div>
            {!confirma && !estado.cargando && !estado.error && (
                <p className="mt-2 text-[13px] text-ink-soft">Solo consulta: no puedes marcar confirmaciones en esta campaña.</p>
            )}

            {estado.error && (
                <div role="alert" className="mt-3 flex flex-wrap items-center gap-2 text-sm text-ink">
                    {estado.error}
                    <Boton variante="secundario" onClick={() => setConflictos(n => n + 1)}>Reintentar</Boton>
                </div>
            )}
            {!estado.error && !estado.cargando && estado.personas.length === 0 && (
                <p className="mt-3 text-sm text-ink-soft">No hay personas con estos filtros.</p>
            )}
            {estado.personas.length > 0 && movil && (
                <ul aria-label={`Personas de ${territorio.nombre}`} aria-busy={estado.cargando || undefined} className={`mt-2 divide-y divide-line ${estado.cargando ? 'opacity-60' : ''}`}>
                    {filas}
                </ul>
            )}
            {estado.personas.length > 0 && !movil && (
                <div className={`mt-3 overflow-x-auto rounded-md border border-line bg-white ${estado.cargando ? 'opacity-60' : ''}`}>
                    <table aria-label={`Personas de ${territorio.nombre}`} aria-busy={estado.cargando || undefined} className="w-full text-[13px]">
                        <thead className="bg-[var(--color-primary)] text-white">
                            <tr>
                                <th scope="col" className="pl-2 pr-1 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider"><span className="sr-only">Confirmado</span><span aria-hidden="true">Conf.</span></th>
                                {COLUMNAS.map(c => <th key={c} scope="col" className="px-3 py-2.5 text-left text-[10px] font-bold uppercase tracking-wider">{c}</th>)}
                            </tr>
                        </thead>
                        <tbody>{filas}</tbody>
                    </table>
                </div>
            )}

            {paginas > 1 && (
                <nav aria-label="Páginas" className="mt-3 flex items-center justify-between gap-2">
                    <Boton variante="secundario" disabled={filtros.p <= 1 || estado.cargando} onClick={() => onFiltros({ p: filtros.p - 1 })}>Anterior</Boton>
                    <span className="text-[13px] text-ink-soft tabular-nums">Página {numero(filtros.p)} de {numero(paginas)}</span>
                    <Boton variante="secundario" disabled={filtros.p >= paginas || estado.cargando} onClick={() => onFiltros({ p: filtros.p + 1 })}>Siguiente</Boton>
                </nav>
            )}
        </div>
    );
}
