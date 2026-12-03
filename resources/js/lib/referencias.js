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
// calculado: the territory was a sum when it came (its cells start empty: what it shows is the live sum).
export function normalizarPantalla(raw = {}) {
    const filasPlanas = (Array.isArray(raw.filas) ? raw.filas : []).map(f => ({
        clave: `u:${f.id}`, id: f.id, nombre: texto(f.nombre), tipo: f.tipo, codigo: texto(f.codigo), padreId: f.padre_id ?? null,
        municipioId: f.municipio_id, conComunas: !!f.con_comunas, valores: valoresDe(f.valores), hijos: [], puestos: [], calculado: false,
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
    // Where each row lives in the screen, to open its section before focusing an error in it.
    const secciones = {};
    filasPlanas.forEach(f => {
        secciones[f.clave] = f.padreId && porId[f.padreId] ? [`comunas:${f.padreId}`] : [];
        f.puestos.forEach(p => { secciones[p.clave] = [...secciones[f.clave], `puestos:${f.id}`]; });
    });
    const pantalla = { referencia: normalizarReferencia(raw.referencia), filas: arbol, planas: filasPlanas, puestos, secciones };
    const sumas = sumasPantalla(pantalla, borradorGuardado(pantalla));
    filasPlanas.forEach(f => { f.calculado = !!sumas[f.clave]?.calculado; });
    return pantalla;
}

const textoCifras = (valores) => Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, valores[clave] === null ? '' : numero(valores[clave])]));

function borradorGuardado(pantalla) {
    return Object.fromEntries([...pantalla.planas, ...pantalla.puestos].map(x => [x.clave, textoCifras(x.valores)]));
}

// The text of each input: '' when there is no figure. A territory that is a sum starts empty: it shows the live sum.
export function borradorPantalla(pantalla) {
    const out = borradorGuardado(pantalla);
    pantalla.planas.forEach(f => { if (f.calculado) out[f.clave] = vacio(); });
    return out;
}

const vacio = () => Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, '']));

export const celdasVacias = vacio;

export const CIFRAS_REF = ['mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'];

// The numbers of a row as they would be saved (a cell that is not a number counts as empty). Habilitados is hombres +
// mujeres when both are written and habilitados is empty.
export function cifrasFila(celdas, esPuesto = false) {
    const v = {};
    CAMPOS_REF.forEach(({ clave }) => {
        const r = esPuesto && clave === 'puestos' ? { ok: true, valor: null } : validarMeta(celdas?.[clave]);
        v[clave] = r.ok ? r.valor : null;
    });
    if (v.hombres != null && v.mujeres != null && v.habilitados == null) v.habilitados = v.hombres + v.mujeres;
    return v;
}

const conCifras = (v) => !!v && Object.values(v).some(x => x !== null && x !== undefined);

const conHabilitados = (v) => (v.habilitados === null && v.hombres !== null && v.mujeres !== null ? { ...v, habilitados: v.hombres + v.mujeres } : v);

const ETIQUETA_CIFRA = { puestos: 'puestos', mesas: 'mesas', habilitados: 'habilitados', hombres: 'hombres', mujeres: 'mujeres', votaron: 'que votaron' };

/**
 * Territories that came with figures typed by hand and are now a sum (their children got figures): said before saving.
 * [{clave, mensaje: «Bucaramanga tenía 1.450 mesas escritas a mano; al digitar comunas pasa a ser la suma de sus comunas.»}]
 */
export function reemplazosPantalla(pantalla, sumas) {
    return pantalla.planas.filter(f => !f.calculado && conCifras(f.valores) && sumas[f.clave]?.calculado).map(f => {
        const partes = CAMPOS_REF.filter(({ clave }) => f.valores[clave] !== null).map(({ clave }) => `${numero(f.valores[clave])} ${ETIQUETA_CIFRA[clave]}`);
        const lista = partes.length > 1 ? `${partes.slice(0, -1).join(', ')} y ${partes[partes.length - 1]}` : partes[0];
        const hijos = f.hijos.length ? 'comunas' : 'puestos';
        return { clave: f.clave, mensaje: `${f.nombre} tenía ${lista} escritas a mano; al digitar ${hijos} pasa a ser la suma de sus ${hijos}.` };
    });
}

