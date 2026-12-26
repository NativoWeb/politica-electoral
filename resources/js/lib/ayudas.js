import { guardarOAbrir } from '@/lib/descargaArchivo';
import { nombreArchivo } from '@/lib/reportes';

// Módulo Ayudas: solicitudes de ayuda y traslados. Estados, consultas, rótulos por tipo y carga útil del formulario.

export const ESTADOS_ORDEN = ['solicitada', 'en_tramite', 'realizada', 'no_concedida'];

export const ESTADO_ETIQUETA = {
    solicitada: 'Solicitada',
    en_tramite: 'En trámite',
    realizada: 'Realizada',
    no_concedida: 'No concedida',
};

export const ESTADO_CLASES = {
    solicitada: 'bg-gray-100 border-gray-400 text-gray-800',
    en_tramite: 'bg-amber-50 border-amber-500 text-amber-900',
    realizada: 'bg-emerald-50 border-emerald-600 text-emerald-900',
    no_concedida: 'bg-rose-50 border-rose-500 text-rose-900',
};

export const ESTADOS_CERRADOS = ['realizada', 'no_concedida'];

export const FILTROS_CLAVES = ['municipio', 'estado', 'tipo', 'entidad', 'desde', 'hasta', 'q', 'prioritaria', 'page'];

export const FILTROS_VACIOS = Object.freeze({ municipio: '', estado: '', tipo: '', entidad: '', desde: '', hasta: '', q: '', prioritaria: '', page: '' });

const lleno = v => v !== null && v !== undefined && v !== '' && v !== false;

// Filters as they live in the URL: only the filled ones, in a fixed order.
export function filtrosActivos(filtros = {}) {
    const out = {};
    FILTROS_CLAVES.forEach(k => {
        const v = filtros[k];
        if (!lleno(v)) return;
        if (k === 'page' && Number(v) <= 1) return;
        out[k] = k === 'prioritaria' ? '1' : String(v);
    });
    return out;
}

export function consulta(filtros = {}) {
    return new URLSearchParams(filtrosActivos(filtros)).toString();
}

export function urlLista(filtros) {
    const q = consulta(filtros);
    return q ? `/ayudas/lista?${q}` : '/ayudas/lista';
}

export function urlExportar(filtros) {
    const q = consulta({ ...filtros, page: '' });
    return q ? `/ayudas/exportar?${q}` : '/ayudas/exportar';
}

// The same export URL with the same filters, asking for the PDF.
export function urlExportarPdf(filtros) {
    const q = consulta({ ...filtros, page: '' });
    return `/ayudas/exportar?${q ? `${q}&` : ''}formato=pdf`;
}

const hoy = () => new Date().toISOString().slice(0, 10);

// The PDF is fetched (not navigated to) so a refusal can be read: 422 says how many ayudas there are, the others are told
// in words. Resolves {ok: true} after saving the file, or {error: text}; never throws.
export async function descargarPdfAyudas(url) {
    let res;
    try {
        res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/pdf, application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    } catch {
        return { error: 'No hay conexión con el servidor. Intente de nuevo.' };
    }
    const tipo = res.headers?.get?.('content-type') || '';
    if (res.ok && tipo.includes('pdf')) {
        try {
            const blob = await res.blob();
            guardarOAbrir(blob, nombreArchivo(res.headers.get('content-disposition'), `ayudas-${hoy()}.pdf`), url);
            return { ok: true };
        } catch {
            return { error: 'No se pudo guardar el PDF. Intente de nuevo.' };
        }
    }
    const cuerpo = await res.json().catch(() => null);
    if (res.status === 422) return { error: cuerpo?.message || 'No se pudo generar el PDF con estos filtros.' };
    if (res.status === 403) return { error: cuerpo?.message || 'No tiene permiso para exportar estos datos.' };
    if (res.status === 429) return { error: cuerpo?.message || 'Pidió varias descargas seguidas. Espere un minuto e intente de nuevo.' };
    if (res.status === 401 || res.status === 419) return { error: 'La página estuvo abierta mucho tiempo. Recárguela e intente de nuevo.' };
    return { error: 'No se pudo generar el PDF. Intente de nuevo en un momento.' };
}

// How many filters (without the page) are on.
export function cantidadFiltros(filtros = {}) {
    return Object.keys(filtrosActivos({ ...filtros, page: '' })).length;
}

export function filtrosDesde(props = {}) {
    return { ...FILTROS_VACIOS, ...filtrosActivos(props) };
}

export const tipoClave = tipo => {
    const texto = `${tipo?.codigo ?? ''} ${tipo?.etiqueta ?? ''}`.toLowerCase();
    if (/polic/.test(texto)) return 'policia';
    if (/docent|maestr|profesor/.test(texto)) return 'docente';
    // After docente (the «Educación: ubicación docente» tipo stays docente) and never for a salud tipo.
    if (/beca|estudi|educa|cupo (en|de) (colegio|entidad|universidad)/.test(texto) && !/salud|hospital|medic/.test(texto)) return 'educacion';
    if (/salud|hospital|medic/.test(texto)) return 'salud';
    return 'otra';
};

