import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within } from '@testing-library/react';
import { ayuda, catalogos, llamadas, mockFetch, municipios, resp } from './ayudasFixtures';
import AyudaDetalle from '@/Components/Ayudas/AyudaDetalle';

const seguimientos = [
    { id: 's2', nota: 'Llamé al hospital', estado_anterior: 'solicitada', estado_nuevo: 'en_tramite', usuario: 'Usuario Demo', creada_en: '2026-03-06T14:00:00Z' },
    { id: 's1', nota: 'Se recibió la solicitud', estado_anterior: null, estado_nuevo: null, usuario: 'Otra Persona Demo', creada_en: '2026-03-05T15:00:00Z' },
];
const conSeg = (over = {}) => ({ data: { ...ayuda(1, over), seguimientos } });

function montar(props = {}, datos = conSeg()) {
    const rutas = [[(u, m) => u === '/ayudas/a1' && m === 'GET', () => resp(200, datos)]];
    const extras = props.rutas ?? [];
    const f = mockFetch([...extras, ...rutas]);
    const cb = { onClose: vi.fn(), onChanged: vi.fn(), onDeleted: vi.fn() };
    render(<AyudaDetalle ayudaId="a1" puedeGestionar catalogos={catalogos} municipios={municipios} {...cb} {...props} />);
    return { f, ...cb };
}

