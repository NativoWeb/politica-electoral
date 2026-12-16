import AppLayout from '@/Layouts/AppLayout';
import { Head, router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { ArrowDownTrayIcon, MagnifyingGlassIcon, PlusIcon, XMarkIcon } from '@heroicons/react/24/outline';
import { MapPinIcon } from '@heroicons/react/24/solid';
import AyudaDetalle from '@/Components/Ayudas/AyudaDetalle';
import AyudaFormModal from '@/Components/Ayudas/AyudaFormModal';
import EstadoChip, { Prioritaria } from '@/Components/Ayudas/EstadoChip';
import { failure, formatDate, request } from '@/lib/actas';
import { showGlobalToast } from '@/lib/api';
import { descargarExportacion } from '@/lib/exportDownload';
import { ESTADOS_ORDEN, cantidadFiltros, filtrosActivos, filtrosDesde, paginaDe, urlExportar, urlLista } from '@/lib/ayudas';

const inputCls = 'w-full min-w-0 px-3 py-2.5 min-h-[44px] border border-[var(--color-line-strong)] rounded-lg text-[15px] bg-white focus:outline-none focus:border-[var(--color-primary)]';
const labelCls = 'block text-[13px] font-bold text-[var(--color-ink-soft)] mb-1';
const COLUMNAS = 'lg:grid-cols-[96px_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)_150px_28px]';

function Resumen({ resumen, filtros, onEstado }) {
    const porEstado = resumen?.por_estado ?? {};
    const activo = filtros.estado;
    const base = 'min-h-[64px] text-left px-3 py-2 rounded-xl border-2 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)]';
    return (
        <div role="group" aria-label="Resumen por estado" className="grid grid-cols-2 lg:grid-cols-5 gap-3">
            <button type="button" aria-pressed={!activo} onClick={() => onEstado('')} className={`${base} ${!activo ? 'bg-blue-50 border-[var(--color-primary)]' : 'bg-white border-[var(--color-line)] hover:border-[var(--color-primary)]/50'}`}>
                <span className="block text-[24px] font-extrabold tabular-nums leading-none text-[var(--color-ink)]">{(resumen?.total ?? 0).toLocaleString('es-CO')}</span>
                <span className="block text-[13px] font-bold uppercase tracking-wide text-[var(--color-ink-soft)] mt-1">Total de ayudas</span>
            </button>
            {ESTADOS_ORDEN.map(codigo => (
                <button key={codigo} type="button" aria-pressed={activo === codigo} onClick={() => onEstado(activo === codigo ? '' : codigo)}
                    className={`${base} ${activo === codigo ? 'bg-blue-50 border-[var(--color-primary)]' : 'bg-white border-[var(--color-line)] hover:border-[var(--color-primary)]/50'}`}>
                    <span className="block text-[24px] font-extrabold tabular-nums leading-none text-[var(--color-ink)]">{(porEstado[codigo] ?? 0).toLocaleString('es-CO')}</span>
                    <EstadoChip estado={codigo} className="mt-1" />
                </button>
            ))}
        </div>
    );
}

function PorMunicipio({ filas: todas, filtros, onMunicipio, territorioLimitado }) {
    // With a limited territory «Sin municipio» is never visible to the user: it is not offered.
    const filas = territorioLimitado ? todas.filter(f => f.municipio_id !== null) : todas;
    if (!filas.length) return null;
    const ordenadas = [...filas].sort((a, b) => {
        if ((a.municipio_id === null) !== (b.municipio_id === null)) return a.municipio_id === null ? 1 : -1;
        return (b.total ?? 0) - (a.total ?? 0) || String(a.nombre).localeCompare(String(b.nombre), 'es');
    });
    return (
        <section aria-labelledby="ayudas-por-municipio" className="bg-white rounded-xl border border-[var(--color-line)]">
            <h2 id="ayudas-por-municipio" className="px-4 pt-3 pb-1 text-[16px] font-extrabold text-[var(--color-ink)]">Por municipio</h2>
            <p className="px-4 text-[13px] text-[var(--color-ink-soft)]">Toque un municipio para ver solo sus ayudas.</p>
            <ul className="p-2 max-h-[340px] overflow-y-auto">
                {ordenadas.map(f => {
                    const clave = f.municipio_id ?? 'sin';
                    const activo = filtros.municipio === clave;
                    const contenido = (
                        <>
                            <span className="flex items-center gap-2 min-w-0">
                                <MapPinIcon className="w-4 h-4 shrink-0 text-[var(--color-primary)]" aria-hidden="true" />
                                <span className="font-bold text-[15px] truncate">{f.nombre}</span>
                                <span className="ml-auto tabular-nums text-[15px] font-extrabold">{f.total}</span>
                            </span>
                            <span className="flex flex-wrap gap-1.5 mt-1">
                                {ESTADOS_ORDEN.filter(e => (f.por_estado?.[e] ?? 0) > 0).map(e => <EstadoChip key={e} estado={e} numero={f.por_estado[e]} className="!py-0.5 !text-[12px]" />)}
                            </span>
                        </>
                    );
                    return (
                        <li key={f.municipio_id ?? 'sin'}>
                            <button type="button" aria-pressed={activo} onClick={() => onMunicipio(activo ? '' : clave)} className={`w-full text-left px-3 py-2 min-h-[44px] rounded-lg hover:bg-blue-50 ${activo ? 'bg-blue-50 ring-2 ring-[var(--color-primary)]' : ''}`}>{contenido}</button>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function FilaAyuda({ a, onAbrir }) {
    const etiqueta = (t) => <span className="lg:hidden text-[13px] font-bold text-[var(--color-ink-soft)]">{t}: </span>;
    return (
        <li>
            <button type="button" onClick={() => onAbrir(a.id)} className={`w-full text-left min-h-[44px] px-3 py-3 border-b border-[var(--color-line)] hover:bg-blue-50 flex flex-col gap-1 lg:grid ${COLUMNAS} lg:gap-3 lg:items-center text-[15px] text-[var(--color-ink)]`}>
                <span className="flex items-center justify-between gap-2 flex-wrap lg:contents">
                    <span className="text-[14px] text-[var(--color-ink-soft)]">{formatDate(a.fecha_solicitud) || 'Sin fecha'}</span>
                    <span className="lg:col-start-7 lg:row-start-1"><EstadoChip estado={a.estado} /></span>
                </span>
                <span className="font-bold break-words">{a.tipo?.etiqueta}</span>
                <span className="break-words min-w-0">{etiqueta('Solicita')}{a.solicitante?.nombre}</span>
                <span className="break-words min-w-0">{etiqueta('Para')}{a.beneficiario?.nombre || <span className="text-[var(--color-ink-soft)]">—</span>}</span>
                <span className="break-words min-w-0">{etiqueta('Municipio')}{a.municipio?.nombre ?? 'Sin municipio'}</span>
                <span className="break-words min-w-0">{etiqueta('Entidad')}{a.entidad?.etiqueta ?? <span className="text-[var(--color-ink-soft)]">—</span>}</span>
                {a.prioritaria && <span className="lg:col-start-8 lg:row-start-1 lg:flex lg:justify-center"><Prioritaria conTexto="responsivo" /></span>}
            </button>
        </li>
    );
}

export default function AyudasIndex({ catalogos = {}, municipios = [], permisos = {}, territorio_limitado: territorioLimitado = false, filtros: filtrosProp = {} }) {
    const puedeGestionar = !!permisos.gestionar;
    const [filtros, setFiltros] = useState(() => filtrosDesde({ ...filtrosProp, page: paginaDe(filtrosProp) }));
    const [texto, setTexto] = useState(() => filtrosProp.q ?? '');
    const [lista, setLista] = useState({ loading: true, error: '', data: [], meta: null, resumen: null });
    const [recarga, setRecarga] = useState(0);
    const [formAbierto, setFormAbierto] = useState(false);
    const [detalle, setDetalle] = useState(null);
    const seq = useRef(0);
    const clave = JSON.stringify(filtrosActivos(filtros));
    const clavePropia = JSON.stringify(filtrosActivos(filtrosProp));

    // Browser back/forward: the URL (props) changed under us.
    useEffect(() => {
        const propios = JSON.parse(clavePropia);
        const nuevos = filtrosDesde({ ...propios, page: paginaDe(propios) });
        setFiltros(nuevos);
        setTexto(nuevos.q);
    }, [clavePropia]);

    useEffect(() => {
        const id = ++seq.current;
        setLista(l => ({ ...l, loading: true, error: '' }));
        request(urlLista(JSON.parse(clave))).then(res => {
            if (id !== seq.current) return;
            if (res.ok) setLista({ loading: false, error: '', data: res.body?.data ?? [], meta: res.body?.meta ?? null, resumen: res.body?.resumen ?? null });
            else setLista(l => ({ ...l, loading: false, error: failure(res, 'No se pudo cargar la lista de ayudas.') }));
        });
    }, [clave, recarga]);

    const actual = useRef(filtros);
    actual.current = filtros;

    const aplicar = useCallback((cambios, { conPagina = false } = {}) => {
        const siguiente = { ...actual.current, ...cambios };
        if (!conPagina) siguiente.page = '';
        actual.current = siguiente;
        setFiltros(siguiente);
        router.get('/ayudas', filtrosActivos(siguiente), { preserveState: true, preserveScroll: true, replace: true, only: ['filtros'] });
    }, []);

    // The search box waits for a pause in the typing before it filters.
    useEffect(() => {
        if (texto.trim() === filtros.q) return undefined;
        const t = setTimeout(() => aplicar({ q: texto.trim() }), 400);
        return () => clearTimeout(t);
    }, [texto, filtros.q, aplicar]);

    function limpiar() {
        setTexto('');
        setFiltros(filtrosDesde({}));
        router.get('/ayudas', {}, { preserveState: true, preserveScroll: true, replace: true, only: ['filtros'] });
    }

    const refrescar = () => setRecarga(n => n + 1);
    const hayFiltros = cantidadFiltros(filtros) > 0;
    const total = lista.resumen?.total ?? lista.meta?.total ?? lista.data.length;
    const vacio = !lista.loading && !lista.error && lista.data.length === 0;
    const paginaVacia = vacio && (lista.meta?.total ?? 0) > 0;
    const cambio = campo => e => aplicar({ [campo]: e.target.value });

    return (
        <AppLayout title="Ayudas">
            <Head title="Ayudas" />
            <div className="px-4 lg:px-6 pt-4 lg:pt-6 pb-6 space-y-4">
                <header className="rounded-2xl bg-[var(--color-primary)] text-white px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h1 className="text-[24px] lg:text-[28px] font-extrabold" style={{ fontFamily: 'var(--font-heading)' }}>Ayudas</h1>
                        <p className="text-[14px] text-white/85">Solicitudes de ayuda y traslados: salud, ubicación de docentes, traslados de policía y otras.</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {puedeGestionar && (
                            <button type="button" onClick={() => setFormAbierto(true)} className="min-h-[48px] px-5 rounded-xl bg-[var(--color-accent)] text-[var(--color-primary-dark)] text-[16px] font-extrabold inline-flex items-center gap-2">
                                <PlusIcon className="w-5 h-5" aria-hidden="true" />Nueva ayuda
                            </button>
                        )}
                        <button type="button" onClick={() => descargarExportacion(urlExportar(filtros), 'Ayudas')} className="min-h-[48px] px-4 rounded-xl border-2 border-white/70 text-white text-[15px] font-bold inline-flex items-center gap-2">
                            <ArrowDownTrayIcon className="w-5 h-5" aria-hidden="true" />Exportar Excel
                        </button>
                    </div>
                </header>

                <section aria-label="Filtros" className="bg-white rounded-xl border border-[var(--color-line)] p-3 lg:p-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        <div>
                            <label htmlFor="f-municipio" className={labelCls}>Municipio</label>
                            <select id="f-municipio" className={inputCls} value={filtros.municipio} onChange={cambio('municipio')}>
                                <option value="">Todos los municipios</option>
                                {territorioLimitado !== true && <option value="sin">Sin municipio</option>}
                                {municipios.map(m => <option key={m.id} value={m.id}>{m.nombre}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f-estado" className={labelCls}>Estado</label>
                            <select id="f-estado" className={inputCls} value={filtros.estado} onChange={cambio('estado')}>
                                <option value="">Todos los estados</option>
                                {(catalogos.estados ?? []).map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f-tipo" className={labelCls}>Tipo de ayuda</label>
                            <select id="f-tipo" className={inputCls} value={filtros.tipo} onChange={cambio('tipo')}>
                                <option value="">Todos los tipos</option>
                                {(catalogos.tipos ?? []).map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f-entidad" className={labelCls}>Entidad</label>
                            <select id="f-entidad" className={inputCls} value={filtros.entidad} onChange={cambio('entidad')}>
                                <option value="">Todas las entidades</option>
                                {(catalogos.entidades ?? []).map(o => <option key={o.codigo} value={o.codigo}>{o.etiqueta}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="f-desde" className={labelCls}>Desde (fecha de solicitud)</label>
                            <input id="f-desde" type="date" className={inputCls} value={filtros.desde} max={filtros.hasta || undefined} onChange={cambio('desde')} />
                        </div>
                        <div>
                            <label htmlFor="f-hasta" className={labelCls}>Hasta</label>
                            <input id="f-hasta" type="date" className={inputCls} value={filtros.hasta} min={filtros.desde || undefined} onChange={cambio('hasta')} />
                        </div>
                        <div className="sm:col-span-2">
                            <label htmlFor="f-buscar" className={labelCls}>Buscar</label>
                            <div className="relative">
                                <MagnifyingGlassIcon className="w-5 h-5 absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-ink-soft)] pointer-events-none" aria-hidden="true" />
                                <input id="f-buscar" type="search" className={`${inputCls} pl-10`} value={texto} onChange={e => setTexto(e.target.value)} placeholder="Nombre, cédula o descripción" autoComplete="off" />
                            </div>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-3 mt-3">
                        <label className="inline-flex items-center gap-2 min-h-[44px] text-[15px] font-semibold text-[var(--color-ink)]">
                            <input type="checkbox" className="w-5 h-5" checked={!!filtros.prioritaria} onChange={e => aplicar({ prioritaria: e.target.checked ? '1' : '' })} />
                            Solo prioritarias
                        </label>
                        <button type="button" onClick={limpiar} disabled={!hayFiltros && !texto} className="min-h-[44px] px-4 rounded-lg border-2 border-[var(--color-line-strong)] text-[15px] font-bold text-[var(--color-ink-soft)] inline-flex items-center gap-2 disabled:opacity-50">
                            <XMarkIcon className="w-5 h-5" aria-hidden="true" />Limpiar filtros
                        </button>
                    </div>
                </section>

                <Resumen resumen={lista.resumen} filtros={filtros} onEstado={estado => aplicar({ estado })} />
                <PorMunicipio filas={lista.resumen?.por_municipio ?? []} filtros={filtros} onMunicipio={municipio => aplicar({ municipio })} territorioLimitado={territorioLimitado === true} />

                <section aria-labelledby="ayudas-lista" className="bg-white rounded-xl border border-[var(--color-line)] overflow-hidden">
                    <h2 id="ayudas-lista" className="px-4 pt-3 pb-2 text-[16px] font-extrabold text-[var(--color-ink)]">
                        Lista de ayudas{lista.meta ? <span className="font-semibold text-[var(--color-ink-soft)]"> · {total.toLocaleString('es-CO')} en total</span> : null}
                    </h2>
                    <div aria-hidden="true" className={`hidden lg:grid ${COLUMNAS} gap-3 px-3 py-2 bg-gray-50 border-y border-[var(--color-line)] text-[12px] font-bold uppercase tracking-wide text-[var(--color-ink-soft)]`}>
                        <span>Fecha</span><span>Tipo</span><span>Solicitante</span><span>Para quién</span><span>Municipio</span><span>Entidad</span><span>Estado</span><span />
                    </div>
                    {lista.loading && <p role="status" className="px-4 py-6 text-[15px] text-[var(--color-ink-soft)]">Cargando ayudas…</p>}
                    {lista.error && (
                        <div role="alert" className="m-3 px-3 py-3 rounded-lg bg-red-50 border border-red-200">
                            <p className="text-[15px] font-semibold text-red-800">{lista.error}</p>
                            <button type="button" onClick={refrescar} className="mt-2 min-h-[44px] px-4 rounded-lg border-2 border-red-700 text-red-800 font-bold">Intentar de nuevo</button>
                        </div>
                    )}
                    {paginaVacia && (
                        <div className="px-4 py-8 text-center">
                            <p className="text-[17px] font-bold text-[var(--color-ink)]">Esta página ya no tiene ayudas.</p>
                            <button type="button" onClick={() => aplicar({ page: '' })} className="mt-3 min-h-[44px] px-4 rounded-lg border-2 border-[var(--color-primary)] text-[var(--color-primary)] font-bold">Ir a la primera página</button>
                        </div>
                    )}
                    {vacio && !paginaVacia && (
                        <div className="px-4 py-8 text-center">
                            <p className="text-[17px] font-bold text-[var(--color-ink)]">{hayFiltros ? 'No hay ayudas con estos filtros.' : 'Todavía no hay ayudas registradas.'}</p>
                            <p className="text-[15px] text-[var(--color-ink-soft)] mt-1">{hayFiltros ? 'Pruebe quitando algún filtro.' : puedeGestionar ? 'Cuando registre la primera, aparecerá aquí.' : 'Cuando alguien registre una, aparecerá aquí.'}</p>
                            <div className="mt-3 flex justify-center gap-2 flex-wrap">
                                {hayFiltros && <button type="button" onClick={limpiar} className="min-h-[44px] px-4 rounded-lg border-2 border-[var(--color-primary)] text-[var(--color-primary)] font-bold">Limpiar filtros</button>}
                                {!hayFiltros && puedeGestionar && <button type="button" onClick={() => setFormAbierto(true)} className="min-h-[44px] px-5 rounded-lg bg-[var(--color-primary)] text-white font-bold">Nueva ayuda</button>}
                            </div>
                        </div>
                    )}
                    {lista.data.length > 0 && (
                        <ul aria-label="Ayudas" className={lista.loading ? 'opacity-60' : ''}>
                            {lista.data.map(a => <FilaAyuda key={a.id} a={a} onAbrir={setDetalle} />)}
                        </ul>
                    )}
                    {lista.meta && lista.meta.last_page > 1 && (
                        <nav aria-label="Páginas de ayudas" className="flex flex-wrap items-center justify-between gap-2 px-3 py-3">
                            <button type="button" disabled={lista.meta.page <= 1 || lista.loading} onClick={() => aplicar({ page: lista.meta.page - 1 }, { conPagina: true })} className="min-h-[44px] min-w-[44px] px-4 rounded-lg border border-[var(--color-line-strong)] font-bold disabled:opacity-40">Anterior</button>
                            <span className="text-[15px] font-semibold text-[var(--color-ink-soft)]">Página {Math.min(lista.meta.page, lista.meta.last_page)} de {lista.meta.last_page}</span>
                            <button type="button" disabled={lista.meta.page >= lista.meta.last_page || lista.loading} onClick={() => aplicar({ page: lista.meta.page + 1 }, { conPagina: true })} className="min-h-[44px] min-w-[44px] px-4 rounded-lg border border-[var(--color-line-strong)] font-bold disabled:opacity-40">Siguiente</button>
                        </nav>
                    )}
                </section>
            </div>

            {formAbierto && (
                <AyudaFormModal
                    catalogos={catalogos}
                    municipios={municipios}
                    territorioLimitado={territorioLimitado === true}
                    onClose={() => setFormAbierto(false)}
                    onSaved={() => { setFormAbierto(false); showGlobalToast('Ayuda guardada.'); refrescar(); }}
                />
            )}
            {detalle && (
                <AyudaDetalle
                    ayudaId={detalle}
                    puedeGestionar={puedeGestionar}
                    catalogos={catalogos}
                    municipios={municipios}
                    territorioLimitado={territorioLimitado === true}
                    onClose={() => setDetalle(null)}
                    onChanged={refrescar}
                    onDeleted={() => { setDetalle(null); showGlobalToast('Ayuda eliminada.'); refrescar(); }}
                />
            )}
        </AppLayout>
    );
}