// Labels and help of the guided form change with the tipo that was chosen.
const TEXTOS_TIPO = {
    salud: {
        solicitante: 'Persona que solicita la ayuda',
        beneficiario: 'Paciente (para quién es la ayuda)',
        entidadDetalle: 'Hospital, ciudad o médico',
        entidadDetalleAyuda: 'Ejemplo: Hospital de la ciudad de destino, o el nombre del médico.',
        descripcion: 'Qué necesita el paciente',
        detalle: 'Detalle de la gestión',
        detalleAyuda: 'EPS, clínica, motivo de la atención y quién acompaña al paciente.',
        detallePlaceholder: 'EPS, clínica, motivo y acompañante',
    },
    docente: {
        solicitante: 'Persona que solicita la ayuda',
        beneficiario: 'Docente (para quién es la ayuda)',
        entidadDetalle: 'Colegio, municipio o sede deseada',
        entidadDetalleAyuda: 'A dónde quiere ser ubicado el docente.',
        descripcion: 'Qué necesita el docente',
        detalle: 'Detalle de la gestión',
        detalleAyuda: 'Cargo, sede actual, sede deseada y motivo.',
        detallePlaceholder: 'Cargo, sede actual, sede deseada y motivo',
    },
    educacion: {
        solicitante: 'Persona que solicita la ayuda',
        beneficiario: 'Estudiante (para quién es la ayuda)',
        entidadDetalle: 'Colegio, universidad o entidad educativa',
        entidadDetalleAyuda: 'Dónde se necesita el cupo o desde dónde se ofrece la beca.',
        descripcion: 'Qué necesita el estudiante',
        detalle: 'Detalle de la gestión',
        detalleAyuda: 'Grado o carrera, institución, si es cupo o beca y quién acompaña el trámite.',
        detallePlaceholder: 'Grado o carrera, institución y tipo de apoyo',
    },
    policia: {
        solicitante: 'Policía que solicita el traslado',
        beneficiario: 'Policía que sería trasladado',
        entidadDetalle: 'Unidad o ciudad de destino',
        entidadDetalleAyuda: 'Dónde pide quedar el policía.',
        descripcion: 'Motivo del traslado',
        detalle: 'Datos del policía y del traslado',
        detalleAyuda: 'Grado, placa, unidad actual y destino solicitado.',
        detallePlaceholder: 'Grado, placa, unidad actual y destino solicitado',
    },
    otra: {
        solicitante: 'Persona que solicita la ayuda',
        beneficiario: 'Para quién es la ayuda',
        entidadDetalle: 'Detalle de la entidad',
        entidadDetalleAyuda: 'Oficina, persona de contacto o ciudad, si aplica.',
        descripcion: 'Qué se necesita',
        detalle: 'Detalle de la gestión',
        detalleAyuda: 'Cualquier dato que ayude a hacer el seguimiento.',
        detallePlaceholder: 'Escriba aquí los datos que ayuden a hacer el seguimiento',
    },
};

export const textosTipo = tipo => TEXTOS_TIPO[tipoClave(tipo)] ?? TEXTOS_TIPO.otra;

export const formVacio = () => ({
    tipo: '', estado: 'solicitada', entidad: '', entidad_detalle: '', fecha_solicitud: '', prioritaria: false,
    descripcion: '', detalle: '',
    solicitante_nombre: '', solicitante_telefono: '', solicitante_lider_id: null,
    beneficiario_nombre: '', beneficiario_cedula: '', beneficiario_telefono: '', beneficiario_lider_id: null,
    geographic_unit_id: '',
});

const txt = v => (v === null || v === undefined ? '' : String(v));

export function formDesdeAyuda(a) {
    return {
        tipo: a.tipo?.codigo ?? '', estado: a.estado?.codigo ?? 'solicitada',
        entidad: a.entidad?.codigo ?? '', entidad_detalle: txt(a.entidad_detalle),
        fecha_solicitud: txt(a.fecha_solicitud), prioritaria: !!a.prioritaria,
        descripcion: txt(a.descripcion), detalle: txt(a.detalle),
        solicitante_nombre: txt(a.solicitante?.nombre), solicitante_telefono: txt(a.solicitante?.telefono), solicitante_lider_id: a.solicitante?.lider_id ?? null,
        beneficiario_nombre: txt(a.beneficiario?.nombre), beneficiario_cedula: txt(a.beneficiario?.cedula),
        beneficiario_telefono: txt(a.beneficiario?.telefono), beneficiario_lider_id: a.beneficiario?.lider_id ?? null,
        geographic_unit_id: a.municipio?.id ?? '',
    };
}

