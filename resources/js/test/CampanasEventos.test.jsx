// Fase D: the «Campañas electorales» field of the event form and the «Eventos» section of the campaign board.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, cleanup, waitFor, within } from '@testing-library/react';

const spies = vi.hoisted(() => ({ transform: null, put: null, post: null, data: null }));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    function useForm(initial) {
        const [data, setDataState] = useState(initial);
        const setData = (key, value) => setDataState(prev => (typeof key === 'function' ? key(prev) : { ...prev, [key]: value }));
        spies.data = data;
        return { data, setData, errors: {}, processing: false, post: spies.post, put: spies.put, transform: spies.transform };
    }

    return {
        Head: () => null,
        Link: ({ children, href, ...rest }) => <a href={href} {...rest}>{children}</a>,
        usePage: () => ({ props: {}, url: '/' }),
        useForm,
        router: { on: () => () => {}, get: vi.fn() },
    };
});

import EventoFormModal from '@/Components/Eventos/EventoFormModal';
import EventosCampana, { filasTerritorio } from '@/Components/CampanasElectorales/EventosCampana';

const ALC = { id: 'c-alc', nombre: 'Alcaldía Bucaramanga 2027', cargo: 'Alcaldía', anio: 2027, activa: true };
const GOB = { id: 'c-gob', nombre: 'Gobernación 2027', cargo: 'Gobernación', anio: 2027, activa: true };
const ARCH = { id: 'c-arch', nombre: 'Concejo Girón 2023', cargo: 'Concejo', anio: 2023, activa: false };
const EVENTO = {
    id: 'ev1', nombre: 'Encuentro Norte', tipo: { id: 't1', nombre: 'Gira' }, starts_at: '2026-11-20T15:00:00+00:00', sitio_encuentro: 'Parque',
    provincia: { id: 'p1' }, municipio: { id: 'm1' }, barrios: [], organizadores: [], figuras: [], campanas_electorales: [ARCH],
};

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const original = globalThis.fetch;

beforeEach(() => {
    spies.transform = vi.fn();
    spies.put = vi.fn();
    spies.post = vi.fn();
});

afterEach(() => {
    cleanup();
    globalThis.fetch = original;
});

