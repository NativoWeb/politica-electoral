import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { AvisoError, Boton, Dialogo, Girando, IconoMas, LinkBoton, tarjetaCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';
import FormReferencia from '@/Components/CampanasElectorales/FormReferencia';
import { TarjetasReferencia } from '@/Components/CampanasElectorales/ComparativoReferencia';
import { showGlobalToast } from '@/lib/api';
import {
    borrarReferencia, mensajeDe, normalizarReferencia, normalizarReferencias, resumenReferencia, urlEditarReferencia,
} from '@/lib/referencias';

// The elecciones de referencia of the campaign in the Detalle: which ones there are, the chosen one with its cards
// against what the campaign has (R3), and (with can.edit) add, edit, delete and «Editar datos». onElegida tells the
// page the chosen one, so each row of the goals table can open its figures.
export default function ReferenciasCampana({ campanaId, referencias: refsProps, referencia: refProps, puedeEditar, onElegida }) {
    const [lista, setLista] = useState(() => normalizarReferencias(refsProps));
    const [elegida, setElegida] = useState(() => normalizarReferencia(refProps));
    const [form, setForm] = useState(null);
    const [borrar, setBorrar] = useState(false);
    const [borrando, setBorrando] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => { setLista(normalizarReferencias(refsProps)); setElegida(normalizarReferencia(refProps)); }, [refsProps, refProps]);
    useEffect(() => { onElegida?.(elegida); }, [elegida, onElegida]);

    function aplicar(data) {
        if (!data) return;
        setLista(normalizarReferencias(data.referencias));
        setElegida(normalizarReferencia(data.referencia));
    }

    function elegir(id) {
        if (!id || id === elegida?.id) return;
        setElegida(lista.find(r => r.id === id) ?? null);
        router.get(window.location.pathname, { referencia: id }, { only: ['referencias', 'referencia'], preserveState: true, preserveScroll: true, replace: true });
    }

    async function confirmarBorrar() {
        if (borrando || !elegida) return;
        setBorrando(true);
        const res = await borrarReferencia(campanaId, elegida.id);
        setBorrando(false);
        setBorrar(false);
        if (res.ok) {
            showGlobalToast('Elección de referencia borrada');
            setError('');
            aplicar(res.body?.data);
            // The deleted one must not stay in the URL (F5, Atrás or a shared link).
            const url = new URL(window.location.href);
            if (url.searchParams.has('referencia')) {
                url.searchParams.delete('referencia');
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
            }
        } else {
            setError(mensajeDe(res, 'No pudimos borrar la referencia. Intenta de nuevo.'));
        }
    }

    return (
        <section aria-labelledby="titulo-referencia" className={`mt-5 p-3 sm:p-4 ${tarjetaCls}`}>
            <div className="flex flex-col sm:flex-row sm:items-center gap-2">
                <h2 id="titulo-referencia" className={`${tituloSeccionCls} flex-1`}>Elección de referencia</h2>
                {puedeEditar && (
                    <Boton variante="secundario" className="sm:min-h-9" onClick={() => setForm('nueva')}><IconoMas />Agregar referencia</Boton>
                )}
            </div>

            {error && <div className="mt-2"><AvisoError>{error}</AvisoError></div>}

            {lista.length === 0 ? (
                <p className="mt-2 text-sm text-ink-soft">
                    {puedeEditar ? 'Agrega una elección de referencia para comparar.' : 'Esta campaña todavía no tiene elecciones de referencia.'}
                </p>
            ) : (
                <div className="mt-2 flex flex-col lg:flex-row lg:items-center gap-2">
                    <label htmlFor="ref-elegida" className="sr-only">Elección de referencia</label>
                    <select
                        id="ref-elegida"
                        value={elegida?.id ?? ''}
                        onChange={e => elegir(e.target.value)}
                        className="min-h-11 sm:min-h-9 px-2 text-sm rounded-md border border-line-strong bg-white lg:min-w-[16rem]"
                    >
                        {lista.map(r => <option key={r.id} value={r.id}>{r.nombre}{r.principal ? ' (principal)' : ''}</option>)}
                    </select>
                    <p className="flex-1 text-[13px] text-ink-soft">
                        {resumenReferencia(elegida)}
                        {elegida?.conDatos !== null && elegida?.conDatos !== undefined && (
                            <> · {elegida.conDatos === 0 ? 'sin cifras todavía' : `cifras en ${elegida.conDatos} ${elegida.conDatos === 1 ? 'territorio' : 'territorios'}`}</>
                        )}
                    </p>
                    {puedeEditar && elegida && (
                        <div className="flex flex-wrap gap-2">
                            <LinkBoton href={urlEditarReferencia(campanaId, elegida.id)} className="sm:min-h-9">Editar datos</LinkBoton>
                            <Boton variante="secundario" className="sm:min-h-9" onClick={() => setForm('editar')}>Editar</Boton>
                            <Boton variante="suave" className="sm:min-h-9" onClick={() => setBorrar(true)}>Borrar</Boton>
                        </div>
                    )}
                </div>
            )}
            {elegida?.tarjetas && <TarjetasReferencia tarjetas={elegida.tarjetas} />}
            {elegida?.avisos?.length > 0 && (
                <ul role="note" className="mt-2 p-2.5 rounded-md border border-accent bg-accent/15 text-[13px] text-ink list-disc pl-6 space-y-0.5">
                    {elegida.avisos.slice(0, 5).map((a, i) => <li key={i}>{a}</li>)}
                    {elegida.avisos.length > 5 && <li>y {elegida.avisos.length - 5} más (míralos en «Editar datos»).</li>}
                </ul>
            )}

            {form && (
                <FormReferencia
                    campanaId={campanaId}
                    referencia={form === 'editar' ? elegida : null}
                    onCerrar={() => setForm(null)}
                    onGuardada={(data, mensaje) => { setForm(null); setError(''); aplicar(data); showGlobalToast(mensaje || 'Referencia guardada'); }}
                />
            )}
            {borrar && elegida && (
                <Dialogo
                    titulo={`¿Borrar «${elegida.nombre}»?`}
                    onVolver={() => !borrando && setBorrar(false)}
                    acciones={<>
                        <Boton onClick={confirmarBorrar} disabled={borrando}>{borrando ? <><Girando className="w-4 h-4" />Borrando…</> : 'Sí, borrar'}</Boton>
                        <Boton variante="secundario" autoFocus onClick={() => setBorrar(false)} disabled={borrando}>No, volver</Boton>
                    </>}
                >
                    <p>Se borran la referencia y todas sus cifras. Los puestos que agregaste a la lista común se quedan.</p>
                </Dialogo>
            )}
        </section>
    );
}
