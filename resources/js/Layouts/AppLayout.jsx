import { Link, router, usePage, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import { FullScreenSpinner } from '@/Components/Spinner';
import { OfflineIndicator } from '@/Components/OfflineManager';
import CompromisosCampana from '@/Components/Eventos/CompromisosCampana';
import GrupoPoliticoSelector from '@/Components/GrupoPoliticoSelector';
import { logout } from '@/lib/logout';
import { canExportFrom } from '@/lib/exportPermission';
import { descargarExportacion } from '@/lib/exportDownload';
import { URL_VISTA_2027, esVista2027 } from '@/lib/vista2027';

const TYPE_LABELS = { persona: 'Persona', municipio: 'Municipio', partido: 'Partido' };
const TYPE_COLORS = {
    persona: 'bg-blue-100 text-blue-700',
    municipio: 'bg-emerald-100 text-emerald-700',
    partido: 'bg-amber-100 text-amber-700',
};

export function GlobalSearch() {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [showDropdown, setShowDropdown] = useState(false);
    const [loading, setLoading] = useState(false);
    const debounceRef = useRef(null);
    const containerRef = useRef(null);

    useEffect(() => {
        function handleClickOutside(e) {
            if (containerRef.current && !containerRef.current.contains(e.target)) setShowDropdown(false);
        }
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    function handleChange(e) {
        const val = e.target.value;
        setQuery(val);
        if (debounceRef.current) clearTimeout(debounceRef.current);
        if (val.trim().length < 2) { setResults([]); setShowDropdown(false); return; }
        debounceRef.current = setTimeout(async () => {
            setLoading(true);
            try {
                const res = await fetch(`/api/search?q=${encodeURIComponent(val.trim())}`);
                const data = await res.json();
                setResults(data.results ?? []);
                setShowDropdown(true);
            } catch { setResults([]); }
            finally { setLoading(false); }
        }, 300);
    }

    function handleSelect(url) { setShowDropdown(false); setQuery(''); router.visit(url); }

    const grouped = results.reduce((acc, r) => { acc[r.type] = acc[r.type] ?? []; acc[r.type].push(r); return acc; }, {});

    return (
        <div ref={containerRef} className="relative w-full">
            <MagnifyingGlassIcon className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" />
            <input
                type="text"
                value={query}
                onChange={handleChange}
                onKeyDown={(e) => {
                    // Handled here: an open ficha must not also close on the same Escape (see useEscapeKey).
                    if (e.key === 'Escape' && showDropdown) { e.preventDefault(); setShowDropdown(false); }
                    if (e.key === 'Enter' && results.length > 0) handleSelect(results[0].url);
                }}
                onFocus={() => results.length > 0 && setShowDropdown(true)}
                placeholder="Buscar persona, municipio, partido..."
                className="w-full pl-9 pr-4 py-2 bg-white border border-gray-200 rounded-lg text-sm text-[var(--color-ink)] placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-[var(--color-primary-light)]"
            />
            {showDropdown && (
                <div className="absolute top-full left-0 right-0 mt-1 bg-white rounded-lg shadow-xl border border-gray-200 z-50 max-h-80 overflow-y-auto">
                    {loading && <div className="px-4 py-3 text-sm text-gray-400 text-center">Buscando...</div>}
                    {!loading && results.length === 0 && <div className="px-4 py-3 text-sm text-gray-400 text-center">Sin resultados</div>}
                    {!loading && Object.entries(grouped).map(([type, items]) => (
                        <div key={type}>
                            <div className="px-4 py-1.5 text-[10px] font-bold tracking-widest text-gray-400 uppercase bg-gray-50 border-b border-gray-100">
                                {TYPE_LABELS[type] ?? type}
                            </div>
                            {items.map((item) => (
                                <button
                                    key={item.id}
                                    onClick={() => handleSelect(item.url)}
                                    className="w-full text-left px-4 py-2.5 hover:bg-blue-50 flex items-center gap-3 border-b border-gray-50 last:border-0 transition-colors"
                                >
                                    <span className={`text-[10px] font-semibold px-1.5 py-0.5 rounded flex-shrink-0 ${TYPE_COLORS[type] ?? 'bg-gray-100 text-gray-600'}`}>
                                        {TYPE_LABELS[type] ?? type}
                                    </span>
                                    <span className="flex-1 min-w-0">
                                        <span className="block text-sm font-medium text-gray-900 truncate">{item.name}</span>
                                        {item.detail && <span className="block text-xs text-gray-400 truncate">{item.detail}</span>}
                                    </span>
                                </button>
                            ))}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

/* ---- Sidebar icons (SVG inline, lightweight) ---- */
const ICONS = {
    ALCALDE: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M12 12c2.5 0 4.5-2 4.5-4.5S14.5 3 12 3 7.5 5 7.5 7.5 9.5 12 12 12z" />
            <path d="M20 21c0-3.3-3.6-6-8-6s-8 2.7-8 6" strokeLinecap="round" />
        </svg>
    ),
    GOBERNADOR: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M3 21h18M5 21V7l7-4 7 4v14" strokeLinecap="round" strokeLinejoin="round" />
            <path d="M9 21v-4h6v4M9 10h.01M15 10h.01M9 14h.01M15 14h.01" strokeLinecap="round" />
        </svg>
    ),
    CONCEJO: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2" strokeLinecap="round" />
            <circle cx="9" cy="7" r="4" />
            <path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75" strokeLinecap="round" />
        </svg>
    ),
    ASAMBLEA: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
    'CAMARA': (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <rect x="2" y="3" width="20" height="14" rx="2" />
            <path d="M8 21h8M12 17v4" strokeLinecap="round" />
        </svg>
    ),
    SENADO: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M3 21h18M4 21V10l8-7 8 7v11" strokeLinecap="round" strokeLinejoin="round" />
            <path d="M10 21v-6h4v6" strokeLinecap="round" strokeLinejoin="round" />
            <path d="M9 7h6" strokeLinecap="round" />
        </svg>
    ),
    MAPA: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
WHATSAPP: (
    <svg viewBox="0 0 24 24" fill="currentColor" className="w-4 h-4 shrink-0" aria-hidden="true">
        <path d="M12 0a12 12 0 0 0-10.4 18L0 24l6.2-1.6A12 12 0 1 0 12 0Zm0 21.8a9.8 9.8 0 0 1-5-1.4l-.4-.2-3.7 1 1-3.7-.2-.4A9.8 9.8 0 1 1 12 21.8Zm5.4-7.3c-.3-.2-1.7-.9-2-1s-.5-.1-.7.2-.7 1-.9 1.2-.3.2-.6.1c-.3-.2-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.7-2.1-.2-.3 0-.5.1-.6l.4-.5c.1-.2.2-.3.3-.5s.1-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5h-.6c-.2 0-.5.1-.8.4s-1 1-1 2.5 1.1 2.9 1.2 3.1 2.1 3.2 5.1 4.5c.7.3 1.3.5 1.7.6.7.2 1.4.2 1.9.1.6-.1 1.8-.7 2-1.4s.3-1.3.2-1.4-.2-.2-.5-.4Z"/>
    </svg>
),
    VOTANTES: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2" strokeLinecap="round" strokeLinejoin="round" />
            <rect x="8" y="2" width="8" height="4" rx="1" ry="1" />
            <circle cx="12" cy="13" r="2.5" />
            <path d="M16 19c0-1.657-1.79-3-4-3s-4 1.343-4 3" strokeLinecap="round" />
        </svg>
    ),
};

/* ── Export buttons (downloaded through fetch: refusals and X-Columnas-Quitadas are told in words) ── */
function ExportButtons({ url }) {
    const [open, setOpen] = useState(false);

    function getExportUrl(format) {
        // Get current full URL with all query params from the browser
        const currentUrl = new URL(window.location.href);
        const params = new URLSearchParams(currentUrl.search);

        // Also parse Inertia URL in case params are there
        const inertiaUrl = url.includes('?') ? url : '';
        if (inertiaUrl) {
            const inertiaParams = new URLSearchParams(inertiaUrl.split('?')[1] || '');
            for (const [k, v] of inertiaParams) {
                if (!params.has(k)) params.set(k, v);
            }
        }

        // Detect source from URL path
        const path = currentUrl.pathname;
        let source = 'mapa-politico';
        let title = 'Mapa Politico';
        if (path.startsWith('/senado')) { source = 'senado'; title = 'Senado'; }
        else if (path.startsWith('/camara')) { source = 'camara'; title = 'Camara'; }
        else if (path.startsWith('/gobernador')) { source = 'gobernador'; title = 'Gobernador'; }
        else if (path.startsWith('/asamblea')) { source = 'asamblea'; title = 'Asamblea'; }
        else if (path.startsWith('/votantes')) { source = 'votantes'; title = 'Votantes'; }
        else if (path.startsWith('/mapa-politico')) { source = 'mapa-politico'; title = 'Mapa Politico'; }

        // Extract municipio ID from path like /senado/uuid
        const pathParts = path.split('/').filter(Boolean);
        if (pathParts.length >= 2 && pathParts[1].length > 10) {
            params.set('municipio', pathParts[1]);
        }

        params.set('source', source);
        params.set('title', title);

        return `/exportar/${format}?${params.toString()}`;
    }

    return (
        <div className="relative">
            <button onClick={() => setOpen(!open)} className="flex items-center gap-1.5 px-3 py-1.5 bg-white/10 hover:bg-white/20 rounded-lg text-white/70 hover:text-white transition-colors" title="Exportar">
                <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                    <path strokeLinecap="round" strokeLinejoin="round" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
                <span className="text-[11px] font-semibold hidden sm:inline">Exportar</span>
            </button>
            {open && (
                <>
                    <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
                    <div className="absolute right-0 top-full mt-1 w-48 bg-white rounded-lg shadow-xl border border-gray-200 z-50 overflow-hidden">
                        <a href={getExportUrl('excel')} className="flex items-center gap-3 px-4 py-3 hover:bg-green-50 text-[13px] font-semibold text-[var(--color-ink)] border-b border-gray-100 transition-colors" onClick={(e) => { e.preventDefault(); setOpen(false); descargarExportacion(getExportUrl('excel')); }}>
                            <svg className="w-5 h-5 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}><path strokeLinecap="round" strokeLinejoin="round" d="M3 10h18M3 14h18m-9-4v8m-7 0h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>
                            Excel (.xlsx)
                        </a>
                        <a href={getExportUrl('pdf')} className="flex items-center gap-3 px-4 py-3 hover:bg-red-50 text-[13px] font-semibold text-[var(--color-ink)] transition-colors" onClick={(e) => { e.preventDefault(); setOpen(false); descargarExportacion(getExportUrl('pdf')); }}>
                            <svg className="w-5 h-5 text-red-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}><path strokeLinecap="round" strokeLinejoin="round" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" /></svg>
                            PDF (.pdf)
                        </a>
                    </div>
                </>
            )}
        </div>
    );
}

// Where a tab label may go to a second line (a <wbr>: no hyphen, the text stays the same for screen readers and
// tests). Browsers that know Spanish hyphenation (hyphens-auto) may cut elsewhere; break-words is the last resort.
const TAB_CORTES = { Gobernador: 5, Votantes: 5, Eventos: 4, Empresas: 5, Exportar: 5 };

function TextoTab({ texto }) {
    const corte = TAB_CORTES[texto];
    if (!corte) return texto;
    return <>{texto.slice(0, corte)}<wbr />{texto.slice(corte)}</>;
}

// Which menu entry is current. «2027» is the Mapa Político filtered to the 2027 candidates: the two never light up together
// (folded or open, «2027» is always an entry of its own).
function itemActivo(item, url) {
    if (item.name === 'MAPA_2027') return esVista2027(url);
    if (item.name === 'MAPA') return url.startsWith(item.href) && !esVista2027(url);
    return url === item.href || (item.href !== '/' && url.startsWith(item.href));
}

const SUBMENU_MAPA_KEY = 'submenu-mapa-abierto';
const SUBMENU_MAPA_ID = 'submenu-mapa-politico';

const SIDEBAR_ITEMS = [
    // electoral: only electoral results, hidden for a grupo político without them (auth.seesElectoralResults).
    { name: 'GOBERNADOR', href: '/gobernador', label: 'Gobernador', permission: 'view.gobernador', electoral: true },
    { name: 'MAPA', href: '/mapa-politico', label: 'Mapa Politico', tabLabel: 'Mapa', permission: 'view.mapa' },
    // Child of Mapa Político (same page filtered to the 2027 candidates): desktop menu only, never a tab of the phone bar.
    { name: 'MAPA_2027', href: URL_VISTA_2027, label: '2027', permission: 'view.mapa', desktopOnly: true, child: true },
    { name: 'VOTANTES', href: '/votantes', label: 'Votantes', permission: 'view.votantes' },
    { name: 'EVENTOS', href: '/eventos', label: 'Eventos', permission: ['view.eventos', 'manage.eventos', 'register.asistentes'] },
    // tabLabel: the shorter label of the mobile tab bar (up to 7 tabs at 360px).
    { name: 'EMPRESARIOS', href: '/empresarios', label: 'Empresarios', tabLabel: 'Empresas', permission: ['view.empresarios', 'manage.empresarios'] },
    // Hidden until the backend turns the module on with features.campanas; desktop only, the tab bar is already full.
    { name: 'CAMPANAS_ELECTORALES', href: '/campanas-electorales', label: 'Campañas electorales', permission: ['view.campanas', 'manage.campanas'], feature: 'campanas', desktopOnly: true },
    // Solicitudes de ayuda y traslados; desktop only, the tab bar is already full.
    { name: 'AYUDAS', href: '/ayudas', label: 'Ayudas', permission: 'view.ayudas', desktopOnly: true },
    // On a phone, Reportes lives in the Exportar sheet (the tab bar is full).
    { name: 'REPORTES', href: '/reportes', label: 'Reportes', permission: 'view.reportes', desktopOnly: true },
    // Bulk WhatsApp of the own grupo político (features.whatsapp); desktop only, the tab bar is already full.
    { name: 'WHATSAPP', href: '/admin/whatsapp', label: 'Flujos', permission: 'view.admin', feature: 'whatsapp', desktopOnly: true },
    { name: 'ADMIN', href: '/admin/territorio', label: 'Admin', permission: 'view.admin' },
    { name: 'AUDITORIA', href: '/admin/auditoria', label: 'Auditoria', permission: 'audit.view', desktopOnly: true },
];

// Platform administration (territory, parties, catalogs, elections...) is only for whoever edits the shared
// electoral data; any other campaign's admin reaches its users from the same menu entry.
function menuItems(items, auth, hasPerm, features) {
    const allowed = (permission) => [].concat(permission).some(hasPerm);
    const enabled = (feature) => !feature || features?.[feature] === true;
    // Auditoría is a card of the Admin page: its own menu item only for who cannot open that page.
    const adminHome = allowed('view.admin') && auth?.canEditElectoral !== false;
    const seesResults = auth?.seesElectoralResults !== false;
    return items.filter(item => enabled(item.feature) && allowed(item.permission) && !(item.name === 'AUDITORIA' && adminHome)
        && !(item.electoral && !seesResults)).flatMap(item => {
        if (item.name !== 'ADMIN' || auth?.canEditElectoral !== false) return [item];
        return hasPerm('manage.users') ? [{ ...item, href: '/admin/usuarios', label: 'Usuarios', icon: 'USUARIOS' }] : [];
    });
}

function CampaignBadge({ campaign, className = '' }) {
    if (!campaign?.name) return null;
    return (
        <span
            className={`inline-flex items-center gap-1.5 min-w-0 px-2.5 py-1 rounded-full bg-white/10 border border-white/15 text-[11px] leading-tight ${className}`}
            title={`Grupo político: ${campaign.name}`}
        >
            <span className="text-white/80 flex-shrink-0">Grupo político:</span>
            <span className="font-semibold text-white/90 truncate">{campaign.name}</span>
        </span>
    );
}

const ICONS_EXTRA = {
    EVENTOS: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <rect x="3" y="5" width="18" height="16" rx="2" />
            <path d="M16 3v4M8 3v4M3 10h18" strokeLinecap="round" />
            <path d="M8 14h2m4 0h2m-8 3h2" strokeLinecap="round" />
        </svg>
    ),
    EMPRESARIOS: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5" aria-hidden="true">
            <rect x="3" y="7" width="18" height="13" rx="2" />
            <path d="M9 7V5a2 2 0 012-2h2a2 2 0 012 2v2M3 13h18" strokeLinecap="round" />
        </svg>
    ),
    ADMIN: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.573-1.066z" strokeLinecap="round" strokeLinejoin="round" />
            <circle cx="12" cy="12" r="3" />
        </svg>
    ),
    TERRITORIO: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 011.447-.894L9 7m0 13l6-3m-6 3V7m6 10l4.553 2.276A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 0L9 7" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
    USUARIOS: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2" strokeLinecap="round" />
            <circle cx="9" cy="7" r="4" />
            <path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75" strokeLinecap="round" />
        </svg>
    ),
    CAMPANAS_ELECTORALES: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5" aria-hidden="true">
            <path d="M5 21V4m0 0h11l-2 4 2 4H5" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
    AYUDAS: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5" aria-hidden="true">
            <path d="M12 20.5s-7.5-4.6-7.5-10.2A4.3 4.3 0 0112 7.7a4.3 4.3 0 017.5 2.6c0 5.6-7.5 10.2-7.5 10.2z" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
    REPORTES: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5" aria-hidden="true">
            <path d="M9 4h6a1 1 0 011 1v1H8V5a1 1 0 011-1z" strokeLinejoin="round" />
            <path d="M8 5H6a1 1 0 00-1 1v14a1 1 0 001 1h12a1 1 0 001-1V6a1 1 0 00-1-1h-2" strokeLinejoin="round" />
            <path d="M9 11h6M9 15h6M9 19h3" strokeLinecap="round" />
        </svg>
    ),
    AUDITORIA: (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className="w-5 h-5">
            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" strokeLinecap="round" strokeLinejoin="round" />
            <path d="M9 12l2 2 4-4" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    ),
};