describe('EventoFormModal: campañas electorales', () => {
    const tipos = [{ id: 't1', nombre: 'Gira', usable: true }];
    const provincias = [{ id: 'p1', name: 'Soto', municipios: [{ id: 'm1', name: 'Bucaramanga' }] }];

    it('without the prop (module off or no permission) the field is not there and the key is not sent', () => {
        render(<EventoFormModal evento={EVENTO} tipos={tipos} provincias={provincias} onClose={() => {}} />);
        expect(screen.queryByText('Campañas electorales (opcional)')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        const payload = spies.transform.mock.calls[0][0](spies.data);
        expect(payload).not.toHaveProperty('electoral_campaign_ids');
        expect(spies.put).toHaveBeenCalledWith('/eventos/ev1', expect.any(Object));
    });

    it('lists the active campaigns plus the archived one already linked, and sends the marked ids', () => {
        render(<EventoFormModal evento={EVENTO} tipos={tipos} provincias={provincias} campanasElectorales={[ALC, GOB]} onClose={() => {}} />);
        const grupo = screen.getByRole('group', { name: 'Campañas electorales (opcional)' });
        const casillas = within(grupo).getAllByRole('checkbox');
        expect(casillas).toHaveLength(3);
        expect(within(grupo).getByText(/archivada/)).toBeTruthy();
        expect(within(grupo).getByRole('checkbox', { name: /Concejo Girón 2023/ }).checked).toBe(true);
        expect(within(grupo).getByText(/no quedan confirmados/)).toBeTruthy();

        fireEvent.click(within(grupo).getByRole('checkbox', { name: /Alcaldía Bucaramanga 2027/ }));
        fireEvent.click(within(grupo).getByRole('checkbox', { name: /Concejo Girón 2023/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));

        expect(spies.transform.mock.calls[0][0](spies.data).electoral_campaign_ids).toEqual(['c-alc']);
    });

    it('BUG-04: a ticked campaign archived meanwhile (422, new props without it) stays marked as archived and can be unticked', () => {
        const TEMP = { id: 'c-temp', nombre: 'Temporal', cargo: 'Concejo', anio: 2027, activa: true };
        const nuevo = { ...EVENTO, campanas_electorales: [] };
        const { rerender } = render(<EventoFormModal evento={nuevo} tipos={tipos} provincias={provincias} campanasElectorales={[ALC, TEMP]} onClose={() => {}} />);
        fireEvent.click(screen.getByRole('checkbox', { name: /Temporal/ }));
        rerender(<EventoFormModal evento={nuevo} tipos={tipos} provincias={provincias} campanasElectorales={[ALC]} onClose={() => {}} />);

        const grupo = screen.getByRole('group', { name: 'Campañas electorales (opcional)' });
        const temporal = within(grupo).getByRole('checkbox', { name: /Temporal/ });
        expect(temporal.checked).toBe(true);
        expect(temporal.closest('label').textContent).toBe('Temporal · Concejo · 2027 · archivada');
        fireEvent.click(temporal);
        expect(within(grupo).queryByRole('checkbox', { name: /Temporal/ })).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(spies.transform.mock.calls[0][0](spies.data).electoral_campaign_ids).toEqual([]);
    });

    it('with no active campaign it says so', () => {
        render(<EventoFormModal tipos={tipos} provincias={provincias} campanasElectorales={[]} onClose={() => {}} />);
        expect(screen.getByText('Su grupo político no tiene campañas electorales activas.')).toBeTruthy();
    });
});

const DATOS = {
    hay_eventos: true, realizados: 2, proximos: 1, asistentes: 31, personas: 30, nuevos: 7, por_aprobar: 3,
    compromisos: { pendiente: 1, en_curso: 0, cumplido: 1, no_cumplido: 0, total: 2 },
    por_territorio: {
        bga: { id: 'bga', nombre: 'Bucaramanga', tipo: 'municipality', municipio_id: 'bga', eventos: 1, proximos: 1, compromisos: 1, asistentes: 29, nuevos: 6 },
        c1: { id: 'c1', nombre: 'Comuna 1 - Norte', tipo: 'comuna', municipio_id: 'bga', eventos: null, proximos: null, compromisos: 0, asistentes: 3, nuevos: 0 },
        giron: { id: 'giron', nombre: 'Girón', tipo: 'municipality', municipio_id: 'giron', eventos: 1, proximos: 0, compromisos: 1, asistentes: 2, nuevos: 1 },
    },
    desglose_personas: true,
    lista: [{ id: 'ev1', nombre: 'Encuentro Norte', fecha: '2026-11-20T15:00:00+00:00', municipio: 'Bucaramanga', realizado: true, asistentes: 29 }],
    lista_max: 50, ver_eventos: true, k: 5, nota: 'Nota de prueba.',
};

// What arrives without view.eventos: no figure of people at all; only events and compromisos, no comunas.
const SIN_EVENTOS = {
    hay_eventos: true, realizados: 2, proximos: 1, compromisos: DATOS.compromisos,
    desglose_personas: false, lista: null, lista_max: 50, ver_eventos: false, nota: 'Las cifras de asistentes las ve quien maneja Eventos.',
    por_territorio: {
        bga: { id: 'bga', nombre: 'Bucaramanga', tipo: 'municipality', municipio_id: 'bga', eventos: 1, proximos: 1, compromisos: 1 },
        giron: { id: 'giron', nombre: 'Girón', tipo: 'municipality', municipio_id: 'giron', eventos: 1, proximos: 0, compromisos: 1 },
    },
};

const encabezados = () => within(screen.getByRole('table')).getAllByRole('columnheader').map(c => c.textContent);

describe('EventosCampana', () => {
    beforeEach(() => { globalThis.fetch = vi.fn(() => json({ success: true, data: DATOS })); });

    it('with view.eventos: exact people by territory, comunas and the list with links', async () => {
        render(<EventosCampana campanaId="camp-1" />);
        await screen.findByRole('heading', { name: 'Eventos' });

        expect(globalThis.fetch).toHaveBeenCalledWith('/campanas-electorales/camp-1/tablero/eventos', expect.any(Object));
        expect(screen.getByText('Próximos: 1')).toBeTruthy();
        expect(screen.getByText('Personas distintas: 30')).toBeTruthy();
        expect(screen.getByText('Por aprobar: 3')).toBeTruthy();
        expect(screen.getByText('Pendientes: 1 · Cumplidos: 1')).toBeTruthy();

        expect(encabezados()).toEqual(['Territorio', 'Eventos', 'Próximos', 'Asistentes', 'Nuevos', 'Compromisos']);
        const filas = within(screen.getByRole('table')).getAllByRole('row').slice(1);
        expect(filas.map(f => within(f).getByRole('rowheader').textContent)).toEqual(['Bucaramanga', 'Comuna 1 - Norte', 'Girón']);
        expect(within(filas[1]).getAllByRole('cell').map(c => c.textContent)).toEqual(['—', '—', '3', '0', '0']);
        expect(within(filas[2]).getAllByRole('cell').map(c => c.textContent)).toEqual(['1', '0', '2', '1', '1']);
        expect(screen.getByRole('link', { name: 'Encuentro Norte' }).getAttribute('href')).toBe('/eventos/ev1');
        expect(screen.getByText('29 asistentes')).toBeTruthy();
    });

    it('BUG-09: one attendee is singular', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: { ...DATOS, lista: [{ ...DATOS.lista[0], asistentes: 1 }] } }));
        render(<EventosCampana campanaId="camp-1" />);
        expect(await screen.findByText('1 asistente')).toBeTruthy();
        expect(screen.queryByText('1 asistentes')).toBeNull();
    });

    it('with the answer the board already loaded it makes no request of its own', () => {
        globalThis.fetch = vi.fn();
        render(<EventosCampana campanaId="camp-1" eventos={{ cargando: false, error: null, datos: DATOS, cargar: () => {} }} />);
        expect(screen.getByRole('heading', { name: 'Eventos' })).toBeTruthy();
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('without view.eventos: no figure of people, only activities and the note', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: SIN_EVENTOS }));
        render(<EventosCampana campanaId="camp-1" />);
        await screen.findByRole('heading', { name: 'Eventos' });

        expect(encabezados()).toEqual(['Territorio', 'Eventos', 'Próximos', 'Compromisos']);
        expect(within(screen.getByRole('table')).getAllByRole('row').slice(1).map(f => within(f).getByRole('rowheader').textContent))
            .toEqual(['Bucaramanga', 'Girón']);
        expect(screen.queryByText('Asistentes')).toBeNull();
        expect(screen.queryByText('Asistentes nuevos')).toBeNull();
        expect(screen.queryByText(/Personas distintas|Por aprobar|menos de 5/)).toBeNull();
        expect(screen.getByText('Eventos realizados')).toBeTruthy();
        expect(screen.getAllByText('Compromisos')).toHaveLength(2);
        expect(screen.getByText('Las cifras de asistentes las ve quien maneja Eventos.')).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('renders nothing when the campaign has no events', async () => {
        globalThis.fetch = vi.fn(() => json({ success: true, data: { ...DATOS, hay_eventos: false, por_territorio: {}, lista: [] } }));
        const { container } = render(<EventosCampana campanaId="camp-1" />);
        await waitFor(() => expect(screen.queryByRole('status')).toBeNull());
        expect(container.textContent).toBe('');
    });

    it('a failure is visible and can be retried', async () => {
        globalThis.fetch = vi.fn()
            .mockImplementationOnce(() => json({ success: false }, 403))
            .mockImplementationOnce(() => Promise.reject(new TypeError('offline')))
            .mockImplementationOnce(() => json({ success: true, data: DATOS }));
        render(<EventosCampana campanaId="camp-1" />);

        expect((await screen.findByRole('alert')).textContent).toContain('No tienes permiso');
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.getByRole('alert').textContent).toContain('No hay conexión'));
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await screen.findByRole('heading', { name: 'Eventos' });
    });

    it('orders municipios by attendees with their comunas below', () => {
        const filas = filasTerritorio({
            a: { id: 'a', nombre: 'Aratoca', municipio_id: 'a', eventos: 3, asistentes: null },
            b: { id: 'b', nombre: 'Bucaramanga', municipio_id: 'b', eventos: 1, asistentes: 40 },
            c: { id: 'c', nombre: 'Comuna 1', municipio_id: 'b', eventos: null, asistentes: 6 },
        });
        expect(filas.map(f => f.id)).toEqual(['b', 'c', 'a']);
    });
});
