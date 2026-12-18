import { useEffect, useId, useRef, useState } from 'react';
import { ArrowDownTrayIcon, ChevronDownIcon, DocumentTextIcon, TableCellsIcon } from '@heroicons/react/24/outline';
import { descargarExportacion } from '@/lib/exportDownload';
import { descargarPdfAyudas, urlExportar, urlExportarPdf } from '@/lib/ayudas';

const OPCIONES = [
    { clave: 'xlsx', texto: 'Excel (.xlsx)', Icono: TableCellsIcon },
    { clave: 'pdf', texto: 'PDF (.pdf)', Icono: DocumentTextIcon },
];

// «Exportar» with a menu: Excel goes the way it always did (the header Exportar download); the PDF is asked with fetch so
// the server's refusal (422: too many ayudas) can be read and told next to the button, with the filters kept.
export default function ExportarAyudas({ filtros }) {
    const menuId = useId();
    const [abierto, setAbierto] = useState(false);
    const [activo, setActivo] = useState(0);
    const [generando, setGenerando] = useState(false);
    const [aviso, setAviso] = useState('');
    const botonRef = useRef(null);
    const itemsRef = useRef([]);
    const enCurso = useRef(false);

    useEffect(() => {
        if (abierto) itemsRef.current[activo]?.focus();
    }, [abierto, activo]);

    function cerrar(devolverFoco = true) {
        setAbierto(false);
        if (devolverFoco) setTimeout(() => botonRef.current?.focus(), 0);
    }

    async function elegir(clave) {
        cerrar();
        setAviso('');
        if (clave === 'xlsx') { descargarExportacion(urlExportar(filtros), 'Ayudas'); return; }
        if (enCurso.current) return;
        enCurso.current = true;
        setGenerando(true);
        const res = await descargarPdfAyudas(urlExportarPdf(filtros));
        enCurso.current = false;
        setGenerando(false);
        if (res.error) setAviso(res.error);
    }

    function teclasBoton(e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); setActivo(e.key === 'ArrowUp' ? OPCIONES.length - 1 : 0); setAbierto(true); }
    }

    function teclasMenu(e) {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(); }
        else if (e.key === 'ArrowDown') { e.preventDefault(); setActivo(a => (a + 1) % OPCIONES.length); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); setActivo(a => (a - 1 + OPCIONES.length) % OPCIONES.length); }
        else if (e.key === 'Tab') cerrar(false);
    }

    return (
        <div className="relative max-w-full">
            <button
                ref={botonRef}
                type="button"
                aria-haspopup="menu"
                aria-expanded={abierto}
                aria-controls={abierto ? menuId : undefined}
                disabled={generando}
                onClick={() => { setActivo(0); setAbierto(a => !a); }}
                onKeyDown={teclasBoton}
                className="min-h-[48px] px-4 rounded-xl border-2 border-white/70 text-white text-[15px] font-bold inline-flex items-center gap-2 disabled:opacity-70 max-w-full"
            >
                <ArrowDownTrayIcon className="w-5 h-5 shrink-0" aria-hidden="true" />
                <span>{generando ? 'Generando PDF…' : 'Exportar'}</span>
                {!generando && <ChevronDownIcon className="w-4 h-4 shrink-0" aria-hidden="true" />}
            </button>
            {abierto && (
                <>
                    <div aria-hidden="true" className="fixed inset-0 z-30" onClick={() => cerrar(false)} />
                    <div id={menuId} role="menu" aria-label="Formato de exportación" onKeyDown={teclasMenu} className="absolute right-0 top-full mt-1 w-56 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-xl border border-[var(--color-line)] z-40 overflow-hidden">
                        {OPCIONES.map((o, i) => (
                            <button
                                key={o.clave}
                                ref={el => { itemsRef.current[i] = el; }}
                                type="button"
                                role="menuitem"
                                tabIndex={i === activo ? 0 : -1}
                                onClick={() => elegir(o.clave)}
                                className="w-full min-h-[48px] px-4 flex items-center gap-3 text-left text-[15px] font-semibold text-[var(--color-ink)] hover:bg-blue-50 focus:bg-blue-50 focus:outline-none border-b border-[var(--color-line)] last:border-0"
                            >
                                <o.Icono className="w-5 h-5 text-[var(--color-primary)] shrink-0" aria-hidden="true" />
                                {o.texto}
                            </button>
                        ))}
                    </div>
                </>
            )}
            <div aria-live="assertive">
                {aviso && <p role="alert" className="absolute right-0 top-full mt-1 z-20 w-72 max-w-[calc(100vw-2rem)] px-3 py-2 rounded-lg bg-red-50 border border-red-300 text-[14px] font-semibold text-red-800">{aviso}</p>}
            </div>
        </div>
    );
}