describe('Ayudas: detalle', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('muestra todos los datos con etiquetas claras y la bitácora', async () => {
        montar();
        const dialogo = await screen.findByRole('dialog', { name: /Salud: traslado a hospital/ });
        await within(dialogo).findByText('Hospital Ficticio de Prueba');
        ['Carla Ejemplo Prueba', 'Pedro Inventado Muestra', '1000000001', 'Valleverde · Norte', '05/03/2026', 'Secretaría de Salud', 'Usuario Demo'].forEach(t => expect(within(dialogo).getAllByText(new RegExp(t)).length).toBeGreaterThan(0));
        const bit = within(dialogo).getByRole('region', { name: 'Seguimiento de la ayuda' });
        const items = within(bit).getAllByRole('listitem');
        expect(items).toHaveLength(2);
        expect(items[0]).toHaveTextContent('Llamé al hospital');
        expect(items[0]).toHaveTextContent('Usuario Demo');
        expect(items[0]).toHaveTextContent('Solicitada');
        expect(items[0]).toHaveTextContent('En trámite');
        expect(items[0].querySelector('svg')).toBeTruthy();
    });

    it('sin fecha de solicitud dice «Sin fecha»', async () => {
        montar({}, conSeg({ fecha_solicitud: null }));
        expect(await screen.findByText('Sin fecha')).toBeInTheDocument();
    });

    it('cambiar estado manda estado y nota, recarga la bitácora y avisa', async () => {
        let estadoActual = 'solicitada';
        const { f, onChanged } = montar({
            rutas: [[(u, m) => u === '/ayudas/a1/estado' && m === 'PUT', () => { estadoActual = 'en_tramite'; return resp(200, { data: ayuda(1) }); }]],
        });
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: 'Cambiar estado' }));
        fireEvent.change(screen.getByLabelText('Nuevo estado'), { target: { value: 'en_tramite' } });
        fireEvent.change(screen.getByLabelText(/Nota/), { target: { value: 'Ya está en la oficina' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar estado' }));
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(estadoActual).toBe('en_tramite');
        expect(JSON.parse(llamadas(f, 'PUT')[0][1].body)).toEqual({ estado: 'en_tramite', nota: 'Ya está en la oficina' });
        expect(screen.getByText('Estado actualizado.')).toBeInTheDocument();
    });

    it('reabrir una ayuda cerrada exige una nota y no envía sin ella', async () => {
        const { f } = montar({}, conSeg({ estado: { codigo: 'realizada', etiqueta: 'Realizada' } }));
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: 'Cambiar estado' }));
        fireEvent.change(screen.getByLabelText('Nuevo estado'), { target: { value: 'en_tramite' } });
        expect(screen.getByLabelText(/obligatoria para reabrir/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar estado' }));
        expect(await screen.findByText('Para reabrir una ayuda escriba una nota que explique por qué.')).toBeInTheDocument();
        expect(llamadas(f, 'PUT')).toHaveLength(0);
        fireEvent.change(screen.getByLabelText(/obligatoria para reabrir/), { target: { value: '   ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar estado' }));
        expect(await screen.findByText('Para reabrir una ayuda escriba una nota que explique por qué.')).toBeInTheDocument();
        expect(llamadas(f, 'PUT')).toHaveLength(0);
    });

    it('elegir el mismo estado no envía; un error del servidor se muestra tal cual', async () => {
        const { f } = montar({ rutas: [[(u, m) => m === 'PUT', () => resp(422, { message: 'La nota es obligatoria al reabrir.', errors: { nota: ['La nota es obligatoria al reabrir.'] } })]] });
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: 'Cambiar estado' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar estado' }));
        expect(await screen.findByText('Elija un estado distinto del actual.')).toBeInTheDocument();
        expect(llamadas(f, 'PUT')).toHaveLength(0);
        fireEvent.change(screen.getByLabelText('Nuevo estado'), { target: { value: 'realizada' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar estado' }));
        expect(await screen.findByText('La nota es obligatoria al reabrir.')).toBeInTheDocument();
    });

    it('agrega un seguimiento y no deja guardar una nota vacía', async () => {
        const { f, onChanged } = montar({ rutas: [[(u, m) => u === '/ayudas/a1/seguimientos' && m === 'POST', () => resp(201, { data: {} })]] });
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: 'Agregar seguimiento' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar seguimiento' }));
        expect(await screen.findByText('Escriba la nota del seguimiento.')).toBeInTheDocument();
        expect(llamadas(f, 'POST')).toHaveLength(0);
        fireEvent.change(screen.getByLabelText('Nota del seguimiento'), { target: { value: 'Se llamó otra vez' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar seguimiento' }));
        await waitFor(() => expect(onChanged).toHaveBeenCalled());
        expect(JSON.parse(llamadas(f, 'POST')[0][1].body)).toEqual({ nota: 'Se llamó otra vez' });
    });

    it('eliminar pide confirmación y borra solo al confirmar', async () => {
        const { f, onDeleted } = montar({ rutas: [[(u, m) => u === '/ayudas/a1' && m === 'DELETE', () => resp(200, { message: 'ok' })]] });
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: /Eliminar/ }));
        const dialogo = await screen.findByRole('alertdialog');
        expect(within(dialogo).getByText('Se ocultará de las listas; el historial se conserva.')).toBeInTheDocument();
        expect(within(dialogo).queryByText(/con todo su seguimiento/)).toBeNull();
        fireEvent.click(within(dialogo).getByRole('button', { name: 'No, volver' }));
        expect(llamadas(f, 'DELETE')).toHaveLength(0);
        fireEvent.click(screen.getByRole('button', { name: /Eliminar/ }));
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Sí, eliminar' }));
        await waitFor(() => expect(onDeleted).toHaveBeenCalledWith('a1'));
        expect(llamadas(f, 'DELETE')).toHaveLength(1);
    });

    it('sin permiso de gestionar es de solo lectura', async () => {
        montar({ puedeGestionar: false });
        await screen.findByText('Hospital Ficticio de Prueba');
        ['Cambiar estado', 'Agregar seguimiento'].forEach(n => expect(screen.queryByRole('button', { name: n })).toBeNull());
        expect(screen.queryByRole('button', { name: /Eliminar/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /Editar/ })).toBeNull();
    });

    it('con permiso pero puede_editar=false (ayuda de otro grupo) tampoco ofrece cambios', async () => {
        montar({}, conSeg({ puede_editar: false }));
        await screen.findByText('Hospital Ficticio de Prueba');
        expect(screen.queryByRole('button', { name: 'Cambiar estado' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Eliminar/ })).toBeNull();
    });

    it('«Editar» abre el formulario con los datos de la ayuda', async () => {
        montar();
        await screen.findByText('Hospital Ficticio de Prueba');
        fireEvent.click(screen.getByRole('button', { name: /Editar/ }));
        expect(await screen.findByRole('dialog', { name: 'Editar ayuda' })).toBeInTheDocument();
        expect(document.getElementById('ayuda-entidad_detalle')).toHaveValue('Hospital Ficticio de Prueba');
    });

    it('si la ayuda ya no existe lo dice con palabras', async () => {
        mockFetch([[(u) => u === '/ayudas/a1', () => resp(404, {})]]);
        render(<AyudaDetalle ayudaId="a1" onClose={() => {}} />);
        expect(await screen.findByText('Ya no existe o no lo puede ver. Recargue la página.')).toBeInTheDocument();
    });
});