const SIDEBAR_KEY = 'sidebar-plegado';

// The desktop side menu folded to its icons, remembered in this browser (storage may be blocked: then it opens).
// Without a saved choice the menu starts folded on a tablet (600-1023 px: the content needs the room) and open from 1024 px.
export const SIDEBAR_ANCHO_ABIERTO = 1024;

function guardado() {
    try {
        const saved = window.localStorage.getItem(SIDEBAR_KEY);
        if (saved === '1' || saved === '0') return saved;
    } catch { /* storage blocked: decide by width */ }
    return null;
}

export function useSidebarCollapsed() {
    const [collapsed, setCollapsed] = useState(() => {
        const saved = guardado();
        if (saved !== null) return saved === '1';
        return typeof window !== 'undefined' && window.innerWidth < SIDEBAR_ANCHO_ABIERTO;
    });
    const manual = useRef(false);

    // Turning the tablet follows the width, but only while the user has not chosen (saved or just toggled): a choice is never overridden.
    useEffect(() => {
        let timer;
        function alCambiar() {
            clearTimeout(timer);
            timer = setTimeout(() => {
                if (manual.current || guardado() !== null) return;
                setCollapsed(window.innerWidth < SIDEBAR_ANCHO_ABIERTO);
            }, 150);
        }
        window.addEventListener('resize', alCambiar);
        return () => { clearTimeout(timer); window.removeEventListener('resize', alCambiar); };
    }, []);

    function toggle() {
        manual.current = true;
        setCollapsed(prev => {
            const next = !prev;
            try { window.localStorage.setItem(SIDEBAR_KEY, next ? '1' : '0'); } catch { /* not remembered, still folds */ }
            return next;
        });
    }
    return [collapsed, toggle];
}

