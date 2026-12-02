import { apiFetch, getCsrfToken } from '@/lib/api';
import { BASE, LOTE_MAXIMO, TEXTO_PESO, mensajeDe, numero, referenciaTerritorioDe, tarjetasReferenciaDe, validarMeta } from '@/lib/campanas';

// Elecciones de referencia (docs/campanas-electorales.md, ADR-F6): the backend contract of the reference header, the
// typing screen and its Excel. Pages only see the shapes built here.

export const CAMPOS_REF = [
    { clave: 'puestos', etiqueta: 'Puestos', corta: 'Puestos' },
    { clave: 'mesas', etiqueta: 'Mesas', corta: 'Mesas' },
    { clave: 'habilitados', etiqueta: 'Habilitados', corta: 'Habilit.' },
    { clave: 'hombres', etiqueta: 'Hombres', corta: 'Hombres' },
    { clave: 'mujeres', etiqueta: 'Mujeres', corta: 'Mujeres' },
    { clave: 'votaron', etiqueta: 'Votaron', corta: 'Votaron' },
];

// A puesto has no «puestos».
export const camposDe = (esPuesto) => (esPuesto ? CAMPOS_REF.filter(c => c.clave !== 'puestos') : CAMPOS_REF);

export const ANIO_REF_MIN = 2000;
export const ANIO_REF_MAX = 2040;

const texto = (v) => (v === null || v === undefined ? '' : String(v));
const ruta = (id, resto = '') => `${BASE}/${encodeURIComponent(id)}/referencias${resto}`;

export const urlEditarReferencia = (id, refId) => ruta(id, `/${encodeURIComponent(refId)}/editar`);
export const urlPlantillaReferencia = (id, refId) => ruta(id, `/${encodeURIComponent(refId)}/plantilla`);

export function normalizarReferencia(r) {
    if (!r || typeof r !== 'object' || !r.id) return null;
    return {
        id: String(r.id),
        nombre: texto(r.nombre),
        anio: r.anio ?? null,
        fecha: texto(r.fecha),
        fuente: texto(r.fuente),
        principal: !!r.es_principal,
        conDatos: r.filas_por_unidad && typeof r.filas_por_unidad === 'object' ? Object.keys(r.filas_por_unidad).length : null,
        avisos: Array.isArray(r.avisos) ? r.avisos.map(a => texto(a?.mensaje)).filter(Boolean) : [],
        // R3: the comparison per visible territory and the cards (only in the chosen reference of the Detalle).
        tarjetas: tarjetasReferenciaDe(r.tarjetas),
        unidades: r.unidades && typeof r.unidades === 'object'
            ? Object.fromEntries(Object.entries(r.unidades).map(([id, u]) => [id, referenciaTerritorioDe(u)]))
            : {},
    };
}

export const normalizarReferencias = (lista) => (Array.isArray(lista) ? lista.map(normalizarReferencia).filter(Boolean) : []);

// «Alcaldía 2023 · 29 oct 2023 · Registraduría»
export function resumenReferencia(r) {
    if (!r) return '';
    const partes = [String(r.anio ?? '')];
    if (r.fecha) partes.push(r.fecha.split('-').reverse().join('/'));
    if (r.fuente) partes.push(`Fuente: ${r.fuente}`);
    return partes.filter(Boolean).join(' · ');
}

/* ── Header form ── */

export function formularioReferencia(r = null) {
    return { nombre: r?.nombre ?? '', anio: r?.anio ? String(r.anio) : '', fecha: r?.fecha ?? '', fuente: r?.fuente ?? '', principal: !!r?.principal };
}

