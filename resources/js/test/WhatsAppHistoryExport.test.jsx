import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import ExcelJS from 'exceljs';
import WhatsApp, {
    filterHistoryRecipients,
    getFilteredSummary,
} from '@/Pages/Admin/WhatsApp';
import { createHistoryExcelBlob } from '@/Pages/Admin/whatsappHistoryExcel';
import { createHistoryPdfBlob } from '@/Pages/Admin/whatsappHistoryPdf';
import {
    createHistoryReportRows,
    getHistoryReportColumns,
    getHistoryReportFilename,
} from '@/Pages/Admin/whatsappHistoryReportData';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { get: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));

const recipients = [
    { id: '1', name: 'Ana Pérez', phone: '3001112233', status: 'error', error_reason: 'Error: "plantilla"; inválida' },
    { id: '2', name: 'Luis Díaz', phone: '3002223344', status: 'enviado', error_reason: null },
];

const eventTemplate = {
    id: 8,
    name: 'Invitación',
    meta_name: 'invitacion_evento',
    body_text: 'Hola {{1}}, te invitamos a {{2}}',
    variables: [
        { position: 1, label: 'Nombre' },
        { position: 2, label: 'Evento' },
    ],
    filters: [],
};

const birthdayTemplate = {
    id: 7,
    name: 'Cumpleaños',
    meta_name: 'oscarfc',
    body_text: 'Feliz cumpleaños {{1}}',
    variables: [],
    filters: [],
};

const readBlob = (blob) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(new Uint8Array(reader.result));
    reader.onerror = reject;
    reader.readAsArrayBuffer(blob);
});

let originalFetch;
let originalCreateObjectURL;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    globalThis.fetch = originalFetch;
    if (originalCreateObjectURL) {
        Object.defineProperty(URL, 'createObjectURL', {
            configurable: true,
            value: originalCreateObjectURL,
        });
    } else {
        delete URL.createObjectURL;
    }
});

describe('resumen del historial de WhatsApp', () => {
    it('incluye los mensajes leídos en el total enviado sin alterar los demás indicadores', () => {
        const recipients = [
            ...Array.from({ length: 8 }, (_, index) => ({
                id: `sent-${index}`,
                status: 'enviando',
            })),
            ...Array.from({ length: 15 }, (_, index) => ({
                id: `delivered-${index}`,
                status: 'enviado',
            })),
            ...Array.from({ length: 114 }, (_, index) => ({
                id: `read-${index}`,
                status: 'leido',
            })),
            ...Array.from({ length: 57 }, (_, index) => ({
                id: `failed-${index}`,
                status: 'error',
            })),
            { id: 'pending-1', status: 'pendiente' },
        ];

        expect(getFilteredSummary(recipients)).toEqual({
            pendiente: 1,
            enviando: 8,
            enviado: 137,
            leido: 114,
            error: 57,
        });
    });
});

describe('vista previa de WhatsApp', () => {
    it('aparece después de destinatarios y se actualiza al seleccionar uno', () => {
        render(
            <WhatsApp
                contacts={{
                    data: [{
                        id: 'preview-contact',
                        name: 'Ana Pérez',
                        phone: '3001112233',
                        birth_date: '1988-04-15',
                    }],
                    current_page: 1,
                    last_page: 1,
                    per_page: 100,
                    total: 1,
                }}
                templates={[eventTemplate]}
                filters={{ template_id: eventTemplate.id }}
            />
        );

        const customization = screen.getByText('Personalización').parentElement.parentElement;
        const recipientsSection = screen.getByText('Destinatarios').parentElement;
        const previewSection = screen.getByText('Vista previa').parentElement.parentElement;
        const sendSection = screen.getByRole('button', { name: 'Enviar' }).parentElement.parentElement;

        expect(customization.className).toContain('order-1');
        expect(recipientsSection.className).toContain('order-3');
        expect(previewSection.className).toContain('order-4');
        expect(sendSection.className).toContain('order-4');
        expect(
            previewSection.compareDocumentPosition(sendSection) & Node.DOCUMENT_POSITION_FOLLOWING
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('checkbox', { name: 'Seleccionar a Ana Pérez' }));
        expect(previewSection).toHaveTextContent('Para: Ana Pérez');
        expect(previewSection).toHaveTextContent('Hola Ana Pérez, te invitamos a {{2}}');
    });
});

