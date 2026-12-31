import AppLayout from '@/Layouts/AppLayout';
import ConfirmDialog from '@/Components/ConfirmDialog';
import { Head, router } from '@inertiajs/react';
import VotanteDetail from '@/Components/VotanteDetail';
import PersonaPanel from '@/Components/PersonaPanel';
import {
    DocumentArrowDownIcon,
    EyeIcon,
    TableCellsIcon,
    XMarkIcon,
} from '@heroicons/react/24/outline';
import { useMemo, useState, useEffect } from 'react';
import { getHistoryReportFilename } from './whatsappHistoryReportData';
import {
    birthdayRangeErrorMessage,
    birthdayRangeMaxTo,
    validateBirthdayRange,
} from './whatsappBirthdayRangeRules';

const emptyPagination = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 100,
    total: 0,
};

const FILTER_LABELS = {
    provincia: 'Provincia',
    municipio: 'Municipio',
    tipo: 'Tipo',
    cargo: 'Cargo',
    partido: 'Partido',
    profesion: 'Profesión',
    barrio: 'Barrio',
    estado: 'Estado',
    cumpleanos: 'Cumpleaños',
    referidos: 'Tienen personas referidas',
};

const FILTER_ORDER = Object.keys(FILTER_LABELS);
const COST_PER_WHATSAPP_MESSAGE_USD = 0.0125;
const WHATSAPP_STATUS_DESCRIPTIONS = {
    'Enviados': 'Mensajes entregados correctamente al destinatario.',
    'Leídos': 'Mensajes que el destinatario ya leyó.',
    'Con error': 'Mensajes que no pudieron entregarse.',
    'Pendientes': 'Mensajes que aún esperan ser enviados.',
    'En curso': 'Mensajes cuyo envío está en proceso.',
};

const normalizeStatus = (status) => String(status ?? '').toLowerCase();

async function whatsappFichaApiFetch(url, options = {}) {
    const xsrfToken = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='));
    const response = await fetch(url, {
        ...options,
        headers: {
            'X-XSRF-TOKEN': xsrfToken ? decodeURIComponent(xsrfToken.split('=')[1]) : '',
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...options.headers,
        },
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw { status: response.status, ...data };
    }
    return data;
}

const historyPhoneKey = (phone) => {
    const digits = String(phone ?? '').replace(/\D/g, '');
    return digits.length === 12 && digits.startsWith('57') ? digits.slice(2) : digits;
};

export const getFilteredSummary = (recipients) => ({
    pendiente: recipients.filter((item) => normalizeStatus(item.status) === 'pendiente').length,
    enviando: recipients.filter((item) => normalizeStatus(item.status) === 'enviando').length,
    enviado: recipients.filter((item) =>
        ['enviando', 'enviado', 'leido'].includes(normalizeStatus(item.status))
    ).length,
    leido: recipients.filter((item) => normalizeStatus(item.status) === 'leido').length,
    error: recipients.filter((item) => normalizeStatus(item.status) === 'error').length,
});

// Only real duplicates are removed: rows of the same person in the same send (a retry). The key is send_id + person_source +
// person_id; a row missing any of them is never grouped. The phone is never a key (relatives share a number) and a row of
// another send or person never hides, nor is hidden by, an error.
const historyStatusPriority = { leido: 5, enviado: 4, enviando: 3, pendiente: 2, error: 1 };

export const filterHistoryRecipients = (
    recipients,
    statusFilter = 'todos'
) => {
    const groups = new Map();

    (recipients ?? []).forEach((recipient, index) => {
        const hasKey = recipient.send_id != null && recipient.person_id != null && recipient.person_source;
        const key = hasKey
            ? `${recipient.send_id}|${recipient.person_source}|${recipient.person_id}`
            : `row:${recipient.id ?? `i${index}`}:${index}`;
        const current = groups.get(key);
        if (!current) {
            groups.set(key, recipient);
            return;
        }

        const priority = (item) => historyStatusPriority[normalizeStatus(item.status)] ?? 0;
        const time = (item) => Date.parse(item.updated_at || item.created_at || '') || 0;
        const wins = priority(recipient) !== priority(current)
            ? priority(recipient) > priority(current)
            : time(recipient) !== time(current)
                ? time(recipient) > time(current)
                : (Number(recipient.id) || 0) > (Number(current.id) || 0);

        // The winner takes the place of the group, so an edited row does not jump around.
        if (wins) groups.set(key, recipient);
    });

    return [...groups.values()].filter((recipient) => (
        statusFilter === 'todos' || normalizeStatus(recipient.status) === statusFilter
    ));
};

const getISOWeekInfo = (date = new Date()) => {
    const target = new Date(Date.UTC(
        date.getFullYear(),
        date.getMonth(),
        date.getDate()
    ));

    target.setUTCDate(
        target.getUTCDate() + 4 - (target.getUTCDay() || 7)
    );

    const year = target.getUTCFullYear();
    const yearStart = new Date(Date.UTC(year, 0, 1));
    const week = Math.ceil(
        (((target - yearStart) / 86400000) + 1) / 7
    );

    return { year, week };
};

const formatAnalyticsCurrency = (value, decimals = 2) => {
    return new Intl.NumberFormat('es-CO', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(Number(value ?? 0));
};

const FILTER_VALUE_KEYS = {
    provincia: ['provincia', 'province'],
    municipio: ['municipio', 'municipality'],
    tipo: ['tipo', 'type'],
    cargo: ['cargo', 'position'],
    partido: ['partido', 'party'],
    profesion: ['profesion', 'profesión', 'profession'],
    barrio: ['barrio', 'neighborhood'],
    estado: ['estado', 'status'],
};

function FilterCombobox({
    id,
    label,
    value,
    options,
    placeholder,
    onChange,
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [searchValue, setSearchValue] = useState('');

    const selectedValues = Array.isArray(value)
        ? value
        : value
            ? [value]
            : [];

    const normalizedSearch = searchValue.trim().toLocaleLowerCase('es');

    const filteredOptions = options.filter((option) =>
        option.toLocaleLowerCase('es').includes(normalizedSearch)
    );

    return (
        <div className="relative">
            <div className="relative">
                <input
                    id={id}
                    type="text"
                    value={searchValue}
                    onChange={(event) => {
                        setSearchValue(event.target.value);
                        setIsOpen(true);
                    }}
                    onFocus={() => setIsOpen(true)}
                    onBlur={() => {
                        window.setTimeout(() => setIsOpen(false), 150);
                    }}
                    placeholder={placeholder}
                    autoComplete="off"
                    className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 pr-10 text-[15px] text-[var(--color-ink)] outline-none focus:border-[var(--color-primary)] focus:ring-1 focus:ring-[var(--color-primary)]"
                />

                <button
                    type="button"
                    aria-label={`Mostrar opciones de ${label}`}
                    aria-expanded={isOpen}
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => setIsOpen((current) => !current)}
                    className="absolute inset-y-0 right-0 flex items-center px-3 text-[var(--color-ink-faint)] hover:text-[var(--color-primary)]"
                >
                    <svg
                        className={`h-4 w-4 transition-transform ${isOpen ? 'rotate-180' : ''}`}
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        aria-hidden="true"
                    >
                        <path
                            fillRule="evenodd"
                            d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.09 1.03l-4.25 4.5a.75.75 0 01-1.09 0l-4.25-4.5a.75.75 0 01.02-1.05z"
                            clipRule="evenodd"
                        />
                    </svg>
                </button>
            </div>

            {selectedValues.length > 0 && (
                <div className="mt-2 flex flex-wrap gap-2">
                    {selectedValues.map((selected) => (
                        <span
                            key={selected}
                            className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-line)] bg-gray-50 px-3 py-1.5 text-xs font-semibold text-[var(--color-primary)]"
                        >
                            {selected}

                            <button
                                type="button"
                                aria-label={`Quitar ${selected} de ${label}`}
                                onClick={() => onChange(selected)}
                                className="font-bold text-[var(--color-ink-faint)] hover:text-red-600"
                            >
                                ×
                            </button>
                        </span>
                    ))}
                </div>
            )}

            {isOpen && (
                <ul className="absolute z-30 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-[var(--color-line)] bg-white py-1 shadow-lg">
                    {filteredOptions.length > 0 ? (
                        filteredOptions.map((option) => {
                            const isSelected = selectedValues.includes(option);

                            return (
                                <li key={option}>
                                    <button
                                        type="button"
                                        onMouseDown={(event) => event.preventDefault()}
                                        onClick={() => {
                                            onChange(option);
                                            setSearchValue('');
                                        }}
                                        className={`flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-gray-100 ${
                                            isSelected
                                                ? 'bg-gray-50 font-semibold text-[var(--color-primary)]'
                                                : 'text-[var(--color-ink)]'
                                        }`}
                                    >
                                        <span>{option}</span>

                                        {isSelected && (
                                            <span className="font-bold text-[var(--color-primary)]">
                                                ✓
                                            </span>
                                        )}
                                    </button>
                                </li>
                            );
                        })
                    ) : (
                        <li className="px-3 py-3 text-sm text-[var(--color-ink-faint)]">
                            No se encontraron opciones.
                        </li>
                    )}
                </ul>
            )}
        </div>
    );
}

function HistoryExportActions({
    history,
    recipients,
    statusFilter,
    type,
    exporting,
    onExport,
    disabled: externallyDisabled = false,
}) {
    const disabled = Boolean(exporting) || externallyDisabled;

    return (
        <div className="flex items-center gap-2">
            <button
                type="button"
                onClick={() => onExport({
                    format: 'pdf',
                    history,
                    recipients,
                    statusFilter,
                    type,
                })}
                disabled={disabled}
                aria-busy={exporting === 'pdf'}
                className="inline-flex items-center gap-2 whitespace-nowrap rounded-lg border border-[var(--color-line)] bg-white px-3 py-2 text-[11px] font-semibold text-[var(--color-primary)] shadow-sm transition hover:bg-gray-50 disabled:cursor-wait disabled:opacity-60"
            >
                <DocumentArrowDownIcon aria-hidden="true" className="h-4 w-4" />
                {exporting === 'pdf' ? 'Generando PDF...' : 'Descargar PDF'}
            </button>
            <button
                type="button"
                onClick={() => onExport({
                    format: 'xlsx',
                    history,
                    recipients,
                    statusFilter,
                    type,
                })}
                disabled={disabled}
                aria-busy={exporting === 'xlsx'}
                className="inline-flex items-center gap-2 whitespace-nowrap rounded-lg border border-[var(--color-line)] bg-white px-3 py-2 text-[11px] font-semibold text-[var(--color-primary)] shadow-sm transition hover:bg-gray-50 disabled:cursor-wait disabled:opacity-60"
            >
                <TableCellsIcon aria-hidden="true" className="h-4 w-4" />
                {exporting === 'xlsx' ? 'Generando Excel...' : 'Descargar Excel'}
            </button>
        </div>
    );
}