/* ── Password Change Modal ── */
function PasswordModal({ open, onClose }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        current_password: '', new_password: '', new_password_confirmation: '',
    });
    const [success, setSuccess] = useState(false);

    if (!open) return null;

    function handleSubmit(e) {
        e.preventDefault();
        post('/cambiar-password', {
            onSuccess: () => { reset(); setSuccess(true); setTimeout(() => { setSuccess(false); onClose(); }, 2000); },
        });
    }

    const inputCls = "w-full px-4 py-3 border border-[var(--color-line)] rounded-lg text-[16px] focus:outline-none focus:border-[var(--color-primary)]";

    return (
        <>
            <div className="fixed inset-0 bg-black/50 z-50" onClick={onClose} />
            <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div className="bg-white rounded-2xl shadow-2xl w-full max-w-[400px] overflow-hidden">
                    <div className="bg-[var(--color-primary)] text-white px-6 py-5 flex items-center justify-between">
                        <h2 className="text-[18px] font-extrabold">CAMBIAR CONTRASEÑA</h2>
                        <button onClick={onClose} className="w-10 h-10 rounded-full bg-white/15 flex items-center justify-center active:bg-white/30">
                            <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5}><path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                        </button>
                    </div>
                    <form onSubmit={handleSubmit} className="p-6 space-y-4">
                        {success && <div className="px-4 py-3 bg-emerald-50 border border-emerald-200 rounded-lg text-[14px] font-semibold text-emerald-700">Contraseña actualizada</div>}
                        <div>
                            <label className="block text-[13px] font-bold text-[var(--color-ink-faint)] mb-1">Contraseña actual</label>
                            <input type="password" className={inputCls} value={data.current_password} onChange={e => setData('current_password', e.target.value)} required />
                            {errors.current_password && <p className="text-[12px] text-red-500 mt-1">{errors.current_password}</p>}
                        </div>
                        <div>
                            <label className="block text-[13px] font-bold text-[var(--color-ink-faint)] mb-1">Nueva contraseña</label>
                            <input type="password" className={inputCls} value={data.new_password} onChange={e => setData('new_password', e.target.value)} required placeholder="Minimo 8 caracteres" />
                            {errors.new_password && <p className="text-[12px] text-red-500 mt-1">{errors.new_password}</p>}
                        </div>
                        <div>
                            <label className="block text-[13px] font-bold text-[var(--color-ink-faint)] mb-1">Confirmar nueva contraseña</label>
                            <input type="password" className={inputCls} value={data.new_password_confirmation} onChange={e => setData('new_password_confirmation', e.target.value)} required />
                        </div>
                        <button type="submit" disabled={processing} className="w-full px-6 py-3.5 bg-[var(--color-primary)] text-white text-[16px] font-bold rounded-xl disabled:opacity-50">
                            {processing ? 'Guardando...' : 'Cambiar contraseña'}
                        </button>
                    </form>
                </div>
            </div>
        </>
    );
}

