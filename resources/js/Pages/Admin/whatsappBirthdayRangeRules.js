// Reglas de la consulta de cumpleaños por rango (el servidor valida lo mismo: WhatsAppController::birthdayRange).
export const BIRTHDAY_RANGE_MAX_DAYS = 92;

const DAY_MS = 24 * 60 * 60 * 1000;

const toUtcDay = (value) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
    if (!match) return null;

    const time = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    return Number.isNaN(time) ? null : time;
};

// Días del rango contando los dos extremos; null si alguna fecha no es válida.
export const birthdayRangeDays = (from, to) => {
    const start = toUtcDay(from);
    const end = toUtcDay(to);

    if (start === null || end === null) return null;

    return Math.round((end - start) / DAY_MS) + 1;
};

// Fecha límite («Hasta» más lejana permitida) a partir de «Desde», en YYYY-MM-DD.
export const birthdayRangeMaxTo = (from) => {
    const start = toUtcDay(from);
    if (start === null) return undefined;

    return new Date(start + (BIRTHDAY_RANGE_MAX_DAYS - 1) * DAY_MS).toISOString().slice(0, 10);
};

// Mensaje de error del rango, o '' si se puede consultar.
export const validateBirthdayRange = (from, to) => {
    if (!from || !to) return 'Selecciona las fechas de inicio y fin.';

    const days = birthdayRangeDays(from, to);
    if (days === null) return 'Las fechas no son válidas.';
    if (days < 1) return 'La fecha Hasta no puede ser anterior a Desde.';
    if (days > BIRTHDAY_RANGE_MAX_DAYS) {
        return `El rango no puede pasar de ${BIRTHDAY_RANGE_MAX_DAYS} días.`;
    }

    return '';
};

// Mensaje para el usuario según la respuesta del servidor (422, 403, 5xx) o el fallo de red.
export const birthdayRangeErrorMessage = (status, data) => {
    if (status === 422) {
        const first = Object.values(data?.errors ?? {})[0];
        const message = Array.isArray(first) ? first[0] : first;

        return message || data?.message || 'Las fechas consultadas no son válidas.';
    }

    if (status === 401 || status === 419) {
        return 'Tu sesión expiró. Recarga la página e inicia sesión de nuevo.';
    }

    if (status === 403) {
        return data?.message || 'No tienes permiso para consultar los cumpleaños.';
    }

    return 'No fue posible consultar los cumpleaños. Intenta nuevamente.';
};

// Un texto que empieza por = + - @ lo interpretaría Excel como fórmula: se antepone una comilla simple.
export const neutralizeSpreadsheetText = (value) => {
    const text = String(value ?? '');

    return /^[=+\-@\t\r]/.test(text) ? `'${text}` : text;
};
