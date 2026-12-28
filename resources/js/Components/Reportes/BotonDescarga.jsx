import { useRef, useState } from 'react';
import {
    FORMATOS, PDF_MAX_COLUMNAS, descargarArchivo, guardarBlob, mensajeError, nombreArchivo, nombreSugerido, numero, unidadDe, cantidad, pedirPlanExcelReferidos,
} from '@/lib/reportes';
import { Boton, Dialogo, Girando, IconoAlerta, IconoCheck, IconoDescarga } from './ui';

const PERSONAS = unidadDe({ clave: 'personas' });

// What the PDF leaves out, said before downloading: rows above its cap and columns beyond the ones that fit.
function avisosPdf(total, topePdf, columnas) {
    const recorta = !!topePdf && total > topePdf;
    const omite = columnas.length > PDF_MAX_COLUMNAS;
    return { recorta, omite, alguno: recorta || omite };
}

// Two buttons, one download at a time: while one file is being prepared both are disabled (the ref guards
// the gap before React re-renders, so a double click or a click on the other button sends nothing).
export default function BotonDescarga({ spec, total, tope, topePdf = 0, columnas = [], chips, vacia = false, unidad = PERSONAS, base = 'Personas' }) {
    const enCurso = useRef(false);
    const [estado, setEstado] = useState({ fase: 'listo', formato: null, mensaje: '' });
    const [preguntar, setPreguntar] = useState(null);
    // Parts of a list above the cap: which are done, which is being prepared, and the last failure (kept in the dialog).
    const [partes, setPartes] = useState({ hechas: [], enCurso: null, error: '', aviso: '' });
    const [incluirReferidos, setIncluirReferidos] = useState(false);
    const [planReferidos, setPlanReferidos] = useState(null);

    async function descargar(formato) {
        if (enCurso.current) return;
        enCurso.current = true;
        setPreguntar(null);
        setEstado({ fase: 'preparando', formato, mensaje: '' });
        try {
            const { blob, disposition } = await descargarArchivo(
                spec,
                formato,
                null,
                formato === 'excel' && incluirReferidos
            );
            const nombre = nombreArchivo(disposition, nombreSugerido(chips, new Date(), FORMATOS[formato].extension, base));
            guardarBlob(blob, nombre);
            setEstado({ fase: 'ok', formato, mensaje: `Listo. Se descargó «${nombre}».` });
        } catch (e) {
            setEstado({ fase: 'error', formato, mensaje: mensajeError(e, 'descarga', formato) });
        } finally {
            enCurso.current = false;
        }
    }

    const nPartes = incluirReferidos && planReferidos
        ? planReferidos.partes.length
        : tope && total > tope ? Math.ceil(total / tope) : 1;

    const rango = (n) => incluirReferidos && planReferidos
        ? `${numero(planReferidos.partes[n - 1]?.filas ?? 0)} filas`
        : `filas ${numero((n - 1) * tope + 1)} a ${numero(Math.min(n * tope, total))}`;

    async function descargarParte(n) {
        if (enCurso.current) return;
        enCurso.current = true;
        setPartes(p => ({ ...p, enCurso: n, error: '', aviso: '' }));
        try {
            const { blob, disposition } = await descargarArchivo(spec, 'excel', n, incluirReferidos);
            const nombre = nombreArchivo(disposition, nombreSugerido(chips, new Date(), 'xlsx', base));
            guardarBlob(blob, nombre);
            setPartes(p => {
                const hechas = p.hechas.includes(n) ? p.hechas : [...p.hechas, n];
                const completo = hechas.length >= nPartes;
                return { ...p, hechas, enCurso: null, aviso: completo ? `Listo. Descargaste las ${nPartes} partes` : `Parte ${n} de ${nPartes} descargada` };
            });
        } catch (e) {
            const msg = e?.status === 422 && e?.data?.message ? e.data.message : mensajeError(e, 'descarga', 'excel');
            setPartes(p => ({ ...p, enCurso: null, error: msg }));
        } finally {
            enCurso.current = false;
        }
    }

    async function alTocar(formato) {
        if (enCurso.current) return;

        if (formato === 'excel' && incluirReferidos) {
            enCurso.current = true;
            let descargarDirecto = false;
            let abrirPartes = false;

            try {
                const plan = await pedirPlanExcelReferidos(spec);
                setPlanReferidos(plan);

                abrirPartes = plan.partes.length > 1;
                descargarDirecto = !abrirPartes;
            } catch (e) {
                setPartes(p => ({
                    ...p,
                    error: mensajeError(e, 'descarga', 'excel'),
                }));
            } finally {
                enCurso.current = false;
            }

            if (abrirPartes) {
                setPartes({ hechas: [], enCurso: null, error: '', aviso: '' });
                setPreguntar('excel');
            } else if (descargarDirecto) {
                descargar('excel');
            }

            return;
        }

        if (formato === 'excel' && tope && total > tope) {
            setPartes({ hechas: [], enCurso: null, error: '', aviso: '' });
            setPreguntar('excel');
        } else if (formato === 'pdf' && avisosPdf(total, topePdf, columnas).alguno) {
            setPreguntar('pdf');
        } else {
            descargar(formato);
        }
    }

    const preparando = estado.fase === 'preparando';
    const volver = () => setPreguntar(null);
    const pdf = avisosPdf(total, topePdf, columnas);
    const primeras = unidad.femenino ? 'las primeras' : 'los primeros';
    const todas = unidad.femenino ? 'tenerlas todas' : 'tenerlos todos';

    function botonFormato({ formato, texto }) {
        const este = preparando && estado.formato === formato;
        return (
            <Boton
                onClick={() => alTocar(formato)}
                disabled={preparando || vacia}
                aria-busy={este}
                variante={formato === 'excel' ? 'primario' : 'secundario'}
                className="w-full sm:w-auto"
            >
                {este ? <Girando /> : <IconoDescarga />}
                {este ? 'Preparando tu archivo…' : texto}
            </Boton>
        );
    }

    return (
        <div>
            <div className="flex flex-col sm:flex-row gap-2">
                {botonFormato({ formato: 'excel', texto: 'Descargar Excel' })}
                {botonFormato({ formato: 'pdf', texto: 'Descargar PDF' })}
            </div>

            {spec.fuente === 'personas' && (
                <label className="mt-3 flex items-start gap-2 text-sm text-ink cursor-pointer">
                    <input
                        type="checkbox"
                        checked={incluirReferidos}
                        onChange={e => setIncluirReferidos(e.target.checked)}
                        className="mt-0.5"
                    />
                    <span>Incluir datos de personas referidas</span>
                </label>
            )}
            <div aria-live="polite" className="mt-2 empty:mt-0">
                {estado.fase === 'ok' && (
                    <p className="flex items-start gap-2 text-sm font-semibold text-good">
                        <IconoCheck className="w-5 h-5 flex-shrink-0" />
                        <span className="text-ink break-words min-w-0">{estado.mensaje}</span>
                    </p>
                )}
                {estado.fase === 'error' && (
                    <p role="alert" className="flex items-start gap-2 text-sm font-semibold text-ink">
                        <IconoAlerta className="w-5 h-5 text-danger flex-shrink-0" />
                        {estado.mensaje}
                    </p>
                )}
            </div>

            {preguntar === 'excel' && (
                <Dialogo
                    titulo="Tu lista es muy grande"
                    onVolver={volver}
                    acciones={<Boton variante="secundario" onClick={volver}>{partes.hechas.length >= nPartes ? 'Cerrar' : 'Volver'}</Boton>}
                >
                    <p>
                        {incluirReferidos
                            ? `La exportación incluye ${numero(planReferidos?.total ?? 0)} filas, agrupadas por referente. Se descarga en ${nPartes} partes para mantener cada grupo completo.`
                            : `Tu lista tiene ${cantidad(total, unidad)}. El Excel admite hasta ${numero(tope)} por archivo, así que se descarga en ${nPartes} partes.`}
                    </p>
                    <ul className={`space-y-2 ${nPartes > 10 ? 'max-h-64 overflow-y-auto' : ''}`}>
                        {Array.from({ length: nPartes }, (_, i) => i + 1).map(n => {
                            const hecha = partes.hechas.includes(n);
                            const este = partes.enCurso === n;
                            const primeraPendiente = n === Array.from({ length: nPartes }, (_, i) => i + 1).find(k => !partes.hechas.includes(k));
                            return (
                                <li key={n}>
                                    <Boton
                                        variante={hecha ? 'secundario' : 'primario'}
                                        className="w-full min-h-12 !justify-start text-left"
                                        disabled={partes.enCurso !== null}
                                        aria-busy={este}
                                        autoFocus={primeraPendiente}
                                        onClick={() => descargarParte(n)}
                                    >
                                        {este ? <Girando /> : hecha ? <IconoCheck className="w-5 h-5" /> : <IconoDescarga />}
                                        <span>
                                            {este ? `Preparando parte ${n} de ${nPartes}…` : `${hecha ? '✓ Descargada · ' : ''}Descargar parte ${n} de ${nPartes} · ${rango(n)}`}
                                        </span>
                                    </Boton>
                                </li>
                            );
                        })}
                    </ul>
                    <div aria-live="polite" className="text-sm font-semibold">{partes.aviso}</div>
                    {partes.error && <p role="alert" className="flex items-start gap-2 text-sm font-semibold"><IconoAlerta className="w-5 h-5 text-danger flex-shrink-0" />{partes.error}</p>}
                    <p className="text-xs text-ink/70">Descarga las partes seguidas: si alguien edita datos entre una y otra, pueden desfasarse.</p>
                </Dialogo>
            )}

            {preguntar === 'pdf' && (
                <Dialogo
                    titulo={pdf.recorta && pdf.omite ? 'Antes de descargar el PDF' : pdf.recorta ? 'Tu lista es muy grande para el PDF' : 'El PDF no cabe con tantos datos'}
                    onVolver={volver}
                    acciones={<>
                        <Boton onClick={() => descargar('pdf')}>
                            {pdf.recorta ? `Descargar PDF con ${primeras} ${numero(topePdf)}` : 'Descargar PDF'}
                        </Boton>
                        <Boton variante="secundario" onClick={() => alTocar('excel')}>Descargar Excel</Boton>
                        <Boton variante="secundario" onClick={volver}>Volver</Boton>
                    </>}
                >
                    {pdf.recorta && (
                        <p>Tu lista tiene {cantidad(total, unidad)}. El PDF trae {primeras} {numero(topePdf)}. Para {todas}, descarga el Excel.</p>
                    )}
                    {pdf.omite && (
                        <p>
                            El PDF solo cabe con {PDF_MAX_COLUMNAS} datos por {unidad.singular}. Saldrán: {columnas.slice(0, PDF_MAX_COLUMNAS).join(', ')}.
                            Para ver todos, usa el Excel.
                        </p>
                    )}
                </Dialogo>
            )}
        </div>
    );
}
