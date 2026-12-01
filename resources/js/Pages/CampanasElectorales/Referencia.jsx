import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
    AvisoError, Boton, Girando, IconoAlerta, IconoChevron, IconoDescarga, IconoMas, IconoSubir, botonDescargaCls, focoCls, tactilCls,
    tituloPaginaCls,
} from '@/Components/CampanasElectorales/ui';
import EnlaceDescarga from '@/Components/EnlaceDescarga';
import FormReferencia from '@/Components/CampanasElectorales/FormReferencia';
import { showGlobalToast } from '@/lib/api';
import { BASE, TEXTO_SALIR, normalizarCampana, numero, validarExcel, validarMeta } from '@/lib/campanas';
import {
    CAMPOS_REF, LOTE_REF, borradorPantalla, cambiosPantalla, camposDe, celdasVacias, cuerpoDatos, erroresBorrador, erroresDeDatos,
    guardarDatosReferencia, importarReferencia, mensajeDe, normalizarPantalla, resumenReferencia, urlPlantillaReferencia,
} from '@/lib/referencias';

// Typing screen of an elección de referencia: municipio → comunas → puestos, the figures of each one, puestos the
// team adds, and the Excel. Saved by batch, all or nothing; hombres + mujeres = habilitados and votaron ≤ habilitados
// are checked here and again on the server.

const COLUMNAS = 'lg:grid lg:grid-cols-[minmax(12rem,1.6fr)_repeat(6,minmax(5.5rem,1fr))] lg:gap-2 lg:items-start';

const Celda = memo(function Celda({ clave, campo, etiqueta, nombre, valor, error, onCambio }) {
    const id = `ref-${clave}-${campo}`;
    return (
        <div>
            <label htmlFor={id} className="block text-xs text-ink-soft lg:sr-only">{etiqueta}<span className="sr-only"> de {nombre}</span></label>
            <input
                id={id}
                type="text"
                inputMode="numeric"
                autoComplete="off"
                value={valor}
                onChange={e => onCambio(clave, campo, e.target.value)}
                onBlur={e => { const v = validarMeta(e.target.value); if (v.ok && v.valor !== null) onCambio(clave, campo, numero(v.valor)); }}
                aria-invalid={!!error || undefined}
                aria-describedby={error ? `${id}-e` : undefined}
                className={`w-full ${tactilCls} lg:min-h-9 px-2 text-sm text-right tabular-nums text-ink rounded-md border ${error ? 'border-danger bg-danger-light' : 'bg-white border-line-strong focus:border-primary'} ${focoCls}`}
            />
            {error && <p id={`${id}-e`} className="mt-1 text-xs font-semibold text-danger">{error}</p>}
        </div>
    );
});

function Fila({ clave, nombre, detalle, esPuesto, celdas, errores, onCambio, nivel = 0, extra = null }) {
    return (
        <div className={`py-2 ${nivel > 0 ? 'lg:pl-5' : ''} ${nivel > 1 ? 'lg:pl-10' : ''}`}>
            <div className={`grid grid-cols-2 sm:grid-cols-3 gap-2 ${COLUMNAS}`}>
                <div className="col-span-2 sm:col-span-3 lg:col-span-1 min-w-0">
                    <p className={`${nivel === 0 ? 'font-heading text-[15px] font-bold' : 'text-sm font-semibold'} text-ink break-words lg:pt-1.5`}>{nombre}</p>
                    {detalle && <p className="text-xs text-ink-soft">{detalle}</p>}
                    {extra}
                </div>
                {esPuesto && <span aria-hidden="true" className="hidden lg:block" />}
                {camposDe(esPuesto).map(c => (
                    <Celda key={c.clave} clave={clave} campo={c.clave} etiqueta={c.etiqueta} nombre={nombre}
                        valor={celdas?.[c.clave] ?? ''} error={errores?.[clave]?.[c.clave]} onCambio={onCambio} />
                ))}
            </div>
        </div>
    );
}