/* ── Mobile Export Sheet ── */
function MobileExportSheet({ open, onClose, url, canExport = true, canReportes = false }) {
    if (!open) return null;

    function getExportUrl(format) {
        const currentUrl = new URL(window.location.href);
        const params = new URLSearchParams(currentUrl.search);
        const inertiaUrl = url.includes('?') ? url : '';
        if (inertiaUrl) {
            const inertiaParams = new URLSearchParams(inertiaUrl.split('?')[1] || '');
            for (const [k, v] of inertiaParams) {
                if (!params.has(k)) params.set(k, v);
            }
        }
        const path = currentUrl.pathname;
        let source = 'mapa-politico', title = 'Mapa Politico';
        if (path.startsWith('/senado')) { source = 'senado'; title = 'Senado'; }
        else if (path.startsWith('/camara')) { source = 'camara'; title = 'Camara'; }
        else if (path.startsWith('/gobernador')) { source = 'gobernador'; title = 'Gobernador'; }
        else if (path.startsWith('/asamblea')) { source = 'asamblea'; title = 'Asamblea'; }
        else if (path.startsWith('/votantes')) { source = 'votantes'; title = 'Votantes'; }
        const pathParts = path.split('/').filter(Boolean);
        if (pathParts.length >= 2 && pathParts[1].length > 10) params.set('municipio', pathParts[1]);
        params.set('source', source);
        params.set('title', title);
        return `/exportar/${format}?${params.toString()}`;
    }

    return (
        <>
            <div className="fixed inset-0 bg-black/50 z-50" onClick={onClose} />
            <div className="fixed bottom-0 left-0 right-0 z-50 bg-white rounded-t-3xl safe-bottom animate-slide-up">
                <div className="w-12 h-1.5 bg-gray-300 rounded-full mx-auto mt-3" />
                <div className="px-6 pt-5 pb-3">
                    <h3 className="text-[18px] font-extrabold text-[var(--color-ink)]">Descargar datos</h3>
                    <p className="text-[14px] text-[var(--color-ink-faint)] mt-1">{canExport ? 'Elige el formato para exportar' : 'Arma tu lista y descárgala'}</p>
                </div>
                <div className="px-4 pb-6 space-y-3">
                    {canReportes && (
                    <Link
                        href="/reportes"
                        onClick={onClose}
                        className="flex items-center gap-4 px-5 py-5 bg-blue-50 border-2 border-blue-200 rounded-2xl active:bg-blue-100 transition-colors"
                    >
                        <div className="w-14 h-14 rounded-xl bg-[var(--color-primary)] flex items-center justify-center flex-shrink-0 text-white [&>svg]:w-7 [&>svg]:h-7">
                            {ICONS_EXTRA.REPORTES}
                        </div>
                        <div>
                            <p className="text-[17px] font-bold text-[var(--color-primary)]">Reportes</p>
                            <p className="text-[16px] text-[var(--color-ink-soft)]">Elige a quiénes y qué datos, y descarga tu lista</p>
                        </div>
                    </Link>
                    )}
                    {canExport && (<>
                    <a
                        href={getExportUrl('excel')}
                        onClick={(e) => { e.preventDefault(); const destino = getExportUrl('excel'); onClose(); descargarExportacion(destino); }}
                        className="flex items-center gap-4 px-5 py-5 bg-emerald-50 border-2 border-emerald-200 rounded-2xl active:bg-emerald-100 transition-colors"
                    >
                        <div className="w-14 h-14 rounded-xl bg-emerald-500 flex items-center justify-center flex-shrink-0">
                            <svg className="w-7 h-7 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}><path strokeLinecap="round" strokeLinejoin="round" d="M3 10h18M3 14h18m-9-4v8m-7 0h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>
                        </div>
                        <div>
                            <p className="text-[17px] font-bold text-emerald-800">Excel</p>
                            <p className="text-[13px] text-emerald-600">Archivo .xlsx para abrir en Excel</p>
                        </div>
                    </a>
                    <a
                        href={getExportUrl('pdf')}
                        onClick={(e) => { e.preventDefault(); const destino = getExportUrl('pdf'); onClose(); descargarExportacion(destino); }}
                        className="flex items-center gap-4 px-5 py-5 bg-red-50 border-2 border-red-200 rounded-2xl active:bg-red-100 transition-colors"
                    >
                        <div className="w-14 h-14 rounded-xl bg-red-500 flex items-center justify-center flex-shrink-0">
                            <svg className="w-7 h-7 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.5}><path strokeLinecap="round" strokeLinejoin="round" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" /></svg>
                        </div>
                        <div>
                            <p className="text-[17px] font-bold text-red-800">PDF</p>
                            <p className="text-[13px] text-red-600">Documento para imprimir o compartir</p>
                        </div>
                    </a>
                    </>)}
                    <button onClick={onClose} className="w-full py-4 text-[16px] font-bold text-[var(--color-ink-faint)] rounded-2xl border-2 border-gray-200 active:bg-gray-100 mt-2">
                        Cancelar
                    </button>
                </div>
            </div>
        </>
    );
}

