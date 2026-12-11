// Alcance político (docs/alcance-politico.md): municipios adicionales donde una persona también aparece en listas y
// filtros. Textos y reglas pequeñas compartidas por la ficha, las listas y los filtros.

// The server tells in the ficha whether the alcance político is on (ALCANCE_POLITICO_ACTIVO). Only an explicit false turns it off.
export const CLAVE_ALCANCE_DISPONIBLE = 'alcance_disponible';
export const alcanceDisponible = (ficha) => ficha?.[CLAVE_ALCANCE_DISPONIBLE] !== false;

// Municipios the server lets this user assign (ficha key): null/absent = any, an array = only those ids.
export const CLAVE_ALCANCE_ASIGNABLES = 'alcance_municipios_asignables';
export const municipiosAsignables = (ficha) => (Array.isArray(ficha?.[CLAVE_ALCANCE_ASIGNABLES]) ? ficha[CLAVE_ALCANCE_ASIGNABLES] : null);

export const AVISO_CAMBIO_MUNICIPIO = 'Al cambiar el municipio se vuelve a calcular la comuna.';

export const AYUDA_ALCANCE = 'Municipios donde esta persona tiene influencia además de su municipio de origen. Aparecerá al buscar o filtrar por esos municipios; no cuenta en los totales.';
export const AVISO_SOLO_LECTURA_ALCANCE = 'Ves esta ficha por su alcance político en tu territorio: no puedes editarla.';

// Parámetro `alcance` de Votantes y Mapa: ausente = ambos (origen + alcance).
export const MODOS_ALCANCE = [
    { valor: '', etiqueta: 'Todos (origen y alcance)' },
    { valor: 'origen', etiqueta: 'De este municipio' },
    { valor: 'solo', etiqueta: 'Solo alcance político' },
];

export const etiquetaModoAlcance = (valor) => MODOS_ALCANCE.find(m => m.valor === (valor || ''))?.etiqueta ?? MODOS_ALCANCE[0].etiqueta;

export const esModoAlcance = (valor) => valor === 'origen' || valor === 'solo';

export function textoFuera(n) {
    return n === 1
        ? 'Tiene alcance en 1 municipio fuera de tu territorio (se conserva).'
        : `Tiene alcance en ${n} municipios fuera de tu territorio (se conservan).`;
}

export function mensajeErrorAlcance(status, body) {
    const primero = body?.errors ? Object.values(body.errors).flat()[0] : null;
    if (status === 403) return body?.message || 'No tienes permiso para cambiar el alcance de esta ficha o de ese municipio.';
    if (status === 404) return 'Esta ficha ya no está disponible. Ciérrala y vuelve a abrirla.';
    if (status === 422) return primero || body?.message || 'Revisa los municipios elegidos.';
    if (status === 503) return 'El alcance político no está disponible por ahora. Intenta más tarde.';
    return 'No se pudo guardar el alcance. Intenta de nuevo y, si sigue fallando, avisa al administrador.';
}

export const mismosIds = (a = [], b = []) => {
    if (a.length !== b.length) return false;
    const set = new Set(a.map(x => x.id));
    return b.every(x => set.has(x.id));
};

// «Total» por origen: la sección del Mapa trae origen + alcance (sectionCounts / sectionPaging.total los incluyen).
export const conteoPorOrigen = (total, alcance = 0) => Math.max(0, (total || 0) - (alcance || 0));

export const textoPorAlcance = (n) => `+${n.toLocaleString('es-CO')} por alcance político`;