function NuevoPuesto({ n, celdas, errores, onCambio, onNombre, onQuitar }) {
    const id = `ref-${n.clave}-nombre`;
    const error = errores?.[n.clave]?.nombre;
    return (
        <Fila
            clave={n.clave}
            nombre={n.nombre.trim() || 'Puesto nuevo'}
            esPuesto
            celdas={celdas}
            errores={errores}
            onCambio={onCambio}
            nivel={2}
            extra={(
                <div className="mt-1 space-y-1">
                    <label htmlFor={id} className="sr-only">Nombre del puesto nuevo</label>
                    <input id={id} value={n.nombre} onChange={e => onNombre(n.clave, e.target.value)} maxLength={200} autoComplete="off"
                        placeholder="Nombre del puesto" aria-invalid={!!error || undefined} aria-describedby={error ? `${id}-e` : undefined}
                        className={`w-full ${tactilCls} lg:min-h-9 px-2 text-sm rounded-md border ${error ? 'border-danger bg-danger-light' : 'bg-white border-line-strong'} ${focoCls}`} />
                    {error && <p id={`${id}-e`} className="text-xs font-semibold text-danger">{error}</p>}
                    <p className="text-xs text-ink-soft">Se agrega a la lista común de puestos al guardar. <button type="button" onClick={() => onQuitar(n.clave)} className="text-primary underline">Quitar</button></p>
                </div>
            )}
        />
    );
}

function Puestos({ duenoId, municipioId, comunaId, puestos, nuevos, borrador, errores, onCambio, onNombre, onQuitar, onAgregar, titulo }) {
    const [abierto, setAbierto] = useState(false);
    const mios = nuevos.filter(n => n.duenoId === duenoId);
    const total = puestos.length + mios.length;
    return (
        <div className="lg:pl-5">
            <button type="button" aria-expanded={abierto} aria-controls={`puestos-${duenoId}`} onClick={() => setAbierto(a => !a)}
                className={`inline-flex items-center gap-1.5 min-h-11 sm:min-h-8 px-1 text-sm font-semibold text-primary rounded-md hover:underline underline-offset-4 ${focoCls}`}>
                <IconoChevron abierto={abierto} className="w-4 h-4" />{abierto ? `Ocultar ${titulo}` : `Ver ${titulo} (${total})`}
            </button>
            {abierto && (
                <div id={`puestos-${duenoId}`} className="divide-y divide-line">
                    {puestos.length === 0 && mios.length === 0 && <p className="py-2 lg:pl-10 text-[13px] text-ink-soft">No hay puestos en la lista común.</p>}
                    {puestos.map(p => (
                        <Fila key={p.clave} clave={p.clave} nombre={p.nombre} detalle={p.digitado ? 'Agregado por un equipo' : null} esPuesto
                            celdas={borrador[p.clave]} errores={errores} onCambio={onCambio} nivel={2} />
                    ))}
                    {mios.map(n => (
                        <NuevoPuesto key={n.clave} n={n} celdas={borrador[n.clave]} errores={errores} onCambio={onCambio} onNombre={onNombre} onQuitar={onQuitar} />
                    ))}
                    <div className="py-2 lg:pl-10">
                        <Boton variante="suave" className="sm:min-h-8 px-1" onClick={() => onAgregar(duenoId, municipioId, comunaId)}><IconoMas />Agregar puesto</Boton>
                    </div>
                </div>
            )}
        </div>
    );
}