// What the single live region says of the territory of the focused row: «Comuna 1: se calcula sola, suma de 3 puestos…».
export function anuncioTerritorio(f, s) {
    if (!f || !s) return '';
    const t = textoSuma(s);
    const partes = [f.nombre];
    if (t) partes.push(`se calcula sola, ${t.suma}${s.valores.mesas !== null ? `, ${numero(s.valores.mesas)} mesas` : ''}${s.valores.votaron !== null ? `, ${numero(s.valores.votaron)} votaron` : ''}`);
    if (t?.parcial) partes.push(t.parcial);
    const p = textoProgreso(s);
    if (p) partes.push(p);
    return `${partes.join('. ')}.`;
}

/**
 * The bottom-up sums of the screen, live (the server's SumasReferencia, same rules): a comuna (or a municipio without
 * comunas) with figures in some puesto is the sum of its puestos; a municipio with comunas with figures, the sum of its
 * comunas. Per 'u:<unit>': {calculado, valores, suma: {con, de, nivel, campos} | null, progreso: {con, de, nivel},
 * enLista} — progreso: puestos (or comunas) with some figure out of those in the list; enLista: puestos in the list.
 */
export function sumasPantalla(pantalla, borrador, nuevos = []) {
    const out = {};
    const nuevosDe = {};
    nuevos.forEach(n => { (nuevosDe[n.duenoId] ??= []).push(n); });
    const orden = [...pantalla.planas.filter(f => !f.hijos.length), ...pantalla.planas.filter(f => f.hijos.length)];
    orden.forEach(f => {
        let hijos;
        let nivel;
        let enLista;
        if (f.hijos.length) {
            nivel = 'comunas';
            hijos = f.hijos.map(h => out[h.clave].valores);
            enLista = f.hijos.reduce((s, h) => s + out[h.clave].enLista, 0);
        } else {
            nivel = 'puestos';
            const lista = [...f.puestos.map(p => p.clave), ...(nuevosDe[f.id] ?? []).map(n => n.clave)];
            hijos = lista.map(clave => cifrasFila(borrador[clave], true));
            enLista = lista.length;
        }
        const con = hijos.filter(conCifras);
        const progreso = { con: con.length, de: hijos.length, nivel };
        if (!con.length) {
            const propios = cifrasFila(borrador[f.clave]);
            out[f.clave] = { calculado: false, valores: propios, suma: null, progreso, enLista };
            return;
        }
        const valores = {};
        const campos = {};
        CIFRAS_REF.forEach(c => {
            const vals = con.map(h => h[c]).filter(x => x !== null && x !== undefined);
            valores[c] = vals.length ? vals.reduce((a, b) => a + b, 0) : null;
            campos[c] = vals.length;
        });
        if (nivel === 'puestos') {
            valores.puestos = con.length;
            campos.puestos = con.length;
        } else {
            const vals = con.map(h => h.puestos).filter(x => x !== null && x !== undefined);
            valores.puestos = vals.length ? vals.reduce((a, b) => a + b, 0) : null;
            campos.puestos = vals.length;
        }
        out[f.clave] = { calculado: true, valores, suma: { con: con.length, de: hijos.length, nivel, campos }, progreso, enLista };
    });
    return out;
}

const ETIQUETA_SUMA = { mesas: 'mesas', habilitados: 'habilitados', hombres: 'hombres', mujeres: 'mujeres', votaron: 'votaron' };

// «suma de 3 puestos» and, field by field when one adds up only part of the children (fields no child has are left
// out: their cell is empty), «Σ parcial: mesas en 4 de 7 · habilitados en 3 de 7 · votaron en 2 de 7».
export function textoSuma(s) {
    if (!s?.calculado) return null;
    const { con, de, nivel, campos } = s.suma;
    const unidad = (n) => (nivel === 'puestos' ? (n === 1 ? 'puesto' : 'puestos') : (n === 1 ? 'comuna' : 'comunas'));
    const parciales = CIFRAS_REF.filter(c => campos[c] > 0 && campos[c] < de).map(c => `${ETIQUETA_SUMA[c]} en ${numero(campos[c])} de ${numero(de)}`);
    return { suma: `suma de ${numero(con)} ${unidad(con)}`, parcial: parciales.length ? `Σ parcial: ${parciales.join(' · ')}` : null };
}

// «5 de 7 puestos con datos» / «12 de 20 comunas con datos».
export function textoProgreso(s) {
    if (!s || !s.progreso.de) return null;
    const { con, de, nivel } = s.progreso;
    return `${numero(con)} de ${numero(de)} ${nivel === 'puestos' ? (de === 1 ? 'puesto' : 'puestos') : (de === 1 ? 'comuna' : 'comunas')} con datos`;
}

