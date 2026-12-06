// Lives outside Pages/: app.jsx bundles every Pages/**/*.jsx file into the app.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import WhatsApp from '@/Pages/Admin/WhatsApp';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { get: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));

const MENSAJE = 'Ya se envió el saludo de cumpleaños de hoy a 234 personas (a las 08:05). ¿Enviarlo de nuevo?';
const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const contacts = {
    data: [
        { id: '11111111-1111-4111-8111-111111111111', name: 'Ana', phone: '3001112233' },
        { id: '22222222-2222-4222-8222-222222222222', name: 'Beto', phone: '3002223344' },
    ],
    current_page: 1,
    last_page: 1,
    per_page: 100,
    total: 2,
};

const templates = [
    { id: 7, name: 'Cumpleaños', meta_name: 'oscarfc', body_text: 'Feliz cumpleaños {{1}}', variables: [], filters: [] },
];

let prepareBodies;
let answers;

function renderPage() {
    render(<WhatsApp contacts={contacts} templates={templates} filters={{ template_id: 7 }} />);
    fireEvent.click(screen.getByRole('button', { name: 'Seleccionar visibles' }));
}

const sendButton = () => screen.getByRole('button', { name: 'Enviar' });

describe('WhatsApp: saludo de cumpleaños repetido', () => {
    const originalFetch = globalThis.fetch;

    beforeEach(() => {
        prepareBodies = [];
        answers = [];
        globalThis.fetch = vi.fn((url, options = {}) => {
            if (url === '/admin/whatsapp/prepare') {
                prepareBodies.push(options.body);
                return Promise.resolve(answers.shift());
            }
            // Tracking of the send in progress.
            return Promise.resolve(json(200, { recipients: [] }));
        });
    });

    afterEach(() => {
        globalThis.fetch = originalFetch;
    });

    it('mantiene oculto el resumen hasta seleccionar una plantilla válida', () => {
        render(<WhatsApp contacts={contacts} templates={templates} filters={{}} />);

        const templateSelector = screen.getByLabelText('Plantilla');
        expect(screen.queryByText('0 seleccionados')).not.toBeInTheDocument();
        expect(screen.queryByText(/Costo aproximado/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Enviar' })).not.toBeInTheDocument();

        fireEvent.change(templateSelector, { target: { value: '7' } });
        expect(screen.getByText('0 seleccionados')).toBeInTheDocument();
        expect(screen.getByText(/Costo aproximado/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Enviar' })).toBeInTheDocument();

        fireEvent.change(templateSelector, { target: { value: '' } });
        expect(screen.queryByText('0 seleccionados')).not.toBeInTheDocument();
        expect(screen.queryByText(/Costo aproximado/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Enviar' })).not.toBeInTheDocument();
    });

    it('pregunta con un diálogo propio, no con window.confirm, y no marca el envío como hecho', async () => {
        const confirmSpy = vi.spyOn(window, 'confirm');
        answers.push(json(409, { success: false, duplicado: true, message: MENSAJE, enviados: 234, hora: '08:05' }));
        renderPage();

        fireEvent.click(sendButton());

        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent(MENSAJE);
        expect(dialog).toHaveTextContent('Saludo de cumpleaños ya enviado');
        expect(confirmSpy).not.toHaveBeenCalled();
        expect(screen.queryByText('Envío en progreso, revise el historial')).not.toBeInTheDocument();
        expect(prepareBodies).toHaveLength(1);
        expect(prepareBodies[0].get('confirmar_repetido')).toBeNull();
        // The safe choice has the focus.
        expect(screen.getByRole('button', { name: 'Cancelar' })).toHaveFocus();
        confirmSpy.mockRestore();
    });

    it('«Enviar de nuevo» reintenta con confirmar_repetido=1 y el mismo envío', async () => {
        answers.push(json(409, { success: false, duplicado: true, message: MENSAJE, enviados: 234, hora: '08:05' }));
        answers.push(json(200, { message: 'Envío en progreso, revise el historial', send_id: 99, recipients_count: 2 }));
        renderPage();

        fireEvent.click(sendButton());
        fireEvent.click(await screen.findByRole('button', { name: 'Enviar de nuevo' }));

        expect(await screen.findByText('Envío en progreso, revise el historial')).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(prepareBodies).toHaveLength(2);
        expect(prepareBodies[1].get('confirmar_repetido')).toBe('1');
        expect(prepareBodies[1].get('template_id')).toBe('7');
        expect(prepareBodies[1].getAll('contact_ids[]')).toEqual(contacts.data.map((c) => c.id));
    });

    it('actualiza el costo aproximado con la cantidad seleccionada', () => {
        renderPage();

        const estimate = screen.getByText(/Costo aproximado/);
        expect(screen.getAllByRole('columnheader')).toHaveLength(4);
        expect(screen.getByRole('columnheader', { name: 'Nombre' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Número celular' })).toBeInTheDocument();
        expect(screen.getByRole('columnheader', { name: 'Fecha de nacimiento' })).toBeInTheDocument();
        expect(screen.getByText('2 seleccionados')).toBeInTheDocument();
        expect(estimate).toHaveTextContent('US$ 0,03');

        fireEvent.click(screen.getAllByRole('checkbox')[0]);
        expect(screen.getByText('1 seleccionado')).toBeInTheDocument();
        expect(estimate).toHaveTextContent('US$ 0,01');
    });

    it('oculta el selector de origen y siempre prepara envíos con todos los destinatarios', async () => {
        answers.push(json(200, { message: 'ok', send_id: 10, recipients_count: 2 }));
        render(<WhatsApp
            contacts={contacts}
            templates={templates}
            filters={{ template_id: 7, source: 'lideres' }}
        />);
        fireEvent.click(screen.getByRole('button', { name: 'Seleccionar visibles' }));

        expect(screen.queryByLabelText('Mostrar destinatarios de')).not.toBeInTheDocument();

        fireEvent.click(sendButton());

        await waitFor(() => expect(prepareBodies).toHaveLength(1));
        expect(prepareBodies[0].get('source')).toBe('todos');
    });

    it('«Cancelar» y Esc cierran sin enviar nada más', async () => {
        answers.push(json(409, { success: false, duplicado: true, message: MENSAJE, enviados: 234, hora: '08:05' }));
        answers.push(json(409, { success: false, duplicado: true, message: MENSAJE, enviados: 234, hora: '08:05' }));
        renderPage();

        fireEvent.click(sendButton());
        fireEvent.click(await screen.findByRole('button', { name: 'Cancelar' }));
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();

        await waitFor(() => expect(sendButton()).toBeEnabled());
        fireEvent.click(sendButton());
        fireEvent.keyDown(await screen.findByRole('alertdialog'), { key: 'Escape' });
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();

        expect(prepareBodies).toHaveLength(2);
        expect(prepareBodies.every((body) => body.get('confirmar_repetido') === null)).toBe(true);
        expect(screen.queryByText('Envío en progreso, revise el historial')).not.toBeInTheDocument();
        await waitFor(() => expect(sendButton()).toBeEnabled());
    });

    it('si otro envío está en curso muestra el error, sin diálogo', async () => {
        answers.push(json(409, {
            success: false,
            en_curso: true,
            message: 'Ya se está preparando el saludo de cumpleaños de hoy. Espera unos segundos y revisa el historial.',
        }));
        renderPage();

        fireEvent.click(sendButton());

        expect(await screen.findByText(/Ya se está preparando el saludo de cumpleaños de hoy/)).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });

    it('un doble clic manda un solo POST', async () => {
        let resolve;
        globalThis.fetch = vi.fn((url, options = {}) => {
            if (url === '/admin/whatsapp/prepare') {
                prepareBodies.push(options.body);
                return new Promise((r) => { resolve = r; });
            }
            return Promise.resolve(json(200, { recipients: [] }));
        });
        renderPage();

        fireEvent.click(sendButton());
        fireEvent.click(screen.getByRole('button', { name: 'Preparando envío...' }));

        expect(prepareBodies).toHaveLength(1);
        resolve(json(200, { message: 'ok', send_id: 5, recipients_count: 2 }));
        expect(await screen.findByText('Envío en progreso, revise el historial')).toBeInTheDocument();
    });
});
