import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import ExcelJS from 'exceljs';
import WhatsApp from '@/Pages/Admin/WhatsApp';
import { createBirthdayRangeExcelBlob } from '@/Pages/Admin/whatsappBirthdayRangeExcel';
import {
    birthdayRangeDays,
    birthdayRangeErrorMessage,
    birthdayRangeMaxTo,
    neutralizeSpreadsheetText,
    validateBirthdayRange,
} from '@/Pages/Admin/whatsappBirthdayRangeRules';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { get: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));
vi.mock('@/Components/VotanteDetail', () => ({ default: () => null }));
vi.mock('@/Components/PersonaPanel', () => ({ default: () => null }));

const birthdayTemplate = {
    id: 7,
    name: 'Cumpleaños',
    meta_name: 'oscarfc',
    body_text: 'Feliz cumpleaños {{1}}',
    variables: [],
    filters: [],
};

const result = (extra = {}) => ({
    from: '2026-12-01',
    to: '2026-12-08',
    total: 2,
    shown: 2,
    truncated: false,
    limit: 5000,
    with_whatsapp_record: 1,
    without_whatsapp_record: 1,
    recipients: [
        { id: 'lider:1', name: 'Zzbr Ana', phone: '3009990000', birth_date: '1980-12-03', birthday_date: '2026-12-03', whatsapp_record: true },
        { id: 'lider:2', name: 'Zzbr Beto', phone: '', birth_date: '1981-12-04', birthday_date: '2026-12-04', whatsapp_record: false },
    ],
    ...extra,
});

let originalFetch;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    if (originalFetch) globalThis.fetch = originalFetch;
});

const mockFetch = (status, body) => {
    originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn().mockResolvedValue(
        new Response(typeof body === 'string' ? body : JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        })
    );
};

const openRange = () => {
    render(
        <WhatsApp
            contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
            templates={[birthdayTemplate]}
            filters={{ template_id: birthdayTemplate.id }}
        />
    );
    fireEvent.click(screen.getByRole('button', { name: /Historial de envíos/ }));
};

const setRange = (from, to) => {
    fireEvent.change(screen.getByLabelText('Desde'), { target: { value: from } });
    fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: to } });
};

describe('reglas del rango de cumpleaños', () => {
    it('cuenta los días con los dos extremos y limita a 92', () => {
        expect(birthdayRangeDays('2026-12-01', '2026-12-01')).toBe(1);
        expect(birthdayRangeDays('2026-12-01', '2027-03-02')).toBe(92);
        expect(validateBirthdayRange('2026-12-01', '2027-03-02')).toBe('');
        expect(validateBirthdayRange('2026-12-01', '2027-03-03')).toBe('El rango no puede pasar de 92 días.');
        expect(validateBirthdayRange('2026-12-10', '2026-12-01')).toBe('La fecha Hasta no puede ser anterior a Desde.');
        expect(validateBirthdayRange('', '2026-12-01')).toBe('Selecciona las fechas de inicio y fin.');
        expect(birthdayRangeMaxTo('2026-12-01')).toBe('2027-03-02');
    });

    it('traduce 422, 403 y errores del servidor a mensajes claros', () => {
        expect(birthdayRangeErrorMessage(422, { errors: { to: ['El rango no puede pasar de 92 días.'] } }))
            .toBe('El rango no puede pasar de 92 días.');
        expect(birthdayRangeErrorMessage(403, { message: 'Tu grupo político no tiene habilitado WhatsApp.' }))
            .toBe('Tu grupo político no tiene habilitado WhatsApp.');
        expect(birthdayRangeErrorMessage(500, null)).toMatch(/No fue posible consultar/);
    });
});