export function validarFormularioReferencia(f) {
    const e = {};
    if (!f.nombre.trim()) e.nombre = 'Escribe el nombre de la elección (por ejemplo «Alcaldía 2023»).';
    else if (f.nombre.trim().length > 120) e.nombre = 'El nombre puede tener hasta 120 letras.';
    const anio = Number(f.anio);
    if (!/^\d{4}$/.test(String(f.anio).trim()) || anio < ANIO_REF_MIN || anio > ANIO_REF_MAX) {
        e.anio = `Escribe el año de la elección, entre ${ANIO_REF_MIN} y ${ANIO_REF_MAX}.`;
    } else if (f.fecha && f.fecha.slice(0, 4) !== String(anio)) {
        e.fecha = `La fecha debe ser del año ${anio}.`;
    }
    if (f.fuente.trim().length > 300) e.fuente = 'La fuente puede tener hasta 300 letras.';
    return e;
}

export const cuerpoReferencia = (f) => ({
    nombre: f.nombre.trim(), anio: Number(f.anio), fecha: f.fecha || null, fuente: f.fuente.trim() || null, es_principal: !!f.principal,
});

const CAMPO_FORM = { nombre: 'nombre', anio: 'anio', fecha: 'fecha', fuente: 'fuente', es_principal: 'principal' };

export function erroresReferencia(body) {
    const out = {};
    Object.entries(body?.errors ?? {}).forEach(([k, v]) => {
        const campo = CAMPO_FORM[k] ?? 'general';
        out[campo] ??= Array.isArray(v) ? v[0] : String(v);
    });
    if (!Object.keys(out).length && body?.message) out.general = body.message;
    return out;
}

/* ── Requests ── */

async function pedir(url, opciones = {}) {
    try {
        const res = await apiFetch(url, opciones);
        const body = await res.json().catch(() => null);
        return { ok: res.ok && body?.success !== false, status: res.status, body: body ?? {} };
    } catch (e) {
        if (e?.name === 'AbortError') throw e;
        return { ok: false, status: 0, body: {} };
    }
}

export { mensajeDe };

export const crearReferencia = (id, cuerpo) => pedir(ruta(id), { method: 'POST', body: JSON.stringify(cuerpo) });
export const editarReferencia = (id, refId, cuerpo) => pedir(ruta(id, `/${encodeURIComponent(refId)}`), { method: 'PUT', body: JSON.stringify(cuerpo) });
export const borrarReferencia = (id, refId) => pedir(ruta(id, `/${encodeURIComponent(refId)}`), { method: 'DELETE' });
export const guardarDatosReferencia = (id, refId, datos) => pedir(ruta(id, `/${encodeURIComponent(refId)}/datos`), { method: 'PUT', body: JSON.stringify({ datos }) });

// {ok, data, mensaje} or {ok: false, mensaje, filas: ['Fila 4: …']}. All or nothing on the server.
export async function importarReferencia(id, refId, archivo) {
    const fd = new FormData();
    fd.append('archivo', archivo);
    let res;
    try {
        res = await fetch(ruta(id, `/${encodeURIComponent(refId)}/importar`), {
            method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() },
        });
    } catch {
        return { ok: false, status: 0, filas: [], mensaje: mensajeDe({ status: 0 }) };
    }
    const body = (await res.json().catch(() => null)) ?? {};
    if (res.ok && body.success !== false) return { ok: true, status: res.status, mensaje: texto(body.message), data: body.data ?? null };
    const filas = Object.values(body.errors ?? {}).flat().map(String);
    if (res.status === 413 || (res.status === 422 && filas.some(f => /no se pudo subir|failed to upload/i.test(f)))) {
        return { ok: false, status: res.status, mensaje: TEXTO_PESO, filas: [] };
    }
    const mensaje = res.status === 422 ? texto(body.message) || 'No se cargó nada.' : mensajeDe({ status: res.status, body }, 'No se cargó nada. Intenta de nuevo.');
    return { ok: false, status: res.status, mensaje, filas: filas.filter(f => f !== mensaje) };
}

/* ── Typing screen ── */

const valoresDe = (v) => Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, v && v[clave] !== null && v[clave] !== undefined ? Number(v[clave]) : null]));

