import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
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

describe('exportación del historial de WhatsApp', () => {
    it('genera un Excel real y un PDF administrativo con los campos y estados originales', async () => {
        const errors = filterHistoryRecipients(recipients, 'error');
        const sent = filterHistoryRecipients(recipients, 'enviado');
        const history = { date: '2025-04-02', campaigns_count: 1 };

        expect(errors).toHaveLength(1);
        expect(sent).toHaveLength(1);
        expect(filterHistoryRecipients(recipients, 'todos')).toHaveLength(2);
        expect(filterHistoryRecipients(recipients, 'todos', '300111', 'plantilla'))
            .toEqual([recipients[0]]);
        expect(filterHistoryRecipients(recipients, 'todos', '300222', 'plantilla'))
            .toHaveLength(0);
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
            'Fecha',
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
            recipients: [{ ...recipients[0], birth_date: '1988-04-15' }],
            type: 'cumpleanos',
        })[0].birthDate).toEqual(new Date('1988-04-15T00:00:00.000Z'));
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
            recipients: [{ ...recipients[0], birth_date: '1988-04-15' }],
            type: 'cumpleanos',
        });
        const birthdayWorkbook = new ExcelJS.Workbook();
        await birthdayWorkbook.xlsx.load(await birthdayExcel.arrayBuffer());
        expect(birthdayWorkbook.getWorksheet('Historial').getRow(1).values.slice(1))
            .toContain('Fecha de nacimiento');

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

        fireEvent.change(screen.getByLabelText('Filtrar por estado'), {
            target: { value: 'error' },
        });
        fireEvent.change(screen.getByLabelText('Filtrar por teléfono'), {
            target: { value: '300111' },
        });
        fireEvent.change(screen.getByLabelText('Filtrar por motivo del error'), {
            target: { value: 'plantilla' },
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