describe('consulta de cumpleaños por rango en pantalla', () => {
    it('no consulta un rango de más de 92 días y avisa', () => {
        mockFetch(200, result());
        openRange();
        setRange('2026-12-01', '2027-03-03');

        expect(screen.getByRole('alert')).toHaveTextContent('El rango no puede pasar de 92 días.');
        expect(screen.getByRole('button', { name: 'Consultar' })).toBeDisabled();
        expect(globalThis.fetch).not.toHaveBeenCalled();
        expect(screen.getByLabelText('Hasta')).toHaveAttribute('max', '2027-03-02');
    });

    it('muestra el resultado y habilita Excel y PDF', async () => {
        mockFetch(200, result());
        openRange();
        setRange('2026-12-01', '2026-12-08');
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));

        await screen.findByText('Zzbr Ana');
        expect(globalThis.fetch.mock.calls[0][0]).toBe('/admin/whatsapp/birthdays/range?from=2026-12-01&to=2026-12-08');
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: /Descargar (PDF|Excel)/ }).every((b) => !b.disabled)).toBe(true);
    });

    it('avisa cuando el resultado está truncado', async () => {
        mockFetch(200, result({ total: 7000, shown: 2, truncated: true }));
        openRange();
        setRange('2026-12-01', '2026-12-08');
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));

        const notice = await screen.findByRole('status');
        expect(notice).toHaveTextContent('Hay 7000 cumpleaños en el rango y solo se muestran los primeros 2');
    });

    it('deshabilita Excel y PDF cuando no hay resultados', async () => {
        mockFetch(200, result({ total: 0, shown: 0, recipients: [], with_whatsapp_record: 0, without_whatsapp_record: 0 }));
        openRange();
        setRange('2026-12-01', '2026-12-08');
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));

        await screen.findByText('No se encontraron cumpleaños en el rango consultado.');
        expect(screen.getByRole('button', { name: 'Descargar PDF' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Descargar Excel' })).toBeDisabled();
    });

    it('muestra el error 422 del servidor', async () => {
        mockFetch(422, { message: 'invalid', errors: { to: ['El rango no puede pasar de 92 días.'] } });
        openRange();
        setRange('2026-12-01', '2026-12-08');
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));

        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('El rango no puede pasar de 92 días.'));
        expect(screen.queryByText('Zzbr Ana')).not.toBeInTheDocument();
    });

    it('muestra el 403, la respuesta que no es JSON y la caída de red', async () => {
        mockFetch(403, { message: 'Tu grupo político no tiene habilitado WhatsApp.' });
        openRange();
        setRange('2026-12-01', '2026-12-08');
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));
        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Tu grupo político no tiene habilitado WhatsApp.'));

        globalThis.fetch = vi.fn().mockResolvedValue(new Response('<html>boom</html>', { status: 500 }));
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));
        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No fue posible consultar los cumpleaños.'));

        globalThis.fetch = vi.fn().mockRejectedValue(new TypeError('Failed to fetch'));
        fireEvent.click(screen.getByRole('button', { name: 'Consultar' }));
        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No hay conexión con el servidor.'));
    });
});

describe('Excel de cumpleaños por rango', () => {
    it('neutraliza los textos que Excel leería como fórmula', () => {
        expect(neutralizeSpreadsheetText('=HYPERLINK("http://x")')).toBe('\'=HYPERLINK("http://x")');
        expect(neutralizeSpreadsheetText('+57300')).toBe("'+57300");
        expect(neutralizeSpreadsheetText('-1+1')).toBe("'-1+1");
        expect(neutralizeSpreadsheetText('@SUM(A1)')).toBe("'@SUM(A1)");
        expect(neutralizeSpreadsheetText('Ana Pérez')).toBe('Ana Pérez');
        expect(neutralizeSpreadsheetText(null)).toBe('');
    });

    it('el archivo trae los nombres y celulares neutralizados y el aviso de lista incompleta', async () => {
        const blob = await createBirthdayRangeExcelBlob({
            from: '2026-12-01',
            to: '2026-12-08',
            results: result({
                total: 9000,
                truncated: true,
                recipients: [
                    { id: 'lider:1', name: '=1+1', tipo: '@Líder', cargo: '-Concejal', partido: 'Partido Zz', municipio: '=Girón', phone: '+573009990000', birth_date: '1980-12-03', birthday_date: '2026-12-03', whatsapp_record: false },
                ],
            }),
        });
        const buffer = await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsArrayBuffer(blob);
        });
        const workbook = new ExcelJS.Workbook();
        await workbook.xlsx.load(buffer);
        const sheet = workbook.worksheets[0];

        expect(sheet.getCell('A3').value).toContain('Lista incompleta: se muestran 1 de 9000');
        expect(sheet.getCell('A7').value).toBe("'=1+1");
        // Columns: Nombre, Tipo, Cargo, Partido, Municipio, Celular, Fecha de nacimiento, Fecha de cumpleaños, Registro de WhatsApp.
        expect(sheet.getCell('B7').value).toBe("'@Líder");
        expect(sheet.getCell('C7').value).toBe("'-Concejal");
        expect(sheet.getCell('D7').value).toBe('Partido Zz');
        expect(sheet.getCell('E7').value).toBe("'=Girón");
        expect(sheet.getCell('F7').value).toBe("'+573009990000");
    });
});