/**
 * Guide of the «puestos» typed in a territory that is not a sum, against the puestos in the list: more → «agrega el que
 * falta» (with the button when its puestos are right below), fewer → «déjalo vacío». null when they match or nothing is typed.
 */
export function guiaPuestos(f, s) {
    if (!s || s.calculado) return null;
    const escrito = s.valores.puestos;
    const lista = s.enLista;
    if (escrito === null || escrito === lista) return null;
    const enLaLista = `${numero(lista)} ${lista === 1 ? 'puesto' : 'puestos'} en la lista`;
    if (escrito > lista) {
        const faltan = escrito - lista;
        return {
            tipo: 'mas',
            agregar: !f.hijos.length,
            mensaje: `${f.nombre} tiene ${enLaLista}. Si son ${numero(escrito)}, agrega ${faltan === 1 ? 'el que falta' : `los ${numero(faltan)} que faltan`}.`,
        };
    }
    return { tipo: 'menos', agregar: false, mensaje: `La lista tiene ${numero(lista)}; si alguno no existe, déjalo vacío.` };
}

// Habilitados of a row is worked out alone while hombres and mujeres are written and agree with it.
export function habilitadosAuto(celdas) {
    const h = validarMeta(celdas?.hombres);
    const m = validarMeta(celdas?.mujeres);
    const hab = validarMeta(celdas?.habilitados);
    if (!h.ok || !m.ok || !hab.ok || h.valor === null || m.valor === null) return false;
    return hab.valor === null || hab.valor === h.valor + m.valor;
}

// The cells after typing «campo»: when hombres or mujeres change and habilitados was empty or was their sum, it follows.
export function conCambio(celdas, campo, valor) {
    const antes = celdas ?? vacio();
    const despues = { ...antes, [campo]: valor };
    if (campo !== 'hombres' && campo !== 'mujeres') return despues;
    const h = validarMeta(despues.hombres);
    const m = validarMeta(despues.mujeres);
    const hab0 = validarMeta(antes.habilitados);
    const h0 = validarMeta(antes.hombres);
    const m0 = validarMeta(antes.mujeres);
    // Was habilitados worked out from hombres + mujeres (not typed by hand)?
    const calculado = hab0.ok && hab0.valor !== null && h0.ok && m0.ok && h0.valor !== null && m0.valor !== null && hab0.valor === h0.valor + m0.valor;
    if (!h.ok || !m.ok || h.valor === null || m.valor === null) {
        // hombres or mujeres emptied: the habilitados they had worked out goes too; one typed by hand stays.
        return calculado && (h.valor === null || m.valor === null) ? { ...despues, habilitados: '' } : despues;
    }
    const eraSuma = hab0.ok && (hab0.valor === null || calculado);
    return eraSuma ? { ...despues, habilitados: numero(h.valor + m.valor) } : despues;
}

// A row with «votaron» needs its habilitados (the server says the same, ReferenciasService::SIN_HABILITADOS).
export const SIN_HABILITADOS = 'Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.';

// Cell errors and cross rules of one row, as the server says them (habilitados counts hombres + mujeres when empty).
export function erroresFila(celdas, esPuesto = false) {
    const e = {};
    const v = {};
    camposDe(esPuesto).forEach(({ clave }) => {
        const r = validarMeta(celdas?.[clave]);
        if (!r.ok) e[clave] = r.error;
        else v[clave] = r.valor;
    });
    const { hombres: h, mujeres: m, votaron: vot } = v;
    let hab = v.habilitados;
    if (!e.habilitados && h != null && m != null && hab != null && h + m !== hab) {
        const d = hab - (h + m);
        e.habilitados = `Hombres + mujeres dan ${numero(h + m)} y habilitados dice ${numero(hab)}: ${d > 0 ? 'sobran' : 'faltan'} ${numero(Math.abs(d))} en habilitados.`;
    }
    if (hab == null && h != null && m != null && !e.hombres && !e.mujeres) hab = h + m;
    if (!e.votaron && !e.habilitados && vot != null && hab == null && !e.hombres && !e.mujeres) e.votaron = SIN_HABILITADOS;
    if (!e.votaron && !e.habilitados && vot != null && hab != null && vot > hab) e.votaron = `votaron (${numero(vot)}) es más que habilitados (${numero(hab)}).`;
    return e;
}

