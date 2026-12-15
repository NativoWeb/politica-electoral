// «2027» of the side menu: the Mapa Político (same page, same controller) filtered to the 2027 candidates. A single place
// for the cargos; test/Vista2027.test.js checks them against database/seeders/CargoCategorySeeder.php.
export const CARGOS_2027 = [
    'Candidato Alcaldía 2027',
    'Candidato Concejo 2027',
    'Candidato Asamblea 2027',
    'Candidato Edil 2027',
    'Candidato Directorio 2027',
];

export const RUTA_MAPA = '/mapa-politico';
export const URL_VISTA_2027 = `${RUTA_MAPA}?cargo=${encodeURIComponent(CARGOS_2027.join(','))}`;

const normaliza = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase();
const CARGOS_NORMALIZADOS = new Set(CARGOS_2027.map(normaliza));

// True when the url is the Mapa Político with a cargo filter made only of 2027 cargos (case and accents ignored).
export function esVista2027(url) {
    let u;
    try { u = new URL(String(url ?? ''), 'http://local'); } catch { return false; }
    if (u.pathname.replace(/\/+$/, '') !== RUTA_MAPA) return false;
    const cargos = (u.searchParams.get('cargo') || '').split(',').map(normaliza).filter(Boolean);
    return cargos.length > 0 && cargos.every(c => CARGOS_NORMALIZADOS.has(c));
}

// How one line of resumen2027 reads in the «Cupos 2027» card.
// parcial: the cupos are the department's and the user only sees their territory (faltan null): never faltan/completo/excede.
// sinDato: no cupos known (sin_dato, or cupos 0): never completo/excede. sinTope: cupos null, no limit defined for that cargo.
// completo/excede/faltan only with cupos > 0.
export function estadoCupos(linea) {
    const cupos = linea?.cupos;
    const tenemos = linea?.tenemos ?? 0;
    if (linea?.parcial) return { tipo: 'parcial', pct: 0, chip: 'Solo tu territorio' };
    if (linea?.sin_dato || (typeof cupos === 'number' && cupos <= 0)) return { tipo: 'sinDato', pct: 0, chip: 'Sin dato' };
    if (cupos === null || cupos === undefined) return { tipo: 'sinTope', pct: 0, chip: 'Sin tope definido' };
    const pct = Math.min(100, (tenemos / cupos) * 100);
    const excedido = linea.excedido ?? Math.max(0, tenemos - cupos);
    if (excedido > 0) return { tipo: 'excede', pct: 100, chip: `Excede en ${excedido}` };
    const faltan = linea.faltan ?? Math.max(0, cupos - tenemos);
    if (faltan === 0) return { tipo: 'completo', pct: 100, chip: 'Completo' };
    return { tipo: 'faltan', pct, chip: faltan === 1 ? 'Falta 1' : `Faltan ${faltan}` };
}

const cuenta = (n, uno, varios) => `${n} ${n === 1 ? uno : varios}`;

export function textoAnillo(linea) {
    const est = estadoCupos(linea);
    if (est.tipo === 'parcial') return `${linea.etiqueta}: ${cuenta(linea.tenemos, 'candidato', 'candidatos')} en tu territorio; cupos del departamento ${linea.cupos}`;
    if (est.tipo === 'sinDato') return `${linea.etiqueta}: sin dato de cupos, ${cuenta(linea.tenemos, 'candidato', 'candidatos')}`;
    const base = linea.clave === 'alcaldia'
        ? `${linea.etiqueta}: ${linea.tenemos} de ${cuenta(linea.cupos, 'municipio', 'municipios')} con candidato`
        : `${linea.etiqueta}: ${linea.tenemos} de ${linea.cupos} cupos`;
    return `${base}, ${est.chip.toLowerCase()}`;
}

// The cupos of 2023 are provisional until the official document arrives: the server says so in `fuente`.
export const esProvisional = (fuente) => /provisional/i.test(String(fuente ?? ''));
