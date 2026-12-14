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