// Errors that block saving. A territory that is a sum is not checked: its cells are not sent.
// soloCambiadas: the keys of the rows changed on screen; when given, only those are checked, like the server does
// with its batch (a saved row nobody touched, e.g. a puesto without comuna that has no input, never blocks saving).
export function erroresBorrador(borrador, nuevos = [], sumas = {}, soloCambiadas = null) {
    const out = {};
    const esNuevo = new Set(nuevos.map(n => n.clave));
    Object.entries(borrador).forEach(([clave, celdas]) => {
        if (sumas[clave]?.calculado) return;
        // Text that is not a figure («abc») is not a change to send, but it is still an error to show.
        const escritoInvalido = Object.values(celdas ?? {}).some(v => String(v ?? '').trim() !== '' && !/^\d+$/.test(String(v).replace(/[.\s]/g, '')));
        if (soloCambiadas && !esNuevo.has(clave) && !soloCambiadas.has(clave) && !escritoInvalido) return;
        const e = erroresFila(celdas, clave.startsWith('p:') || esNuevo.has(clave));
        if (Object.keys(e).length) out[clave] = e;
    });
    nuevos.forEach(n => {
        if (!n.nombre.trim()) (out[n.clave] ??= {}).nombre = 'Escribe el nombre del puesto.';
    });
    return out;
}

// The batch of PUT /datos: only what changed. An emptied input goes as null (it had a figure); a new puesto goes with
// what was typed in it, or not at all when nothing was. A territory that is a sum is never sent (the server adds it up);
// one that was a sum and no longer is sends only what is typed in it now.
export function cambiosPantalla(pantalla, borrador, nuevos = []) {
    const out = [];
    const sumas = sumasPantalla(pantalla, borrador, nuevos);
    const nulos = Object.fromEntries(CAMPOS_REF.map(({ clave }) => [clave, null]));
    [...pantalla.planas, ...pantalla.puestos].forEach(x => {
        const celdas = borrador[x.clave];
        if (!celdas) return;
        const esPuesto = x.clave.startsWith('p:');
        if (!esPuesto && sumas[x.clave]?.calculado) return;
        // What was saved, read like the server does (habilitados = hombres + mujeres): opening saved data is no change.
        const valores = !esPuesto && x.calculado ? nulos : conHabilitados(x.valores);
        const ahora = cifrasFila(celdas, esPuesto);
        const item = {};
        CAMPOS_REF.forEach(({ clave: c }) => {
            if (esPuesto && c === 'puestos') return;
            if (ahora[c] !== valores[c]) item[c] = ahora[c];
        });
        if (Object.keys(item).length) {
            out.push({ ...(esPuesto ? { puesto_votacion_id: x.clave.slice(2) } : { geographic_unit_id: x.clave.slice(2) }), ...item });
        }
    });
    nuevos.forEach(n => {
        const ahora = cifrasFila(borrador[n.clave], true);
        const item = {};
        camposDe(true).forEach(({ clave: c }) => {
            if (ahora[c] !== null) item[c] = ahora[c];
        });
        if (Object.keys(item).length) {
            out.push({ puesto_nuevo: { nombre: n.nombre.trim(), municipio_id: n.municipioId, comuna_id: n.comunaId ?? null }, ...item, _clave: n.clave });
        }
    });
    return out;
}

// The sections to open so the rows with errors can be seen (and focused).
export function seccionesDe(pantalla, nuevos, claves) {
    const out = new Set();
    const nuevoDe = Object.fromEntries(nuevos.map(n => [n.clave, n]));
    claves.forEach(clave => {
        const n = nuevoDe[clave];
        const de = n ? [...(pantalla.secciones[`u:${n.duenoId}`] ?? []), `puestos:${n.duenoId}`] : (pantalla.secciones[clave] ?? []);
        de.forEach(s => out.add(s));
    });
    return [...out];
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
            id: p.id, nombre: texto(p.nombre), digitado: !!p.digitado, sinSuma: !!p.sin_suma,
            valores: Object.fromEntries(['mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'].map(c => [c, n(p.valores?.[c])])),
            votantes: n(p.tenemos?.votantes), lideres: n(p.tenemos?.lideres), pctVotaron: n(p.pct_votaron), participacion: n(p.participacion),
        })),
        noCruza: Array.isArray(d.no_cruza) ? d.no_cruza.map(b => ({ clave: texto(b.clave), etiqueta: texto(b.etiqueta), votantes: n(b.votantes), lideres: n(b.lideres) })) : null,
        cobertura: d.cobertura ? { conPuesto: n(d.cobertura.con_puesto), fichas: n(d.cobertura.fichas) ?? 0, pct: n(d.cobertura.pct) } : null,
        nota: texto(d.nota),
    };
}