// Empty text goes as null so an edit can clear a field.
export function cargaUtil(form, token, { incluirEstado = true } = {}) {
    const vacioNulo = v => (txt(v).trim() === '' ? null : txt(v).trim());
    // Phones and cédula go without spaces, dots or dashes (the server accepts only digits and an optional +).
    const numero = v => { const n = txt(v).replace(/[\s.\-()]/g, ''); return n === '' ? null : n; };
    const carga = {
        tipo: form.tipo,
        entidad: vacioNulo(form.entidad),
        entidad_detalle: vacioNulo(form.entidad_detalle),
        fecha_solicitud: vacioNulo(form.fecha_solicitud),
        prioritaria: !!form.prioritaria,
        descripcion: vacioNulo(form.descripcion),
        detalle: vacioNulo(form.detalle),
        solicitante_nombre: txt(form.solicitante_nombre).trim(),
        solicitante_telefono: numero(form.solicitante_telefono),
        solicitante_lider_id: form.solicitante_lider_id || null,
        beneficiario_nombre: vacioNulo(form.beneficiario_nombre),
        beneficiario_cedula: numero(form.beneficiario_cedula),
        beneficiario_telefono: numero(form.beneficiario_telefono),
        beneficiario_lider_id: form.beneficiario_lider_id || null,
        geographic_unit_id: form.geographic_unit_id || null,
        request_token: token,
    };
    if (incluirEstado) carga.estado = form.estado || 'solicitada';
    return carga;
}

export function validar(form, { municipioObligatorio = false } = {}) {
    const errores = {};
    if (!form.tipo) errores.tipo = 'Elija qué tipo de ayuda es.';
    if (!txt(form.solicitante_nombre).trim()) errores.solicitante_nombre = 'Escriba el nombre de quien solicita la ayuda.';
    if (municipioObligatorio && !form.geographic_unit_id) errores.geographic_unit_id = 'Elija el municipio: su territorio es limitado y la ayuda debe quedar en uno de sus municipios.';
    return errores;
}

export const sinPuntoFinal = t => String(t ?? '').trim().replace(/[\s.!:;,]+$/, '').toLowerCase();

// The page asked for: from the props, else from the URL (reload on /ayudas?page=3, Back button).
export function paginaDe(props = {}) {
    if (props.page) return String(props.page);
    if (typeof window === 'undefined') return '';
    const n = Number(new URLSearchParams(window.location.search).get('page'));
    return Number.isInteger(n) && n > 1 ? String(n) : '';
}

const normaliza = t => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();

// A saved ayuda whose beneficiario is the solicitante. The same linked ficha says so. Without a ficha on both sides, only the
// same name plus the same phone on both (and no cédula of its own in the beneficiario) does: two namesakes without a phone
// or ficha, or a beneficiario with an own cédula, are two people.
export function esMismaPersona(a) {
    const s = a?.solicitante ?? {};
    const b = a?.beneficiario ?? {};
    if (s.lider_id && b.lider_id) return s.lider_id === b.lider_id;
    if (s.lider_id || b.lider_id) return false;
    if (!normaliza(s.nombre) || normaliza(s.nombre) !== normaliza(b.nombre)) return false;
    const ts = String(s.telefono ?? '').replace(/\D/g, '');
    const tb = String(b.telefono ?? '').replace(/\D/g, '');
    if (!ts || !tb || ts !== tb) return false;
    return String(b.cedula ?? '').trim() === '';
}

// Same name for the catalog check: no capitals, no accents, no punctuation, spaces collapsed.
export const normalizarNombre = t => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9ñ\s]/g, ' ').replace(/\s+/g, ' ').trim();

// The «Otra / Otro» option of a catalog: the one that opens the create field.
export const esOtraOpcion = o => ['otra', 'otro'].includes(String(o?.codigo ?? '').toLowerCase()) || ['otra', 'otro'].includes(normalizarNombre(o?.etiqueta));

export const nuevoToken = () => {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
        const r = Math.floor(Math.random() * 16);
        return (c === 'x' ? r : (r % 4) + 8).toString(16);
    });
};

// Reopening: a closed ayuda going back to an open state.
export const esReapertura = (anterior, nuevo) => ESTADOS_CERRADOS.includes(anterior) && ['solicitada', 'en_tramite'].includes(nuevo);

export const puedeVerAyudas = user => {
    const perms = user?.permissions || [];
    return !!user?.isSuperadmin || perms.includes('*') || perms.includes('view.ayudas');
};

export const puedeGestionarAyudas = user => {
    const perms = user?.permissions || [];
    return !!user?.isSuperadmin || perms.includes('*') || perms.includes('manage.ayudas');
};
