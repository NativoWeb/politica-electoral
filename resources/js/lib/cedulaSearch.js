// Same rule as MapaPoliticoController::searchedCedula: once dots, spaces, commas, apostrophes and dashes are gone,
// only digits means the search holds a cédula ("1.098.639.719" = "1098639719").
export const CEDULA_PREFIX_MIN = 6;

export function searchedCedula(search) {
    const digits = String(search ?? '').trim().replace(/[\s.,'´’‘`-]/gu, '');
    return /^\d+$/.test(digits) ? digits : null;
}

// The exact cédula, or the cédulas starting with it from CEDULA_PREFIX_MIN digits on.
export function cedulaMatches(cedula, searched) {
    const value = String(cedula ?? '');
    if (!value || !searched) return false;
    return searched.length >= CEDULA_PREFIX_MIN ? value.startsWith(searched) : value === searched;
}