export default function AppLayout({ children, title, breadcrumb }) {
    const { url, props } = usePage();
    const auth = props.auth?.user;
    const perms = auth?.permissions || [];
    const hasPerm = (p) => perms.includes('*') || perms.includes(p);
    const visibleItems = menuItems(SIDEBAR_ITEMS, auth, hasPerm, props.features);
    const canExport = canExportFrom(url.split('?')[0], hasPerm);
    const canReportes = hasPerm('view.reportes');
    // The Exportar tab opens a sheet with the screen's Excel/PDF and, with view.reportes, the Reportes entry.
    const showExportTab = canExport || canReportes;
    const canSeeCompromisos = hasPerm('view.eventos') || hasPerm('manage.eventos') || hasPerm('view.empresarios') || hasPerm('manage.empresarios');
    const tabItems = visibleItems.filter(item => !item.desktopOnly);
    // Six tabs (with Exportar) at 360px only fit with the smaller label. The bar keeps its 72px, so «Tamaño del texto»
    // grows these labels only up to 1px (the value carries the variable, so lib/escalaTexto leaves it alone); a long
    // word goes to a second line (TextoTab) instead of being cut with «…».
    const tabLabelCls = tabItems.length + (showExportTab ? 1 : 0) > 5
        ? 'text-[min(calc(11px*var(--a11y-texto,1)),12px)]'
        : 'text-[min(calc(12px*var(--a11y-texto,1)),13px)]';
    const tabTextoCls = `${tabLabelCls} font-bold leading-[1.1] text-center max-w-full px-0.5 line-clamp-2 hyphens-auto break-words`;
    const [navigating, setNavigating] = useState(false);
    const [exportSheetOpen, setExportSheetOpen] = useState(false);
    const [offlineAlert, setOfflineAlert] = useState(false);
    const [mobileUserMenu, setMobileUserMenu] = useState(false);
    const [showPasswordModal, setShowPasswordModal] = useState(false);
    const [sidebarCollapsed, toggleSidebar] = useSidebarCollapsed();
    const grupoVista = props.grupoVista;
    // «2027» hangs from Mapa Político: folded by default, opened by the user (remembered) and always open while viewing 2027.
    const en2027 = esVista2027(url);
    const [submenuMapaElegido, setSubmenuMapaElegido] = useState(() => {
        try { return window.localStorage.getItem(SUBMENU_MAPA_KEY) === '1'; } catch { return false; }
    });
    const submenuMapaAbierto = en2027 || submenuMapaElegido;
    function alternarSubmenuMapa() {
        if (en2027) return;
        setSubmenuMapaElegido(prev => {
            const next = !prev;
            try { window.localStorage.setItem(SUBMENU_MAPA_KEY, next ? '1' : '0'); } catch { /* not remembered, still toggles */ }
            return next;
        });
    }
    // enFila: the link is inside a row that already draws the background (Mapa Político with its chevron).
    const enlaceMenu = (item, enFila = false) => {
        const isActive = itemActivo(item, url);
        // Folded, «2027» is an entry of its own under Mapa (same size as the others); open, it is the indented child.
        const hijoPlegado = item.child && sidebarCollapsed;
        const hijoAbierto = item.child && !sidebarCollapsed;
        return (
            <Link
                key={item.name}
                href={item.href}
                prefetch="hover"
                title={hijoPlegado ? 'Mapa Político · 2027' : sidebarCollapsed ? item.label : undefined}
                aria-label={sidebarCollapsed ? item.label : undefined}
                aria-current={isActive ? 'page' : undefined}
                className={`
                    relative flex items-center gap-3 py-2.5 min-h-[44px] transition-all font-semibold tracking-wide focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60
                    ${enFila ? 'flex-1 min-w-0 whitespace-nowrap rounded-l-lg pl-3 pr-1 text-[13px]' : `rounded-lg ${hijoAbierto ? 'min-h-[44px] pl-10 pr-3 text-[12px]' : `px-3 text-[13px] ${sidebarCollapsed ? 'justify-center' : ''}`}`}
                    ${enFila
                        ? (isActive ? 'text-white' : 'text-white/50 hover:text-white/90')
                        : isActive
                            ? 'bg-white/15 text-white shadow-sm'
                            : 'text-white/50 hover:text-white/90 hover:bg-white/8'
                    }
                `}
            >
                {isActive && (
                    <div className="absolute left-0 top-1/2 -translate-y-1/2 w-[3px] h-5 bg-[var(--color-accent)] rounded-r-full" />
                )}
                {hijoAbierto
                    ? <span aria-hidden="true" className="absolute left-6 top-1/2 -translate-y-1/2 w-1.5 h-1.5 rounded-full bg-current opacity-60" />
                    : hijoPlegado
                        ? <span aria-hidden="true" className="flex-shrink-0 w-5 h-5 flex items-center justify-center rounded-[5px] border-[1.8px] border-current text-[10px] font-extrabold leading-none tracking-tight">27</span>
                        : <span className="flex-shrink-0">{ICONS[item.icon ?? item.name] || ICONS_EXTRA[item.icon ?? item.name]}</span>}
                {!sidebarCollapsed && <span>{item.label}</span>}
            </Link>
        );
    };

    useEffect(() => {
        let navTimeout;
        const removeStart = router.on('start', () => {
            setNavigating(true);
            // Auto-dismiss spinner after 5s to prevent stuck loading
            navTimeout = setTimeout(() => setNavigating(false), 5000);
        });
        const removeFinish = router.on('finish', () => { setNavigating(false); clearTimeout(navTimeout); });
        const removeError = router.on('error', () => { setNavigating(false); clearTimeout(navTimeout); });
        return () => { removeStart(); removeFinish(); removeError(); clearTimeout(navTimeout); };
    }, []);

    return (
        <div className="min-h-screen bg-[var(--color-bg)]" style={{ '--menu-ancho': sidebarCollapsed ? '64px' : '200px' }}>
            {/* Header */}
            <header className="bg-[var(--color-primary)] text-white relative z-40 safe-top">
                <div className="flex items-center justify-between px-3 tablet:px-6 h-11 tablet:h-14">
                    <div className="flex items-center gap-3 min-w-0">
                        <Link href="/" className="flex items-center gap-2 tablet:gap-3 flex-shrink-0">
                            <div className="w-6 h-4 tablet:w-7 tablet:h-5 rounded-[3px] overflow-hidden flex flex-col flex-shrink-0 shadow-sm">
                                <span className="flex-[2] bg-[#FCD116]" />
                                <span className="flex-1 bg-[#003893]" />
                                <span className="flex-1 bg-[#CE1126]" />
                            </div>
                            <div>
                                <p className="text-[11px] tablet:text-[13px] font-bold tracking-wide leading-tight">ELECTORAL</p>
                                <p className="text-[8px] tablet:text-[9px] text-white/50 tracking-[0.2em] hidden tablet:block">SANTANDER</p>
                            </div>
                        </Link>
                        {grupoVista?.options?.length > 1
                            ? <GrupoPoliticoSelector vista={grupoVista} className="max-w-[52vw] tablet:max-w-[170px] lg:max-w-[320px]" />
                            : <CampaignBadge campaign={auth?.campaign} className="max-w-[46vw] tablet:max-w-[150px] lg:max-w-[260px]" />}
                    </div>

                    {/* Every search result is an electoral page: no search for a group without the results. */}
                    <div className="hidden tablet:block flex-1 min-w-0 max-w-lg mx-3 lg:mx-8">
                        {auth?.seesElectoralResults !== false && <GlobalSearch />}
                    </div>

                    {/* Header actions from 600 px (tablet and desktop) */}
                    <div className="hidden tablet:flex items-center gap-2 flex-shrink-0">
                        <OfflineIndicator />
                        {canSeeCompromisos && <CompromisosCampana />}
                        {canExport && <ExportButtons url={url} />}
                        <div className="relative group">
                            <button className="flex items-center gap-2 hover:bg-white/10 rounded-lg px-2 py-1.5 transition-colors">
                                <div className="w-8 h-8 rounded-full bg-white/15 border border-white/20 flex items-center justify-center text-white text-[12px] font-bold flex-shrink-0">
                                    {auth?.name?.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase() || 'U'}
                                </div>
                                <div className="text-right hidden lg:block">
                                    <p className="text-[11px] font-semibold text-white/90 leading-tight">{auth?.name || 'Usuario'}</p>
                                    <p className="text-[9px] text-white/40">{auth?.role || auth?.email || ''}</p>
                                </div>
                            </button>
                            <div className="absolute right-0 top-full mt-1 w-48 bg-white rounded-lg shadow-xl border border-gray-200 opacity-0 invisible group-hover:opacity-100 group-hover:visible group-focus-within:opacity-100 group-focus-within:visible transition-all z-50">
                                <div className="px-4 py-3 border-b border-gray-100">
                                    <p className="text-[12px] font-semibold text-[var(--color-ink)] truncate">{auth?.name}</p>
                                    <p className="text-[10px] text-[var(--color-ink-faint)] truncate">{auth?.email}</p>
                                </div>
                                <Link href="/perfil" className="block w-full text-left px-4 py-2.5 text-[12px] text-[var(--color-ink-soft)] hover:bg-gray-50 transition-colors border-b border-gray-100">
                                    {auth?.whatsapp?.allowed || auth?.whatsapp?.linked ? 'Mi perfil y WhatsApp' : 'Mi perfil'}
                                </Link>
                                <button onClick={() => setShowPasswordModal(true)} className="w-full text-left px-4 py-2.5 text-[12px] text-[var(--color-ink-soft)] hover:bg-gray-50 transition-colors border-b border-gray-100">
                                    Cambiar contraseña
                                </button>
                                <button onClick={() => logout(auth)} className="w-full text-left px-4 py-2.5 text-[12px] text-[var(--color-ink-soft)] hover:bg-gray-50 transition-colors">
                                    Cerrar sesión
                                </button>
                            </div>
                        </div>
                    </div>

                    {/* Phone: offline + user menu */}
                    <div className="tablet:hidden flex items-center gap-1.5">
                        <OfflineIndicator />
                        {canSeeCompromisos && <CompromisosCampana />}
                        <button
                            onClick={() => setMobileUserMenu(!mobileUserMenu)}
                            className="w-9 h-9 rounded-full bg-white/15 flex items-center justify-center active:bg-white/30 text-white text-[11px] font-bold"
                        >
                            {auth?.name?.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase() || 'U'}
                        </button>
                    </div>
                </div>

                {/* Breadcrumb — from 600 px */}
                {breadcrumb && (
                    <div className={`hidden tablet:flex bg-black/15 px-4 ${sidebarCollapsed ? 'tablet:pl-[calc(64px+1.5rem)]' : 'tablet:pl-[calc(200px+1.5rem)]'} py-1.5 text-[11px] items-center gap-1.5 text-white/60`}>
                        {breadcrumb.map((item, i) => (
                            <span key={i} className="flex items-center gap-1.5">
                                {i > 0 && <span className="text-white/25">/</span>}
                                {item.href ? (
                                    <Link href={item.href} className="hover:text-white transition-colors">{item.label}</Link>
                                ) : (
                                    <span className="text-white/90 font-semibold">{item.label}</span>
                                )}
                            </span>
                        ))}
                    </div>
                )}
                {/* Mobile search bar */}
                {auth?.seesElectoralResults !== false && (
                    <div className="tablet:hidden bg-[var(--color-primary-dark)] px-3 py-2">
                        <GlobalSearch />
                    </div>
                )}
            </header>

            {grupoVista?.createBlocked && (
                <div role="status" className="bg-amber-50 border-b border-amber-200 text-amber-900 px-4 tablet:px-6 py-2.5 text-[15px] font-semibold">
                    {grupoVista.createBlocked}
                </div>
            )}

            {/* Mobile user menu (bottom sheet) */}
            {mobileUserMenu && (
                <>
                    <div className="fixed inset-0 bg-black/50 z-50" onClick={() => setMobileUserMenu(false)} />
                    <div className="fixed bottom-0 left-0 right-0 z-50 bg-white rounded-t-3xl safe-bottom animate-slide-up">
                        <div className="w-12 h-1.5 bg-gray-300 rounded-full mx-auto mt-3" />
                        <div className="px-6 pt-4 pb-2">
                            <p className="text-[16px] font-bold text-[var(--color-ink)]">{auth?.name}</p>
                            <p className="text-[13px] text-[var(--color-ink-faint)]">{auth?.email}</p>
                            {auth?.campaign?.name && (
                                <p className="text-[14px] text-[var(--color-ink-soft)] mt-1">Grupo político: <span className="font-semibold text-[var(--color-ink)]">{auth.campaign.name}</span></p>
                            )}
                        </div>
                        <div className="px-4 pb-6 space-y-2">
                            <Link href="/perfil" onClick={() => setMobileUserMenu(false)} className="w-full flex items-center gap-4 px-5 py-4 rounded-2xl active:bg-gray-100 transition-colors">
                                <svg className="w-6 h-6 text-[#128C4A]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 0a12 12 0 0 0-10.4 18L0 24l6.2-1.6A12 12 0 1 0 12 0Zm0 21.8a9.8 9.8 0 0 1-5-1.4l-.4-.2-3.7 1 1-3.7-.2-.4A9.8 9.8 0 1 1 12 21.8Z" /></svg>
                                <span className="text-[16px] font-semibold text-[var(--color-ink)]">{auth?.whatsapp?.allowed || auth?.whatsapp?.linked ? 'Mi perfil y WhatsApp' : 'Mi perfil'}</span>
                            </Link>
                            <button onClick={() => { setMobileUserMenu(false); setShowPasswordModal(true); }} className="w-full flex items-center gap-4 px-5 py-4 rounded-2xl active:bg-gray-100 transition-colors">
                                <svg className="w-6 h-6 text-[var(--color-ink-faint)]" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" /></svg>
                                <span className="text-[16px] font-semibold text-[var(--color-ink)]">Cambiar contraseña</span>
                            </button>
                            <button onClick={() => { setMobileUserMenu(false); logout(auth); }} className="w-full flex items-center gap-4 px-5 py-4 rounded-2xl active:bg-red-50 transition-colors">
                                <svg className="w-6 h-6 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" /></svg>
                                <span className="text-[16px] font-semibold text-red-600">Cerrar sesión</span>
                            </button>
                        </div>
                    </div>
                </>
            )}

            {/* Password change modal */}
            <PasswordModal open={showPasswordModal} onClose={() => setShowPasswordModal(false)} />

            <div className="flex">
                {/* Sidebar — from 600 px (tablet and desktop) */}
                <aside
                    aria-label="Menú principal"
                    className={`hidden tablet:flex sticky top-0 left-0 z-0 ${sidebarCollapsed ? 'w-[64px]' : 'w-[200px]'} bg-[#002244] h-screen overflow-y-auto overflow-x-hidden flex-col transition-[width] duration-200`}
                >
                    <div className={`h-14 flex-shrink-0 flex items-end px-2 ${sidebarCollapsed ? 'justify-center' : 'justify-end'}`}>
                        <button
                            type="button"
                            onClick={toggleSidebar}
                            aria-expanded={!sidebarCollapsed}
                            aria-label={sidebarCollapsed ? 'Mostrar el menú' : 'Ocultar el menú'}
                            title={sidebarCollapsed ? 'Mostrar el menú' : 'Ocultar el menú'}
                            className="w-11 h-11 flex items-center justify-center rounded-lg text-white/70 hover:text-white hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60 transition-colors"
                        >
                            <svg className={`w-5 h-5 transition-transform ${sidebarCollapsed ? 'rotate-180' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.2} aria-hidden="true">
                                <path strokeLinecap="round" strokeLinejoin="round" d="M11 19l-7-7 7-7M19 19l-7-7 7-7" />
                            </svg>
                        </button>
                    </div>
                    <nav className="flex flex-col py-3 gap-0.5 px-2">
                        {visibleItems.map((item) => {
                            if (item.child) return null;
                            const hijo = item.name === 'MAPA' ? visibleItems.find(i => i.child) : null;
                            if (!hijo) return enlaceMenu(item);
                            if (sidebarCollapsed) return [enlaceMenu(item), enlaceMenu(hijo)];
                            return (
                                <div key={item.name} className="flex flex-col gap-0.5">
                                    <div className={`flex items-stretch rounded-lg transition-all ${itemActivo(item, url) ? 'bg-white/15 shadow-sm' : 'hover:bg-white/8'}`}>
                                        {enlaceMenu(item, true)}
                                        <button
                                            type="button"
                                            onClick={alternarSubmenuMapa}
                                            aria-expanded={submenuMapaAbierto}
                                            aria-controls={SUBMENU_MAPA_ID}
                                            aria-disabled={en2027 ? true : undefined}
                                            aria-label={submenuMapaAbierto ? 'Ocultar submenú de Mapa Politico' : 'Mostrar submenú de Mapa Politico'}
                                            title={en2027 ? 'Abierto mientras ves 2027' : undefined}
                                            className="relative w-11 min-h-[44px] flex-shrink-0 flex items-center justify-center rounded-r-lg text-white/60 hover:text-white hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60 transition-colors before:content-[''] before:absolute before:inset-x-0 before:-inset-y-1"
                                        >
                                            <svg className={`w-4 h-4 motion-safe:transition-transform motion-safe:duration-150 ${submenuMapaAbierto ? '' : '-rotate-90'}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} aria-hidden="true" focusable="false"><path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" /></svg>
                                        </button>
                                    </div>
                                    <div id={SUBMENU_MAPA_ID} hidden={!submenuMapaAbierto} className={submenuMapaAbierto ? 'submenu-abre' : undefined}>
                                        {enlaceMenu(hijo)}
                                    </div>
                                </div>
                            );
                        })}
                    </nav>
                </aside>

                {/* Main content — pb-24 on a phone for the tab bar */}
                <main className="flex-1 min-w-0 pb-24 tablet:pb-0">
                    {children}
                </main>
            </div>

            {/* ══ Bottom Tab Bar — phone only (< 600 px), BIG for elderly users ══ */}
            <nav data-barra-inferior className="tablet:hidden fixed bottom-0 left-0 right-0 z-40 bg-[#002244] safe-bottom shadow-[0_-4px_20px_rgba(0,0,0,0.3)]">
                <div className="flex items-stretch h-[72px]">
                    {tabItems.map((item) => {
                        // No «2027» tab on a phone: the Mapa tab stays lit in that view too.
                        const isActive = url === item.href || (item.href !== '/' && url.startsWith(item.href));
                        return (
                            <Link
                                key={item.name}
                                href={item.href}
                                className={`flex flex-col items-center justify-center flex-1 min-w-0 gap-1 transition-colors active:bg-white/10 ${
                                    isActive ? 'text-[var(--color-accent)]' : 'text-white/50'
                                }`}
                            >
                                <span className="w-7 h-7 flex items-center justify-center [&>svg]:w-7 [&>svg]:h-7">
                                    {ICONS[item.icon ?? item.name] || ICONS_EXTRA[item.icon ?? item.name]}
                                </span>
                                <span className={tabTextoCls}><TextoTab texto={item.tabLabel ?? item.label} /></span>
                                {isActive && <span className="w-6 h-[3px] bg-[var(--color-accent)] rounded-full" />}
                            </Link>
                        );
                    })}

                    {/* Exportar Excel/PDF (and Reportes) */}
                    {showExportTab && (
                    <button
                        onClick={() => setExportSheetOpen(true)}
                        className="flex flex-col items-center justify-center flex-1 min-w-0 gap-1 text-white/50 active:bg-white/10 transition-colors"
                    >
                        <svg className="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={1.8}>
                            <path strokeLinecap="round" strokeLinejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                        <span className={tabTextoCls}><TextoTab texto="Exportar" /></span>
                    </button>
                    )}
                </div>
            </nav>

            {/* Spinner global de navegación — sutil, no bloquea */}
            {navigating && (
                <div className="fixed top-0 left-0 right-0 z-50 h-1 bg-[var(--color-primary)] animate-pulse" />
            )}

            {/* Offline navigation alert */}
            {offlineAlert && (
                <div className="fixed top-16 left-1/2 -translate-x-1/2 z-50 px-5 py-4 bg-red-500 text-white rounded-2xl shadow-2xl flex items-center gap-3 max-w-[90vw] animate-slide-up">
                    <svg className="w-7 h-7 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}><path strokeLinecap="round" strokeLinejoin="round" d="M18.364 5.636a9 9 0 010 12.728M5.636 18.364a9 9 0 010-12.728" /><line x1="4" y1="4" x2="20" y2="20" strokeLinecap="round" strokeWidth={2.5} /></svg>
                    <div>
                        <p className="text-[15px] font-bold">Sin conexion</p>
                        <p className="text-[13px] text-white/80">No puedes navegar sin internet</p>
                    </div>
                </div>
            )}

            {/* Mobile export bottom sheet */}
            <MobileExportSheet open={exportSheetOpen} onClose={() => setExportSheetOpen(false)} url={url} canExport={canExport} canReportes={canReportes} />
        </div>
    );
}
