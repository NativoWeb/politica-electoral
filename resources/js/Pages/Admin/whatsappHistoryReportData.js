const toExcelDate = (value) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
    if (!match) return value ?? '';

    const [, year, month, day] = match;
    const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));

    return date.getUTCFullYear() === Number(year) &&
        date.getUTCMonth() === Number(month) - 1 &&
        date.getUTCDate() === Number(day)
        ? date
        : value;
};

export const formatHistoryReportDate = (value) => {
    if (value instanceof Date) {
        return new Intl.DateTimeFormat('es-CO', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            timeZone: 'UTC',
        }).format(value);
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
    return match ? `${match[3]}/${match[2]}/${match[1]}` : String(value ?? '');
};

export const getHistoryReportColumns = (type) => {
    const columns = [
        { key: 'name', header: 'Nombre del destinatario', minWidth: 18, maxWidth: 36 },
        { key: 'phone', header: 'Número de celular', minWidth: 20, maxWidth: 22 },
        { key: 'status', header: 'Estado del envío', minWidth: 16, maxWidth: 20 },
        { key: 'errorReason', header: 'Motivo del error', minWidth: 28, maxWidth: 60 },
    ];

    if (type === 'cumpleanos') {
        columns.push({
            key: 'birthDate',
            header: 'Fecha de nacimiento',
            minWidth: 22,
            maxWidth: 22,
            date: true,
        });
        columns.push({
            key: 'campaignDate',
            header: 'Fecha del envío',
            minWidth: 22,
            maxWidth: 22,
            date: true,
        });
    } else {
        columns.push({
            key: 'date',
            header: 'Fecha',
            minWidth: 14,
            maxWidth: 16,
            date: true,
        });
    }

    return columns;
};

export const createHistoryReportRows = ({ history, recipients, type }) => {
    if (!history?.date) {
        throw new Error('El historial no contiene una fecha para el reporte.');
    }

    return (recipients ?? []).map((recipient) => ({
        name: recipient.name ?? '',
        phone: recipient.phone ?? '',
        status: recipient.status ?? '',
        ...(type === 'cumpleanos'
            ? {
                birthDate: toExcelDate(recipient.birth_date),
                campaignDate: toExcelDate(recipient.campaign_date),
            }
            : { date: toExcelDate(history.date) }),
        errorReason: recipient.error_reason ?? '',
    }));
};

export const getHistoryReportFilename = (type, date, statusFilter, extension) => {
    const filterSuffix = statusFilter && statusFilter !== 'todos'
        ? `-${statusFilter}`
        : '';

    return `historial-envios-${type}-${date}${filterSuffix}.${extension}`;
};
