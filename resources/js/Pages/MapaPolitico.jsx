import AppLayout from '@/Layouts/AppLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { useState, useMemo, useEffect, useCallback, useRef } from 'react';
import { downloadMunicipio, downloadProvincia, isDownloaded, getAllOfflineData } from '@/lib/offlineDb';
import { fmt, partyLogo, partyColor, partyKey } from '@/lib/electoral';
import { apiFetch } from '@/lib/api';
import { CARGOS_DISPONIBLES, AREA_METROPOLITANA, ASISTENTES_EVENTO_LABEL, TIPO_COLORS, VOTANTES_LABEL, coversAllTipos, tipoOptionsFor, inAreaMetropolitana, municipioLabel } from '@/lib/mapaPoliticoConstants';
import { cedulaMatches, searchedCedula } from '@/lib/cedulaSearch';
import { appendNew, mergeSectionRows, nextOffset, remainingInSection, sectionQuery } from '@/lib/mapaPoliticoPaging';
import SectionLoadMore from '@/Components/SectionLoadMore';
import { canSeeEventAttendees } from '@/lib/eventosIntegracion';
import PersonaPanel from '@/Components/PersonaPanel';
import CrearLiderModal from '@/Components/CrearLiderModal';
import SearchableDropdown from '@/Components/SearchableDropdown';
import CampaignChip from '@/Components/CampaignChip';
import AlcanceBadge from '@/Components/AlcanceBadge';
import { MODOS_ALCANCE, conteoPorOrigen, esModoAlcance, etiquetaModoAlcance, textoPorAlcance } from '@/lib/alcancePolitico';
import { useCampaign, useCreateBlocked } from '@/lib/campaign';
import { esVista2027, RUTA_MAPA, URL_VISTA_2027 } from '@/lib/vista2027';
import Cupos2027 from '@/Components/Cupos2027';
import Pastillas2027 from '@/Components/Pastillas2027';
import MunicipioBuscador from '@/Components/MunicipioBuscador';

const TIPO_ICONS = {
    'Alcaldía': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" /></svg>
    ),
    'Concejo': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
    ),
    'Líderes': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z" /></svg>
    ),
    'Nuevos Líderes': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" /></svg>
    ),
    [VOTANTES_LABEL]: (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" /></svg>
    ),
    'Directorio Municipal': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" /></svg>
    ),
    'Senado': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M3 21h18M3 10h18M3 7l9-4 9 4M4 10h16v11H4V10z" /></svg>
    ),
    'Cámara': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M8 14v3m4-3v3m4-3v3M3 21h18M3 10h18M3 7l9-4 9 4" /></svg>
    ),
    'Asamblea': (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
    ),
    [ASISTENTES_EVENTO_LABEL]: (
        <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
    ),
};

const SECTION_ORDER = ['Alcaldía', 'Concejo', 'Líderes', 'Nuevos Líderes', VOTANTES_LABEL, 'Senado', 'Cámara', 'Asamblea', ASISTENTES_EVENTO_LABEL];
// People, not candidates: a flat list instead of party accordions.
const FLAT_SECTIONS = ['Líderes', 'Nuevos Líderes', VOTANTES_LABEL, ASISTENTES_EVENTO_LABEL];