export default function WhatsApp({
    contacts = emptyPagination,
    templates = [],
    filters = {},
    filter_options: serverFilterOptions = {},
    can_view_analytics: canViewAnalytics = false,
    selectable_total: selectableTotal = 0,
    duplicate_contact_ids: serverDuplicateContactIds = [],
}) {

       // Analíticas de WhatsApp
    const initialAnalyticsPeriod = getISOWeekInfo();

    const [analyticsOpen, setAnalyticsOpen] = useState(false);
    const [analyticsYear, setAnalyticsYear] = useState(
        initialAnalyticsPeriod.year
    );
    const [analyticsWeek, setAnalyticsWeek] = useState(
        initialAnalyticsPeriod.week
    );

    const [analyticsData, setAnalyticsData] = useState(null);
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const [analyticsError, setAnalyticsError] = useState('');
    const [analyticsReloadKey, setAnalyticsReloadKey] = useState(0);

    const [selectedTemplateId, setSelectedTemplateId] = useState(
        filters.template_id ? String(filters.template_id) : ''
    );
    const [selectedContactIds, setSelectedContactIds] = useState([]);
    const [selectAllMatching, setSelectAllMatching] = useState(false);
    const [excludedContactIds, setExcludedContactIds] = useState([]);

    const [search, setSearch] = useState(filters.search ?? '');
    const source = 'todos';
    const [filterValues, setFilterValues] = useState(() => {
        const initial = {};

        FILTER_ORDER.forEach((key) => {
            const value = filters[`filter_${key}`] ?? '';

            initial[key] = ['cumpleanos', 'referidos'].includes(key)
                ? value
                : Array.isArray(value)
                    ? value
                    : value
                        ? [value]
                        : [];
        });

        return initial;
    });
    useEffect(() => {
        setSelectedTemplateId(
            filters.template_id ? String(filters.template_id) : ''
        );
    }, [filters.template_id]);

    const [variableValues, setVariableValues] = useState({});

    const [imageFile, setImageFile] = useState(null);
    const [imageUrl, setImageUrl] = useState('');
    const [imagePreview, setImagePreview] = useState('');

    const [isSending, setIsSending] = useState(false);
    const [sendMessage, setSendMessage] = useState('');
    const [sendError, setSendError] = useState('');
    // Today's birthday greeting already went out: the server's question, answered in a dialog.
    const [repeatQuestion, setRepeatQuestion] = useState('');

    // Se conserva el sondeo para evitar preparar otro envío mientras
    // el actual sigue en progreso. Ya no se muestra la tabla de seguimiento.
    const [sendTracking, setSendTracking] = useState([]);
    const [isTrackingActive, setIsTrackingActive] = useState(false);
    const [currentSendId, setCurrentSendId] = useState(null);

    const [birthdayDate, setBirthdayDate] = useState(
        filters.birth_month && filters.birth_day
            ? `${new Date().getFullYear()}-${String(filters.birth_month).padStart(2, '0')}-${String(filters.birth_day).padStart(2, '0')}`
            : filters.cumpleanos ?? ''
    );

    const [birthdayMode, setBirthdayMode] = useState('manual');

    const [birthdayHistoryDate, setBirthdayHistoryDate] = useState(() => {
        const today = new Date();
        return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    });

    const [birthdayHistory, setBirthdayHistory] = useState(null);
    const [birthdayHistoryLoading, setBirthdayHistoryLoading] = useState(false);
    const [birthdayHistoryError, setBirthdayHistoryError] = useState('');

    // Consulta independiente de cumpleaños por rango.
    const [birthdayRangeFrom, setBirthdayRangeFrom] = useState('');
    const [birthdayRangeTo, setBirthdayRangeTo] = useState('');
    const [birthdayRangeResults, setBirthdayRangeResults] = useState(null);
    const [birthdayRangeLoading, setBirthdayRangeLoading] = useState(false);
    const [birthdayRangeError, setBirthdayRangeError] = useState('');
    const [birthdayRangeExporting, setBirthdayRangeExporting] = useState('');
    const [birthdayRangeExportError, setBirthdayRangeExportError] = useState('');

    const [historyFicha, setHistoryFicha] = useState(null);
    const [historyFichaFeedback, setHistoryFichaFeedback] = useState(null);

        // Historial de eventos
    const [eventMode, setEventMode] = useState('manual');

    const [eventHistoryDate, setEventHistoryDate] = useState(() => {
        const today = new Date();
        return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    });

    const [eventHistory, setEventHistory] = useState(null);
    const [eventHistoryLoading, setEventHistoryLoading] = useState(false);
    const [eventHistoryError, setEventHistoryError] = useState('');
    // Historial de Navidad
    const [christmasMode, setChristmasMode] = useState('manual');

    const [christmasHistoryDate, setChristmasHistoryDate] = useState(() => {
        const today = new Date();
        return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    });

    const [christmasHistory, setChristmasHistory] = useState(null);
    const [christmasHistoryLoading, setChristmasHistoryLoading] = useState(false);
    const [christmasHistoryError, setChristmasHistoryError] = useState('');
    const [historyExporting, setHistoryExporting] = useState('');
    const [historyExportError, setHistoryExportError] = useState('');

    const STATUS_FILTERS = [
        { value: 'todos', label: 'Todos los estados' },
        { value: 'pendiente', label: 'Pendiente' },
        { value: 'enviado', label: 'Enviado' },
        { value: 'leido', label: 'Leído' },
        { value: 'error', label: 'Error' },
    ];

    const [birthdayStatusFilter, setBirthdayStatusFilter] = useState('todos');
    const [eventStatusFilter, setEventStatusFilter] = useState('todos');
    const [christmasStatusFilter, setChristmasStatusFilter] = useState('todos');

    const contactData = contacts?.data ?? [];
    const duplicatePhoneContactIds = new Set(
        serverDuplicateContactIds.map((id) => String(id))
    );
    const seenPhoneValues = new Set();

    contactData.forEach((contact) => {
        if (!contact.phone) return;

        if (seenPhoneValues.has(contact.phone)) {
            duplicatePhoneContactIds.add(String(contact.id));
        } else {
            seenPhoneValues.add(contact.phone);
        }
    });

    const selectedTemplate = useMemo(
        () => templates.find(
            (template) => String(template.id) === String(selectedTemplateId)
        ) ?? null,
        [templates, selectedTemplateId]
    );

    const isBirthdayTemplate = selectedTemplate?.meta_name === 'oscarfc';
    const isEventTemplate = selectedTemplate?.meta_name === 'invitacion_evento';
    const isChristmasTemplate = selectedTemplate?.meta_name === 'navidad_jojo';
    const hasImageHeader = selectedTemplate?.header_type === 'image';

    const configuredFilters = useMemo(() => {
        const savedFilters = Array.isArray(selectedTemplate?.filters)
            ? selectedTemplate.filters
            : [];

        return FILTER_ORDER.filter((key) => savedFilters.includes(key));
    }, [selectedTemplate]);

    // Para oscarfc se conserva el filtro de cumpleaños existente.
    // Si otra plantilla configura cumpleaños, se muestra como filtro dinámico.
    const visibleConfiguredFilters = configuredFilters.filter(
        (key) => !(key === 'cumpleanos' && isBirthdayTemplate)
    );

    const sortedVariables = useMemo(() => {
        if (!selectedTemplate?.variables?.length) return [];

        return [...selectedTemplate.variables].sort(
            (a, b) => Number(a.position) - Number(b.position)
        );
    }, [selectedTemplate]);

    const previewContact = useMemo(() => {
        if (selectAllMatching || selectedContactIds.length !== 1) return null;

        return contactData.find(
            (contact) => String(contact.id) === String(selectedContactIds[0])
        ) ?? null;
    }, [contactData, selectedContactIds, selectAllMatching]);

    const selectedCount = selectAllMatching
        ? Math.max(
            0,
            Number(selectableTotal) - excludedContactIds.length
        )
        : selectedContactIds.length;

    const previewName = selectedContactIds.length === 1 && !selectAllMatching
        ? previewContact?.name ?? '[NOMBRE DEL CONTACTO]'
        : '[NOMBRE DEL CONTACTO]';

    const previewText = useMemo(() => {
        if (!selectedTemplate) return '';

        let text = selectedTemplate.body_text ?? '';

        for (const variable of sortedVariables) {
            const position = Number(variable.position);
            const value = position === 1
                ? previewName
                : variableValues?.[position] ?? '';

            text = text.replace(
                new RegExp(`\\{\\{${position}\\}\\}`, 'g'),
                value || `{{${position}}}`
            );
        }

        return text;
    }, [selectedTemplate, sortedVariables, previewName, variableValues]);

    useEffect(() => {
        if (!currentSendId || !isTrackingActive) return;

        let cancelled = false;

        const fetchTrackingStatus = async () => {
            try {
                const response = await fetch(
                    `/admin/whatsapp/sends/${currentSendId}/status`,
                    {
                        method: 'GET',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    }
                );

                if (!response.ok) {
                    throw new Error('No fue posible consultar el estado del envío.');
                }

                const data = await response.json();

                if (cancelled) return;

                const recipients = data?.recipients ?? [];
                setSendTracking(recipients);

                const hasPendingRecipients = recipients.some((recipient) =>
                    ['pendiente', 'enviando'].includes(
                        normalizeStatus(recipient.status)
                    )
                );

                if (recipients.length > 0 && !hasPendingRecipients) {
                    setIsTrackingActive(false);
                }
            } catch (error) {
                if (!cancelled) {
                    console.error('Error consultando estado del envío:', error);
                }
            }
        };

        fetchTrackingStatus();
        const interval = setInterval(fetchTrackingStatus, 3000);

        return () => {
            cancelled = true;
            clearInterval(interval);
        };
    }, [currentSendId, isTrackingActive]);

    const clearSelection = () => {
        setSelectedContactIds([]);
        setSelectAllMatching(false);
        setExcludedContactIds([]);
    };


    const handleTemplateChange = (event) => {
        const templateId = event.target.value;

        setSelectedTemplateId(templateId);
        setBirthdayMode('manual');
        setBirthdayHistory(null);
        setBirthdayHistoryError('');
        setEventMode('manual');
        setEventHistory(null);
        setEventHistoryError('');

        setChristmasMode('manual');
        setChristmasHistory(null);
        setChristmasHistoryError('');

        setBirthdayStatusFilter('todos');
        setEventStatusFilter('todos');
        setChristmasStatusFilter('todos');
        setVariableValues({});
        clearSelection();
        setBirthdayDate('');
        setFilterValues(
            Object.fromEntries(
                FILTER_ORDER.map((key) => [
                    key,
                    ['cumpleanos', 'referidos'].includes(key) ? '' : [],
                ])
            )
        );

        setSendMessage('');
        setSendError('');
        setSendTracking([]);
        setIsTrackingActive(false);
        setCurrentSendId(null);

        setImageFile(null);
        setImageUrl('');
        setImagePreview('');

        const params = {
            source: source || 'todos',
        };

        if (templateId) {
            params.template_id = templateId;
        }

        router.get('/admin/whatsapp', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };



    const buildFilterParams = ({
        searchValue = search,
        birthdayValue = birthdayDate,
        values = filterValues,
    } = {}) => {
        const params = {
            source,
        };

        if (selectedTemplate?.id) {
            params.template_id = String(selectedTemplate.id);
        }

        if (String(searchValue ?? '').trim()) {
            params.search = String(searchValue).trim();
        }

        visibleConfiguredFilters.forEach((key) => {
            const value = key === 'cumpleanos' && isBirthdayTemplate
                ? ''
                : values[key];

            if (['cumpleanos', 'referidos'].includes(key)) {
                if (value !== undefined && value !== null && String(value).trim()) {
                    params[`filter_${key}`] = String(value).trim();
                }

                return;
            }

            const selectedValues = Array.isArray(value)
                ? value
                : value
                    ? [value]
                    : [];

            const cleanedValues = selectedValues
                .map((item) => String(item).trim())
                .filter(Boolean);

            if (cleanedValues.length > 0) {
                params[`filter_${key}`] = cleanedValues;
            }
        });

        // Mantener el filtro histórico de cumpleaños de oscarfc.
        if (isBirthdayTemplate && birthdayValue) {
            const [, month, day] = birthdayValue.split('-');

            if (month && day) {
                // Without the leading zero: «01» is not an integer for the server.
                params.birth_month = String(Number(month));
                params.birth_day = String(Number(day));
            }
        }

        return params;
    };


    const applyFilters = (options = {}) => {
        const params = buildFilterParams(options);

        setSendMessage('');
        setSendError('');

        router.get('/admin/whatsapp', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const handleFilterValueChange = (key, value) => {
        setFilterValues((current) => {
            if (['cumpleanos', 'referidos'].includes(key)) {
                return {
                    ...current,
                    [key]: value,
                };
            }

            const selected = Array.isArray(current[key])
                ? current[key]
                : current[key]
                    ? [current[key]]
                    : [];

            const exists = selected.includes(value);

            return {
                ...current,
                [key]: exists
                    ? selected.filter((item) => item !== value)
                    : [...selected, value],
            };
        });
    };

    const handleVariableChange = (position, value) => {
        if (Number(position) === 1) return;

        setVariableValues((current) => ({
            ...current,
            [position]: value,
        }));
    };

    const handleImageFileChange = (event) => {
        const file = event.target.files?.[0];

        if (!file) return;

        if (!file.type.startsWith('image/')) {
            event.target.value = '';
            setSendError('Selecciona un archivo de imagen válido.');
            return;
        }

        setSendError('');
        setImageFile(file);
        setImageUrl('');
        setImagePreview(URL.createObjectURL(file));
    };

    const handleImageUrlChange = (event) => {
        const value = event.target.value;

        setImageUrl(value);
        setImageFile(null);
        setImagePreview(value.trim());
    };

    const clearImage = () => {
        setImageFile(null);
        setImageUrl('');
        setImagePreview('');
    };

    const toggleContact = (contact) => {
        if (
            !contact.phone ||
            duplicatePhoneContactIds.has(String(contact.id))
        ) return;

        const contactId = String(contact.id);

        if (selectAllMatching) {
            setExcludedContactIds((current) => {
                const excluded = current.some((id) => String(id) === contactId);

                return excluded
                    ? current.filter((id) => String(id) !== contactId)
                    : [...current, contact.id];
            });

            return;
        }

        setSelectedContactIds((current) => {
            const alreadySelected = current.some(
                (id) => String(id) === contactId
            );

            return alreadySelected
                ? current.filter((id) => String(id) !== contactId)
                : [...current, contact.id];
        });
    };

    const selectableContactData = contactData.filter(
        (contact) =>
            Boolean(contact.phone) &&
            !duplicatePhoneContactIds.has(String(contact.id))
    );

    const isContactSelected = (contact) => {
        if (
            !contact.phone ||
            duplicatePhoneContactIds.has(String(contact.id))
        ) return false;

        if (selectAllMatching) {
            return !excludedContactIds.some(
                (id) => String(id) === String(contact.id)
            );
        }

        return selectedContactIds.some(
            (id) => String(id) === String(contact.id)
        );
    };

    const allVisibleSelected =
        selectableContactData.length > 0 &&
        selectableContactData.every(isContactSelected);

    const toggleAllContacts = () => {
        const visibleIds = selectableContactData
            .map((contact) => contact.id)
            .filter(Boolean);

        if (!visibleIds.length) return;

        if (selectAllMatching) {
            setExcludedContactIds((current) => {
                const visibleAreSelected = visibleIds.every(
                    (id) => !current.some(
                        (excludedId) => String(excludedId) === String(id)
                    )
                );

                if (visibleAreSelected) {
                    return [
                        ...current,
                        ...visibleIds.filter(
                            (id) => !current.some(
                                (excludedId) => String(excludedId) === String(id)
                            )
                        ),
                    ];
                }

                return current.filter(
                    (id) => !visibleIds.some(
                        (visibleId) => String(visibleId) === String(id)
                    )
                );
            });

            return;
        }

        if (allVisibleSelected) {
            setSelectedContactIds((current) =>
                current.filter(
                    (id) => !visibleIds.some(
                        (visibleId) => String(visibleId) === String(id)
                    )
                )
            );

            return;
        }

        setSelectedContactIds((current) => {
            const result = [...current];

            visibleIds.forEach((id) => {
                if (!result.some((existingId) => String(existingId) === String(id))) {
                    result.push(id);
                }
            });

            return result;
        });
    };

    const selectAllMatchingContacts = () => {
        if (!contacts?.total) return;

        setSelectAllMatching(true);
        setSelectedContactIds([]);
        setExcludedContactIds([]);
        setSendMessage('');
        setSendError('');
    };

    const prepareSending = async ({ confirmRepeat = false } = {}) => {
        if (
            !selectedTemplate ||
            selectedCount === 0 ||
            isSending ||
            isTrackingActive
        ) {
            return;
        }

        setIsSending(true);
        setSendMessage('');
        setSendError('');
        setSendTracking([]);
        setIsTrackingActive(false);
        setCurrentSendId(null);

        try {

        const formData = new FormData();

        const filterParams = buildFilterParams();

        Object.entries(filterParams).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                value.forEach((item) => {
                    formData.append(`${key}[]`, String(item));
                });

                return;
            }

            formData.append(key, String(value));
        });

        formData.set('template_id', String(selectedTemplate.id));
        formData.set('source', source);

        if (confirmRepeat) {
            formData.append('confirmar_repetido', '1');
        }

        if (selectAllMatching) {
            formData.append('select_all_matching', '1');

            excludedContactIds.forEach((contactId) => {
                formData.append('excluded_contact_ids[]', String(contactId));
            });
        } else {
            selectedContactIds.forEach((contactId) => {
                formData.append('contact_ids[]', String(contactId));
            });
        }


            if (!isBirthdayTemplate) {
                Object.entries(variableValues).forEach(([position, value]) => {
                    formData.append(`variables[${position}]`, value ?? '');
                });

                if (imageUrl.trim()) {
                    formData.append('image_url', imageUrl.trim());
                }

                if (imageFile) {
                    formData.append('image', imageFile);
                }
            }

            const response = await fetch('/admin/whatsapp/prepare', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN':
                        document.querySelector('meta[name="csrf-token"]')
                            ?.getAttribute('content') ?? '',
                },
                body: formData,
            });

            const data = await response.json();

            if (response.status === 409 && data?.duplicado) {
                setRepeatQuestion(data.message);
                return;
            }

            if (!response.ok) {
                throw new Error(
                    data?.message ?? 'No fue posible preparar el envío.'
                );
            }

            const sendId = data?.send_id;

            if (!sendId) {
                throw new Error(
                    'Laravel no devolvió el identificador del envío.'
                );
            }

            setCurrentSendId(sendId);
            setSendMessage('Envío en progreso, revise el historial');
            setIsTrackingActive(true);
        } catch (error) {
            setSendError(
                error?.message ?? 'Ocurrió un error al preparar el envío.'
            );
        } finally {
            setIsSending(false);
        }
    };

    const submitSearch = (event) => {
        event.preventDefault();
        applyFilters();
    };

    const clearSearch = () => {
        setSearch('');
        applyFilters({ searchValue: '' });
    };

    const handleBirthdayDateChange = (event) => {
        const value = event.target.value;

        setBirthdayDate(value);
        applyFilters({ birthdayValue: value });
    };

    const selectTodayBirthdays = () => {
        const today = new Date();
        const value = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;

        setBirthdayDate(value);
        applyFilters({ birthdayValue: value });
    };

    const clearBirthdayFilter = () => {
        setBirthdayDate('');
        applyFilters({ birthdayValue: '' });
    };

    const loadBirthdayHistory = async () => {
        if (!birthdayHistoryDate) {
            setBirthdayHistoryError('Selecciona una fecha para consultar.');
            setBirthdayHistory(null);
            return;
        }

        setBirthdayHistoryLoading(true);
        setBirthdayHistoryError('');
        setBirthdayHistory(null);

        try {
            const response = await fetch(
                `/admin/whatsapp/birthdays/history?date=${encodeURIComponent(birthdayHistoryDate)}`,
                {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }
            );

            const data = await response.json();

            if (!response.ok) {
                throw new Error(
                    data?.message ?? 'No fue posible consultar el historial.'
                );
            }

            setBirthdayHistory(data);
        } catch (error) {
            setBirthdayHistoryError(
                error?.message ?? 'Ocurrió un error consultando el historial.'
            );
        } finally {
            setBirthdayHistoryLoading(false);
        }
    };

    const loadBirthdayRange = async () => {
        const rangeError = validateBirthdayRange(birthdayRangeFrom, birthdayRangeTo);

        if (rangeError) {
            setBirthdayRangeError(rangeError);
            setBirthdayRangeResults(null);
            return;
        }

        setBirthdayRangeLoading(true);
        setBirthdayRangeError('');
        setBirthdayRangeResults(null);
        setBirthdayRangeExportError('');

        try {
            const params = new URLSearchParams({
                from: birthdayRangeFrom,
                to: birthdayRangeTo,
            });

            const response = await fetch(
                `/admin/whatsapp/birthdays/range?${params.toString()}`,
                {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }
            );

            const data = await response.json().catch(() => null);

            if (!response.ok || !data) {
                setBirthdayRangeError(
                    birthdayRangeErrorMessage(response.status, data)
                );
                return;
            }

            setBirthdayRangeResults(data);
        } catch {
            setBirthdayRangeError(
                'No hay conexión con el servidor. Revisa tu internet e intenta nuevamente.'
            );
        } finally {
            setBirthdayRangeLoading(false);
        }
    };

    const loadEventHistory = async () => {
        if (!eventHistoryDate) {
            setEventHistoryError('Selecciona una fecha para consultar.');
            setEventHistory(null);
            return;
        }

        setEventHistoryLoading(true);
        setEventHistoryError('');
        setEventHistory(null);

        try {
            const response = await fetch(
                `/admin/whatsapp/events/history?date=${encodeURIComponent(eventHistoryDate)}`,
                {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }
            );

            const data = await response.json();

            if (!response.ok) {
                throw new Error(
                    data?.message ?? 'No fue posible consultar el historial de eventos.'
                );
            }

            setEventHistory(data);
        } catch (error) {
            setEventHistoryError(
                error?.message ?? 'Ocurrió un error consultando el historial.'
            );
        } finally {
            setEventHistoryLoading(false);
        }
    };

    const loadChristmasHistory = async () => {
        if (!christmasHistoryDate) {
            setChristmasHistoryError('Selecciona una fecha para consultar.');
            setChristmasHistory(null);
            return;
        }

        setChristmasHistoryLoading(true);
        setChristmasHistoryError('');
        setChristmasHistory(null);

        try {
            const response = await fetch(
                `/admin/whatsapp/christmas/history?date=${encodeURIComponent(christmasHistoryDate)}`,
                {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }
            );

            const data = await response.json();

            if (!response.ok) {
                throw new Error(
                    data?.message ?? 'No fue posible consultar el historial de Navidad.'
                );
            }

            setChristmasHistory(data);
        } catch (error) {
            setChristmasHistoryError(
                error?.message ?? 'Ocurrió un error consultando el historial de Navidad.'
            );
        } finally {
            setChristmasHistoryLoading(false);
        }
    };

    const closeHistoryFicha = () => {
        setHistoryFicha(null);
        setHistoryFichaFeedback(null);
    };

    const openHistoryFicha = async (recipient, historyType) => {
        const validPerson =
            (recipient.person_source === 'persons' && recipient.person_type === 'persona')
            || (recipient.person_source === 'lideres'
                && ['votante', 'lider'].includes(recipient.person_type));
        if (!validPerson || !recipient.person_id) return;

        const component = recipient.person_type === 'votante' ? 'votante' : 'persona';
        setHistoryFichaFeedback(null);
        setHistoryFicha({
            recipientId: recipient.id,
            historyType,
            personId: recipient.person_id,
            personSource: recipient.person_source,
            personType: recipient.person_type,
            status: recipient.status,
            component,
            loading: true,
        });

        const url = component === 'votante'
            ? `/votantes/${recipient.person_id}`
            : `/mapa-politico/persona/${recipient.person_id}`;
        try {
            const data = await whatsappFichaApiFetch(url, { method: 'GET' });
            if (component === 'votante' && (!data.success || !data.data)) {
                throw { message: data.message || 'No se encontró la ficha.' };
            }
            setHistoryFicha((current) => (
                current?.recipientId === recipient.id
                    ? {
                        ...current,
                        loading: false,
                        data: component === 'votante' ? data.data : null,
                    }
                    : current
            ));
        } catch (error) {
            setHistoryFicha((current) => (
                current?.recipientId === recipient.id
                    ? {
                        ...current,
                        loading: false,
                        error: error?.status === 403
                            ? 'No tienes permiso para consultar esta ficha.'
                            : error?.message || 'No fue posible cargar la ficha.',
                    }
                    : current
            ));
        }
    };

    const syncHistoryPhoneAfterSave = async (ficha, savedFields) => {
        if (
            !savedFields
            || !historyPhoneKey(savedFields.phone)
            || historyPhoneKey(savedFields.phone) === historyPhoneKey(savedFields.previousPhone)
        ) {
            return;
        }

        try {
            const result = await whatsappFichaApiFetch(
                `/admin/whatsapp/history/recipients/${ficha.recipientId}/phone`,
                {
                    method: 'PATCH',
                    body: JSON.stringify({ phone: savedFields.phone }),
                }
            );
            const updateHistory = (setHistory) => setHistory((history) => (
                history
                    ? {
                        ...history,
                        recipients: history.recipients.map((item) => (
                            item.id === ficha.recipientId
                                ? { ...item, phone: result.phone ?? null }
                                : item
                        )),
                    }
                    : history
            ));

            if (ficha.historyType === 'birthday') {
                updateHistory(setBirthdayHistory);
            } else if (ficha.historyType === 'christmas') {
                updateHistory(setChristmasHistory);
            } else {
                updateHistory(setEventHistory);
            }
            setHistoryFichaFeedback({
                type: 'success',
                message: 'Ficha guardada y celular del envío sincronizado.',
            });
        } catch (error) {
            setHistoryFichaFeedback({
                type: 'error',
                message: `La ficha se guardó, pero el celular del historial no se pudo sincronizar: ${error?.message || 'intenta de nuevo.'}`,
            });
        }
    };

    const onHistoryVotanteSaved = async (_id, savedFields) => {
        const ficha = historyFicha;
        if (!ficha) return;

        await syncHistoryPhoneAfterSave(ficha, savedFields);
        try {
            const response = await whatsappFichaApiFetch(`/votantes/${ficha.personId}`, { method: 'GET' });
            if (response.success && response.data) {
                setHistoryFicha((current) => (
                    current?.recipientId === ficha.recipientId
                        ? { ...current, data: response.data, version: (current.version || 0) + 1 }
                        : current
                ));
            }
        } catch (error) {
            setHistoryFichaFeedback({
                type: 'error',
                message: `Los cambios se guardaron, pero no se pudo recargar la ficha: ${error?.message || 'intenta de nuevo.'}`,
            });
        }
    };

    const renderHistoryPhone = (recipient, historyType) => {
        const canOpenFicha = recipient.person_id
            && ((recipient.person_source === 'persons' && recipient.person_type === 'persona')
                || (recipient.person_source === 'lideres'
                    && ['votante', 'lider'].includes(recipient.person_type)));

        return (
            <div className="flex items-center gap-1">
                <span>{recipient.phone || 'Sin celular'}</span>
                {canOpenFicha && (
                    <button
                        type="button"
                        onClick={() => openHistoryFicha(recipient, historyType)}
                        title="Abrir ficha completa"
                        aria-label={`Abrir ficha de ${recipient.name}`}
                        className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 hover:text-[var(--color-primary)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-primary)]"
                    >
                        <EyeIcon className="h-3.5 w-3.5" aria-hidden="true" />
                    </button>
                )}
            </div>
        );
    };

    // Consulta las analíticas semanales almacenadas en Laravel.
    useEffect(() => {
        if (!analyticsOpen || !canViewAnalytics) return;

        let cancelled = false;

        const loadAnalytics = async () => {
            setAnalyticsLoading(true);
            setAnalyticsError('');

            try {
                const params = new URLSearchParams({
                    year: String(analyticsYear),
                    week: String(analyticsWeek),
                });

                const response = await fetch(
                    `/admin/whatsapp/analytics/weekly?${params.toString()}`,
                    {
                        method: 'GET',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    }
                );

                const isJson = (response.headers.get('content-type') ?? '').includes('application/json');

                if (!isJson) {
                    throw new Error('Su sesión expiró. Recargue la página.');
                }

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(
                        data?.message ??
                        'No fue posible consultar las analíticas.'
                    );
                }

                if (!cancelled) {
                    setAnalyticsData(data);
                }
            } catch (error) {
                if (!cancelled) {
                    setAnalyticsData(null);
                    setAnalyticsError(
                        error?.message ??
                        'Ocurrió un error consultando las analíticas.'
                    );
                }
            } finally {
                if (!cancelled) {
                    setAnalyticsLoading(false);
                }
            }
        };

        loadAnalytics();

        return () => {
            cancelled = true;
        };
    }, [analyticsOpen, canViewAnalytics, analyticsYear, analyticsWeek, analyticsReloadKey]);

    const formatBirthDate = (birthDate) => {
        if (!birthDate) return 'Sin fecha';

        const date = new Date(`${birthDate}T00:00:00`);

        if (Number.isNaN(date.getTime())) return birthDate;

        return new Intl.DateTimeFormat('es-CO', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
        }).format(date);
    };

    const getStatusLabel = (status) => {
        switch (normalizeStatus(status)) {
            case 'pendiente': return 'Pendiente';
            case 'enviando': return 'Enviando';
            case 'enviado': return 'Enviado';
            case 'leido': return 'Leído';
            case 'error': return 'Error';
            default: return status || 'Sin estado';
        }
    };

    const getStatusClass = (status) => {
        switch (normalizeStatus(status)) {
            case 'pendiente': return 'bg-gray-100 text-gray-600';
            case 'enviando': return 'bg-amber-100 text-amber-800';
            case 'enviado': return 'bg-green-100 text-green-700';
            case 'leido': return 'bg-blue-100 text-blue-700';
            case 'error': return 'bg-red-100 text-red-700';
            default: return 'bg-gray-100 text-gray-600';
        }
    };

    const hasUsableWhatsAppPhone = (phone) => {
        let digits = String(phone ?? '').replace(/\D/g, '');

        if (digits.startsWith('0057')) {
            digits = digits.slice(4);
        } else if (digits.startsWith('57') && digits.length === 12) {
            digits = digits.slice(2);
        }

        return digits.length === 10;
    };

    const hasValidImageUrl = (imageUrl) => {
        if (typeof imageUrl !== 'string' || !imageUrl) return false;

        try {
            const url = new URL(imageUrl);

            return ['https:', 'http:'].includes(url.protocol);
        } catch {
            return false;
        }
    };

    const openRecipientWhatsApp = (recipient) => {
        const rawPhone = String(recipient.phone ?? '').replace(/\D/g, '');

        if (!rawPhone || !recipient.message_text) return;

        let phone = rawPhone;

        // Agregar el indicativo de Colombia cuando el número tiene 10 dígitos.
        if (phone.length === 10) {
            phone = `57${phone}`;
        } else if (phone.startsWith('0057')) {
            phone = phone.slice(2);
        }

        const url = `https://wa.me/${phone}?text=${encodeURIComponent(
            recipient.message_text
        )}`;

        window.open(url, '_blank', 'noopener,noreferrer');
    };

    const openRecipientImage = (imageUrl) => {
        if (!imageUrl) return;

        try {
            const url = new URL(imageUrl);

            if (!['https:', 'http:'].includes(url.protocol)) return;

            window.open(url.href, '_blank', 'noopener,noreferrer');
        } catch {
            console.error('La URL de la imagen no es válida.');
        }
    };

    const filteredBirthdayRecipients = filterHistoryRecipients(
        birthdayHistory?.recipients,
        birthdayStatusFilter
    );

    const filteredEventRecipients = filterHistoryRecipients(
        eventHistory?.recipients,
        eventStatusFilter
    );

    const filteredChristmasRecipients = filterHistoryRecipients(
        christmasHistory?.recipients,
        christmasStatusFilter
    );
    const handleHistoryExport = async ({
        format,
        history,
        recipients,
        statusFilter,
        type,
    }) => {
        setHistoryExportError('');
        setHistoryExporting(format);

        try {
            const reportModule = format === 'pdf'
                ? await import('./whatsappHistoryPdf')
                : await import('./whatsappHistoryExcel');
            const reportOptions = { history, recipients, type };
            const blob = format === 'pdf'
                ? reportModule.createHistoryPdfBlob(reportOptions)
                : await reportModule.createHistoryExcelBlob(reportOptions);
            const filename = getHistoryReportFilename(
                type,
                history.date,
                statusFilter,
                format
            );
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');

            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch (error) {
            console.error('No fue posible generar el reporte de WhatsApp.', error);
            setHistoryExportError(
                'No fue posible generar el archivo. Intenta nuevamente.'
            );
        } finally {
            setHistoryExporting('');
        }
    };

    const handleBirthdayRangeExport = async ({ format }) => {
        if (!birthdayRangeResults) return;

        setBirthdayRangeExportError('');
        setBirthdayRangeExporting(format);

        try {
            const reportModule = format === 'pdf'
                ? await import('./whatsappBirthdayRangePdf')
                : await import('./whatsappBirthdayRangeExcel');

            const reportOptions = {
                results: birthdayRangeResults,
                from: birthdayRangeFrom,
                to: birthdayRangeTo,
            };

            const blob = format === 'pdf'
                ? reportModule.createBirthdayRangePdfBlob(reportOptions)
                : await reportModule.createBirthdayRangeExcelBlob(reportOptions);

            const filename = `cumpleanos_rango_${birthdayRangeFrom}_${birthdayRangeTo}.${format}`;

            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');

            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch (error) {
            console.error('No fue posible generar el reporte de cumpleaños.', error);
            setBirthdayRangeExportError(
                'No fue posible generar el archivo. Intenta nuevamente.'
            );
        } finally {
            setBirthdayRangeExporting('');
        }
    };
    const canSend =
        Boolean(selectedTemplate) &&
        selectedCount > 0 &&
        !isSending &&
        !isTrackingActive;
    const estimatedSendCost = selectedCount * COST_PER_WHATSAPP_MESSAGE_USD;

    return (
        <AppLayout
            title="Envíos de WhatsApp"
            breadcrumb={[
                { label: 'SANTANDER', href: '/' },
                { label: 'ADMINISTRACIÓN', href: '/admin' },
                { label: 'ENVÍOS DE WHATSAPP' },
            ]}
        >
            <Head title="Envíos de WhatsApp — Inteligencia Electoral" />

            <div className="px-4 pt-4 lg:px-6 lg:pt-6">
                <header className="flex flex-col gap-4 rounded-2xl bg-[var(--color-primary)] px-5 py-4 text-white sm:flex-row sm:items-center sm:justify-between lg:px-6">
                    <div className="min-w-0">
                        <p className="mb-1 text-[11px] font-semibold uppercase tracking-[0.2em] text-white/70">
                            Comunicaciones
                        </p>
                        <h1 className="font-[var(--font-heading)] text-[24px] font-extrabold tracking-tight lg:text-[28px]">
                            Envíos de WhatsApp
                        </h1>
                        <p className="mt-1 text-[14px] text-white/85">
                            Preparar envíos mediante plantillas aprobadas.
                        </p>
                    </div>

                    {canViewAnalytics && (
                        <button
                            type="button"
                            onClick={() => setAnalyticsOpen(true)}
                            className="min-h-[44px] self-start rounded-xl border-2 border-white/70 px-4 py-2.5 text-[14px] font-bold text-white transition hover:bg-white/15 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:self-center"
                        >
                            Analíticas
                        </button>
                    )}
                </header>
            </div>

            <div className="px-4 pb-6 pt-4 lg:px-6 lg:pt-5">
                <div className="mx-auto max-w-screen-2xl">
                    <div className="rounded-xl border border-[var(--color-line)] bg-white p-4 shadow-sm lg:p-6">
                        <h2 className="text-[18px] font-extrabold text-[var(--color-ink)]">
                            Nuevo envío
                        </h2>
                        <p className="mb-5 mt-1 text-[14px] text-[var(--color-ink-soft)]">
                            Selecciona una plantilla y posteriormente los destinatarios.
                        </p>

                        <div>
                            <label htmlFor="plantilla" className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]">
                                Plantilla
                            </label>
                            <select
                                id="plantilla"
                                value={selectedTemplateId}
                                onChange={handleTemplateChange}
                                className="block min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)] shadow-sm focus:border-[var(--color-primary)] focus:outline-none focus:ring-1 focus:ring-[var(--color-primary)]"
                            >
                                <option value="">Selecciona una plantilla</option>
                                {templates.map((template) => (
                                    <option key={template.id} value={template.id}>
                                        {template.name}
                                    </option>
                                ))}
                            </select>

                            {!templates.length && (
                                <p className="mt-2 text-[11px] text-red-600">
                                    No hay plantillas disponibles.
                                </p>
                            )}
                        </div>

                        {isBirthdayTemplate && (
                            <div className="mb-6 mt-6">
                                <p className="mb-3 text-[13px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                    Modo de cumpleaños
                                </p>

                                <div role="group" aria-label="Modo de cumpleaños" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <button
                                        type="button"
                                        aria-pressed={birthdayMode === 'manual'}
                                        onClick={() => setBirthdayMode('manual')}
                                        className={`rounded-lg border p-4 text-left transition ${
                                            birthdayMode === 'manual'
                                                ? 'border-[var(--color-primary)] bg-blue-50 ring-1 ring-[var(--color-primary)]'
                                                    : 'border-[var(--color-line)] bg-white hover:border-[var(--color-primary)]/50 hover:bg-gray-50'
                                        }`}
                                    >
                                        <span className="block text-sm font-bold text-[var(--color-ink)]">
                                            Envío manual
                                        </span>
                                        <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                            Filtrar y seleccionar destinatarios para preparar un envío.
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        aria-pressed={birthdayMode === 'history'}
                                        onClick={() => {
                                            setBirthdayMode('history');
                                            setBirthdayHistory(null);
                                            setBirthdayHistoryError('');
                                        }}
                                        className={`rounded-lg border p-4 text-left transition ${
                                            birthdayMode === 'history'
                                                ? 'border-[var(--color-primary)] bg-gray-50 ring-1 ring-[var(--color-primary)]'
                                                : 'border-[var(--color-line)] bg-white hover:bg-gray-50'
                                        }`}
                                    >
                                        <span className="block text-sm font-bold text-[var(--color-ink)]">
                                            Historial de envíos
                                        </span>
                                        <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                            Consultar destinatarios y estados por fecha.
                                        </span>
                                    </button>
                                </div>
                            </div>
                        )}
                        {isEventTemplate && (
                            <div className="mb-6 mt-6">
                                <p className="mb-3 text-[13px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                    Modo de eventos
                                </p>

                                <div role="group" aria-label="Modo de eventos" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <button
                                        type="button"
                                        aria-pressed={eventMode === 'manual'}
                                        onClick={() => setEventMode('manual')}
                                        className={`rounded-lg border p-4 text-left transition ${
                                            eventMode === 'manual'
                                                ? 'border-[var(--color-primary)] bg-blue-50 ring-1 ring-[var(--color-primary)]'
                                                    : 'border-[var(--color-line)] bg-white hover:border-[var(--color-primary)]/50 hover:bg-gray-50'
                                        }`}
                                    >
                                        <span className="block text-sm font-bold text-[var(--color-ink)]">
                                            Envío manual
                                        </span>
                                        <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                            Seleccionar destinatarios y preparar un envío.
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        aria-pressed={eventMode === 'history'}
                                        onClick={() => {
                                            setEventMode('history');
                                            setEventHistory(null);
                                            setEventHistoryError('');
                                        }}
                                        className={`rounded-lg border p-4 text-left transition ${
                                            eventMode === 'history'
                                                ? 'border-[var(--color-primary)] bg-blue-50 ring-1 ring-[var(--color-primary)]'
                                                    : 'border-[var(--color-line)] bg-white hover:border-[var(--color-primary)]/50 hover:bg-gray-50'
                                        }`}
                                    >
                                        <span className="block text-sm font-bold text-[var(--color-ink)]">
                                            Historial de eventos
                                        </span>
                                        <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                            Consultar destinatarios y estados por fecha.
                                        </span>
                                    </button>
                                </div>
                            </div>
                        )}
                            {isChristmasTemplate && (
                                <div className="mb-6 mt-6">
                                    <p className="mb-3 text-[13px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                        Modo de Navidad
                                    </p>

                                    <div role="group" aria-label="Modo de Navidad" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <button
                                            type="button"
                                            aria-pressed={christmasMode === 'manual'}
                                            onClick={() => setChristmasMode('manual')}
                                            className={`rounded-lg border p-4 text-left transition ${
                                                christmasMode === 'manual'
                                                    ? 'border-[var(--color-primary)] bg-blue-50 ring-1 ring-[var(--color-primary)]'
                                                    : 'border-[var(--color-line)] bg-white hover:border-[var(--color-primary)]/50 hover:bg-gray-50'
                                            }`}
                                        >
                                            <span className="block text-sm font-bold text-[var(--color-ink)]">
                                                Envío manual
                                            </span>
                                            <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                                Seleccionar destinatarios y preparar un envío.
                                            </span>
                                        </button>

                                        <button
                                            type="button"
                                            aria-pressed={christmasMode === 'history'}
                                            onClick={() => {
                                                setChristmasMode('history');
                                                setChristmasHistory(null);
                                                setChristmasHistoryError('');
                                            }}
                                            className={`rounded-lg border p-4 text-left transition ${
                                                christmasMode === 'history'
                                                    ? 'border-[var(--color-primary)] bg-blue-50 ring-1 ring-[var(--color-primary)]'
                                                    : 'border-[var(--color-line)] bg-white hover:border-[var(--color-primary)]/50 hover:bg-gray-50'
                                            }`}
                                        >
                                            <span className="block text-sm font-bold text-[var(--color-ink)]">
                                                Historial de Navidad
                                            </span>
                                            <span className="mt-1 block text-[11px] text-[var(--color-ink-faint)]">
                                                Consultar destinatarios y estados por fecha.
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            )}
                            <div className={`flex flex-col gap-4 ${
                                (isBirthdayTemplate && birthdayMode === 'history') ||
                                (isEventTemplate && eventMode === 'history') ||
                                (isChristmasTemplate && christmasMode === 'history')
                                    ? 'hidden'
                                    : ''
                            }`}>
                            {selectedTemplate ? (
                                <>
                                    <div className="contents">
                                    {(isBirthdayTemplate || visibleConfiguredFilters.length > 0) && (
                                    <div className={`min-w-0 space-y-4 ${
                                        isBirthdayTemplate ? 'order-1' : 'order-2'
                                    }`}>
                                        {isBirthdayTemplate && (
                                            <div className="grid grid-cols-1 gap-3 rounded-xl border border-[var(--color-line)] bg-white p-4 shadow-sm lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
                                                <div>
                                                    <label htmlFor="birthday-filter" className="block text-[11px] font-bold uppercase tracking-wider text-[var(--color-ink)]">
                                                        Filtrar por cumpleaños
                                                    </label>
                                                    <p className="mt-1 text-[10px] text-[var(--color-ink-faint)]">
                                                        Elige una fecha para encontrar personas que cumplen años ese día.
                                                    </p>
                                                </div>
                                                <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                                                    <input
                                                        id="birthday-filter"
                                                        type="date"
                                                        value={birthdayDate}
                                                        onChange={handleBirthdayDateChange}
                                                        className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none focus:border-[var(--color-primary)] focus:ring-1 focus:ring-[var(--color-primary)] sm:w-64"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={selectTodayBirthdays}
                                                        className="min-h-[44px] w-fit shrink-0 rounded-xl bg-[var(--color-accent)] px-4 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95"
                                                    >
                                                        Cumplen hoy
                                                    </button>
                                                    {birthdayDate && (
                                                        <button
                                                            type="button"
                                                            onClick={clearBirthdayFilter}
                                                            className="min-h-[44px] w-fit shrink-0 rounded-xl border-2 border-[var(--color-line-strong)] bg-white px-4 py-2.5 text-[14px] font-bold text-[var(--color-ink-soft)] hover:bg-gray-50"
                                                        >
                                                            Quitar filtro
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        {visibleConfiguredFilters.length > 0 && (
                                            <div className="overflow-visible rounded-xl border border-[var(--color-line)] bg-white shadow-sm">
                                                <div className="rounded-t-xl border-b-4 border-[var(--color-accent)] bg-[var(--color-primary)] px-4 py-3.5 text-white lg:px-5">
                                                    <h3 className="text-[16px] font-extrabold tracking-wide">
                                                        Filtrar destinatarios
                                                    </h3>
                                                    <p className="mt-1 text-[13px] leading-relaxed text-white/80">
                                                        Los filtros visibles corresponden a la configuración de la plantilla.
                                                    </p>
                                                </div>

                                                <div className="space-y-4 p-4 lg:p-5">
                                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                                    {visibleConfiguredFilters.map((key) => (
                                                        <div key={key}>
                                                            <label
                                                                htmlFor={`filter-${key}`}
                                                                className="mb-1.5 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                                            >
                                                                {FILTER_LABELS[key]}
                                                            </label>

                                                            {key === 'referidos' ? (
                                                                <input
                                                                    id={`filter-${key}`}
                                                                    type="number"
                                                                    min="0"
                                                                    step="1"
                                                                    inputMode="numeric"
                                                                    value={filterValues[key] ?? ''}
                                                                    placeholder="Mínimo de referidos"
                                                                    onChange={(event) =>
                                                                        handleFilterValueChange(key, event.target.value)
                                                                    }
                                                                    className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-gray-50 px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none transition focus:border-[var(--color-primary)] focus:bg-white focus:ring-1 focus:ring-[var(--color-primary)]"
                                                                />
                                                            ) : key === 'cumpleanos' ? (
                                                                <input
                                                                    id={`filter-${key}`}
                                                                    type="date"
                                                                    value={filterValues[key] ?? ''}
                                                                    onChange={(event) =>
                                                                        handleFilterValueChange(key, event.target.value)
                                                                    }
                                                                    className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-gray-50 px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none transition focus:border-[var(--color-primary)] focus:bg-white focus:ring-1 focus:ring-[var(--color-primary)]"
                                                                />
                                                            ) : (
                                                                <FilterCombobox
                                                                    id={`filter-${key}`}
                                                                    label={FILTER_LABELS[key]}
                                                                    value={filterValues[key] ?? ''}
                                                                    options={serverFilterOptions[key] ?? []}
                                                                    placeholder={`Filtrar por ${FILTER_LABELS[key].toLowerCase()}`}
                                                                    onChange={(value) => handleFilterValueChange(key, value)}
                                                                />
                                                            )}
                                                        </div>
                                                    ))}
                                                </div>

                                                <div className="flex flex-wrap gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => applyFilters()}
                                                        className="min-h-[44px] rounded-xl bg-[var(--color-accent)] px-4 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95"
                                                    >
                                                        Aplicar filtros
                                                    </button>

                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const cleared = Object.fromEntries(
                                                                FILTER_ORDER.map((key) => [
                                                                    key,
                                                                    ['cumpleanos', 'referidos'].includes(key) ? '' : [],
                                                                ])
                                                            );

                                                            setFilterValues(cleared);
                                                            setBirthdayDate('');

                                                            applyFilters({
                                                                values: cleared,
                                                                birthdayValue: '',
                                                            });
                                                        }}
                                                        className="min-h-[44px] rounded-xl border-2 border-[var(--color-line-strong)] bg-white px-4 py-2.5 text-[14px] font-bold text-[var(--color-ink-soft)] hover:bg-gray-50"
                                                    >
                                                        Limpiar filtros
                                                    </button>
                                                </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                    )}

                                    <div className={`min-w-0 overflow-hidden rounded-xl border border-[var(--color-line)] bg-white p-4 shadow-sm ${
                                        isBirthdayTemplate ? 'order-2' : 'order-3'
                                    }`}>
                                        <h3 className="-mx-4 -mt-4 mb-4 border-b-4 border-[var(--color-accent)] bg-[var(--color-primary)] px-4 py-3.5 text-[16px] font-extrabold tracking-wide text-white">
                                            Destinatarios
                                        </h3>
                                        <form onSubmit={submitSearch} className="flex flex-col gap-2 sm:flex-row">
                                            <input
                                                type="text"
                                                value={search}
                                                onChange={(event) => setSearch(event.target.value)}
                                                placeholder="Buscar por nombre o teléfono..."
                                                className="min-h-[44px] min-w-0 flex-1 rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none focus:border-[var(--color-primary)] focus:ring-1 focus:ring-[var(--color-primary)]"
                                            />
                                            <button
                                                type="submit"
                                                className="min-h-[44px] w-fit rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95"
                                            >
                                                Buscar
                                            </button>
                                            {search && (
                                                <button
                                                    type="button"
                                                    onClick={clearSearch}
                                                    className="min-h-[44px] w-fit rounded-xl border-2 border-[var(--color-line-strong)] bg-white px-4 py-2.5 text-[14px] font-bold text-[var(--color-ink-soft)] hover:bg-gray-50"
                                                >
                                                    Limpiar
                                                </button>
                                            )}
                                        </form>

                                        <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                            <span className="text-[11px] text-[var(--color-ink-faint)]">
                                                Página {contacts?.current_page ?? 1} de {contacts?.last_page ?? 1}
                                                {' · '}
                                                {contacts?.total ?? 0} resultados
                                            </span>

                                            <div className="flex flex-wrap gap-x-4 gap-y-2">
                                                {selectableContactData.length > 0 && (
                                                    <button
                                                        type="button"
                                                        onClick={toggleAllContacts}
                                                        className="text-[11px] font-semibold text-[var(--color-primary)] hover:underline"
                                                    >
                                                        {allVisibleSelected ? 'Deseleccionar visibles' : 'Seleccionar visibles'}
                                                    </button>
                                                )}

                                                {(contacts?.total ?? 0) > selectableContactData.length && !selectAllMatching && (
                                                    <button
                                                        type="button"
                                                        onClick={selectAllMatchingContacts}
                                                        className="text-[11px] font-semibold text-[var(--color-primary)] hover:underline"
                                                    >
                                                        Seleccionar todos los resultados
                                                    </button>
                                                )}

                                                {selectAllMatching && (
                                                    <button
                                                        type="button"
                                                        onClick={clearSelection}
                                                        className="text-[11px] font-semibold text-red-600 hover:underline"
                                                    >
                                                        Cancelar selección global
                                                    </button>
                                                )}
                                            </div>
                                        </div>

                                        {selectAllMatching && (
                                            <p className="mt-2 rounded-lg border border-blue-200 bg-blue-50 p-3 text-[11px] text-blue-800">
                                                Selección global activada: se solicitarán todos los resultados que coincidan con los filtros, excepto los contactos que desmarques.
                                            </p>
                                        )}

                                        <div className="mt-3 overflow-x-auto rounded-xl border border-[var(--color-line)]">
                                            <table className="w-full min-w-[640px] border-collapse text-left">
                                                <thead className="bg-gray-50 text-[12px] font-bold uppercase tracking-wide text-[var(--color-ink-soft)]">
                                                    <tr>
                                                        <th scope="col" className="w-10 px-3 py-2">
                                                            <span className="sr-only">Seleccionar</span>
                                                        </th>
                                                        <th scope="col" className="px-3 py-2">Nombre</th>
                                                        <th scope="col" className="px-3 py-2">Número celular</th>
                                                        <th scope="col" className="px-3 py-2">Fecha de nacimiento</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-[var(--color-line)] text-[14px] text-[var(--color-ink)]">
                                                    {contactData.length > 0 ? (
                                                        contactData.map((contact) => (
                                                            <tr key={contact.id} className="transition-colors hover:bg-blue-50/60">
                                                                <td className="px-3 py-2">
                                                                    <input
                                                                        type="checkbox"
                                                                        aria-label={`Seleccionar a ${contact.name}`}
                                                                        checked={isContactSelected(contact)}
                                                                        disabled={!contact.phone || duplicatePhoneContactIds.has(String(contact.id))}
                                                                        onChange={() => toggleContact(contact)}
                                                                        className="h-4 w-4 rounded border-gray-300 accent-[var(--color-primary)] disabled:cursor-not-allowed disabled:opacity-40"
                                                                    />
                                                                </td>
                                                                <td className="px-3 py-2 font-medium">
                                                                    {contact.name}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {contact.phone || 'Sin celular'}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {formatBirthDate(contact.birth_date)}
                                                                </td>
                                                            </tr>
                                                        ))
                                                    ) : (
                                                        <tr>
                                                            <td colSpan={4} className="px-3 py-8 text-center text-[12px] text-[var(--color-ink-faint)]">
                                                                No se encontraron contactos disponibles. Los contactos sin celular no pueden seleccionarse para el envío.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>

                                        <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                            <span className="text-[10px] text-[var(--color-ink-faint)]">
                                                {selectAllMatching
                                                    ? `${selectedCount} destinatarios seleccionados en todos los resultados`
                                                    : `${selectedContactIds.length} destinatarios seleccionados`}
                                            </span>

                                            <div className="flex gap-2">
                                                {contacts?.prev_page_url && (
                                                    <button
                                                        type="button"
                                                        onClick={() => router.get(
                                                            contacts.prev_page_url,
                                                            {},
                                                            { preserveState: true, preserveScroll: true, replace: true }
                                                        )}
                                                        className="rounded-lg border border-[var(--color-line)] bg-white px-3 py-2 text-[11px] font-semibold text-[var(--color-primary)] hover:bg-gray-50"
                                                    >
                                                        Anterior
                                                    </button>
                                                )}

                                                {contacts?.next_page_url && (
                                                    <button
                                                        type="button"
                                                        onClick={() => router.get(
                                                            contacts.next_page_url,
                                                            {},
                                                            { preserveState: true, preserveScroll: true, replace: true }
                                                        )}
                                                        className="rounded-lg border border-[var(--color-line)] bg-white px-3 py-2 text-[11px] font-semibold text-[var(--color-primary)] hover:bg-gray-50"
                                                    >
                                                        Siguiente
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                    </div>

                                    {!isBirthdayTemplate && (
                                    <div className="order-1 min-w-0 space-y-4">
                                    {sortedVariables.length > 0 && (
                                        <div className="overflow-hidden rounded-xl border border-[var(--color-line)] bg-white shadow-sm">
                                            <label className="block border-b-4 border-[var(--color-accent)] bg-[var(--color-primary)] px-4 py-3.5 text-[16px] font-extrabold tracking-wide text-white lg:px-5">
                                                Personalización
                                            </label>

                                            <div className="space-y-4 p-4 lg:p-5">
                                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                                {sortedVariables.map((variable) => {
                                                    const position = Number(variable.position);

                                                    if (position === 1) return null;

                                                    return (
                                                        <div key={variable.position} className="md:first:col-span-2">
                                                            <label
                                                                htmlFor={`variable-${variable.position}`}
                                                                className="mb-1.5 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                                            >
                                                                {variable.label}
                                                            </label>
                                                            <input
                                                                id={`variable-${variable.position}`}
                                                                type="text"
                                                                value={variableValues?.[position] ?? ''}
                                                                onChange={(event) => handleVariableChange(position, event.target.value)}
                                                                placeholder={`Escribe el ${String(variable.label ?? '').toLowerCase()}`}
                                                                className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none focus:border-[var(--color-primary)] focus:ring-1 focus:ring-[var(--color-primary)]"
                                                            />
                                                        </div>
                                                    );
                                                })}
                                            </div>

                                            <p className="rounded-lg border-l-4 border-[var(--color-accent)] bg-amber-50/70 px-3 py-2.5 text-[13px] leading-relaxed text-[var(--color-ink-soft)]">
                                                <strong className="font-semibold">El nombre del contacto se agregará automáticamente al momento del envío.</strong>
                                            </p>
                                            </div>
                                        </div>
                                    )}

                                    {hasImageHeader && (
                                        <div className="rounded-xl border border-[var(--color-line)] bg-gray-50/70 p-4">
                                            <label className="mb-3 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-ink)]">
                                                Imagen del encabezado
                                            </label>

                                            <div className="rounded-lg bg-white p-3">
                                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                                                    <input
                                                        type="file"
                                                        accept="image/*"
                                                        onChange={handleImageFileChange}
                                                        className="hidden"
                                                        id="whatsapp-image-file"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => document.getElementById('whatsapp-image-file')?.click()}
                                                        className="min-h-[44px] rounded-xl bg-[var(--color-accent)] px-4 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95"
                                                    >
                                                        Adjuntar imagen
                                                    </button>
                                                    <span className="text-[11px] text-[var(--color-ink-faint)]">
                                                        o usa una URL pública
                                                    </span>
                                                    <input
                                                        type="url"
                                                        value={imageUrl}
                                                        onChange={handleImageUrlChange}
                                                        placeholder="https://ejemplo.com/imagen.jpg"
                                                        className="min-h-[44px] min-w-0 flex-1 rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)] outline-none focus:border-[var(--color-primary)] focus:ring-1 focus:ring-[var(--color-primary)]"
                                                    />
                                                </div>

                                                {(imageFile || imageUrl) && (
                                                    <div className="mt-3 flex items-center justify-between gap-3">
                                                        <p className="min-w-0 truncate text-[10px] text-[var(--color-ink-faint)]">
                                                            {imageFile
                                                                ? `Archivo seleccionado: ${imageFile.name}`
                                                                : `Imagen desde URL pública: ${imageUrl}`}
                                                        </p>
                                                        <button
                                                            type="button"
                                                            onClick={clearImage}
                                                            className="shrink-0 text-[10px] font-semibold text-[var(--color-primary)] hover:underline"
                                                        >
                                                            Quitar
                                                        </button>
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                    </div>
                                    )}

                                    {!isBirthdayTemplate && (
                                        <div className="order-4 overflow-hidden rounded-xl border border-[var(--color-line)] bg-white shadow-sm">
                                            <div className="mb-2 flex items-center justify-between border-b-4 border-[var(--color-accent)] bg-[var(--color-primary)] px-4 py-3.5">
                                                <label className="block text-[15px] font-extrabold tracking-wide text-white">
                                                    Vista previa
                                                </label>

                                                {selectedContactIds.length === 1 && previewContact && (
                                                    <span className="text-[10px] text-[var(--color-ink-faint)]">
                                                        Para: <strong>{previewContact.name}</strong>
                                                    </span>
                                                )}

                                                {(selectedContactIds.length > 1 || selectAllMatching) && (
                                                    <span className="text-[10px] text-[var(--color-ink-faint)]">
                                                        Vista previa general para <strong>{selectedCount}</strong> destinatarios
                                                    </span>
                                                )}
                                            </div>

                                            <div className="rounded-xl bg-gray-50 p-4">
                                                {hasImageHeader && imagePreview && (
                                                    <div className="mb-4 overflow-hidden rounded-lg bg-white">
                                                        <img
                                                            src={imagePreview}
                                                            alt="Vista previa del encabezado"
                                                            className="max-h-80 w-full object-contain"
                                                        />
                                                    </div>
                                                )}

                                                {selectedCount > 0 ? (
                                                    <p className="whitespace-pre-wrap text-sm leading-6 text-[var(--color-ink)]">
                                                        {previewText}
                                                    </p>
                                                ) : (
                                                    <p className="text-[12px] text-[var(--color-ink-faint)]">
                                                        Selecciona uno o más contactos para visualizar el mensaje.
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="rounded-lg border border-dashed border-[var(--color-line)] p-6 text-center">
                                    <p className="text-[12px] text-[var(--color-ink-faint)]">
                                        Selecciona una plantilla para comenzar.
                                    </p>
                                </div>
                            )}

                            {selectedTemplate && (
                            <div className="order-4 mt-2 rounded-xl border border-[var(--color-line)] bg-gray-50 p-4">
                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div
                                        aria-live="polite"
                                        className="flex flex-col gap-2 rounded-lg border border-[var(--color-line)] bg-slate-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <p className="text-sm font-bold text-[var(--color-primary)]">
                                            {selectedCount.toLocaleString('es-CO')}{' '}
                                            {selectedCount === 1 ? 'seleccionado' : 'seleccionados'}
                                        </p>

                                        <p className="text-sm font-semibold text-[var(--color-ink-soft)]">
                                            Costo aproximado: {formatAnalyticsCurrency(estimatedSendCost)}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => prepareSending()}
                                        disabled={!canSend}
                                        className={`min-h-[44px] w-fit rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-[15px] font-extrabold text-[var(--color-primary-dark)] transition ${
                                            !canSend
                                                ? 'cursor-not-allowed opacity-50'
                                                : 'hover:brightness-95'
                                        }`}
                                    >
                                        {isSending
                                            ? 'Preparando envío...'
                                            : isTrackingActive
                                                ? 'Envío en progreso...'
                                                : 'Enviar'}
                                    </button>
                                </div>

                                {sendMessage && (
                                    <p className="mt-2 text-[11px] font-medium text-green-600">
                                        {sendMessage}
                                    </p>
                                )}

                                {sendError && (
                                    <p className="mt-2 text-[11px] font-medium text-red-600">
                                        {sendError}
                                    </p>
                                )}
                            </div>
                            )}
                        </div>

                        {/* Se conserva el historial de cumpleaños. */}
                        {isBirthdayTemplate && birthdayMode === 'history' && (
                            <div className="mt-6 space-y-5 rounded-xl border border-[var(--color-line)] bg-gray-50/70 p-4 lg:p-5">
                                <div>
                                    <h3 className="text-[17px] font-extrabold text-[var(--color-ink)]">
                                        Historial de envíos de cumpleaños
                                    </h3>
                                    <p className="mt-1 text-[14px] text-[var(--color-ink-soft)]">
                                        Consulta los envíos registrados para una fecha.
                                    </p>
                                </div>

                                <div className="rounded-xl border border-[var(--color-line)] bg-white p-4">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                                    <div className="w-full sm:max-w-sm">
                                        <label
                                            htmlFor="birthday-history-date"
                                            className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                        >
                                            Fecha de cumpleaños
                                        </label>
                                        <input
                                            id="birthday-history-date"
                                            type="date"
                                            value={birthdayHistoryDate}
                                            onChange={(event) => {
                                                setBirthdayHistoryDate(event.target.value);
                                                setBirthdayHistory(null);
                                                setBirthdayHistoryError('');
                                            }}
                                            className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                        />
                                    </div>

                                    <button
                                        type="button"
                                        onClick={loadBirthdayHistory}
                                        disabled={birthdayHistoryLoading || !birthdayHistoryDate}
                                        className="min-h-[44px] rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {birthdayHistoryLoading ? 'Consultando...' : 'Consultar historial'}
                                    </button>
                                    </div>
                                </div>

                                {birthdayHistoryError && (
                                    <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-[11px] text-red-700">
                                        {birthdayHistoryError}
                                    </p>
                                )}

                                {birthdayHistory && (
                                    <>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label
                                                htmlFor="birthday-status-filter"
                                                className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                            >
                                                Filtrar por estado
                                            </label>
                                            <select
                                                id="birthday-status-filter"
                                                value={birthdayStatusFilter}
                                                onChange={(event) => setBirthdayStatusFilter(event.target.value)}
                                                className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                            >
                                                {STATUS_FILTERS.map((filter) => (
                                                    <option key={filter.value} value={filter.value}>
                                                        {filter.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                            {[
                                                { label: 'Enviados', value: getFilteredSummary(filteredBirthdayRecipients).enviado, style: 'bg-green-50 text-green-700' },
                                                { label: 'Leídos', value: getFilteredSummary(filteredBirthdayRecipients).leido, style: 'bg-blue-50 text-blue-700' },
                                                { label: 'Con error', value: getFilteredSummary(filteredBirthdayRecipients).error, style: 'bg-red-50 text-red-700' },
                                                { label: 'Pendientes', value: getFilteredSummary(filteredBirthdayRecipients).pendiente, style: 'bg-gray-100 text-gray-700' },
                                            ].map((item, index) => (
                                                <div
                                                    key={item.label}
                                                    className={`group relative min-w-0 rounded-xl border border-black/5 p-4 shadow-sm ${item.style}`}
                                                >
                                                    <p className="pr-5 text-[10px] font-bold uppercase tracking-wider">
                                                        {item.label}
                                                    </p>
                                                    <p className="mt-1 text-3xl font-extrabold tabular-nums">
                                                        {item.value}
                                                    </p>
                                                    <button
                                                        type="button"
                                                        aria-label={`Información sobre ${item.label}`}
                                                        aria-describedby={`whatsapp-birthday-stat-${index}-tooltip`}
                                                        className="absolute right-2 top-2 flex h-4 w-4 items-center justify-center rounded-full border border-current text-[10px] font-bold leading-none opacity-70 transition-opacity hover:opacity-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current"
                                                    >
                                                        !
                                                    </button>
                                                    <span
                                                        id={`whatsapp-birthday-stat-${index}-tooltip`}
                                                        role="tooltip"
                                                        className="invisible absolute right-0 top-full z-20 mt-2 w-48 rounded-md bg-gray-900 px-3 py-2 text-left text-xs font-normal normal-case leading-relaxed text-white opacity-0 shadow-lg transition-opacity group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100"
                                                    >
                                                        {WHATSAPP_STATUS_DESCRIPTIONS[item.label]}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>

                                        <div className="space-y-2">
                                            <div className="flex flex-col gap-3 rounded-xl border border-[var(--color-line)] bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-[var(--color-ink-soft)]">
                                                    <span>
                                                        Cumpleaños: <strong>{formatBirthDate(birthdayHistory.date)}</strong>
                                                    </span>
                                                    <span>
                                                        Envíos: <strong>{birthdayHistory.campaigns_count}</strong>
                                                    </span>
                                                    <span>
                                                        Destinatarios: <strong>{filteredBirthdayRecipients.length}</strong>
                                                    </span>
                                                </div>
                                                <HistoryExportActions
                                                    history={birthdayHistory}
                                                    recipients={filteredBirthdayRecipients}
                                                    statusFilter={birthdayStatusFilter}
                                                    type="cumpleanos"
                                                    exporting={historyExporting}
                                                    onExport={handleHistoryExport}
                                                />
                                            </div>
                                            {historyExportError && (
                                                <p role="alert" className="text-[11px] font-medium text-red-600">
                                                    {historyExportError}
                                                </p>
                                            )}
                                        </div>

                                        <div className="overflow-x-auto rounded-xl border border-[var(--color-line)]">
                                            <table className="w-full min-w-[760px] text-left">
                                                <thead>
                                                    <tr className="border-b border-[var(--color-line)] bg-gray-50">
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Destinatario
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Celular
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Fecha de nacimiento
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Fecha del envío
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Estado
                                                            </th>
                                                         <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Acciones
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {filteredBirthdayRecipients.length > 0 ? (
                                                        filteredBirthdayRecipients.map((recipient) => (
                                                            <tr
                                                                key={recipient.id}
                                                                className="border-b border-[var(--color-line)] transition-colors last:border-b-0 hover:bg-blue-50/50"
                                                            >
                                                                <td className="px-4 py-3">
                                                                    <p className="text-[14px] font-bold text-[var(--color-ink)]">
                                                                        {recipient.name}
                                                                    </p>
                                                                </td>
                                                                <td className="px-4 py-3 text-[11px] text-[var(--color-ink)]">
                                                                    {renderHistoryPhone(recipient, 'birthday')}
                                                                </td>
                                                                <td className="px-4 py-3 text-[11px] text-[var(--color-ink)]">
                                                                    {formatBirthDate(recipient.birth_date)}
                                                                </td>
                                                                <td className="px-4 py-3 text-[11px] text-[var(--color-ink)]">
                                                                    {formatBirthDate(recipient.campaign_date)}
                                                                </td>
                                                                <td className="px-4 py-3">
                                                                    <div className="space-y-1">
                                                                        <span
                                                                            className={`inline-flex items-center rounded-full px-2.5 py-1 text-[10px] font-semibold ${getStatusClass(recipient.status)}`}
                                                                        >
                                                                            {getStatusLabel(recipient.status)}
                                                                        </span>

                                                                        {normalizeStatus(recipient.status) === 'error' && (
                                                                            <p className="max-w-xs text-[10px] text-red-600">
                                                                                {recipient.error_reason || 'Sin detalle del error'}
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                </td>

                                                                <td className="px-4 py-3">
                                                                    {normalizeStatus(recipient.status) === 'error' && (
                                                                        <div className="flex flex-nowrap items-center gap-1">
                                                                            {hasUsableWhatsAppPhone(recipient.phone) && recipient.message_text && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientWhatsApp(recipient)}
                                                                                    title="Abrir WhatsApp"
                                                                                    aria-label="Abrir WhatsApp"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-green-700 hover:bg-green-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="currentColor">
                                                                                        <path fillRule="evenodd" d="M12.04 2C6.58 2 2.14 6.44 2.14 11.9c0 1.75.46 3.46 1.33 4.97L2 22l5.27-1.38a9.9 9.9 0 0 0 4.77 1.22h.01c5.46 0 9.9-4.44 9.9-9.9A9.86 9.86 0 0 0 12.04 2Zm0 18.16h-.01c-1.49 0-2.95-.4-4.22-1.16l-.3-.18-3.13.82.84-3.05-.2-.31a8.21 8.21 0 1 1 7.02 3.88Z" clipRule="evenodd" />
                                                                                        <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.173-1.289.173-1.413-.074-.124-.272-.198-.57-.347Z" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}

                                                                            {hasValidImageUrl(recipient.image_url) && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientImage(recipient.image_url)}
                                                                                    title="Ver imagen"
                                                                                    aria-label="Ver imagen"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-[var(--color-primary)] hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-primary)]"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                                                                        <rect width="18" height="18" x="3" y="3" rx="2" />
                                                                                        <circle cx="9" cy="9" r="2" />
                                                                                        <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        ))
                                                    ) : (
                                                        <tr>
                                                            <td
                                                                colSpan={6}
                                                                className="px-4 py-8 text-center text-[11px] text-[var(--color-ink-faint)]"
                                                            >
                                                                No hay destinatarios registrados para esta fecha.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                                                {/* Consulta de cumpleaños por rango */}
                        {isBirthdayTemplate && birthdayMode === 'history' && (
                            <div className="mt-6 space-y-5 rounded-xl border border-[var(--color-line)] bg-gray-50/70 p-4 lg:p-5">
                                <div>
                                    <h3 className="text-[17px] font-extrabold text-[var(--color-ink)]">
                                        Consulta de cumpleaños por rango
                                    </h3>
                                    <p className="mt-1 text-[12px] text-[var(--color-ink-soft)]">
                                        Consulta los cumpleaños de las personas entre dos fechas (máximo 92 días).
                                    </p>
                                </div>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                                    <div>
                                        <label
                                            htmlFor="birthday-range-from"
                                            className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                        >
                                            Desde
                                        </label>
                                        <input
                                            id="birthday-range-from"
                                            type="date"
                                            value={birthdayRangeFrom}
                                            disabled={birthdayRangeLoading}
                                            onChange={(event) => {
                                                setBirthdayRangeFrom(event.target.value);
                                                setBirthdayRangeResults(null);
                                                setBirthdayRangeError('');
                                                setBirthdayRangeExportError('');
                                            }}
                                            className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                        />
                                    </div>

                                    <div>
                                        <label
                                            htmlFor="birthday-range-to"
                                            className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                        >
                                            Hasta
                                        </label>
                                        <input
                                            id="birthday-range-to"
                                            type="date"
                                            value={birthdayRangeTo}
                                            disabled={birthdayRangeLoading}
                                            onChange={(event) => {
                                                setBirthdayRangeTo(event.target.value);
                                                setBirthdayRangeResults(null);
                                                setBirthdayRangeError('');
                                                setBirthdayRangeExportError('');
                                            }}
                                            min={birthdayRangeFrom || undefined}
                                            max={birthdayRangeMaxTo(birthdayRangeFrom)}
                                            className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                        />
                                    </div>

                                    <button
                                        type="button"
                                        onClick={loadBirthdayRange}
                                        disabled={
                                            birthdayRangeLoading ||
                                            !birthdayRangeFrom ||
                                            !birthdayRangeTo ||
                                            Boolean(validateBirthdayRange(birthdayRangeFrom, birthdayRangeTo))
                                        }
                                        className="min-h-[44px] rounded-lg bg-[var(--color-primary)] px-5 py-2.5 text-[13px] font-bold text-white transition-opacity hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {birthdayRangeLoading ? 'Consultando...' : 'Consultar'}
                                    </button>
                                </div>

                                {(birthdayRangeError
                                    || (birthdayRangeFrom && birthdayRangeTo
                                        ? validateBirthdayRange(birthdayRangeFrom, birthdayRangeTo)
                                        : '')) && (
                                    <p role="alert" className="text-[12px] font-medium text-red-600">
                                        {birthdayRangeError
                                            || validateBirthdayRange(birthdayRangeFrom, birthdayRangeTo)}
                                    </p>
                                )}

                                {birthdayRangeResults && (
                                    <div className="space-y-4">
                                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                            {[
                                                {
                                                    label: 'Total de cumpleaños',
                                                    value: birthdayRangeResults.total,
                                                },
                                                {
                                                    label: 'Con registro de envío',
                                                    value: birthdayRangeResults.with_whatsapp_record,
                                                },
                                                {
                                                    label: 'Sin registro de envío',
                                                    value: birthdayRangeResults.without_whatsapp_record,
                                                },
                                            ].map((item) => (
                                                <div
                                                    key={item.label}
                                                    className="rounded-xl border border-[var(--color-line)] bg-white p-4"
                                                >
                                                    <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                        {item.label}
                                                    </p>
                                                    <p className="mt-1 text-2xl font-extrabold tabular-nums text-[var(--color-ink)]">
                                                        {item.value ?? 0}
                                                    </p>
                                                </div>
                                            ))}
                                        </div>

                                        {birthdayRangeResults.truncated && (
                                            <p
                                                role="status"
                                                className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-[12px] font-semibold text-amber-800"
                                            >
                                                Hay {birthdayRangeResults.total} cumpleaños en el rango y solo se muestran
                                                los primeros {birthdayRangeResults.shown ?? birthdayRangeResults.recipients?.length ?? 0}.
                                                Acorta el rango para ver el resto. Los conteos de registro de envío
                                                corresponden a los que se muestran.
                                            </p>
                                        )}

                                        <div className="space-y-2">
                                            <div className="flex flex-col gap-3 rounded-xl border border-[var(--color-line)] bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                                <p className="text-[12px] text-[var(--color-ink-soft)]">
                                                    Resultados: <strong>{birthdayRangeResults.total ?? 0}</strong>
                                                </p>

                                                <HistoryExportActions
                                                    history={birthdayRangeResults}
                                                    recipients={birthdayRangeResults.recipients ?? []}
                                                    statusFilter="todos"
                                                    type="cumpleanos-rango"
                                                    exporting={birthdayRangeExporting}
                                                    onExport={handleBirthdayRangeExport}
                                                    disabled={
                                                        birthdayRangeLoading ||
                                                        !(birthdayRangeResults.recipients?.length > 0)
                                                    }
                                                />
                                            </div>

                                            {birthdayRangeExportError && (
                                                <p role="alert" className="text-[11px] font-medium text-red-600">
                                                    {birthdayRangeExportError}
                                                </p>
                                            )}
                                        </div>

                                        <div className="overflow-x-auto rounded-xl border border-[var(--color-line)] bg-white">
                                            <table className="w-full min-w-[1250px] text-left">
                                                <thead>
                                                    <tr className="border-b border-[var(--color-line)] bg-gray-50">
                                                        {[
                                                            'Nombre',
                                                            'Tipo',
                                                            'Cargo',
                                                            'Partido',
                                                            'Municipio',
                                                            'Celular',
                                                            'Fecha de nacimiento',
                                                            'Fecha de cumpleaños',
                                                            'Registro de WhatsApp',
                                                        ].map((heading) => (
                                                            <th
                                                                key={heading}
                                                                className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]"
                                                            >
                                                                {heading}
                                                            </th>
                                                        ))}
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {birthdayRangeResults.recipients?.length > 0 ? (
                                                        birthdayRangeResults.recipients.map((recipient) => (
                                                            <tr
                                                                key={recipient.id}
                                                                className="border-b border-[var(--color-line)] last:border-b-0"
                                                            >
                                                                <td className="px-4 py-3 text-[13px] font-semibold text-[var(--color-ink)]">
                                                                    {recipient.name}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.tipo || '—'}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.cargo || '—'}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.partido || '—'}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.municipio || '—'}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.phone || 'Sin celular registrado'}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {formatBirthDate(recipient.birth_date)}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {formatBirthDate(recipient.birthday_date)}
                                                                </td>
                                                                <td className="px-4 py-3 text-[13px] text-[var(--color-ink)]">
                                                                    {recipient.whatsapp_record
                                                                        ? 'Con registro de envío'
                                                                        : 'Sin registro de envío'}
                                                                </td>
                                                            </tr>
                                                        ))
                                                    ) : (
                                                        <tr>
                                                            <td
                                                                colSpan={9}
                                                                className="px-4 py-8 text-center text-[12px] text-[var(--color-ink-faint)]"
                                                            >
                                                                No se encontraron cumpleaños en el rango consultado.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                        {/* Historial de eventos */}
                        {isEventTemplate && eventMode === 'history' && (
                            <div className="mt-6 space-y-5 rounded-xl border border-[var(--color-line)] bg-gray-50/70 p-4 lg:p-5">
                                <div>
                                    <h3 className="text-[17px] font-extrabold text-[var(--color-ink)]">
                                        Historial de envíos de eventos
                                    </h3>
                                    <p className="mt-1 text-[14px] text-[var(--color-ink-soft)]">
                                        Consulta los envíos registrados para una fecha.
                                    </p>
                                </div>

                                {/* Fecha de consulta */}
                                <div className="rounded-xl border border-[var(--color-line)] bg-white p-4">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                                    <div className="w-full sm:max-w-sm">
                                        <label
                                            htmlFor="event-history-date"
                                            className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                        >
                                            Fecha del envío
                                        </label>
                                        <input
                                            id="event-history-date"
                                            type="date"
                                            value={eventHistoryDate}
                                            onChange={(event) => {
                                                setEventHistoryDate(event.target.value);
                                                setEventHistory(null);
                                                setEventHistoryError('');
                                            }}
                                            className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                        />
                                    </div>

                                    <button
                                        type="button"
                                        onClick={loadEventHistory}
                                        disabled={eventHistoryLoading || !eventHistoryDate}
                                        className="min-h-[44px] rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {eventHistoryLoading ? 'Consultando...' : 'Consultar historial'}
                                    </button>
                                    </div>
                                </div>

                                {eventHistoryError && (
                                    <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-[11px] text-red-700">
                                        {eventHistoryError}
                                    </p>
                                )}

                                {eventHistory && (
                                    <>
                                        <div className="grid grid-cols-1 gap-3 rounded-xl border border-[var(--color-line)] bg-white p-4 sm:grid-cols-2">
                                            <div>
                                                <label
                                                    htmlFor="event-status-filter"
                                                    className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                                >
                                                    Filtrar por estado
                                                </label>
                                                <select
                                                    id="event-status-filter"
                                                    value={eventStatusFilter}
                                                    onChange={(event) => setEventStatusFilter(event.target.value)}
                                                    className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                                >
                                                    {STATUS_FILTERS.map((filter) => (
                                                        <option key={filter.value} value={filter.value}>
                                                            {filter.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                        </div>
                                        {/* Resumen */}
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                            {[
                                                {
                                                    label: 'Enviados',
                                                    value: getFilteredSummary(filteredEventRecipients).enviado,
                                                    style: 'bg-green-50 text-green-700',
                                                },
                                                {
                                                    label: 'Leídos',
                                                    value: getFilteredSummary(filteredEventRecipients).leido,
                                                    style: 'bg-blue-50 text-blue-700',
                                                },
                                                {
                                                    label: 'Con error',
                                                    value: getFilteredSummary(filteredEventRecipients).error,
                                                    style: 'bg-red-50 text-red-700',
                                                },
                                                {
                                                    label: 'Pendientes',
                                                    value: getFilteredSummary(filteredEventRecipients).pendiente,
                                                    style: 'bg-gray-100 text-gray-700',
                                                },
                                            ].map((item, index) => (
                                                <div
                                                    key={item.label}
                                                    className={`group relative min-w-0 rounded-xl border border-black/5 p-4 shadow-sm ${item.style}`}
                                                >
                                                    <p className="pr-5 text-[10px] font-bold uppercase tracking-wider">
                                                        {item.label}
                                                    </p>
                                                    <p className="mt-1 text-3xl font-extrabold tabular-nums">
                                                        {item.value}
                                                    </p>
                                                    <button
                                                        type="button"
                                                        aria-label={`Información sobre ${item.label}`}
                                                        aria-describedby={`whatsapp-event-stat-${index}-tooltip`}
                                                        className="absolute right-2 top-2 flex h-4 w-4 items-center justify-center rounded-full border border-current text-[10px] font-bold leading-none opacity-70 transition-opacity hover:opacity-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current"
                                                    >
                                                        !
                                                    </button>
                                                    <span
                                                        id={`whatsapp-event-stat-${index}-tooltip`}
                                                        role="tooltip"
                                                        className="invisible absolute right-0 top-full z-20 mt-2 w-48 rounded-md bg-gray-900 px-3 py-2 text-left text-xs font-normal normal-case leading-relaxed text-white opacity-0 shadow-lg transition-opacity group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100"
                                                    >
                                                        {WHATSAPP_STATUS_DESCRIPTIONS[item.label]}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>

                                        {/* Información de la consulta */}
                                        <div className="space-y-2">
                                            <div className="flex flex-col gap-3 rounded-xl border border-[var(--color-line)] bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-[var(--color-ink-soft)]">
                                                    <span>
                                                        Fecha: <strong>{formatBirthDate(eventHistory.date)}</strong>
                                                    </span>
                                                    <span>
                                                        Envíos: <strong>{eventHistory.campaigns_count}</strong>
                                                    </span>
                                                    <span>
                                                        Destinatarios: <strong>{filteredEventRecipients.length}</strong>
                                                    </span>
                                                </div>
                                                <HistoryExportActions
                                                    history={eventHistory}
                                                    recipients={filteredEventRecipients}
                                                    statusFilter={eventStatusFilter}
                                                    type="eventos"
                                                    exporting={historyExporting}
                                                    onExport={handleHistoryExport}
                                                />
                                            </div>
                                            {historyExportError && (
                                                <p role="alert" className="text-[11px] font-medium text-red-600">
                                                    {historyExportError}
                                                </p>
                                            )}
                                        </div>

                                        {/* Tabla */}
                                        <div className="overflow-x-auto rounded-xl border border-[var(--color-line)]">
                                            <table className="w-full min-w-[560px] text-left">
                                                <thead>
                                                    <tr className="border-b border-[var(--color-line)] bg-gray-50">
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Destinatario
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Celular
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Estado
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Acciones
                                                        </th>
                                                    </tr>
                                                </thead>

                                                <tbody>
                                                    {filteredEventRecipients.length > 0 ? (
                                                        filteredEventRecipients.map((recipient) => (
                                                            <tr
                                                                key={recipient.id}
                                                                className="border-b border-[var(--color-line)] transition-colors last:border-b-0 hover:bg-blue-50/50"
                                                            >
                                                                <td className="px-4 py-3">
                                                                    <p className="text-[14px] font-bold text-[var(--color-ink)]">
                                                                        {recipient.name}
                                                                    </p>
                                                                </td>

                                                                <td className="px-4 py-3 text-[11px] text-[var(--color-ink)]">
                                                                    {renderHistoryPhone(recipient, 'event')}
                                                                </td>


                                                                {/* Estado */}
                                                                <td className="px-4 py-3">
                                                                    <div className="space-y-1">
                                                                        <span
                                                                            className={`inline-flex items-center rounded-full px-2.5 py-1 text-[10px] font-semibold ${getStatusClass(recipient.status)}`}
                                                                        >
                                                                            {getStatusLabel(recipient.status)}
                                                                        </span>

                                                                        {normalizeStatus(recipient.status) === 'error' && (
                                                                            <p className="max-w-xs text-[10px] text-red-600">
                                                                                {recipient.error_reason || 'Sin detalle del error'}
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                </td>

                                                                {/* Acciones */}
                                                                <td className="px-4 py-3">
                                                                    {normalizeStatus(recipient.status) === 'error' && (
                                                                        <div className="flex flex-nowrap items-center gap-1">
                                                                            {hasUsableWhatsAppPhone(recipient.phone) && recipient.message_text && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientWhatsApp(recipient)}
                                                                                    title="Abrir WhatsApp"
                                                                                    aria-label="Abrir WhatsApp"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-green-700 hover:bg-green-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="currentColor">
                                                                                        <path fillRule="evenodd" d="M12.04 2C6.58 2 2.14 6.44 2.14 11.9c0 1.75.46 3.46 1.33 4.97L2 22l5.27-1.38a9.9 9.9 0 0 0 4.77 1.22h.01c5.46 0 9.9-4.44 9.9-9.9A9.86 9.86 0 0 0 12.04 2Zm0 18.16h-.01c-1.49 0-2.95-.4-4.22-1.16l-.3-.18-3.13.82.84-3.05-.2-.31a8.21 8.21 0 1 1 7.02 3.88Z" clipRule="evenodd" />
                                                                                        <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.173-1.289.173-1.413-.074-.124-.272-.198-.57-.347Z" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}

                                                                            {hasValidImageUrl(recipient.image_url) && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientImage(recipient.image_url)}
                                                                                    title="Ver imagen"
                                                                                    aria-label="Ver imagen"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-[var(--color-primary)] hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-primary)]"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                                                                        <rect width="18" height="18" x="3" y="3" rx="2" />
                                                                                        <circle cx="9" cy="9" r="2" />
                                                                                        <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        ))
                                                    ) : (
                                                        <tr>
                                                            <td
                                                                colSpan={4}
                                                                className="px-4 py-8 text-center text-[11px] text-[var(--color-ink-faint)]"
                                                            >
                                                                No hay destinatarios registrados para esta fecha.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                        {/* Historial de Navidad */}
                        {isChristmasTemplate && christmasMode === 'history' && (
                            <div className="mt-6 space-y-5 rounded-xl border border-[var(--color-line)] bg-gray-50/70 p-4 lg:p-5">
                                <div>
                                    <h3 className="text-[17px] font-extrabold text-[var(--color-ink)]">
                                        Historial de envíos de Navidad
                                    </h3>
                                    <p className="mt-1 text-[14px] text-[var(--color-ink-soft)]">
                                        Consulta los envíos registrados para una fecha.
                                    </p>
                                </div>

                                {/* Fecha de consulta */}
                                <div className="rounded-xl border border-[var(--color-line)] bg-white p-4">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                                    <div className="w-full sm:max-w-sm">
                                        <label
                                            htmlFor="christmas-history-date"
                                            className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                        >
                                            Fecha del envío
                                        </label>
                                        <input
                                            id="christmas-history-date"
                                            type="date"
                                            value={christmasHistoryDate}
                                            onChange={(event) => {
                                                setChristmasHistoryDate(event.target.value);
                                                setChristmasHistory(null);
                                                setChristmasHistoryError('');
                                            }}
                                            className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                        />
                                    </div>

                                    <button
                                        type="button"
                                        onClick={loadChristmasHistory}
                                        disabled={christmasHistoryLoading || !christmasHistoryDate}
                                        className="min-h-[44px] rounded-xl bg-[var(--color-accent)] px-5 py-2.5 text-[14px] font-extrabold text-[var(--color-primary-dark)] transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {christmasHistoryLoading ? 'Consultando...' : 'Consultar historial'}
                                    </button>
                                    </div>
                                </div>

                                {christmasHistoryError && (
                                    <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-[11px] text-red-700">
                                        {christmasHistoryError}
                                    </p>
                                )}

                                {christmasHistory && (
                                    <>
                                        <div className="grid grid-cols-1 gap-3 rounded-xl border border-[var(--color-line)] bg-white p-4 sm:grid-cols-2">
                                            <div>
                                                <label
                                                    htmlFor="christmas-status-filter"
                                                    className="mb-1 block text-[13px] font-bold text-[var(--color-ink-soft)]"
                                                >
                                                    Filtrar por estado
                                                </label>
                                                <select
                                                    id="christmas-status-filter"
                                                    value={christmasStatusFilter}
                                                    onChange={(event) => setChristmasStatusFilter(event.target.value)}
                                                    className="min-h-[44px] w-full rounded-lg border border-[var(--color-line-strong)] bg-white px-3 py-2.5 text-[15px] text-[var(--color-ink)]"
                                                >
                                                    {STATUS_FILTERS.map((filter) => (
                                                        <option key={filter.value} value={filter.value}>
                                                            {filter.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                        </div>
                                        {/* Resumen */}
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                            {[
                                                {
                                                    label: 'Enviados',
                                                    value: getFilteredSummary(filteredChristmasRecipients).enviado,
                                                    style: 'bg-green-50 text-green-700',
                                                },
                                                {
                                                    label: 'Leídos',
                                                    value: getFilteredSummary(filteredChristmasRecipients).leido,
                                                    style: 'bg-blue-50 text-blue-700',
                                                },
                                                {
                                                    label: 'Con error',
                                                    value: getFilteredSummary(filteredChristmasRecipients).error,
                                                    style: 'bg-red-50 text-red-700',
                                                },
                                                {
                                                    label: 'Pendientes',
                                                    value: getFilteredSummary(filteredChristmasRecipients).pendiente,
                                                    style: 'bg-gray-100 text-gray-700',
                                                },
                                            ].map((item, index) => (
                                                <div
                                                    key={item.label}
                                                    className={`group relative min-w-0 rounded-xl border border-black/5 p-4 shadow-sm ${item.style}`}
                                                >
                                                    <p className="pr-5 text-[10px] font-bold uppercase tracking-wider">
                                                        {item.label}
                                                    </p>
                                                    <p className="mt-1 text-3xl font-extrabold tabular-nums">
                                                        {item.value}
                                                    </p>
                                                    <button
                                                        type="button"
                                                        aria-label={`Información sobre ${item.label}`}
                                                        aria-describedby={`whatsapp-christmas-stat-${index}-tooltip`}
                                                        className="absolute right-2 top-2 flex h-4 w-4 items-center justify-center rounded-full border border-current text-[10px] font-bold leading-none opacity-70 transition-opacity hover:opacity-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current"
                                                    >
                                                        !
                                                    </button>
                                                    <span
                                                        id={`whatsapp-christmas-stat-${index}-tooltip`}
                                                        role="tooltip"
                                                        className="invisible absolute right-0 top-full z-20 mt-2 w-48 rounded-md bg-gray-900 px-3 py-2 text-left text-xs font-normal normal-case leading-relaxed text-white opacity-0 shadow-lg transition-opacity group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100"
                                                    >
                                                        {WHATSAPP_STATUS_DESCRIPTIONS[item.label]}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>

                                        {/* Información de la consulta */}
                                        <div className="space-y-2">
                                            <div className="flex flex-col gap-3 rounded-xl border border-[var(--color-line)] bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-[var(--color-ink-soft)]">
                                                    <span>
                                                        Fecha: <strong>{formatBirthDate(christmasHistory.date)}</strong>
                                                    </span>
                                                    <span>
                                                        Envíos: <strong>{christmasHistory.campaigns_count}</strong>
                                                    </span>
                                                    <span>
                                                        Destinatarios: <strong>{filteredChristmasRecipients.length}</strong>
                                                    </span>
                                                </div>
                                                <HistoryExportActions
                                                    history={christmasHistory}
                                                    recipients={filteredChristmasRecipients}
                                                    statusFilter={christmasStatusFilter}
                                                    type="navidad"
                                                    exporting={historyExporting}
                                                    onExport={handleHistoryExport}
                                                />
                                            </div>
                                            {christmasHistory.truncated && (
                                                <p role="status" className="text-[11px] font-medium text-amber-700">
                                                    Se muestran los primeros {christmasHistory.recipients.length} de {christmasHistory.recipients_count} destinatarios.
                                                </p>
                                            )}
                                            {historyExportError && (
                                                <p role="alert" className="text-[11px] font-medium text-red-600">
                                                    {historyExportError}
                                                </p>
                                            )}
                                        </div>

                                        {/* Tabla */}
                                        <div className="overflow-x-auto rounded-xl border border-[var(--color-line)]">
                                            <table className="w-full min-w-[560px] text-left">
                                                <thead>
                                                    <tr className="border-b border-[var(--color-line)] bg-gray-50">
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Destinatario
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Celular
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Estado
                                                        </th>
                                                        <th className="px-4 py-3 text-[12px] font-bold uppercase tracking-wider text-[var(--color-ink-soft)]">
                                                            Acciones
                                                        </th>
                                                    </tr>
                                                </thead>

                                                <tbody>
                                                    {filteredChristmasRecipients.length > 0 ? (
                                                        filteredChristmasRecipients.map((recipient) => (
                                                            <tr
                                                                key={recipient.id}
                                                                className="border-b border-[var(--color-line)] transition-colors last:border-b-0 hover:bg-blue-50/50"
                                                            >
                                                                <td className="px-4 py-3">
                                                                    <p className="text-[14px] font-bold text-[var(--color-ink)]">
                                                                        {recipient.name}
                                                                    </p>
                                                                </td>

                                                                <td className="px-4 py-3 text-[11px] text-[var(--color-ink)]">
                                                                    {renderHistoryPhone(recipient, 'christmas')}
                                                                </td>


                                                                {/* Estado */}
                                                                <td className="px-4 py-3">
                                                                    <div className="space-y-1">
                                                                        <span
                                                                            className={`inline-flex items-center rounded-full px-2.5 py-1 text-[10px] font-semibold ${getStatusClass(recipient.status)}`}
                                                                        >
                                                                            {getStatusLabel(recipient.status)}
                                                                        </span>

                                                                        {normalizeStatus(recipient.status) === 'error' && (
                                                                            <p className="max-w-xs text-[10px] text-red-600">
                                                                                {recipient.error_reason || 'Sin detalle del error'}
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                </td>

                                                                {/* Acciones */}
                                                                <td className="px-4 py-3">
                                                                    {normalizeStatus(recipient.status) === 'error' && (
                                                                        <div className="flex flex-nowrap items-center gap-1">
                                                                            {hasUsableWhatsAppPhone(recipient.phone) && recipient.message_text && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientWhatsApp(recipient)}
                                                                                    title="Abrir WhatsApp"
                                                                                    aria-label="Abrir WhatsApp"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-green-700 hover:bg-green-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="currentColor">
                                                                                        <path fillRule="evenodd" d="M12.04 2C6.58 2 2.14 6.44 2.14 11.9c0 1.75.46 3.46 1.33 4.97L2 22l5.27-1.38a9.9 9.9 0 0 0 4.77 1.22h.01c5.46 0 9.9-4.44 9.9-9.9A9.86 9.86 0 0 0 12.04 2Zm0 18.16h-.01c-1.49 0-2.95-.4-4.22-1.16l-.3-.18-3.13.82.84-3.05-.2-.31a8.21 8.21 0 1 1 7.02 3.88Z" clipRule="evenodd" />
                                                                                        <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.173-1.289.173-1.413-.074-.124-.272-.198-.57-.347Z" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}

                                                                            {hasValidImageUrl(recipient.image_url) && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => openRecipientImage(recipient.image_url)}
                                                                                    title="Ver imagen"
                                                                                    aria-label="Ver imagen"
                                                                                    className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-[var(--color-primary)] hover:bg-gray-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-primary)]"
                                                                                >
                                                                                    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                                                                        <rect width="18" height="18" x="3" y="3" rx="2" />
                                                                                        <circle cx="9" cy="9" r="2" />
                                                                                        <path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21" />
                                                                                    </svg>
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        ))
                                                    ) : (
                                                        <tr>
                                                            <td
                                                                colSpan={4}
                                                                className="px-4 py-8 text-center text-[11px] text-[var(--color-ink-faint)]"
                                                            >
                                                                No hay destinatarios registrados para esta fecha.
                                                            </td>
                                                        </tr>
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {repeatQuestion && (
                <ConfirmDialog
                    title="Saludo de cumpleaños ya enviado"
                    message={repeatQuestion}
                    confirmLabel="Enviar de nuevo"
                    danger
                    onCancel={() => setRepeatQuestion('')}
                    onConfirm={() => {
                        setRepeatQuestion('');
                        prepareSending({ confirmRepeat: true });
                    }}
                />
            )}

            {canViewAnalytics && analyticsOpen && (
                <div
                    className="fixed inset-0 z-[100] flex items-center justify-center overflow-y-auto bg-black/60 p-4"
                    onMouseDown={(event) => {
                        if (event.target === event.currentTarget) {
                            setAnalyticsOpen(false);
                        }
                    }}
                >
                    <div
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="whatsapp-analytics-title"
                        className="my-auto w-full max-w-2xl rounded-xl bg-white shadow-2xl"
                    >
                        <div className="flex items-center justify-between border-b border-[var(--color-line)] px-6 py-5">
                            <div>
                                <h2
                                    id="whatsapp-analytics-title"
                                    className="text-lg font-bold text-[var(--color-ink)]"
                                >
                                    Analíticas de WhatsApp
                                </h2>
                                <p className="mt-1 text-[11px] text-[var(--color-ink-faint)]">
                                    Rendimiento general de la cuenta de WhatsApp.
                                </p>
                            </div>

                            <button
                                type="button"
                                onClick={() => setAnalyticsOpen(false)}
                                aria-label="Cerrar analíticas"
                                className="rounded-lg px-3 py-2 text-xl text-gray-500 hover:bg-gray-100 hover:text-gray-800"
                            >
                                ×
                            </button>
                        </div>

                        <div className="space-y-5 p-6">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label
                                        htmlFor="analytics-year"
                                        className="mb-1 block text-[11px] font-semibold text-[var(--color-ink)]"
                                    >
                                        Año
                                    </label>
                                    <select
                                        id="analytics-year"
                                        value={analyticsYear}
                                        onChange={(event) => {
                                            setAnalyticsYear(Number(event.target.value));
                                            setAnalyticsData(null);
                                        }}
                                        className="w-full rounded-lg border border-[var(--color-line)] bg-white px-3 py-2.5 text-sm text-[var(--color-ink)]"
                                    >
                                        {Array.from(
                                            { length: 5 },
                                            (_, index) => new Date().getFullYear() - 3 + index
                                        ).map((year) => (
                                            <option key={year} value={year}>
                                                {year}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label
                                        htmlFor="analytics-week"
                                        className="mb-1 block text-[11px] font-semibold text-[var(--color-ink)]"
                                    >
                                        Semana
                                    </label>
                                    <select
                                        id="analytics-week"
                                        value={analyticsWeek}
                                        onChange={(event) => {
                                            setAnalyticsWeek(Number(event.target.value));
                                            setAnalyticsData(null);
                                        }}
                                        className="w-full rounded-lg border border-[var(--color-line)] bg-white px-3 py-2.5 text-sm text-[var(--color-ink)]"
                                    >
                                        {Array.from(
                                            { length: 53 },
                                            (_, index) => index + 1
                                        ).map((week) => (
                                            <option key={week} value={week}>
                                                Semana {week}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            {analyticsLoading && (
                                <div className="py-10 text-center">
                                    <p className="text-sm text-[var(--color-ink-faint)]">
                                        Consultando analíticas...
                                    </p>
                                </div>
                            )}

                            {!analyticsLoading && analyticsError && (
                                <div className="rounded-lg border border-red-200 bg-red-50 p-4">
                                    <p className="text-sm font-semibold text-red-700">
                                        No fue posible cargar las analíticas
                                    </p>
                                    <p className="mt-1 text-[11px] text-red-600">
                                        {analyticsError}
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setAnalyticsData(null);
                                            setAnalyticsReloadKey((key) => key + 1);
                                        }}
                                        className="mt-3 text-[11px] font-semibold text-red-700 underline"
                                    >
                                        Reintentar
                                    </button>
                                </div>
                            )}

                            {!analyticsLoading && !analyticsError && analyticsData && (
                                <>
                                    <div className="rounded-lg bg-gray-50 px-4 py-3">
                                        <p className="text-[11px] text-[var(--color-ink-faint)]">
                                            Periodo consultado
                                        </p>
                                        <p className="mt-1 text-sm font-semibold text-[var(--color-ink)]">
                                            {analyticsData.start_date} al {analyticsData.end_date}
                                        </p>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 rounded-xl border border-[var(--color-line)] bg-white p-4 sm:grid-cols-2">
                                        <div className="rounded-lg border border-[var(--color-line)] p-4">
                                            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">
                                                Importe gastado
                                            </p>
                                            <p className="mt-2 text-2xl font-extrabold text-[var(--color-ink)]">
                                                {formatAnalyticsCurrency(analyticsData.spend, 2)}
                                            </p>
                                            <p className="mt-1 text-[10px] text-[var(--color-ink-faint)]">
                                                Dólares estadounidenses
                                            </p>
                                        </div>

                                        <div className="rounded-lg border border-[var(--color-line)] p-4">
                                            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">
                                                Costo por entregado
                                            </p>
                                            <p className="mt-2 text-2xl font-extrabold text-[var(--color-ink)]">
                                                {formatAnalyticsCurrency(
                                                    analyticsData.cost_per_delivered,
                                                    6
                                                )}
                                            </p>
                                            <p className="mt-1 text-[10px] text-[var(--color-ink-faint)]">
                                                Costo promedio por mensaje entregado
                                            </p>
                                        </div>

                                        <div className="rounded-lg border border-[var(--color-line)] p-4">
                                            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">
                                                Mensajes enviados
                                            </p>
                                            <p className="mt-2 text-2xl font-extrabold text-[var(--color-ink)]">
                                                {Number(analyticsData.sent ?? 0).toLocaleString('es-CO')}
                                            </p>
                                        </div>

                                        <div className="rounded-lg border border-[var(--color-line)] p-4">
                                            <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-ink-faint)]">
                                                Mensajes entregados
                                            </p>
                                            <p className="mt-2 text-2xl font-extrabold text-[var(--color-ink)]">
                                                {Number(analyticsData.delivered ?? 0).toLocaleString('es-CO')}
                                            </p>
                                        </div>
                                    </div>
                                </>
                            )}

                            <div className="flex justify-end border-t border-[var(--color-line)] pt-4">
                                <button
                                    type="button"
                                    onClick={() => setAnalyticsOpen(false)}
                                    className="rounded-lg bg-[var(--color-primary)] px-5 py-2.5 text-[11px] font-semibold text-white hover:opacity-90"
                                >
                                    Cerrar
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {historyFicha && (historyFicha.loading || historyFicha.error) && (
                <div className="fixed inset-0 z-[70] flex items-center justify-center bg-black/50 p-4">
                    <div className="w-full max-w-md rounded-xl bg-white p-6 shadow-2xl">
                        {historyFicha.loading ? (
                            <p role="status" className="text-center text-sm text-[var(--color-ink-soft)]">
                                Cargando ficha...
                            </p>
                        ) : (
                            <>
                                <p role="alert" className="text-sm text-red-700">{historyFicha.error}</p>
                                <button
                                    type="button"
                                    onClick={closeHistoryFicha}
                                    className="mt-4 rounded-lg border border-[var(--color-line)] px-4 py-2 text-sm font-semibold text-[var(--color-ink)]"
                                >
                                    Cerrar
                                </button>
                            </>
                        )}
                    </div>
                </div>
            )}

            {historyFicha?.component === 'votante' && !historyFicha.loading && !historyFicha.error && (
                <>
                    <button
                        type="button"
                        aria-label="Cerrar ficha"
                        className="fixed inset-0 z-[60] bg-black/50"
                        onClick={closeHistoryFicha}
                    />
                    <aside className="fixed inset-y-0 right-0 z-[61] w-full overflow-y-auto bg-white shadow-2xl md:w-[440px]">
                        <VotanteDetail
                            key={historyFicha.version || 0}
                            data={historyFicha.data}
                            loading={false}
                            creating={false}
                            onClose={closeHistoryFicha}
                            onSaved={onHistoryVotanteSaved}
                            onDeleted={closeHistoryFicha}
                            apiFetch={whatsappFichaApiFetch}
                            municipios={[]}
                            showToast={(message, type = 'success') => setHistoryFichaFeedback({
                                type: type === 'error' ? 'error' : 'success',
                                message,
                            })}
                        />
                    </aside>
                </>
            )}

            {historyFicha?.component === 'persona' && !historyFicha.loading && !historyFicha.error && (
                <PersonaPanel
                    personId={historyFicha.personId}
                    onClose={closeHistoryFicha}
                    onSaved={(_id, savedFields) => syncHistoryPhoneAfterSave(historyFicha, savedFields)}
                />
            )}

            {historyFichaFeedback && (
                <div
                    role={historyFichaFeedback.type === 'error' ? 'alert' : 'status'}
                    className={`fixed right-4 top-4 z-[80] flex max-w-lg items-start gap-3 rounded-lg border px-4 py-3 text-sm shadow-lg ${
                        historyFichaFeedback.type === 'error'
                            ? 'border-red-200 bg-red-50 text-red-800'
                            : 'border-green-200 bg-green-50 text-green-800'
                    }`}
                >
                    <span>{historyFichaFeedback.message}</span>
                    <button
                        type="button"
                        aria-label="Cerrar aviso"
                        onClick={() => setHistoryFichaFeedback(null)}
                        className="shrink-0 rounded p-0.5 hover:bg-black/5"
                    >
                        <XMarkIcon className="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>
            )}

        </AppLayout>
    );
}