function Territorio({ f, borrador, errores, nuevos, onCambio, onNombre, onQuitar, onAgregar }) {
    const [abierto, setAbierto] = useState(false);
    const comun = { borrador, errores, nuevos, onCambio, onNombre, onQuitar, onAgregar };
    const esComunaSola = f.tipo !== 'municipality';
    return (
        <li className="bg-panel border border-line rounded-lg p-3 sm:p-4 lg:rounded-none lg:border-x-0 lg:border-t-0 lg:px-4 lg:py-2">
            <Fila clave={f.clave} nombre={f.nombre} detalle={f.codigo ? `Código ${f.codigo}` : null} celdas={borrador[f.clave]} errores={errores} onCambio={onCambio} />
            {esComunaSola || !f.conComunas ? (
                <Puestos duenoId={f.id} municipioId={f.municipioId} comunaId={esComunaSola ? f.id : null} puestos={f.puestos} titulo="puestos" {...comun} />
            ) : (
                <>
                    <button type="button" aria-expanded={abierto} aria-controls={`comunas-${f.id}`} onClick={() => setAbierto(a => !a)}
                        className={`inline-flex items-center gap-1.5 min-h-11 sm:min-h-8 px-1 text-sm font-semibold text-primary rounded-md hover:underline underline-offset-4 ${focoCls}`}>
                        <IconoChevron abierto={abierto} className="w-4 h-4" />{abierto ? 'Ocultar comunas' : `Ver comunas y puestos (${f.hijos.length})`}
                    </button>
                    {abierto && (
                        <ul id={`comunas-${f.id}`} className="divide-y divide-line border-t border-line mt-1" aria-label={`Comunas y corregimientos de ${f.nombre}`}>
                            {f.hijos.map(h => (
                                <li key={h.id}>
                                    <Fila clave={h.clave} nombre={h.nombre} detalle={h.codigo ? `Código ${h.codigo}` : null} celdas={borrador[h.clave]} errores={errores} onCambio={onCambio} nivel={1} />
                                    <Puestos duenoId={h.id} municipioId={f.id} comunaId={h.id} puestos={h.puestos} titulo="puestos" {...comun} />
                                </li>
                            ))}
                            {f.puestos.length > 0 && (
                                <li className="py-1">
                                    <p className="pt-2 lg:pl-5 text-[13px] text-ink-soft">Puestos de la lista común sin comuna:</p>
                                    <Puestos duenoId={`${f.id}-sin`} municipioId={f.id} comunaId={null} puestos={f.puestos} titulo="puestos sin comuna" {...comun} />
                                </li>
                            )}
                        </ul>
                    )}
                </>
            )}
        </li>
    );
}

