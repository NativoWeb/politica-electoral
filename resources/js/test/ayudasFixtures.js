import { vi } from 'vitest';
import contrato from '../../../tests/Fixtures/ayudas-contrato.json';

// The shared contract fixture (also checked by the PHP tests against the real answers). The fixtures below start from its
// shapes, so a server change that edits the contract fixture reaches these tests.
export { contrato };
const clon = o => JSON.parse(JSON.stringify(o));

export const catalogos = {
    tipos: [
        { codigo: 'salud', etiqueta: 'Salud: traslado a hospital' },
        { codigo: 'ubicacion_docente', etiqueta: 'Ubicación de docente' },
        { codigo: 'traslado_policia', etiqueta: 'Traslado de policía' },
        { codigo: 'otra', etiqueta: 'Otra ayuda' },
    ],
    entidades: [{ codigo: 'secretaria_salud', etiqueta: 'Secretaría de Salud' }, { codigo: 'policia', etiqueta: 'Policía Nacional' }],
    estados: [
        { codigo: 'solicitada', etiqueta: 'Solicitada' }, { codigo: 'en_tramite', etiqueta: 'En trámite' },
        { codigo: 'realizada', etiqueta: 'Realizada' }, { codigo: 'no_concedida', etiqueta: 'No concedida' },
    ],
};

export const municipios = [
    { id: 'm-valle', nombre: 'Valleverde', provincia: 'Norte', santander: true },
    { id: 'm-rio', nombre: 'Riogris', provincia: 'Sur', santander: true },
];

// Whole Santander (87), the list of a user without limited territory.
export const municipiosSantander = Array.from({ length: 87 }, (_, i) => ({ id: `m-${i}`, nombre: `Municipio ${i}`, provincia: 'Norte', santander: true }));

const persona = (nombre, extra = {}) => ({ nombre, telefono: null, lider_id: null, lider_nombre: null, ...extra });

export const ayuda = (n, over = {}) => ({
    ...clon(contrato.lista.data[0]),
    id: `a${n}`,
    tipo: { codigo: 'salud', etiqueta: 'Salud: traslado a hospital' },
    estado: { codigo: 'solicitada', etiqueta: 'Solicitada' },
    entidad: { codigo: 'secretaria_salud', etiqueta: 'Secretaría de Salud' },
    entidad_detalle: 'Hospital Ficticio de Prueba',
    fecha_solicitud: '2026-03-05',
    fecha_cierre: null,
    prioritaria: false,
    descripcion: 'Traslado urgente',
    detalle: 'EPS Ejemplo, acompañante: hermano',
    solicitante: persona('Carla Ejemplo Prueba', { telefono: '3000000001' }),
    beneficiario: persona('Pedro Inventado Muestra', { cedula: '1000000001', telefono: '3000000002' }),
    municipio: { id: 'm-valle', nombre: 'Valleverde', provincia: 'Norte' },
    creada_por: 'Usuario Demo', creada_en: '2026-03-05T15:00:00Z', actualizada_en: '2026-03-05T15:00:00Z', puede_editar: true,
    ...over,
});

const cero = { solicitada: 0, en_tramite: 0, realizada: 0, no_concedida: 0 };
export const resumen = {
    total: 3,
    por_estado: { solicitada: 1, en_tramite: 1, realizada: 1, no_concedida: 0 },
    por_municipio: [
        { municipio_id: null, nombre: 'Sin municipio', total: 1, por_estado: { ...cero, solicitada: 1 } },
        { municipio_id: 'm-rio', nombre: 'Riogris', total: 1, por_estado: { ...cero, realizada: 1 } },
        { municipio_id: 'm-valle', nombre: 'Valleverde', total: 2, por_estado: { ...cero, solicitada: 1, en_tramite: 1 } },
    ],
};

export const listaOk = (data, over = {}) => ({
    ...clon({ success: contrato.lista.success }),
    data,
    meta: { page: 1, per_page: 25, total: data.length, last_page: 1 },
    resumen,
    ...over,
});

export const seguimiento = (id, over = {}) => ({ ...clon(contrato.detalle.data.seguimientos[0]), id, ...over });

export const paginaProps = (over = {}) => ({ catalogos, municipios, permisos: { gestionar: true }, territorio_limitado: false, filtros: clon(contrato.pagina.filtros), ...over });

export const resp = (status, body) => ({
    ok: status >= 200 && status < 300, status,
    json: () => Promise.resolve(body),
    headers: { get: () => 'application/json' },
});

// fetch mock: routes is a list of [matcher, handler]; the first matching one answers (a string matches the start of a GET url).
export function mockFetch(routes) {
    const fn = vi.fn((url, opts = {}) => {
        const metodo = (opts.method || 'GET').toUpperCase();
        for (const [match, handler] of routes) {
            const ok = typeof match === 'function' ? match(String(url), metodo) : String(url).startsWith(match) && metodo === 'GET';
            if (ok) return Promise.resolve(typeof handler === 'function' ? handler(String(url), opts) : handler);
        }
        return Promise.resolve(resp(404, { message: 'no mock' }));
    });
    globalThis.fetch = fn;
    return fn;
}

export const llamadas = (fn, metodo) => fn.mock.calls.filter(([, o]) => (o?.method || 'GET').toUpperCase() === metodo);