// The props of CampanasElectorales/Referencia (and the data of a save): territories in a tree, each with its puestos.
// Keys: 'u:<unit>' a territory, 'p:<puesto>' a puesto of the list, 'n:<n>' a puesto typed here, not yet saved.
export function normalizarPantalla(raw = {}) {
    const filasPlanas = (Array.isArray(raw.filas) ? raw.filas : []).map(f => ({
        clave: `u:${f.id}`, id: f.id, nombre: texto(f.nombre), tipo: f.tipo, codigo: texto(f.codigo), padreId: f.padre_id ?? null,
        municipioId: f.municipio_id, conComunas: !!f.con_comunas, valores: valoresDe(f.valores), hijos: [], puestos: [],
    }));
    const porId = Object.fromEntries(filasPlanas.map(f => [f.id, f]));
    const puestos = (Array.isArray(raw.puestos) ? raw.puestos : []).map(p => ({
        clave: `p:${p.id}`, id: p.id, nombre: texto(p.nombre), municipioId: p.municipio_id, comunaId: p.comuna_id ?? null,
        digitado: !!p.digitado, valores: valoresDe(p.valores),
    }));
    puestos.forEach(p => {
        const dueno = porId[p.comunaId] ?? porId[p.municipioId];
        if (dueno) dueno.puestos.push(p);
    });
    const arbol = [];
    filasPlanas.forEach(f => {
        if (f.padreId && porId[f.padreId]) porId[f.padreId].hijos.push(f);
        else arbol.push(f);
    });
    return {
        referencia: normalizarReferencia(raw.referencia),
        filas: arbol,
        planas: filasPlanas,
        puestos,
        avisos: (Array.isArray(raw.avisos) ? raw.avisos : []).map(a => texto(a?.mensaje)).filter(Boolean),
    };
}

// The text of each input: '' when there is no figure.
export function borradorPantalla(pantalla) {
    const out = {};
    [...pantalla.planas, ...pantalla.puestos].forEach(x => {
        out[x.clave] = Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, x.valores[clave] === null ? '' : numero(x.valores[clave])]));
    });
    return out;
}

const vacio = () => Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, '']));

export const celdasVacias = vacio;

// Cell errors and cross rules of one row, as the server says them.
export function erroresFila(celdas, esPuesto = false) {
    const e = {};
    const v = {};
    camposDe(esPuesto).forEach(({ clave }) => {
        const r = validarMeta(celdas?.[clave]);
        if (!r.ok) e[clave] = r.error;
        else v[clave] = r.valor;
    });
    const { hombres: h, mujeres: m, habilitados: hab, votaron: vot } = v;
    if (!e.habilitados && h != null && m != null && hab != null && h + m !== hab) {
        e.habilitados = `hombres + mujeres (${numero(h + m)}) no da los habilitados (${numero(hab)}).`;
    }
    if (!e.votaron && vot != null && hab != null && vot > hab) e.votaron = `votaron (${numero(vot)}) es más que habilitados (${numero(hab)}).`;
    return e;
}

export function erroresBorrador(borrador, nuevos = []) {
    const out = {};
    const esNuevo = new Set(nuevos.map(n => n.clave));
    Object.entries(borrador).forEach(([clave, celdas]) => {
        const e = erroresFila(celdas, clave.startsWith('p:') || esNuevo.has(clave));
        if (Object.keys(e).length) out[clave] = e;
    });
    nuevos.forEach(n => {
        if (!n.nombre.trim()) (out[n.clave] ??= {}).nombre = 'Escribe el nombre del puesto.';
    });
    return out;
}