export default function CampanaReferencia(props) {
    const campana = useMemo(() => normalizarCampana(props.campana), [props.campana]);
    const id = campana.id;
    const [pantalla, setPantalla] = useState(() => normalizarPantalla(props));
    const [borrador, setBorrador] = useState(() => borradorPantalla(pantalla));
    const [nuevos, setNuevos] = useState([]);
    const [erroresServidor, setErroresServidor] = useState({});
    const [aviso, setAviso] = useState(null);
    const [guardando, setGuardando] = useState(false);
    const [cargando, setCargando] = useState(false);
    const [excel, setExcel] = useState(null);
    const [editarCabecera, setEditarCabecera] = useState(false);
    const enviando = useRef(false);
    const saliendo = useRef(false);
    const contador = useRef(0);
    const input = useRef(null);
    const ref = pantalla.referencia;
    const volver = `${BASE}/${id}`;

    const aplicar = useCallback((data) => {
        const nueva = normalizarPantalla(data);
        setPantalla(nueva);
        setBorrador(borradorPantalla(nueva));
        setNuevos([]);
        setErroresServidor({});
    }, []);

    const cambios = useMemo(() => cambiosPantalla(pantalla, borrador, nuevos), [pantalla, borrador, nuevos]);
    const pendientesNuevos = nuevos.some(n => n.nombre.trim() || Object.values(borrador[n.clave] ?? {}).some(v => String(v).trim()));
    const hayCambios = cambios.length > 0 || pendientesNuevos;
    const erroresLocales = useMemo(() => erroresBorrador(borrador, nuevos.filter(n => n.nombre.trim() || Object.values(borrador[n.clave] ?? {}).some(v => String(v).trim()))), [borrador, nuevos]);
    const errores = useMemo(() => {
        const out = { ...erroresServidor };
        Object.entries(erroresLocales).forEach(([k, v]) => { out[k] = { ...out[k], ...v }; });
        return out;
    }, [erroresLocales, erroresServidor]);

    useEffect(() => {
        if (!hayCambios) return undefined;
        const alSalir = e => { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', alSalir);
        const off = router.on?.('before', event => {
            if (event.detail?.visit?.prefetch || saliendo.current) return;
            if (!window.confirm(TEXTO_SALIR)) event.preventDefault();
        });
        return () => {
            window.removeEventListener('beforeunload', alSalir);
            if (typeof off === 'function') off();
        };
    }, [hayCambios]);

    const alCambiar = useCallback((clave, campo, valor) => {
        setBorrador(b => ({ ...b, [clave]: { ...(b[clave] ?? celdasVacias()), [campo]: valor } }));
        setErroresServidor(e => (e[clave]?.[campo] ? { ...e, [clave]: { ...e[clave], [campo]: undefined } } : e));
        setAviso(a => (a?.tipo === 'ok' ? null : a));
    }, []);
    const alNombre = useCallback((clave, nombre) => {
        setNuevos(ns => ns.map(n => (n.clave === clave ? { ...n, nombre } : n)));
        setErroresServidor(e => (e[clave]?.nombre ? { ...e, [clave]: { ...e[clave], nombre: undefined } } : e));
    }, []);
    const alQuitar = useCallback((clave) => {
        setNuevos(ns => ns.filter(n => n.clave !== clave));
        setBorrador(b => { const { [clave]: _q, ...resto } = b; return resto; });
    }, []);
    const alAgregar = useCallback((duenoId, municipioId, comunaId) => {
        contador.current += 1;
        const clave = `n:${contador.current}`;
        setNuevos(ns => [...ns, { clave, nombre: '', duenoId, municipioId, comunaId }]);
        setBorrador(b => ({ ...b, [clave]: celdasVacias() }));
        setTimeout(() => document.getElementById(`ref-${clave}-nombre`)?.focus(), 0);
    }, []);

    function avisarError(texto) {
        setAviso({ tipo: 'error', texto });
        showGlobalToast(texto, 'error');
    }

    async function guardar() {
        if (enviando.current) return;
        if (Object.keys(erroresLocales).length) { avisarError('Revisa las casillas marcadas en rojo.'); return; }
        if (!cambios.length) { setAviso({ tipo: 'info', texto: pendientesNuevos ? 'Escribe al menos una cifra en el puesto nuevo.' : 'No hay cambios para guardar.' }); return; }
        if (cambios.length > LOTE_REF) {
            avisarError(`Cambiaste ${numero(cambios.length)} filas. Guarda como máximo ${LOTE_REF} a la vez, o usa la carga desde Excel.`);
            return;
        }
        enviando.current = true;
        setGuardando(true);
        setAviso(null);
        const enviados = cambios;
        const res = await guardarDatosReferencia(id, ref.id, cuerpoDatos(enviados));
        enviando.current = false;
        setGuardando(false);
        if (res.ok) {
            const msg = res.body?.message || 'Cifras guardadas';
            showGlobalToast(msg);
            aplicar(res.body?.data ?? {});
            setAviso({ tipo: 'ok', texto: msg });
            return;
        }
        const { celdas, general } = res.status === 422 ? erroresDeDatos(res.body, enviados) : { celdas: {}, general: null };
        setErroresServidor(celdas);
        avisarError(general ?? (Object.keys(celdas).length ? 'Revisa las casillas marcadas en rojo.' : mensajeDe(res, 'No pudimos guardar las cifras. Intenta de nuevo.')));
    }

    function descartar() {
        setBorrador(borradorPantalla(pantalla));
        setNuevos([]);
        setErroresServidor({});
        setAviso(null);
    }

    function salir() {
        if (hayCambios && !window.confirm(TEXTO_SALIR)) return;
        saliendo.current = true;
        router.visit(volver);
    }

    function abrirExcel() {
        if (cargando) return;
        if (hayCambios) { setExcel({ ok: false, mensaje: 'Guarda o descarta tus cambios antes de cargar el Excel.', filas: [] }); return; }
        setExcel(null);
        input.current?.click();
    }

    async function alElegir(e) {
        const archivo = e.target.files?.[0] ?? null;
        e.target.value = '';
        if (!archivo) return;
        const problema = validarExcel(archivo);
        if (problema) { setExcel({ ok: false, mensaje: problema, filas: [] }); return; }
        setCargando(true);
        const res = await importarReferencia(id, ref.id, archivo);
        setCargando(false);
        if (res.ok) {
            setExcel({ ok: true, mensaje: res.mensaje || 'Archivo cargado.', filas: [] });
            if (res.data) aplicar(res.data);
            return;
        }
        setExcel({ ok: false, mensaje: res.mensaje, filas: res.filas });
    }

    const filasCambiadas = cambios.length;

    return (
        <AppLayout title={ref ? `Referencia ${ref.nombre}` : 'Elección de referencia'}>
            <Head title={ref ? `Referencia ${ref.nombre}` : 'Elección de referencia'} />
            <div className="max-w-6xl mx-auto px-4 lg:px-6 pt-4 lg:pt-6 pb-10 text-[15px] text-ink">
                <button type="button" onClick={salir} className={`-ml-2 px-2 min-h-10 text-[13px] font-semibold text-primary rounded-md hover:underline ${focoCls}`}>
                    ← {campana.nombre || 'Campaña'}
                </button>

                <header className="mt-2 flex flex-col lg:flex-row lg:items-end lg:justify-between gap-3">
                    <div className="min-w-0">
                        <p className="text-[13px] text-ink-soft">Elección de referencia</p>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className={tituloPaginaCls}>{ref?.nombre}</h1>
                            {ref?.principal && <span className="inline-flex items-center h-6 px-2.5 rounded-full text-xs font-semibold border bg-bg border-line-strong">Principal</span>}
                        </div>
                        <p className="mt-1 text-[13px] text-ink-soft">{resumenReferencia(ref)}</p>
                    </div>
                    <div className="flex flex-col sm:flex-row flex-wrap gap-2">
                        <Boton variante="secundario" onClick={() => setEditarCabecera(true)}>Editar nombre y año</Boton>
                        <EnlaceDescarga href={urlPlantillaReferencia(id, ref?.id)} nombre={`referencia-${ref?.nombre ?? ''}`} className={botonDescargaCls}>
                            <IconoDescarga className="w-4 h-4" />Descargar plantilla Excel
                        </EnlaceDescarga>
                        <button type="button" onClick={abrirExcel} disabled={cargando} aria-busy={cargando || undefined} className={`${botonDescargaCls} disabled:opacity-60`}>
                            {cargando ? <><Girando className="w-4 h-4" />Cargando…</> : <><IconoSubir />Cargar Excel</>}
                        </button>
                        <input ref={input} type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" className="hidden" onChange={alElegir} data-testid="excel-referencia" />
                    </div>
                </header>

                <div className="mt-4 space-y-2" aria-live="polite">
                    <p className="text-[13px] text-ink-soft">
                        Escribe las cifras que tengas; deja vacío lo que no sepas (vacío no es cero). Hombres + mujeres debe dar los habilitados, y los que votaron no pueden pasar de los habilitados.
                    </p>
                    {excel?.ok && <p role="status" className="p-3 rounded-md border border-good bg-good-light text-sm font-semibold text-ink">{excel.mensaje}</p>}
                    {excel && !excel.ok && (
                        <AvisoError>
                            <span>
                                {excel.mensaje}
                                {excel.filas.length > 0 && (
                                    <ul className="mt-1 list-disc pl-5 space-y-0.5 max-h-64 overflow-y-auto">{excel.filas.map((f, i) => <li key={i}>{f}</li>)}</ul>
                                )}
                            </span>
                        </AvisoError>
                    )}
                    {pantalla.avisos.length > 0 && (
                        <div role="note" className="p-2.5 rounded-md border border-accent bg-accent/15 text-[13px] text-ink">
                            <p className="font-semibold">Las sumas no cuadran (se guardó igual):</p>
                            <ul className="mt-1 list-disc pl-5 space-y-0.5 max-h-40 overflow-y-auto">{pantalla.avisos.map((a, i) => <li key={i}>{a}</li>)}</ul>
                        </div>
                    )}
                </div>

                <section aria-label="Cifras por territorio" className="mt-4 lg:bg-panel lg:border lg:border-line lg:rounded-lg">
                    <div aria-hidden="true" className={`hidden ${COLUMNAS} px-4 py-2 border-b border-line text-xs font-bold uppercase tracking-wider text-ink-soft`}>
                        <span>Territorio / puesto</span>
                        {CAMPOS_REF.map(c => <span key={c.clave} className="text-right">{c.corta}</span>)}
                    </div>
                    {pantalla.filas.length === 0 ? (
                        <p className="p-5 text-sm">No hay territorios para mostrar en esta campaña.</p>
                    ) : (
                        <ul className="space-y-3 lg:space-y-0" aria-label="Territorios">
                            {pantalla.filas.map(f => (
                                <Territorio key={f.id} f={f} borrador={borrador} errores={errores} nuevos={nuevos}
                                    onCambio={alCambiar} onNombre={alNombre} onQuitar={alQuitar} onAgregar={alAgregar} />
                            ))}
                        </ul>
                    )}
                </section>

                <div data-barra-inferior className="sticky bottom-[calc(72px+env(safe-area-inset-bottom,0px))] lg:bottom-0 z-20 mt-4 -mx-4 lg:mx-0 px-4 py-2.5 bg-panel border-t lg:border border-line-strong lg:rounded-t-lg shadow-[0_-8px_24px_rgba(0,27,60,0.12)]">
                    {aviso?.tipo === 'error' && (
                        <p role="alert" className="mb-2 flex items-start gap-2 p-2.5 rounded-md border border-danger bg-danger-light text-sm font-semibold text-ink">
                            <IconoAlerta className="w-5 h-5 flex-shrink-0 text-danger" />{aviso.texto}
                        </p>
                    )}
                    {aviso?.tipo === 'info' && <p className="mb-2 p-2.5 rounded-md border border-line-strong bg-bg text-sm">{aviso.texto}</p>}
                    <div className="flex flex-col sm:flex-row sm:items-center gap-2">
                        <p className="flex-1 text-sm tabular-nums" role="status">
                            {aviso?.tipo === 'ok' && !hayCambios
                                ? <strong className="font-semibold">{aviso.texto}</strong>
                                : hayCambios
                                    ? <><strong className="font-semibold">{filasCambiadas === 1 ? '1 fila cambiada' : `${numero(filasCambiadas)} filas cambiadas`}</strong><span className="text-ink-soft"> sin guardar</span></>
                                    : <span className="text-ink-soft">Sin cambios</span>}
                        </p>
                        {hayCambios && <Boton variante="suave" onClick={descartar} disabled={guardando}>Descartar</Boton>}
                        <Boton variante="secundario" onClick={salir} disabled={guardando}>{hayCambios ? 'Salir sin guardar' : 'Volver a la campaña'}</Boton>
                        <Boton onClick={guardar} disabled={guardando} aria-busy={guardando || undefined}>
                            {guardando ? <><Girando className="w-4 h-4" />Guardando…</> : 'Guardar cambios'}
                        </Boton>
                    </div>
                </div>
            </div>

            {editarCabecera && ref && (
                <FormReferencia
                    campanaId={id}
                    referencia={ref}
                    onCerrar={() => setEditarCabecera(false)}
                    onGuardada={(data, mensaje) => {
                        setEditarCabecera(false);
                        if (data?.referencia) setPantalla(p => ({ ...p, referencia: { ...p.referencia, ...normalizarPantalla({ referencia: data.referencia }).referencia, avisos: p.referencia.avisos } }));
                        showGlobalToast(mensaje || 'Cambios guardados');
                    }}
                />
            )}
        </AppLayout>
    );
}
