import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import WhatsApp from '@/Pages/Admin/WhatsApp';

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { get: vi.fn(), post: vi.fn(), reload: vi.fn() },
}));
vi.mock('@/Components/VotanteDetail', () => ({ default: () => null }));
vi.mock('@/Components/PersonaPanel', () => ({ default: () => null }));

const navidad = { id: 9, name: 'Navidad', meta_name: 'navidad_jojo', body_text: 'Feliz Navidad', variables: [], filters: [] };

const history = (extra = {}) => ({
    date: '2026-12-20',
    campaigns_count: 1,
    recipients_count: 2,
    truncated: false,
    summary: { pendiente: 0, enviando: 0, enviado: 2, leido: 0, error: 0 },
    recipients: [
        { id: 1, person_id: null, send_id: 4, name: 'Zzn Ana', phone: '3001110000', status: 'enviado', created_at: '2026-12-20T15:00:00Z' },
        { id: 2, person_id: null, send_id: 4, name: 'Zzn Beto', phone: '3001110001', status: 'enviado', created_at: '2026-12-20T15:00:00Z' },
    ],
    ...extra,
});

let originalFetch;

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    if (originalFetch) globalThis.fetch = originalFetch;
});

const consult = async (body, status = 200) => {
    originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn().mockResolvedValue(
        new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
    );
    render(
        <WhatsApp
            contacts={{ data: [], current_page: 1, last_page: 1, per_page: 100, total: 0 }}
            templates={[navidad]}
            filters={{ template_id: navidad.id }}
        />
    );
    fireEvent.click(screen.getByRole('button', { name: /Historial de Navidad/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Consultar historial' }));
};

describe('historial de Navidad en pantalla', () => {
    it('consulta la ruta de Navidad y lista los destinatarios de esa fecha', async () => {
        await consult(history());

        await screen.findByText('Zzn Ana');
        expect(globalThis.fetch.mock.calls[0][0]).toMatch(/^\/admin\/whatsapp\/christmas\/history\?date=\d{4}-\d{2}-\d{2}$/);
        expect(screen.getByText('Zzn Beto')).toBeInTheDocument();
        expect(screen.queryByText(/Se muestran los primeros/)).not.toBeInTheDocument();
    });

    it('avisa cuando el servidor recortó la lista y cuántos son en total', async () => {
        await consult(history({ truncated: true, recipients_count: 7000 }));

        expect(await screen.findByText(/Se muestran los primeros 2 de 7000 destinatarios\./)).toBeInTheDocument();
    });

    it('muestra el mensaje del servidor si la consulta falla', async () => {
        await consult({ message: 'Fecha inválida.' }, 422);

        expect(await screen.findByText('Fecha inválida.')).toBeInTheDocument();
    });
});