// The batch of PUT /datos: only what changed. An emptied input goes as null (it had a figure); a new puesto goes with
// what was typed in it, or not at all when nothing was.
export function cambiosPantalla(pantalla, borrador, nuevos = []) {
    const out = [];
    const original = Object.fromEntries([...pantalla.planas, ...pantalla.puestos].map(x => [x.clave, x.valores]));
    Object.entries(original).forEach(([clave, valores]) => {
        const celdas = borrador[clave];
        if (!celdas) return;
        const item = {};
        CAMPOS_REF.forEach(({ clave: c }) => {
            if (clave.startsWith('p:') && c === 'puestos') return;
            const r = validarMeta(celdas[c]);
            const nuevo = r.ok ? r.valor : null;
            if (nuevo !== valores[c]) item[c] = nuevo;
        });
        if (Object.keys(item).length) {
            out.push({ ...(clave.startsWith('u:') ? { geographic_unit_id: clave.slice(2) } : { puesto_votacion_id: clave.slice(2) }), ...item });
        }
    });
    nuevos.forEach(n => {
        const celdas = borrador[n.clave] ?? {};
        const item = {};
        camposDe(true).forEach(({ clave: c }) => {
            const r = validarMeta(celdas[c]);
            if (r.ok && r.valor !== null) item[c] = r.valor;
        });
        if (Object.keys(item).length) {
            out.push({ puesto_nuevo: { nombre: n.nombre.trim(), municipio_id: n.municipioId, comuna_id: n.comunaId ?? null }, ...item, _clave: n.clave });
        }
    });
    return out;
}

// What goes on the wire (without the screen's own key of a new puesto).
export const cuerpoDatos = (cambios) => cambios.map(({ _clave, ...item }) => item);

export const claveDe = (item) => (item._clave ?? (item.geographic_unit_id ? `u:${item.geographic_unit_id}` : `p:${item.puesto_votacion_id}`));

// The 422 of PUT /datos: errors["datos.N.campo"] on that cell of the N-th row sent; anything else is said on top.
export function erroresDeDatos(body, enviados) {
    const celdas = {};
    let general = null;
    Object.entries(body?.errors ?? {}).forEach(([k, v]) => {
        const msg = Array.isArray(v) ? v[0] : String(v);
        const m = /^datos\.(\d+)\.([a-z_]+)/.exec(k);
        const item = m && enviados[Number(m[1])];
        if (!item) { general ??= msg; return; }
        const campo = CAMPOS_REF.some(c => c.clave === m[2]) ? m[2] : 'nombre';
        (celdas[claveDe(item)] ??= {})[campo] = msg;
    });
    return { celdas, general };
}

export const LOTE_REF = LOTE_MAXIMO;

/* ── Puestos of one territory (R4): GET /{id}/referencias/{refId}/puestos?unidad= ── */

const n = (v) => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? null : Number(v));

// {ok, nuestro, puestos, noCruza, cobertura, nota} or {ok: false, status}. nuestro: the user has view.votantes and our
// figures per puesto come, exact; without it only the reference figures (and the note says who sees the rest).
export async function verPuestosReferencia(id, refId, unidad, { signal } = {}) {
    const res = await pedir(ruta(id, `/${encodeURIComponent(refId)}/puestos?unidad=${encodeURIComponent(unidad)}`), { signal });
    if (!res.ok) return res;
    const d = res.body?.data ?? {};
    return {
        ...res,
        nuestro: d.nuestro === true,
        puestos: (Array.isArray(d.puestos) ? d.puestos : []).map(p => ({
            id: p.id, nombre: texto(p.nombre), digitado: !!p.digitado,
            valores: Object.fromEntries(['mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'].map(c => [c, n(p.valores?.[c])])),
            votantes: n(p.tenemos?.votantes), lideres: n(p.tenemos?.lideres), pctVotaron: n(p.pct_votaron), participacion: n(p.participacion),
        })),
        noCruza: Array.isArray(d.no_cruza) ? d.no_cruza.map(b => ({ clave: texto(b.clave), etiqueta: texto(b.etiqueta), votantes: n(b.votantes), lideres: n(b.lideres) })) : null,
        cobertura: d.cobertura ? { conPuesto: n(d.cobertura.con_puesto), fichas: n(d.cobertura.fichas) ?? 0, pct: n(d.cobertura.pct) } : null,
        nota: texto(d.nota),
    };
}