describe('acciones del historial de WhatsApp', () => {
    it.each([
        {
            history: 'cumpleaños',
            template: birthdayTemplate,
            modeButton: /Historial de envíos/,
            historyUrl: '/admin/whatsapp/birthdays/history',
        },
        {
            history: 'eventos',
            template: eventTemplate,
            modeButton: /Historial de eventos/,
            historyUrl: '/admin/whatsapp/events/history',
        },
    ])('muestra y conserva las acciones disponibles para fallidos en $history', async ({
        template,
        modeButton,
        historyUrl,
    }) => {
        const historyRecipients = [
            {
                id: 'failed-recipient',
                name: 'Ana Pérez',
                phone: '3001112233',
                status: 'error',
                message_text: 'Mensaje para reenviar',
                image_url: 'https://example.test/imagen.jpg',
            },
            {
                id: 'sent-recipient',
                name: 'Luis Díaz',
                phone: '3002223344',
                status: 'enviado',
                message_text: 'Mensaje enviado',
                image_url: 'https://example.test/enviada.jpg',
            },
            {
                id: 'failed-without-image',
                name: 'Carlos Ruiz',
                phone: '3003334455',
                status: 'error',
                message_text: 'Mensaje fallido sin imagen',
                image_url: null,
            },
            {
                id: 'failed-with-invalid-phone',
                name: 'Diana López',
                phone: '300 111',
                status: 'error',
                message_text: 'Mensaje para reenviar',
                image_url: 'https://example.test/imagen-diana.jpg',
            },
            {
                id: 'failed-without-phone-or-message',
                name: 'Eduardo Mora',
                phone: '',
                status: 'error',
                message_text: null,
                image_url: 'https://example.test/imagen-eduardo.jpg',
            },
            {
                id: 'failed-with-invalid-image-url',
                name: 'Fernanda Gil',
                phone: null,
                status: 'error',
                message_text: null,
                image_url: 'not-a-url',
            },
        ];
        originalFetch = globalThis.fetch;
        globalThis.fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            date: '2025-04-02',
            campaigns_count: 1,
            recipients_count: historyRecipients.length,
            recipients: historyRecipients,
        }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
        const openWindow = vi.spyOn(window, 'open').mockImplementation(() => null);

        render(
            <WhatsApp
                contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
                templates={[template]}
                filters={{ template_id: template.id }}
            />
        );

        fireEvent.click(screen.getByRole('button', { name: modeButton }));
        fireEvent.click(screen.getByRole('button', { name: 'Consultar historial' }));
        await screen.findByText('3001112233');
        expect(globalThis.fetch.mock.calls[0][0]).toContain(historyUrl);
        expect(screen.getByLabelText('Filtrar por estado')).toBeInTheDocument();
        expect(screen.queryByLabelText('Filtrar por teléfono')).not.toBeInTheDocument();
        expect(screen.queryByLabelText('Filtrar por motivo del error')).not.toBeInTheDocument();

        const rowFor = (name) => screen.getByText(name).closest('tr');
        const failedRow = rowFor('Ana Pérez');
        const sentRow = screen.getByText('3002223344').closest('tr');
        const failedWithoutImageRow = rowFor('Carlos Ruiz');
        const failedWithInvalidPhoneRow = rowFor('Diana López');
        const failedWithoutPhoneOrMessageRow = rowFor('Eduardo Mora');
        const failedWithInvalidImageUrlRow = rowFor('Fernanda Gil');
        const whatsappButton = within(failedRow).getByRole('button', { name: 'Abrir WhatsApp' });
        const imageButton = within(failedRow).getByRole('button', { name: 'Ver imagen' });

        expect(whatsappButton).toHaveAttribute('title', 'Abrir WhatsApp');
        expect(imageButton).toHaveAttribute('title', 'Ver imagen');
        expect(whatsappButton.textContent).toBe('');
        expect(imageButton.textContent).toBe('');
        expect(whatsappButton.parentElement.className).toContain('flex-nowrap');
        expect(within(sentRow).queryByRole('button', { name: 'Abrir WhatsApp' })).not.toBeInTheDocument();
        expect(within(sentRow).queryByRole('button', { name: 'Ver imagen' })).not.toBeInTheDocument();
        expect(within(failedWithoutImageRow).getByRole('button', { name: 'Abrir WhatsApp' }))
            .toBeInTheDocument();
        expect(within(failedWithoutImageRow).queryByRole('button', { name: 'Ver imagen' }))
            .not.toBeInTheDocument();
        expect(within(failedWithInvalidPhoneRow).queryByRole('button', { name: 'Abrir WhatsApp' }))
            .not.toBeInTheDocument();
        expect(within(failedWithInvalidPhoneRow).getByRole('button', { name: 'Ver imagen' }))
            .toBeInTheDocument();
        expect(within(failedWithoutPhoneOrMessageRow).queryByRole('button', { name: 'Abrir WhatsApp' }))
            .not.toBeInTheDocument();
        expect(within(failedWithoutPhoneOrMessageRow).getByRole('button', { name: 'Ver imagen' }))
            .toBeInTheDocument();
        expect(within(failedWithInvalidImageUrlRow).queryByRole('button', { name: 'Ver imagen' }))
            .not.toBeInTheDocument();

        fireEvent.click(whatsappButton);
        expect(openWindow).toHaveBeenLastCalledWith(
            'https://wa.me/573001112233?text=Mensaje%20para%20reenviar',
            '_blank',
            'noopener,noreferrer'
        );

        fireEvent.click(imageButton);
        expect(openWindow).toHaveBeenLastCalledWith(
            'https://example.test/imagen.jpg',
            '_blank',
            'noopener,noreferrer'
        );
    });

    it.each([
        {
            scenario: 'varias coincidencias',
            message: 'No se pudo actualizar el celular porque esta persona tiene varios contactos actuales con el mismo número registrado en el historial. Revisa sus contactos antes de realizar el cambio.',
        },
        {
            scenario: 'ninguna coincidencia',
            message: 'No se pudo actualizar el celular porque el número del historial no coincide con ninguno de los celulares actuales de esta persona. Revisa sus contactos antes de realizar el cambio.',
        },
        {
            scenario: 'registro ambiguo',
            message: 'No se pudo identificar de forma única el registro de esta persona. Se requiere una revisión manual.',
        },
    ])('muestra el mensaje de $scenario y permite reintentar o cancelar', async ({ message }) => {
        const historyRecipient = {
            id: 'conflict-recipient',
            name: 'Ana Pérez',
            phone: '3001112233',
            status: 'error',
            error_reason: 'Número no disponible',
            message_text: 'Mensaje de prueba',
            image_url: null,
        };
        const historyUrl = '/admin/whatsapp/events/history';
        const updateUrl = '/admin/whatsapp/history/recipients/conflict-recipient/phone';
        const json = (body, status = 200) => new Response(JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        });

        originalFetch = globalThis.fetch;
        globalThis.fetch = vi.fn((url, options = {}) => {
            if (url.startsWith(`${historyUrl}?`)) {
                return Promise.resolve(json({
                    date: '2025-04-02',
                    campaigns_count: 1,
                    recipients_count: 1,
                    recipients: [historyRecipient],
                }));
            }

            if (url === updateUrl && options.method === 'PATCH') {
                return Promise.resolve(json({ message }, 409));
            }

            return Promise.resolve(json({ message: 'Solicitud inesperada.' }, 501));
        });

        render(
            <WhatsApp
                contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
                templates={[eventTemplate]}
                filters={{ template_id: eventTemplate.id }}
            />
        );

        fireEvent.click(screen.getByRole('button', { name: /Historial de eventos/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Consultar historial' }));
        const oldPhone = await screen.findByText('3001112233');
        const row = oldPhone.closest('tr');

        fireEvent.click(within(row).getByRole('button', { name: 'Editar celular de Ana Pérez' }));
        const phoneInput = within(row).getByRole('textbox', { name: 'Celular de Ana Pérez' });
        fireEvent.change(phoneInput, { target: { value: '3012223344' } });
        fireEvent.click(within(row).getByRole('button', { name: 'Guardar celular de Ana Pérez' }));

        expect(await within(row).findByRole('alert')).toHaveTextContent(message);
        expect(phoneInput).toHaveValue('3012223344');
        expect(within(row).getByRole('button', { name: 'Guardar celular de Ana Pérez' }))
            .toBeEnabled();
        expect(globalThis.fetch).toHaveBeenLastCalledWith(updateUrl, expect.objectContaining({
            method: 'PATCH',
            body: JSON.stringify({ phone: '3012223344' }),
        }));

        const saveButton = within(row).getByRole('button', { name: 'Guardar celular de Ana Pérez' });
        fireEvent.click(saveButton);
        await waitFor(() => expect(saveButton).toBeEnabled());

        const patchRequests = globalThis.fetch.mock.calls.filter(
            ([url, options]) => url === updateUrl && options.method === 'PATCH'
        );
        expect(patchRequests).toHaveLength(2);
        expect(patchRequests[1][1]).toEqual(expect.objectContaining({
            method: 'PATCH',
            body: JSON.stringify({ phone: '3012223344' }),
        }));
        expect(within(row).getByRole('alert')).toHaveTextContent(message);

        fireEvent.click(within(row).getByRole('button', { name: 'Cancelar edición del celular de Ana Pérez' }));

        expect(within(row).getByText('3001112233')).toBeInTheDocument();
        expect(within(row).queryByRole('alert')).not.toBeInTheDocument();
    });
});

describe('exportación del historial de WhatsApp', () => {
    it('muestra la fecha de cumpleaños consultada y conserva la fecha del envío', async () => {
        const birthdayDate = '2026-12-07';
        originalFetch = globalThis.fetch;
        globalThis.fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            date: birthdayDate,
            campaigns_count: 1,
            recipients_count: 1,
            recipients: [{
                id: 21,
                name: 'Cumpleañera',
                phone: '3001112233',
                birth_date: '1985-12-07',
                campaign_date: '2026-12-08',
                status: 'enviado',
            }],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } }));

        render(
            <WhatsApp
                contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
                templates={[birthdayTemplate]}
                filters={{ template_id: birthdayTemplate.id }}
            />
        );

        fireEvent.click(within(screen.getByRole('group', { name: 'Modo de cumpleaños' }))
            .getByRole('button', { name: /Historial de envíos/ }));
        fireEvent.change(screen.getByLabelText('Fecha de cumpleaños'), {
            target: { value: birthdayDate },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Consultar historial' }));

        expect(await screen.findByText('Cumpleañera')).toBeInTheDocument();
        expect(screen.getByText('08/12/2026')).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Fecha del envío' })).toBeInTheDocument();
        expect(screen.getByText('Cumpleaños:').parentElement).toHaveTextContent('07/12/2026');
        expect(globalThis.fetch).toHaveBeenCalledWith(
            expect.stringContaining(`date=${birthdayDate}`),
            expect.any(Object)
        );
    });

    it('genera un Excel real y un PDF administrativo con los campos y estados originales', async () => {
        const errors = filterHistoryRecipients(recipients, 'error');
        const sent = filterHistoryRecipients(recipients, 'enviado');
        const history = { date: '2025-04-02', campaigns_count: 1 };

        expect(errors).toHaveLength(1);
        expect(sent).toHaveLength(1);
        expect(filterHistoryRecipients(recipients, 'todos')).toHaveLength(2);
        expect(getHistoryReportColumns('eventos').map(({ header }) => header)).toEqual([
            'Nombre del destinatario',
            'Número de celular',
            'Estado del envío',
            'Motivo del error',
            'Fecha',
        ]);
        expect(getHistoryReportColumns('cumpleanos').map(({ header }) => header)).toEqual([
            'Nombre del destinatario',
            'Número de celular',
            'Estado del envío',
            'Motivo del error',
            'Fecha de nacimiento',
            'Fecha del envío',
        ]);
        expect(createHistoryReportRows({ history, recipients: errors, type: 'eventos' }))
            .toEqual([{
                name: 'Ana Pérez',
                phone: '3001112233',
                status: 'error',
                date: new Date('2025-04-02T00:00:00.000Z'),
                errorReason: 'Error: "plantilla"; inválida',
            }]);
        expect(createHistoryReportRows({
            history,
            recipients: [{
                ...recipients[0],
                birth_date: '1988-04-15',
                campaign_date: '2025-04-08',
            }],
            type: 'cumpleanos',
        })[0]).toMatchObject({
            birthDate: new Date('1988-04-15T00:00:00.000Z'),
            campaignDate: new Date('2025-04-08T00:00:00.000Z'),
        });
        expect(getHistoryReportFilename('eventos', history.date, 'error', 'xlsx'))
            .toBe('historial-envios-eventos-2025-04-02-error.xlsx');
        expect(getHistoryReportFilename('eventos', history.date, 'todos', 'pdf'))
            .toBe('historial-envios-eventos-2025-04-02.pdf');

        const excel = await createHistoryExcelBlob({
            history,
            recipients: errors,
            type: 'eventos',
        });
        expect(excel.type).toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        expect([...new Uint8Array(await excel.arrayBuffer()).slice(0, 2)]).toEqual([0x50, 0x4b]);

        const workbook = new ExcelJS.Workbook();
        await workbook.xlsx.load(await excel.arrayBuffer());
        const worksheet = workbook.getWorksheet('Historial');
        expect(worksheet.getRow(1).values.slice(1)).toEqual([
            'Nombre del destinatario',
            'Número de celular',
            'Estado del envío',
            'Motivo del error',
            'Fecha',
        ]);
        expect(worksheet.getCell('A1').fill.fgColor.argb).toBe('FF183653');
        expect(worksheet.getRow(2).values.slice(1)).toEqual([
            'Ana Pérez',
            '3001112233',
            'error',
            'Error: "plantilla"; inválida',
            new Date('2025-04-02T00:00:00.000Z'),
        ]);
        expect(worksheet.getCell('E2').numFmt).toBe('dd/mm/yyyy');
        expect(worksheet.getCell('A2').fill.fgColor.argb).toBe('FFF2F6FA');
        expect(worksheet.views[0]).toMatchObject({ state: 'frozen', ySplit: 1 });
        expect(worksheet.getTable('HistorialWhatsApp')).toBeDefined();
        expect(worksheet.getCell('A1').font.bold).toBe(true);

        const birthdayExcel = await createHistoryExcelBlob({
            history,
            recipients: [{
                ...recipients[0],
                birth_date: '1988-04-15',
                campaign_date: '2025-04-08',
            }],
            type: 'cumpleanos',
        });
        const birthdayWorkbook = new ExcelJS.Workbook();
        await birthdayWorkbook.xlsx.load(await birthdayExcel.arrayBuffer());
        const birthdayWorksheet = birthdayWorkbook.getWorksheet('Historial');
        expect(birthdayWorksheet.getRow(1).values.slice(1)).toEqual([
            'Nombre del destinatario',
            'Número de celular',
            'Estado del envío',
            'Motivo del error',
            'Fecha de nacimiento',
            'Fecha del envío',
        ]);
        expect(birthdayWorksheet.getRow(2).values.slice(1)).toEqual([
            'Ana Pérez',
            '3001112233',
            'error',
            'Error: "plantilla"; inválida',
            new Date('1988-04-15T00:00:00.000Z'),
            new Date('2025-04-08T00:00:00.000Z'),
        ]);
        const birthdayPdf = createHistoryPdfBlob({
            history: { date: '2025-04-15', campaigns_count: 1 },
            recipients: [{
                ...recipients[0],
                birth_date: '1988-04-15',
                campaign_date: '2025-04-08',
            }],
            type: 'cumpleanos',
        });
        expect(birthdayPdf.type).toBe('application/pdf');
        expect(new TextDecoder().decode(await birthdayPdf.arrayBuffer()).startsWith('%PDF-')).toBe(true);

        const emptyExcel = await createHistoryExcelBlob({
            history,
            recipients: [],
            type: 'eventos',
        });
        const emptyWorkbook = new ExcelJS.Workbook();
        await emptyWorkbook.xlsx.load(await emptyExcel.arrayBuffer());
        expect(emptyWorkbook.getWorksheet('Historial').getCell('A2').value).toBeNull();

        const pdf = createHistoryPdfBlob({
            history,
            recipients: errors,
            type: 'eventos',
            reportDate: new Date('2025-04-03T12:00:00.000Z'),
        });
        expect(pdf.type).toBe('application/pdf');
        expect(new TextDecoder().decode(await pdf.arrayBuffer()).startsWith('%PDF-')).toBe(true);
    });

    it('descarga solo el estado visible y usa la fecha consultada sin otra petición', async () => {
        const requestedDate = '2025-04-02';
        originalFetch = globalThis.fetch;
        originalCreateObjectURL = URL.createObjectURL;
        const downloadedBlobs = [];
        const downloadedFilenames = [];
        const createObjectURL = vi.fn((blob) => {
            downloadedBlobs.push(blob);
            return `blob:history-report-${downloadedBlobs.length}`;
        });
        Object.defineProperty(URL, 'createObjectURL', {
            configurable: true,
            value: createObjectURL,
        });
        const anchorClick = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
            downloadedFilenames.push(this.download);
        });
        globalThis.fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            date: requestedDate,
            campaigns_count: 1,
            recipients_count: recipients.length,
            recipients,
        }), { status: 200, headers: { 'Content-Type': 'application/json' } }));

        render(
            <WhatsApp
                contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
                templates={[eventTemplate]}
                filters={{ template_id: eventTemplate.id }}
            />
        );

        const recipientSearch = screen.getByPlaceholderText('Buscar por nombre o teléfono...');
        const customization = screen.getByText('Personalización').parentElement.parentElement;
        const customizationFields = screen.getByText('Personalización').nextElementSibling;
        const previewSection = screen.getByText('Vista previa').parentElement.parentElement;
        const formLayout = recipientSearch.closest('div.contents').parentElement;
        expect(customization.className).toContain('order-1');
        expect(customizationFields.className).toContain('space-y-3');
        expect(customizationFields.className).not.toContain('grid-cols');
        expect(previewSection.className).toContain('rounded-lg border');
        expect(formLayout.className).toContain('flex-col');
        expect(formLayout.className).not.toContain('grid-cols');
        expect(screen.getAllByRole('columnheader')).toHaveLength(4);
        expect(screen.getByRole('columnheader', { name: 'Nombre' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Número celular' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Fecha de nacimiento' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Historial de eventos/ }));
        fireEvent.change(screen.getByLabelText('Fecha del envío'), {
            target: { value: requestedDate },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Consultar historial' }));
        await screen.findByText('3001112233');
        expect(screen.getByLabelText('Filtrar por estado')).toBeInTheDocument();
        expect(screen.queryByLabelText('Filtrar por teléfono')).not.toBeInTheDocument();
        expect(screen.queryByLabelText('Filtrar por motivo del error')).not.toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Filtrar por estado'), {
            target: { value: 'error' },
        });
        expect(screen.getByText('3001112233')).toBeInTheDocument();
        expect(screen.queryByText('3002223344')).not.toBeInTheDocument();

        expect(screen.getAllByRole('button', { name: /Descargar (PDF|Excel)/ })).toHaveLength(2);
        expect(screen.queryByRole('button', { name: 'Descargar CSV' })).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Descargar Excel' }));
        await waitFor(() => expect(downloadedBlobs).toHaveLength(1));

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(globalThis.fetch.mock.calls[0][0]).toContain(`date=${requestedDate}`);
        expect(anchorClick).toHaveBeenCalledOnce();
        expect(downloadedFilenames[0]).toBe(
            `historial-envios-eventos-${requestedDate}-error.xlsx`
        );

        const workbook = new ExcelJS.Workbook();
        await workbook.xlsx.load(await downloadedBlobs[0].arrayBuffer());
        const worksheet = workbook.getWorksheet('Historial');
        expect(worksheet.getRow(2).values.slice(1)).toEqual([
            'Ana Pérez',
            '3001112233',
            'error',
            'Error: "plantilla"; inválida',
            new Date(`${requestedDate}T00:00:00.000Z`),
        ]);
        expect(worksheet.getRow(3).getCell(1).value).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Descargar PDF' }));
        await waitFor(() => expect(downloadedBlobs).toHaveLength(2));
        expect(downloadedFilenames[1]).toBe(
            `historial-envios-eventos-${requestedDate}-error.pdf`
        );
        const pdfBytes = await readBlob(downloadedBlobs[1]);
        expect(new TextDecoder().decode(pdfBytes).startsWith('%PDF-')).toBe(true);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it('mantiene la selección y la personalización del evento en el payload existente', async () => {
        originalFetch = globalThis.fetch;
        globalThis.fetch = vi.fn((url) => Promise.resolve(new Response(
            JSON.stringify(url === '/admin/whatsapp/prepare'
                ? { message: 'Envío en progreso', send_id: 10, recipients_count: 1 }
                : { recipients: [] }),
            { status: 200, headers: { 'Content-Type': 'application/json' } }
        )));

        render(
            <WhatsApp
                contacts={{
                    data: [{ id: 'person-1', name: 'Ana', phone: '3001112233' }],
                    current_page: 1,
                    last_page: 1,
                    per_page: 100,
                    total: 1,
                }}
                templates={[eventTemplate]}
                filters={{ template_id: eventTemplate.id }}
            />
        );

        fireEvent.change(screen.getByLabelText('Evento'), {
            target: { value: 'Asamblea 2025' },
        });
        fireEvent.click(screen.getAllByRole('checkbox')[0]);
        fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));

        await waitFor(() => {
            expect(globalThis.fetch).toHaveBeenCalledWith(
                '/admin/whatsapp/prepare',
                expect.objectContaining({ method: 'POST' })
            );
        });

        const requestBody = globalThis.fetch.mock.calls[0][1].body;
        expect(requestBody.get('template_id')).toBe(String(eventTemplate.id));
        expect(requestBody.getAll('contact_ids[]')).toEqual(['person-1']);
        expect(requestBody.get('variables[2]')).toBe('Asamblea 2025');
    });
});