/* ── Acordeón por Partido (estilo Registraduría) ── */
function PartyAccordion({ partyName, rows, index, onSelectPerson, partyTotal, defaultOpen = false }) {
    const [open, setOpen] = useState(defaultOpen);
    const logo = partyLogo(partyName);
    const color = partyColor(partyName, index);
    const totalVotos = partyTotal ? partyTotal.votos : rows.reduce((sum, r) => sum + (r.votos || 0), 0);
    const listaVotos = partyTotal?.lista || 0;
    const electos = rows.filter(r => r.outcome === 'elected' || (r.cargo && r.cargo.includes('Electo')));
    const porAlcance = rows.filter(r => r.por_alcance).length;

    return (
        <div className="border border-[var(--color-line)] rounded-xl overflow-hidden mb-2">
            <button
                onClick={() => setOpen(!open)}
                className="w-full flex items-center gap-3 px-4 py-3 hover:bg-gray-50 transition-colors"
            >
                {/* Color bar */}
                <div className="w-1 h-10 rounded-full flex-shrink-0" style={{ backgroundColor: color }} />

                {/* Logo */}
                {logo ? (
                    <img src={logo} alt="" className="w-8 h-8 object-contain flex-shrink-0" />
                ) : (
                    <div className="w-8 h-8 rounded-full flex-shrink-0 flex items-center justify-center text-white text-[10px] font-bold" style={{ backgroundColor: color }}>
                        {(partyName || '?').slice(0, 2).toUpperCase()}
                    </div>
                )}

                {/* Info */}
                <div className="flex-1 text-left">
                    <p className="text-[13px] font-bold text-[var(--color-ink)] uppercase">{partyName || 'Sin partido'}</p>
                    <p className="text-[11px] text-[var(--color-ink-faint)]">
                        {rows.length - porAlcance} {rows.length - porAlcance === 1 ? 'persona' : 'personas'}
                        {porAlcance > 0 && <span className="ml-1 text-violet-800 font-semibold">· {textoPorAlcance(porAlcance)}</span>}
                        {electos.length > 0 && <span className="ml-1 text-[var(--color-good)] font-bold">· {electos.length} electo{electos.length > 1 ? 's' : ''}</span>}
                    </p>
                </div>

                {/* Votos */}
                {totalVotos > 0 && (
                    <span className="text-[13px] font-bold text-[var(--color-ink)] font-[var(--font-mono)]">{fmt(totalVotos)} votos</span>
                )}

                {/* Arrow */}
                <svg className={`w-4 h-4 text-gray-400 transition-transform ${open ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
            </button>

            {open && (
                <div className="border-t border-[var(--color-line)] bg-gray-50/50">
                    {listaVotos > 0 && (
                        <div className="flex items-center gap-3 px-5 py-2.5 border-b border-[var(--color-line)] bg-white">
                            <span className="w-5 flex-shrink-0" />
                            <div className="w-1 h-6 rounded-full flex-shrink-0" style={{ backgroundColor: color }} />
                            <div className="flex-1 min-w-0">
                                <span className="text-[13px] font-extrabold text-[var(--color-ink)] uppercase">Lista</span>
                                <p className="text-[11px] text-[var(--color-ink-faint)]">Votos por el partido, sin marcar candidato</p>
                            </div>
                            <span className="text-[12px] font-bold text-[var(--color-ink)] font-[var(--font-mono)] flex-shrink-0">{fmt(listaVotos)}</span>
                        </div>
                    )}
                    {rows.map((row, i) => {
                        const isElecto = row.outcome === 'elected' || (row.cargo && row.cargo.includes('Electo'));
                        return (
                            <div
                                key={`${row.id}-${i}`}
                                onClick={() => onSelectPerson(row.id)}
                                className={`flex items-center gap-3 px-5 py-2.5 border-b border-[var(--color-line)] last:border-0 hover:bg-blue-50 cursor-pointer transition-colors ${isElecto ? 'bg-emerald-50/60' : ''}`}
                            >
                                <StarToggle id={row.id} initial={!!row.destacado} campaignId={row.campaign_id} porAlcance={!!row.por_alcance} />
                                <div className="w-1 h-6 rounded-full flex-shrink-0" style={{ backgroundColor: color, opacity: 0.4 }} />
                                <div className="flex-1 min-w-0">
                                    <div className="flex items-center gap-2">
                                        <span className="text-[13px] font-bold text-[var(--color-primary)] uppercase truncate">{row.nombre}</span>
                                        {isElecto && <span className="px-1.5 py-0.5 bg-[var(--color-good-light)] text-[var(--color-good)] text-[8px] font-bold uppercase rounded flex-shrink-0">Electo</span>}
                                        <CampaignChip campaignId={row.campaign_id} />
                                    </div>
                                    <p className="text-[11px] text-[var(--color-ink-faint)]">{row.municipio ?? ''} · {row.cargo ?? ''}</p>
                                    {row.por_alcance && <AlcanceBadge origen={row.municipio_origen ?? row.municipio} className="mt-0.5" />}
                                </div>
                                {row.telefono && <span className="text-[11px] text-[var(--color-primary)] font-semibold flex-shrink-0">{row.telefono}</span>}
                                {row.votos > 0 && <span className="text-[12px] font-bold text-[var(--color-ink)] font-[var(--font-mono)] flex-shrink-0">{fmt(row.votos)}</span>}
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

/* ── Sección colapsable (Alcaldía, Concejo, etc.) ── */
/* ── Toggle destacado helper ── */
function toggleDestacado(personId, currentValue, onDone) {
    apiFetch(`/mapa-politico/persona/${personId}`, {
        method: 'PUT',
        body: JSON.stringify({ destacado: !currentValue }),
    }).then(() => onDone && onDone()).catch(() => {});
}

/* ── Star toggle button (reusable) ── */
function StarToggle({ id, initial, campaignId, porAlcance = false }) {
    const [starred, setStarred] = useState(initial);
    const { isOther } = useCampaign();
    if (isOther(campaignId) || porAlcance) {
        return (
            <span
                className="flex-shrink-0"
                role="img"
                aria-label={starred ? 'Destacado (solo lectura)' : 'No destacado'}
                title={porAlcance ? 'Se ve por su alcance político: solo se puede consultar' : 'Solo su grupo político puede cambiar el destacado'}
            >
                <svg className={`w-5 h-5 ${starred ? 'text-amber-400' : 'text-gray-200'}`} fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></svg>
            </span>
        );
    }
    return (
        <button
            onClick={(e) => { e.stopPropagation(); const next = !starred; setStarred(next); toggleDestacado(id, starred); }}
            className="flex-shrink-0 active:scale-125 transition-transform"
            title={starred ? 'Quitar destacado' : 'Destacar'}
        >
            <svg className={`w-5 h-5 ${starred ? 'text-amber-400' : 'text-gray-300'}`} fill="currentColor" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></svg>
        </button>
    );
}

/* ── Flat person row — used on mobile for all types ── */
// Phones (< 600 px) have no side menu, so the 2027 view is reached from here: «Todo | 2027», a joined bar like «Ver».
function InterruptorVista({ es2027 }) {
    const opciones = [{ clave: 'todo', texto: 'Todo', url: RUTA_MAPA, activa: !es2027 }, { clave: '2027', texto: '2027', url: URL_VISTA_2027, activa: es2027 }];
    return (
        <div className="tablet:hidden bg-white px-4 py-2 border-b border-[var(--color-line)] flex items-center gap-3">
            <span aria-hidden="true" className="text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)]">Vista</span>
            <div role="group" aria-label="Vista" className="grid grid-cols-2 gap-px rounded-lg overflow-hidden border border-[var(--color-line-strong)] bg-[var(--color-line-strong)] flex-1 max-w-[240px]">
                {opciones.map(o => (
                    <button key={o.clave} type="button" aria-pressed={o.activa} onClick={() => { if (!o.activa) router.visit(o.url); }}
                        className={`inline-flex items-center justify-center gap-1.5 min-h-[44px] px-3 text-[15px] font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[var(--color-primary)] ${o.activa ? 'bg-[var(--color-primary)] text-white' : 'bg-white text-[var(--color-ink)] hover:bg-blue-50'}`}>
                        {o.activa && <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3} aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>}
                        {o.texto}
                    </button>
                ))}
            </div>
        </div>
    );
}

// «Ver más» of the 2027 view: one clear button under the list or table (the server pages each section by name, id).
function VerMas2027({ aprox = false, mostrados, faltan, cargando, fallo, onCargar }) {
    if (!faltan || faltan <= 0) return null;
    return (
        <div className="px-4 py-4 flex flex-col items-center gap-2 bg-white border-t border-[var(--color-line)]">
            <p role="status" className="text-[14px] font-semibold text-[var(--color-ink)]">
                {cargando ? 'Cargando más candidatos…' : `Mostrando ${fmt(mostrados)} de ${aprox ? 'hasta ' : ''}${fmt(mostrados + faltan)}`}
            </p>
            {fallo && <p role="alert" className="text-[14px] font-semibold text-red-700">No se pudieron cargar. Revise su conexión e intente otra vez.</p>}
            <button type="button" onClick={onCargar} disabled={cargando} className="w-full sm:w-auto min-h-[48px] px-6 rounded-lg bg-[var(--color-primary)] text-white text-[15px] font-bold disabled:opacity-60">
                {cargando ? 'Cargando…' : fallo ? 'Reintentar' : `Ver más (faltan ${fmt(faltan)})`}
            </button>
        </div>
    );
}

// 2027 view on a tablet or phone: one compact two-line row per person instead of the 8-column table (no sideways scroll).
function tiposCortos(tipo) {
    const lista = String(tipo ?? '').split(',').map(t => t.trim()).filter(Boolean);
    return { lista, visibles: lista.slice(0, 2), mas: Math.max(lista.length - 2, 0) };
}

function ListaCompacta2027({ data, onSelectPerson }) {
    return (
        <ul aria-label="Candidatos 2027" className="divide-y divide-[var(--color-line)] bg-white">
            {data.map((row, i) => {
                const t = tiposCortos(row.tipo_registro);
                const lugar = [row.municipio, row.barrio].filter(Boolean).join(' · ') || '—';
                const tel = row.telefono ? String(row.telefono).replace(/\D/g, '').replace(/^57/, '') : '';
                return (
                    <li key={`${row.id}-${i}`} className="flex items-center min-h-[52px] hover:bg-blue-50/50">
                        <div className="pl-2 flex-shrink-0"><StarToggle id={row.id} initial={!!row.destacado} campaignId={row.campaign_id} porAlcance={!!row.por_alcance} /></div>
                        <button type="button" onClick={() => onSelectPerson(row.id)} className="flex-1 min-w-0 text-left px-3 py-1.5 min-h-[52px]">
                            <span className="flex items-center gap-2 min-w-0">
                                <span className="font-bold text-[14px] text-[var(--color-primary)] uppercase truncate">{row.nombre}</span>
                                <CampaignChip campaignId={row.campaign_id} />
                            </span>
                            <span className="block text-[12px] text-[var(--color-ink-soft)] truncate">{lugar}</span>
                            <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5 mt-0.5 text-[12px] leading-tight text-[var(--color-ink-soft)]">
                                {row.cargo && <span className="px-1.5 py-0.5 rounded bg-blue-50 text-[var(--color-primary)] font-semibold">{row.cargo}</span>}
                                {row.partido && <span className="truncate max-w-[180px]">{row.partido}</span>}
                                {t.visibles.map(x => <span key={x} className={`px-1.5 py-0.5 rounded text-[10px] font-bold ${TIPO_COLORS[x] ?? 'bg-gray-100 text-gray-500'}`}>{x}</span>)}
                                {t.mas > 0 && <span title={t.lista.join(', ')} className="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 text-[10px] font-bold">+{t.mas}</span>}
                                {row.votos > 0 && <span className="font-bold">{fmt(row.votos)} votos</span>}
                            </span>
                        </button>
                        {tel && (
                            <a href={`https://wa.me/57${tel}`} target="_blank" rel="noopener" aria-label={`WhatsApp ${row.telefono}`} className="flex-shrink-0 min-w-[44px] min-h-[44px] mr-1 px-1 flex flex-col items-center justify-center text-[11px] font-semibold text-[var(--color-primary)]">
                                <span className="w-5 h-5 bg-[#25D366] rounded-full" aria-hidden="true" />
                                <span>{row.telefono}</span>
                            </a>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

function PersonRow({ row, onSelectPerson, color }) {
    const isElecto = row.outcome === 'elected' || (row.cargo && row.cargo.includes('Electo'));
    const initials = (row.nombre || '?').split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase();

    return (
        <div
            onClick={() => onSelectPerson(row.id)}
            className={`flex items-center gap-3 px-4 py-3.5 border-b border-gray-100 last:border-0 active:bg-blue-50 cursor-pointer transition-colors ${isElecto ? 'bg-emerald-50/40' : ''}`}
        >
            <StarToggle id={row.id} initial={!!row.destacado} campaignId={row.campaign_id} porAlcance={!!row.por_alcance} />

            {/* Avatar */}
            <div
                className="w-10 h-10 rounded-full flex items-center justify-center text-[12px] font-bold flex-shrink-0 text-white"
                style={{ backgroundColor: color || 'var(--color-primary)' }}
            >
                {initials}
            </div>

            {/* Info */}
            <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2">
                    <span className="text-[14px] font-bold text-[var(--color-ink)] uppercase truncate">{row.nombre}</span>
                    {isElecto && <span className="px-1.5 py-0.5 bg-[var(--color-good-light)] text-[var(--color-good)] text-[9px] font-bold uppercase rounded flex-shrink-0">Electo</span>}
                    <CampaignChip campaignId={row.campaign_id} />
                </div>
                <p className="text-[12px] text-[var(--color-ink-faint)] truncate">
                    {row.municipio ?? ''}
                    {row.partido && <> · <span className="font-semibold">{row.partido}</span></>}
                </p>
                {row.por_alcance && <AlcanceBadge origen={row.municipio_origen ?? row.municipio} className="mt-0.5" />}
            </div>

            {/* Right: votos or phone + chevron */}
            <div className="flex items-center gap-2 flex-shrink-0">
                {row.votos > 0 && <span className="text-[12px] font-bold text-[var(--color-ink-soft)]">{fmt(row.votos)}</span>}
                <svg className="w-5 h-5 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M9 5l7 7-7 7" /></svg>
            </div>
        </div>
    );
}

// paging: { total, remaining, loading, error, onLoad } when the server cut the section (or did not load it, like Votantes).
// alcance: how many of the section's rows show only through their alcance político (they are in `total`, not in the count).
function CollapsibleSection({ tipo, rows, onSelectPerson, partyTotals, defaultOpen = false, paging = null, alcance = 0 }) {
    const [open, setOpen] = useState(defaultOpen);
    const total = paging ? Math.max(paging.total, rows.length) : rows.length;
    const porAlcance = Math.min(total, Math.max(alcance, rows.filter(r => r.por_alcance).length));
    const porOrigen = conteoPorOrigen(total, porAlcance);
    // A section sent without rows (Votantes) loads its first page when opened.
    useEffect(() => {
        if (open && paging && rows.length === 0 && paging.remaining > 0 && !paging.loading && !paging.error) paging.onLoad();
    }, [open]); // eslint-disable-line react-hooks/exhaustive-deps
    const colorCls = TIPO_COLORS[tipo] ?? 'bg-gray-100 text-gray-600';
    const icon = TIPO_ICONS[tipo];
    const totalsByParty = useMemo(() => Object.fromEntries((partyTotals || []).map(pt => [pt.partido, pt])), [partyTotals]);
    const byParty = useMemo(() => {
        const groups = {};
        rows.forEach(r => {
            const key = r.partido || 'Sin partido';
            if (!groups[key]) groups[key] = [];
            groups[key].push(r);
        });
        const partyVotes = ([name, list]) => totalsByParty[name]?.votos ?? list.reduce((s, r) => s + (r.votos || 0), 0);
        return Object.entries(groups).sort((a, b) => partyVotes(b) - partyVotes(a));
    }, [rows, totalsByParty]);
    const totalVotos = byParty.reduce((sum, [name, list]) => sum + (totalsByParty[name]?.votos ?? list.reduce((s, r) => s + (r.votos || 0), 0)), 0);

    return (
        <div className="border border-[var(--color-line)] rounded-xl overflow-hidden bg-white">
            <button
                onClick={() => setOpen(!open)}
                className="w-full flex items-center gap-4 px-5 py-4 hover:bg-gray-50 transition-colors"
            >
                <div className={`w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 ${colorCls}`}>
                    {icon}
                </div>
                <div className="flex-1 text-left">
                    <h3 className="text-[16px] font-extrabold text-[var(--color-ink)] uppercase">{tipo}</h3>
                    <p className="text-[12px] text-[var(--color-ink-faint)]">
                        {total > rows.length ? `${fmt(rows.length)} de ${fmt(total)} registros` : `${rows.length} ${rows.length === 1 ? 'registro' : 'registros'}`}
                        {porAlcance > 0 && <span className="text-violet-800 font-semibold"> · incluye {textoPorAlcance(porAlcance).slice(1)}</span>}
                        {byParty.length > 0 && !FLAT_SECTIONS.includes(tipo) && ` · ${byParty.length} partido${byParty.length > 1 ? 's' : ''}`}
                        {totalVotos > 0 && ` · ${fmt(totalVotos)} votos`}
                    </p>
                </div>
                <span className={`px-3 py-1 rounded-full text-[13px] font-bold ${colorCls}`} title={porAlcance > 0 ? `${fmt(porOrigen)} de este territorio, sin contar ${fmt(porAlcance)} por alcance político` : undefined}>{fmt(porOrigen)}</span>
                <svg className={`w-5 h-5 text-gray-400 transition-transform ${open ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
            </button>

            {open && (
                <div className="border-t border-[var(--color-line)]">
                    {/* Party totals (Cámara/Senado) */}
                    {partyTotals && partyTotals.length > 0 && (
                        <div className="bg-[var(--color-primary)]/5 border-b border-[var(--color-line)] px-4 py-3">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)] mb-2">Votacion total por partido</p>
                            <div className="grid grid-cols-2 lg:grid-cols-3 gap-2">
                                {partyTotals.map((pt, i) => {
                                    const logo = partyLogo(pt.partido);
                                    const color = partyColor(pt.partido, i);
                                    return (
                                        <div key={i} className="flex items-center gap-2 bg-white rounded-lg px-3 py-2.5 border border-[var(--color-line)]">
                                            {logo ? (
                                                <img src={logo} alt="" className="w-6 h-6 object-contain flex-shrink-0" />
                                            ) : (
                                                <div className="w-6 h-6 rounded flex-shrink-0 flex items-center justify-center text-white text-[8px] font-bold" style={{ backgroundColor: color }}>
                                                    {(pt.partido || '?').slice(0, 2).toUpperCase()}
                                                </div>
                                            )}
                                            <span className="text-[11px] font-semibold text-[var(--color-ink)] truncate flex-1">{pt.partido}</span>
                                            <span className="text-[12px] font-bold text-[var(--color-primary)] flex-shrink-0">{pt.votos.toLocaleString('es-CO')}</span>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                    <div className="px-4 py-3 space-y-1">
                        {FLAT_SECTIONS.includes(tipo) ? (
                            <div className="space-y-1">
                                {rows.map((row, i) => (
                                    <PersonRow
                                        key={`${row.id}-${i}`}
                                        row={row}
                                        onSelectPerson={onSelectPerson}
                                        color={partyColor(row.partido, i)}
                                    />
                                ))}
                            </div>
                        ) : (
                            byParty.map(([party, partyRows], idx) => (
                                <PartyAccordion
                                    key={party}
                                    partyName={party}
                                    rows={partyRows}
                                    index={idx}
                                    onSelectPerson={onSelectPerson}
                                    partyTotal={totalsByParty[party]}
                                    defaultOpen={defaultOpen}
                                />
                            ))
                        )}
                    </div>
                    {paging && (
                        rows.length === 0 && paging.loading
                            ? <p className="px-4 py-3 text-[13px] text-[var(--color-ink-faint)]">Cargando...</p>
                            : <SectionLoadMore remaining={paging.remaining} shown={rows.length} loading={paging.loading} error={paging.error} onLoad={paging.onLoad} />
                    )}
                </div>
            )}
        </div>
    );
}

/* ── MAIN ── */
export default function MapaPolitico({ data: serverData = [], municipios = [], provincias = [], municipioInfo, cargosDisponibles = [], cargosPorTipo = {}, cargoCategorias = [], barrios = [], sectionCounts = {}, sectionPaging = {}, sectionAlcance = {}, partyTotals = {}, resumen2027 = null, filters: serverFilters = {} }) {
    const authUser = usePage().props.auth?.user;
    const tipoOptions = tipoOptionsFor(canSeeEventAttendees(authUser));
    // Creating a líder needs write.data on the server (H1).
    const canWrite = !!authUser?.canWrite;
    const [allData, setAllData] = useState(() => serverData);
    const [localFilters, setLocalFilters] = useState({});
    const [localSearch, setLocalSearch] = useState(serverFilters.search ?? '');
    const [selectedProv, setSelectedProv] = useState(serverFilters.provincia ?? '');
    const [selectedPerson, setSelectedPerson] = useState(null);
    const [showCrearLider, setShowCrearLider] = useState(false);
    // Not while the superadmin's header shows another group (the server refuses it too).
    const createBlocked = useCreateBlocked();
    const [selectedCargos, setSelectedCargos] = useState(serverFilters.cargo ? serverFilters.cargo.split(',') : []);
    const cargoTimer = useRef(null);
    const aplicarRef = useRef(null);
    const enviadoRef = useRef(null);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [offlineStatus, setOfflineStatus] = useState('idle');
    const [isOnline, setIsOnline] = useState(typeof navigator !== 'undefined' ? navigator.onLine : true);
    const [offlineDataLoaded, setOfflineDataLoaded] = useState(false);
    const [offlineMunicipios, setOfflineMunicipios] = useState(null);
    const campaign = useCampaign();
    // Extra pages of the sections the server cut, by section label; a new server response starts over.
    const [extraRows, setExtraRows] = useState({});
    // Per section label: { offset, hasMore } of the pages fetched.
    const [pageState, setPageState] = useState({});
    const [loadingSection, setLoadingSection] = useState(null);
    const [failedSection, setFailedSection] = useState(null);
    // Bumped whenever the server sends new data or filters: an answer of «Ver más» asked before that belongs to the old
    // listing and is dropped (it would mix rows of another filter and a wrong offset).
    const filtrosClave = JSON.stringify(serverFilters);
    const generacion = useRef(0);
    const enVuelo = useRef(false);
    useEffect(() => {
        generacion.current += 1;
        enVuelo.current = false;
        setExtraRows(prev => (Object.keys(prev).length ? {} : prev));
        setPageState(prev => (Object.keys(prev).length ? {} : prev));
        setFailedSection(null);
        setLoadingSection(null);
    }, [serverData, filtrosClave]);
    const onlineData = useMemo(() => mergeSectionRows(serverData, extraRows), [serverData, extraRows]);

    // Load IndexedDB data when offline (replaces stale SW cache data)
    useEffect(() => {
        if (isOnline) {
            setOfflineDataLoaded(false);
            return;
        }
        getAllOfflineData().then(result => {
            if (result && result.data.length > 0) {
                setAllData(result.data);
                setOfflineDataLoaded(true);
                setOfflineMunicipios(result.municipioNames);
            }
        }).catch(() => {});
    }, [isOnline]);

    // Keep allData in sync with server props when online
    useEffect(() => {
        if (isOnline) setAllData(serverData);
    }, [serverData, isOnline]);

    const isOfflineFiltering = !isOnline && Object.keys(localFilters).length > 0;
    const filters = isOfflineFiltering ? localFilters : serverFilters;

    const data = useMemo(() => {
        const source = (!isOnline && offlineDataLoaded) ? allData : onlineData;
        if (!isOfflineFiltering && isOnline) return onlineData;
        if (!isOfflineFiltering && !isOnline) return source;
        let result = allData;
        const f = localFilters;
        if (f.search) {
            const cedula = searchedCedula(f.search);
            const q = f.search.toLowerCase();
            result = cedula
                ? result.filter(r => cedulaMatches(r.cedula, cedula))
                : result.filter(r => (r.nombre || '').toLowerCase().includes(q) || (r.cedula || '').includes(q));
        }
        if (f.municipio) {
            result = result.filter(r => r.municipioId === f.municipio || r.municipio_id === f.municipio);
        }
        if (f.provincia) {
            const prov = f.provincia.toLowerCase();
            if (prov === 'área metropolitana') {
                const am = AREA_METROPOLITANA.map(n => n.toLowerCase());
                result = result.filter(r => am.includes((r.municipio || '').toLowerCase()));
            } else {
                result = result.filter(r => (r.provincia || '').toLowerCase() === prov);
            }
        }
        if (f.tipo && f.tipo !== 'todos') {
            const tipos = f.tipo.split(',');
            const tipoLabels = tipos.map(v => tipoOptions.find(o => o.value === v)?.label).filter(Boolean);
            result = result.filter(r => {
                const rowTipos = (r.tipo_registro || '').split(',').map(t => t.trim());
                return tipoLabels.some(tl => rowTipos.includes(tl));
            });
        }
        if (f.cargo) {
            const norm = v => v.normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase();
            const cargos = f.cargo.split(',').map(norm);
            result = result.filter(r => {
                const rowCargos = (r.cargo || '').split(',').map(norm);
                return cargos.some(c => rowCargos.includes(c));
            });
        }
        if (f.partido) {
            result = result.filter(r => partyKey(r.partido) === partyKey(f.partido));
        }
        if (f.profesion) {
            result = result.filter(r => r.profesion === f.profesion);
        }
        if (f.barrio) {
            const barrs = f.barrio.split(',').map(b => b.toLowerCase());
            result = result.filter(r => barrs.some(b => (r.barrio || '').toLowerCase().includes(b)));
        }
        if (f.destacado === '1') {
            result = result.filter(r => r.destacado);
        }
        if (f.campana) {
            result = result.filter(r => r.campaign_id === f.campana);
        }
        return result;
    }, [isOnline, isOfflineFiltering, offlineDataLoaded, onlineData, allData, localFilters]);

    const remainingOf = (label) => (isOnline ? remainingInSection(sectionPaging[label], pageState[label]) : 0);
    const cutSections = Object.keys(sectionPaging).filter(label => remainingOf(label) > 0);
    const restantes2027 = cutSections.reduce((n, label) => n + remainingOf(label), 0);
    // A person in two sections counts in each: while a section is cut the total may be a little above the real one.
    const totalAprox2027 = restantes2027 > 0 && data.some(r => String(r.tipo_registro ?? '').includes(','));

    const loadMoreSection = useCallback(async (label) => {
        const paging = sectionPaging[label];
        if (!paging || loadingSection || enVuelo.current) return;
        const miGeneracion = generacion.current;
        const vigente = () => miGeneracion === generacion.current;
        enVuelo.current = true;
        setLoadingSection(label);
        setFailedSection(null);
        try {
            const offset = nextOffset(paging, pageState[label]);
            const res = await apiFetch(`/mapa-politico/seccion?${sectionQuery(serverFilters, paging.key, offset)}`);
            const json = await res.json();
            if (!vigente()) return;
            if (!res.ok || !json.success) throw new Error(json.message || 'error');
            setExtraRows(prev => ({ ...prev, [label]: appendNew(prev[label], json.data) }));
            setPageState(prev => ({ ...prev, [label]: { offset: json.next_offset ?? offset + json.data.length, hasMore: json.has_more !== false } }));
        } catch {
            if (vigente()) setFailedSection(label);
        } finally {
            if (vigente()) { enVuelo.current = false; setLoadingSection(null); }
        }
    }, [sectionPaging, serverFilters, pageState, loadingSection]);

    const pagingFor = (label) => (sectionPaging[label] && isOnline ? {
        total: sectionPaging[label].total,
        remaining: remainingOf(label),
        loading: loadingSection === label,
        error: failedSection === label,
        onLoad: () => loadMoreSection(label),
    } : null);

    useEffect(() => {
        const goOnline = () => { setIsOnline(true); setLocalFilters({}); };
        const goOffline = () => setIsOnline(false);
        window.addEventListener('online', goOnline);
        window.addEventListener('offline', goOffline);
        return () => { window.removeEventListener('online', goOnline); window.removeEventListener('offline', goOffline); };
    }, []);

    // Check if current municipio is already downloaded
    useEffect(() => {
        if (!municipioInfo?.id) { setOfflineStatus('idle'); return; }
        isDownloaded(municipioInfo.id).then(yes => setOfflineStatus(yes ? 'already' : 'idle'));
    }, [municipioInfo?.id]);

    const handleOfflineDownload = useCallback(async () => {
        if (!municipioInfo?.id) return;
        setOfflineStatus('downloading');
        try {
            await downloadMunicipio(municipioInfo.id);
            setOfflineStatus('saved');
        } catch {
            setOfflineStatus('idle');
            alert('No se pudo guardar. Revisa tu conexion.');
        }
    }, [municipioInfo?.id]);

    // Sync local state when Inertia props change (e.g. after redirect)
    useEffect(() => {
        setLocalSearch(filters.search ?? '');
        setSelectedProv(filters.provincia ?? '');
    }, [filters.search, filters.provincia]);
    // The server's cargo comes back after each visit; while a change of the user is waiting to be sent it must not undo it.
    useEffect(() => {
        if (!cargoTimer.current) setSelectedCargos(filters.cargo ? filters.cargo.split(',') : []);
    }, [filters.cargo]);

    const filteredMunicipios = useMemo(() => {
        if (!selectedProv) return municipios;
        if (selectedProv === 'Área Metropolitana') return municipios.filter(m => inAreaMetropolitana(m));
        return municipios.filter(m => m.provincia === selectedProv);
    }, [municipios, selectedProv]);

    const [provOfflineStatus, setProvOfflineStatus] = useState('idle');
    const [provProgress, setProvProgress] = useState(null);
    const [provDownloadedName, setProvDownloadedName] = useState('');

    useEffect(() => {
        setProvProgress(null);
        if (!selectedProv || !filteredMunicipios.length) { setProvOfflineStatus('idle'); return; }
        let cancelled = false;
        Promise.all(filteredMunicipios.map(m => isDownloaded(m.id))).then(results => {
            if (cancelled) return;
            setProvOfflineStatus(results.every(Boolean) ? 'already' : 'idle');
        }).catch(() => { if (!cancelled) setProvOfflineStatus('idle'); });
        return () => { cancelled = true; };
    }, [selectedProv, filteredMunicipios]);

    const handleProvOfflineDownload = useCallback(async () => {
        if (!selectedProv || !filteredMunicipios.length) return;
        setProvDownloadedName(selectedProv);
        setProvOfflineStatus('downloading');
        setProvProgress({ completed: 0, failed: 0, total: filteredMunicipios.length, current: '' });
        try {
            const result = await downloadProvincia(filteredMunicipios, (progress) => {
                setProvProgress(progress);
            });
            setProvOfflineStatus('saved');
            if (result.failed > 0) {
                alert(`${result.completed} municipios guardados, ${result.failed} con error.`);
            }
        } catch {
            setProvOfflineStatus('idle');
            alert('No se pudo guardar. Revisa tu conexion.');
        }
        setProvProgress(null);
    }, [selectedProv, filteredMunicipios]);

    // Phones and tablets: with a municipality chosen, Alcaldía (and only it) opens on its own.
    const openAlcaldia = Boolean(filters.municipio) && typeof window !== 'undefined' && window.matchMedia('(max-width: 1023px)').matches;

    // Determine if we should show collapsible sections or flat table
    const porAlcanceVisibles = data.filter(r => r.por_alcance).length;
    const vista2027 = !!filters.cargo && esVista2027(`${RUTA_MAPA}?cargo=${encodeURIComponent(filters.cargo)}`);
    const tipoFilter = filters.tipo ?? 'todos';
    const tipoIsAll = coversAllTipos(tipoFilter, tipoOptions);
    const hasSpecificFilters = filters.search || filters.cargo || filters.barrio || filters.destacado || filters.profesion;
    const showSections = tipoIsAll && !hasSpecificFilters;

    // Group data by tipo_registro for sections
    const groupedData = useMemo(() => {
        if (!showSections) return {};
        const groups = {};
        data.forEach(row => {
            // A row may have multiple tipos (e.g. "Alcaldía, Líderes")
            // A row counts once per section even if a tipo repeats (e.g. rows merged offline)
            const tipos = new Set((row.tipo_registro || '').split(',').map(t => t.trim()).filter(Boolean));
            tipos.forEach(t => {
                if (!groups[t]) groups[t] = [];
                groups[t].push(row);
            });
        });
        return groups;
    }, [data, showSections]);

    function applyFilters(overrides = {}) {
        // This request carries the cargo of the screen (selectedCargos), so a cargo change still waiting for its timer is
        // sent here and the timer is dropped.
        clearTimeout(cargoTimer.current);
        cargoTimer.current = null;
        // The filters of a request still in flight come before the server's (they have not come back yet).
        const base = enviadoRef.current ?? {
            municipio: filters.municipio,
            tipo: filters.tipo ?? 'todos',
            partido: filters.partido,
            barrio: filters.barrio,
            destacado: filters.destacado,
            profesion: filters.profesion,
            estado: filters.estado && filters.estado !== 'activos' ? filters.estado : undefined,
            campana: filters.campana,
            alcance: esModoAlcance(filters.alcance) ? filters.alcance : undefined,
        };
        const params = {
            ...base,
            cargo: selectedCargos.length ? selectedCargos.join(',') : undefined,
            search: localSearch || undefined,
            provincia: selectedProv || undefined,
            ...overrides,
        };
        // The alcance político only means something inside a municipio.
        if (!params.municipio) delete params.alcance;
        Object.keys(params).forEach(k => { if (!params[k]) delete params[k]; });

        if (!isOnline) {
            setLocalFilters(params);
            return;
        }

        enviadoRef.current = params;
        router.get('/mapa-politico', params, {
            preserveState: true,
            replace: true,
            onFinish: () => { if (enviadoRef.current === params) enviadoRef.current = null; },
        });
    }

    // The Cargo list, its chips and the 2027 pills all go through here: the screen answers at once (selectedCargos) and the
    // server is asked once, a moment after the last change, so several quick taps are not lost to a slow answer.
    aplicarRef.current = applyFilters;
    function cambiarCargos(lista) {
        setSelectedCargos(lista);
        clearTimeout(cargoTimer.current);
        const enviar = () => { cargoTimer.current = null; aplicarRef.current({ cargo: lista.length ? lista.join(',') : undefined }); };
        if (!isOnline) { cargoTimer.current = null; enviar(); return; }
        cargoTimer.current = setTimeout(enviar, 500);
    }
    useEffect(() => () => clearTimeout(cargoTimer.current), []);

    function handleSearch(e) {
        if (e.key === 'Enter') applyFilters({ search: localSearch || undefined });
    }

    function clearAllFilters() {
        clearTimeout(cargoTimer.current);
        cargoTimer.current = null;
        enviadoRef.current = null;
        setLocalSearch(''); setSelectedProv(''); setSelectedCargos([]); setLocalFilters({}); setFiltersOpen(false);
        if (isOnline) router.get('/mapa-politico', {}, { preserveState: false });
    }

    const removeFromList = (list, value) => list.split(',').filter(v => v !== value).join(',') || undefined;
    const activeChips = [];
    if (selectedProv) activeChips.push({ key: 'prov', label: selectedProv, onRemove: () => { setSelectedProv(''); applyFilters({ provincia: undefined, municipio: undefined }); } });
    if (filters.municipio) activeChips.push({ key: 'mun', label: municipios.find(m => m.id === filters.municipio)?.name || 'Municipio', onRemove: () => applyFilters({ municipio: undefined }) });
    if (filters.tipo && filters.tipo !== 'todos') filters.tipo.split(',').filter(t => tipoOptions.some(o => o.value === t)).forEach(t => activeChips.push({ key: `tipo-${t}`, label: tipoOptions.find(o => o.value === t).label, onRemove: () => applyFilters({ tipo: removeFromList(filters.tipo, t) || 'todos' }) }));
    selectedCargos.forEach(c => activeChips.push({ key: `cargo-${c}`, label: c, onRemove: () => cambiarCargos(selectedCargos.filter(x => x !== c)) }));
    if (filters.municipio && esModoAlcance(filters.alcance)) activeChips.push({ key: 'alcance', label: etiquetaModoAlcance(filters.alcance), onRemove: () => applyFilters({ alcance: undefined }) });
    if (filters.partido) activeChips.push({ key: 'partido', label: filters.partido, onRemove: () => applyFilters({ partido: undefined }) });
    if (filters.profesion) activeChips.push({ key: 'profesion', label: filters.profesion, onRemove: () => applyFilters({ profesion: undefined }) });
    if (filters.barrio) filters.barrio.split(',').forEach(b => activeChips.push({ key: `barrio-${b}`, label: b, onRemove: () => applyFilters({ barrio: removeFromList(filters.barrio, b) }) }));
    if (isOnline && filters.estado && filters.estado !== 'activos') activeChips.push({ key: 'estado', label: filters.estado === 'inactivos' ? 'Inactivos' : 'Activos e inactivos', onRemove: () => applyFilters({ estado: undefined }) });
    if (campaign.hasMultiple && filters.campana) activeChips.push({ key: 'campana', label: `Grupo político ${campaign.nameOf(filters.campana) || ''}`.trim(), onRemove: () => applyFilters({ campana: undefined }) });
    if (filters.destacado) activeChips.push({ key: 'destacado', label: 'Destacados', onRemove: () => applyFilters({ destacado: undefined }) });
    if (filters.search) activeChips.push({ key: 'search', label: `"${filters.search}"`, onRemove: () => { setLocalSearch(''); applyFilters({ search: undefined }); } });

    // «N registros», Destacados and the offline downloads: in the filters block, or (2027 view) right above the table.
    const filaConteo = (
                <div className="flex items-center gap-3 text-[11px] text-[var(--color-ink-faint)] flex-wrap">
                    <span className="font-bold text-[var(--color-ink)]">{vista2027 && restantes2027 > 0 ? `Mostrando ${fmt(data.length)} de ${totalAprox2027 ? 'hasta ' : ''}${fmt(data.length + restantes2027)} registros` : `${data.length} ${data.length === 1 ? 'registro' : 'registros'}${cutSections.length > 0 ? ' cargados' : ''}`}</span>
                    {porAlcanceVisibles > 0 && <span className="font-semibold text-violet-800">· {textoPorAlcance(porAlcanceVisibles)}</span>}
                    {municipioInfo && <span>· {municipioInfo.name} ({municipioInfo.provincia})</span>}

                    {/* Destacados toggle */}
                    <button
                        onClick={() => applyFilters({ destacado: filters.destacado ? undefined : '1' })}
                        className={`flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[12px] font-bold transition-colors ${
                            filters.destacado
                                ? 'bg-amber-400 text-white'
                                : 'bg-amber-50 text-amber-600 border border-amber-200'
                        }`}
                    >
                        <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z" /></svg>
                        Destacados
                    </button>

                    {/* Offline download button — only when a municipio is selected */}
                    {municipioInfo && offlineStatus === 'idle' && (
                        <button
                            onClick={handleOfflineDownload}
                            className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-[var(--color-primary)] text-white text-[12px] font-bold rounded-lg active:bg-[var(--color-primary-dark)] transition-colors"
                        >
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                            Guardar sin internet
                        </button>
                    )}
                    {municipioInfo && offlineStatus === 'downloading' && (
                        <span className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-blue-50 text-[var(--color-primary)] text-[12px] font-bold rounded-lg">
                            <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" /><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" /></svg>
                            Guardando...
                        </span>
                    )}
                    {municipioInfo && (offlineStatus === 'saved' || offlineStatus === 'already') && (
                        <span className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-emerald-50 text-emerald-700 text-[12px] font-bold rounded-lg">
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5}><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>
                            Guardado
                        </span>
                    )}

                    {/* Offline download — provincia (when no specific municipio) */}
                    {selectedProv && !municipioInfo && provOfflineStatus === 'idle' && (
                        <button
                            onClick={handleProvOfflineDownload}
                            className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-[var(--color-primary)] text-white text-[12px] font-bold rounded-lg active:bg-[var(--color-primary-dark)] transition-colors"
                        >
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                            Guardar {selectedProv} sin internet
                        </button>
                    )}
                    {selectedProv && !municipioInfo && provOfflineStatus === 'downloading' && provProgress && (
                        <span className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-blue-50 text-[var(--color-primary)] text-[12px] font-bold rounded-lg">
                            <svg className="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" /><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" /></svg>
                            {provProgress.current} ({provProgress.completed + provProgress.failed}/{provProgress.total})
                        </span>
                    )}
                    {selectedProv && !municipioInfo && (provOfflineStatus === 'saved' || provOfflineStatus === 'already') && (
                        <span className="ml-auto flex items-center gap-1.5 px-3 py-2 bg-emerald-50 text-emerald-700 text-[12px] font-bold rounded-lg">
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5}><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>
                            {selectedProv} guardada
                        </span>
                    )}
                </div>
    );

    // 2027 view: the filters are not shown, so any the URL brings (provincia, partido, barrio...) appears as a chip. The cargo
    // is the «Ver» buttons, the municipio is the Municipio filter and Destacados is its own button.
    const chips2027 = activeChips.filter(chip => chip.key !== 'mun' && chip.key !== 'destacado' && !chip.key.startsWith('cargo-'));

    return (
        <AppLayout title="Mapa Político" breadcrumb={[{ label: 'SANTANDER', href: '/' }, { label: 'MAPA POLITICO' }]}>
            <Head title="Mapa Politico — Inteligencia Electoral" />

            <div className="sticky top-0 z-20 bg-white shadow-sm">
            <div className="bg-[var(--color-primary)] text-white px-4 lg:px-6 py-2 lg:py-4 flex items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-[16px] lg:text-[22px] font-extrabold">MAPA POLITICO{vista2027 && ' · 2027'}</h1>
                    <p className="hidden lg:block text-[11px] text-white/40 mt-0.5 truncate">Directorio unificado · Alcaldías, Concejos, Líderes, Nuevos Líderes, Senado, Cámara y Asamblea</p>
                </div>
                {canWrite && !createBlocked && <button onClick={() => setShowCrearLider(true)} aria-label="Crear Líder" className="px-3 lg:px-5 py-1.5 lg:py-3 bg-white/15 hover:bg-white/25 text-white text-[13px] lg:text-[15px] font-bold rounded-lg transition-colors border border-white/20 flex items-center gap-2 flex-shrink-0">
                    <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" /></svg>
                    <span className="hidden sm:inline">Crear Líder</span>
                </button>}
            </div>

            <InterruptorVista es2027={vista2027} />

            {/* Banner sin conexión */}
            {!isOnline && (
                <div className="bg-red-500 text-white px-4 py-3 flex items-center gap-3">
                    <svg className="w-6 h-6 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                        <path strokeLinecap="round" strokeLinejoin="round" d="M18.364 5.636a9 9 0 010 12.728M5.636 18.364a9 9 0 010-12.728" />
                        <line x1="4" y1="4" x2="20" y2="20" strokeLinecap="round" strokeWidth={2.5} />
                    </svg>
                    <div>
                        <p className="text-[15px] font-bold">Sin conexión a internet</p>
                        <p className="text-[13px] text-white/80">
                            {offlineDataLoaded && offlineMunicipios
                                ? `Mostrando datos guardados: ${offlineMunicipios.join(', ')}. Puedes filtrar estos datos.`
                                : 'Puedes filtrar los datos cargados. Para nuevos datos, conecta a internet.'}
                        </p>
                    </div>
                </div>
            )}

            {/* Filtros: not in the 2027 view, where the cards, «Ver» and the Municipio filter take their place */}
            {!vista2027 && (
            <div className="bg-white border-b border-[var(--color-line)] px-4 lg:px-5 py-2 lg:py-3 space-y-2 lg:space-y-3">
                {/* Mobile: toggle + search inline */}
                <div className="flex items-center gap-2 lg:hidden">
                    <button
                        onClick={() => setFiltersOpen(!filtersOpen)}
                        aria-expanded={filtersOpen}
                        className="flex items-center gap-2 px-3 py-2.5 bg-[var(--color-primary)] text-white rounded-lg text-[13px] md:text-[14px] font-bold hover:bg-[var(--color-primary-light)] transition-colors flex-shrink-0"
                    >
                        <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" /></svg>
                        Filtros
                        {activeChips.length > 0 && (
                            <span className="min-w-[20px] h-5 px-1.5 bg-amber-400 text-[var(--color-primary)] rounded-full text-[11px] font-extrabold flex items-center justify-center">{activeChips.length}</span>
                        )}
                        <svg className={`w-4 h-4 transition-transform ${filtersOpen ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5}><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
                    </button>
                    <input type="text" value={localSearch} onChange={e => setLocalSearch(e.target.value)} onKeyDown={handleSearch} placeholder="Nombre o cédula…" aria-label="Buscar por nombre o cédula"
                        className="flex-1 min-w-0 text-[14px] border border-[var(--color-line)] rounded-lg px-3 py-2.5 focus:outline-none focus:border-[var(--color-primary)] text-[var(--color-ink)]" />
                    <button onClick={() => applyFilters({ search: localSearch || undefined })} className="px-3 py-2.5 bg-[var(--color-primary)] text-white text-[13px] font-bold rounded-lg flex-shrink-0">
                        <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                    </button>
                </div>

                {/* Mobile/tablet: active filters as removable chips, visible while collapsed */}
                {activeChips.length > 0 && (
                    <div className="lg:hidden flex items-center gap-1.5 overflow-x-auto -mx-4 px-4 pb-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                        {activeChips.map(chip => (
                            <span key={chip.key} className="flex-shrink-0 inline-flex items-center gap-1 pl-2.5 pr-1 py-1 bg-blue-50 border border-blue-200 text-[var(--color-primary)] rounded-full text-[12px] font-semibold max-w-[200px]">
                                <span className="truncate">{chip.label}</span>
                                <button onClick={chip.onRemove} aria-label={`Quitar filtro ${chip.label}`} className="w-6 h-6 flex items-center justify-center rounded-full hover:bg-blue-100 flex-shrink-0">
                                    <svg className="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                                </button>
                            </span>
                        ))}
                        <button onClick={clearAllFilters} className="flex-shrink-0 px-2 py-1 text-[12px] font-semibold text-red-600 underline">
                            Limpiar
                        </button>
                    </div>
                )}

                {/* Filter grid — always visible on desktop, collapsible on mobile */}
                <div className={`${filtersOpen ? 'block' : 'hidden'} lg:block`}>
                    <div className="grid grid-cols-2 lg:flex lg:flex-wrap items-end gap-2 lg:gap-3">
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Provincia"
                                options={provincias}
                                selected={selectedProv}
                                onChange={val => { setSelectedProv(val || ''); applyFilters({ provincia: val || undefined, municipio: undefined }); }}
                                multi={false}
                                placeholder="Todas"
                            />
                        </div>
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Municipio"
                                options={filteredMunicipios.map(municipioLabel)}
                                selected={filters.municipio ? municipioLabel(filteredMunicipios.find(m => m.id === filters.municipio)) || undefined : undefined}
                                onChange={val => {
                                    const mun = filteredMunicipios.find(m => municipioLabel(m) === val);
                                    applyFilters({ municipio: mun?.id || undefined });
                                }}
                                multi={false}
                                placeholder="Todos"
                            />
                        </div>
                        {filters.municipio && isOnline && (
                            <div className="col-span-1">
                                <label htmlFor="mapa-filtro-alcance" className="block text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mb-1">Municipio: origen o alcance</label>
                                <select
                                    id="mapa-filtro-alcance"
                                    value={esModoAlcance(filters.alcance) ? filters.alcance : ''}
                                    onChange={e => applyFilters({ alcance: e.target.value || undefined })}
                                    className="w-full text-[15px] border border-[var(--color-line)] rounded-lg px-4 py-3 focus:outline-none focus:border-[var(--color-primary)] text-[var(--color-ink)] bg-white"
                                >
                                    {MODOS_ALCANCE.map(o => <option key={o.valor} value={o.valor}>{o.etiqueta}</option>)}
                                </select>
                            </div>
                        )}
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Tipo"
                                options={tipoOptions.filter(o => o.value !== 'todos').map(o => o.label)}
                                selected={filters.tipo && filters.tipo !== 'todos' ? filters.tipo.split(',').map(v => tipoOptions.find(o => o.value === v)?.label).filter(Boolean).join(',') || undefined : undefined}
                                onChange={val => {
                                    if (!val) { applyFilters({ tipo: 'todos' }); return; }
                                    const values = val.split(',').map(label => tipoOptions.find(o => o.label === label)?.value).filter(Boolean).join(',');
                                    applyFilters({ tipo: values || 'todos' });
                                }}
                                multi={true}
                                placeholder="Todos"
                            />
                        </div>
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Cargo"
                                options={(() => {
                                    const selectedTipos = (filters.tipo && filters.tipo !== 'todos') ? filters.tipo.split(',') : ['todos'];
                                    let opts;
                                    if (selectedTipos.includes('todos')) {
                                        opts = cargosPorTipo['todos'] || CARGOS_DISPONIBLES;
                                    } else {
                                        const merged = [...new Set(selectedTipos.flatMap(t => cargosPorTipo[t] || []))];
                                        opts = merged.length > 0 ? merged : CARGOS_DISPONIBLES;
                                    }
                                    const highlightedNames = new Set((cargoCategorias || []).filter(c => c.is_highlighted).map(c => c.name));
                                    const highlighted = opts.filter(c => highlightedNames.has(c));
                                    const normal = opts.filter(c => !highlightedNames.has(c));
                                    return [...highlighted, ...normal.sort()];
                                })()}
                                selected={selectedCargos.join(',') || undefined}
                                onChange={val => cambiarCargos(val ? val.split(',') : [])}
                                multi={true}
                                highlightedOptions={(cargoCategorias || []).filter(c => c.is_highlighted).map(c => c.name)}
                            />
                        </div>
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Partido"
                                options={data.length > 0 ? [...new Set(data.map(d => d.partido).filter(Boolean))].sort() : []}
                                selected={filters.partido}
                                onChange={val => applyFilters({ partido: val })}
                                multi={false}
                            />
                        </div>
                        <div className="col-span-1">
                            <SearchableDropdown
                                label="Profesion"
                                options={data.length > 0 ? [...new Set(data.map(d => d.profesion).filter(Boolean))].sort() : []}
                                selected={filters.profesion}
                                onChange={val => applyFilters({ profesion: val })}
                                multi={false}
                            />
                        </div>
                        {barrios.length > 0 && (
                            <div className="col-span-1">
                                <SearchableDropdown
                                    label="Barrio"
                                    options={barrios}
                                    selected={filters.barrio}
                                    onChange={val => applyFilters({ barrio: val })}
                                    multi={true}
                                />
                            </div>
                        )}
                        <div className="col-span-1">
                            <label className="block text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mb-1">Estado</label>
                            <select
                                value={filters.estado || 'activos'}
                                onChange={e => applyFilters({ estado: e.target.value === 'activos' ? undefined : e.target.value })}
                                className="w-full text-[15px] border border-[var(--color-line)] rounded-lg px-4 py-3 focus:outline-none focus:border-[var(--color-primary)] text-[var(--color-ink)] bg-white"
                            >
                                <option value="activos">Activos</option>
                                <option value="inactivos">Inactivos</option>
                                <option value="todos">Todos</option>
                            </select>
                        </div>
                        {campaign.hasMultiple && (
                            <div className="col-span-1">
                                <label htmlFor="mapa-filtro-campana" className="block text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mb-1">Grupo político</label>
                                <select
                                    id="mapa-filtro-campana"
                                    value={filters.campana || ''}
                                    onChange={e => applyFilters({ campana: e.target.value || undefined })}
                                    className="w-full text-[15px] border border-[var(--color-line)] rounded-lg px-4 py-3 focus:outline-none focus:border-[var(--color-primary)] text-[var(--color-ink)] bg-white"
                                >
                                    <option value="">Todas</option>
                                    {campaign.list.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                            </div>
                        )}
                        {/* Search visible only on desktop (mobile has it above) */}
                        <div className="hidden lg:block">
                            <label className="block text-[12px] font-extrabold uppercase tracking-wider text-[var(--color-ink)] mb-1">Buscar</label>
                            <input type="text" value={localSearch} onChange={e => setLocalSearch(e.target.value)} onKeyDown={handleSearch} placeholder="Nombre o cédula…"
                                className="text-[15px] border border-[var(--color-line)] rounded-lg px-4 py-3 w-[240px] focus:outline-none focus:border-[var(--color-primary)] text-[var(--color-ink)]" />
                        </div>
                        <div className="col-span-2 lg:col-span-1 flex gap-2 pt-1 lg:pt-4">
                            <button onClick={() => { applyFilters({ search: localSearch || undefined }); setFiltersOpen(false); }} className="flex-1 lg:flex-initial px-4 lg:px-6 py-2.5 lg:py-3 bg-[var(--color-primary)] text-white text-[13px] lg:text-[15px] font-bold rounded-lg hover:bg-[var(--color-primary-light)] transition-colors">Filtrar</button>
                            <button onClick={clearAllFilters} className="flex-1 lg:flex-initial px-3 lg:px-5 py-2.5 lg:py-3 border border-[var(--color-line)] text-[13px] lg:text-[15px] font-semibold text-[var(--color-ink-soft)] rounded-lg hover:bg-gray-50 transition-colors">Limpiar</button>
                        </div>
                    </div>
                </div>

                {filaConteo}
            </div>
            )}
            </div>

            {(resumen2027 || vista2027) && (
                <div className="px-4 pt-3 space-y-3">
                    {resumen2027 && <Cupos2027 resumen={resumen2027} onElegirCargo={cambiarCargos} cargosActivos={selectedCargos} />}
                    {vista2027 && (
                        <div className="flex flex-col md:flex-row md:flex-wrap md:items-end gap-3">
                            <Pastillas2027 cargos={selectedCargos} onElegir={cambiarCargos} />
                            <MunicipioBuscador className="w-full md:w-[200px] lg:w-[260px] md:flex-shrink-0" municipios={municipios} value={filters.municipio} onChange={id => applyFilters({ municipio: id })} />
                        </div>
                    )}
                </div>
            )}

            {vista2027 && (
                <div className="px-4 pt-3 space-y-2">
                    {chips2027.length > 0 && (
                        <div role="group" aria-label="Filtros activos" className="flex flex-wrap items-center gap-2">
                            {chips2027.map(chip => (
                                <span key={chip.key} className="inline-flex items-center gap-1 pl-3 pr-1 py-1 bg-blue-50 border border-blue-200 text-[var(--color-primary)] rounded-full text-[14px] font-semibold max-w-[260px]">
                                    <span className="truncate">{chip.label}</span>
                                    <button type="button" onClick={chip.onRemove} aria-label={`Quitar filtro ${chip.label}`} className="w-9 h-9 flex items-center justify-center rounded-full hover:bg-blue-100 flex-shrink-0">
                                        <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3} aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                                    </button>
                                </span>
                            ))}
                        </div>
                    )}
                    {filaConteo}
                </div>
            )}

            {/* Contenido principal */}
            {showSections && (data.length > 0 || cutSections.length > 0) ? (
                /* ── Vista de secciones colapsables ── */
                <div className="p-4 space-y-3">
                    {SECTION_ORDER.map(tipo => {
                        const rows = groupedData[tipo] || [];
                        const paging = pagingFor(tipo);
                        if (rows.length === 0 && !paging && tipo !== 'Nuevos Líderes') return null;
                        return (
                            <CollapsibleSection
                                key={tipo === 'Alcaldía' && openAlcaldia ? `${tipo}-${filters.municipio}` : tipo}
                                tipo={tipo}
                                defaultOpen={tipo === 'Alcaldía' && openAlcaldia}
                                rows={rows}
                                paging={paging}
                                alcance={sectionAlcance[tipo] || 0}
                                onSelectPerson={setSelectedPerson}
                                partyTotals={
                                    tipo === 'Cámara' ? partyTotals['Cámara de Representantes'] :
                                    tipo === 'Senado' ? partyTotals['Senado'] :
                                    tipo === 'Asamblea' ? partyTotals['Asamblea'] :
                                    null
                                }
                            />
                        );
                    })}
                </div>
            ) : data.length === 0 && cutSections.length === 0 ? (
                /* ── Sin datos ── */
                <div className="px-4 py-16 text-center">
                    <div className="flex flex-col items-center gap-3">
                        <svg className="w-16 h-16 text-[var(--color-ink-faint)]/30" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1}><path strokeLinecap="round" strokeLinejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                        <p className="text-[18px] font-bold text-[var(--color-ink-faint)]">No se encontraron resultados</p>
                        <p className="text-[14px] text-[var(--color-ink-faint)]/60">Ajusta los filtros o limpia la búsqueda</p>
                    </div>
                </div>
            ) : (
                /* ── Tabla plana (cuando hay filtros específicos) ── */
                <div className="overflow-x-auto">
                    {vista2027 && <div className="min-[1280px]:hidden"><ListaCompacta2027 data={data} onSelectPerson={setSelectedPerson} /></div>}
                    <table className={`w-full text-[13px] ${vista2027 ? 'hidden min-[1280px]:table' : ''}`}>
                        <thead className="sticky top-0 bg-[var(--color-primary)] text-white z-10">
                            <tr>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Nombre</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Municipio</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Barrio/Vereda</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Tipo</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Cargo</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Partido</th>
                                <th className="text-left px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Telefono</th>
                                <th className="text-right px-4 py-3 text-[10px] font-bold uppercase tracking-wider">Votos</th>
                            </tr>
                        </thead>
                        <tbody>
                            {data.map((row, i) => {
                                const isElecto = row.outcome === 'elected' || (row.cargo && row.cargo.includes('Electo'));
                                return (
                                    <tr
                                        key={`${row.id}-${i}`}
                                        className={`border-b border-[var(--color-line)] hover:bg-blue-50/50 transition-colors cursor-pointer ${isElecto ? 'bg-emerald-50/60' : ''}`}
                                        onClick={() => setSelectedPerson(row.id)}
                                    >
                                        <td className="px-4 py-3">
                                            <div className="flex items-center gap-2">
                                                <StarToggle id={row.id} initial={!!row.destacado} campaignId={row.campaign_id} porAlcance={!!row.por_alcance} />
                                                <span className="font-bold text-[var(--color-primary)] uppercase hover:underline">{row.nombre}</span>
                                                {isElecto && <span className="px-1.5 py-0.5 bg-[var(--color-good-light)] text-[var(--color-good)] text-[8px] font-bold uppercase rounded">Electo</span>}
                                                <CampaignChip campaignId={row.campaign_id} />
                                            </div>
                                            {row.por_alcance && <AlcanceBadge origen={row.municipio_origen ?? row.municipio} className="mt-0.5" />}
                                            {row.email && <p className="text-[10px] text-[var(--color-ink-faint)] mt-0.5">{row.email}</p>}
                                        </td>
                                        <td className="px-4 py-3 text-[var(--color-ink-soft)]">
                                            <p>{row.municipio ?? '—'}</p>
                                            <p className="text-[10px] text-[var(--color-ink-faint)]">{row.provincia ?? ''}</p>
                                        </td>
                                        <td className="px-4 py-3 text-[var(--color-ink-soft)] text-[12px]">{row.barrio ?? '—'}</td>
                                        <td className="px-4 py-3">
                                            <span className={`px-2 py-0.5 rounded text-[9px] font-bold ${TIPO_COLORS[row.tipo_registro] ?? 'bg-gray-100 text-gray-500'}`}>{row.tipo_registro}</span>
                                        </td>
                                        <td className="px-4 py-3 text-[var(--color-ink-soft)] text-[12px]">
                                            {row.cargo ?? '—'}
                                            {row.tipo_aval && <span className="ml-1 px-1 py-0.5 bg-amber-50 text-amber-700 text-[8px] font-bold uppercase rounded border border-amber-200">{row.tipo_aval}</span>}
                                        </td>
                                        <td className="px-4 py-3 text-[var(--color-ink-soft)]">{row.partido ?? '—'}</td>
                                        <td className="px-4 py-3">
                                            {row.telefono ? <span className="flex items-center gap-1"><span className="text-[var(--color-primary)] font-semibold text-[12px]">{row.telefono}</span><a href={`https://wa.me/57${row.telefono.replace(/\D/g,'').replace(/^57/,'')}`} target="_blank" rel="noopener" onClick={e => e.stopPropagation()} className="w-6 h-6 bg-[#25D366] rounded-full flex items-center justify-center flex-shrink-0"><svg className="w-3.5 h-3.5 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/></svg></a></span> : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right font-bold font-[var(--font-mono)] text-[var(--color-ink)]">
                                            {row.votos > 0 ? fmt(row.votos) : '—'}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                    {vista2027
                        ? <VerMas2027 aprox={totalAprox2027} mostrados={data.length} faltan={restantes2027} cargando={!!loadingSection} fallo={!!failedSection} onCargar={() => loadMoreSection(cutSections[0])} />
                        : cutSections.map(label => (
                            <div key={label}>
                                <p className="px-4 pt-3 text-[12px] font-bold uppercase text-[var(--color-ink-faint)]">{label}</p>
                                <SectionLoadMore remaining={remainingOf(label)} shown={0} loading={loadingSection === label} error={failedSection === label} onLoad={() => loadMoreSection(label)} />
                            </div>
                        ))}
                </div>
            )}

            {/* Panel lateral de detalle */}
            {selectedPerson && (
                <PersonaPanel personId={selectedPerson} onClose={() => setSelectedPerson(null)} cargosPorTipo={cargosPorTipo} cargoCategorias={cargoCategorias} fallbackData={data.find(d => d.id === selectedPerson)} municipios={municipios} />
            )}

            {/* Modal crear líder */}
            <CrearLiderModal open={showCrearLider} onClose={() => setShowCrearLider(false)} municipios={municipios} provincias={provincias} cargosPorTipo={cargosPorTipo} cargoCategorias={cargoCategorias} />

        </AppLayout>
    );
}
