import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within } from '@testing-library/react';
import { ayuda, catalogos, llamadas, mockFetch, municipios, municipiosSantander, resp } from './ayudasFixtures';
import AyudaFormModal from '@/Components/Ayudas/AyudaFormModal';

const montar = (props = {}) => {
    const onSaved = vi.fn();
    const onClose = vi.fn();
    render(<AyudaFormModal catalogos={catalogos} municipios={municipiosSantander} onSaved={onSaved} onClose={onClose} {...props} />);
    return { onSaved, onClose };
};
const llenarMinimo = () => {
    fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
    fireEvent.change(screen.getByLabelText(/Paciente|Persona que solicita/, { selector: '#ayuda-solicitante_nombre' }), { target: { value: 'Carla Ejemplo Prueba' } });
};
const guardar = () => fireEvent.click(screen.getByRole('button', { name: /Guardar|Guardando/ }));
const cuerpo = (fn, i = 0) => JSON.parse(llamadas(fn, 'POST')[i][1].body);

describe('Ayudas: formulario guiado', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('muestra las cinco secciones con títulos simples', () => {
        mockFetch([]);
        montar();
        ['1. Qué se necesita', '2. Quién la solicita', '3. Para quién es la ayuda', '4. Dónde', '5. Gestión'].forEach(t => expect(screen.getByText(t)).toBeInTheDocument());
    });

    it('sin tipo ni nombre no envía nada y marca los dos campos', async () => {
        const f = mockFetch([]);
        montar();
        guardar();
        expect(await screen.findByText('Elija qué tipo de ayuda es.')).toBeInTheDocument();
        expect(screen.getByText('Escriba el nombre de quien solicita la ayuda.')).toBeInTheDocument();
        expect(screen.getByLabelText(/Tipo de ayuda/)).toHaveAttribute('aria-invalid', 'true');
        expect(llamadas(f, 'POST')).toHaveLength(0);
    });

    it('un nombre de solo espacios cuenta como vacío', async () => {
        const f = mockFetch([]);
        montar();
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
        fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: '    ' } });
        guardar();
        expect(await screen.findByText('Escriba el nombre de quien solicita la ayuda.')).toBeInTheDocument();
        expect(llamadas(f, 'POST')).toHaveLength(0);
    });

    it('cambia los rótulos según el tipo: traslado de policía', () => {
        mockFetch([]);
        montar();
        expect(screen.getByLabelText(/Persona que solicita la ayuda/)).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'traslado_policia' } });
        expect(screen.getByLabelText(/Policía que solicita el traslado/)).toBeInTheDocument();
        expect(screen.getByLabelText('Datos del policía y del traslado')).toHaveAttribute('placeholder', 'Grado, placa, unidad actual y destino solicitado');
    });

    it('un doble clic en Guardar manda una sola petición con el token y el payload completo', async () => {
        let soltar;
        const f = mockFetch([[(u, m) => u === '/ayudas' && m === 'POST', () => new Promise(r => { soltar = () => r(resp(201, { data: ayuda(9) })); })]]);
        const { onSaved } = montar();
        llenarMinimo();
        fireEvent.change(document.getElementById('ayuda-geographic_unit_id'), { target: { value: 'm-3' } });
        fireEvent.change(document.getElementById('ayuda-beneficiario_cedula'), { target: { value: '1000000009' } });
        guardar();
        guardar();
        expect(screen.getByRole('button', { name: 'Guardando…' })).toBeDisabled();
        expect(llamadas(f, 'POST')).toHaveLength(1);
        soltar();
        await waitFor(() => expect(onSaved).toHaveBeenCalledTimes(1));
        const c = cuerpo(f);
        expect(c).toMatchObject({ tipo: 'salud', estado: 'solicitada', solicitante_nombre: 'Carla Ejemplo Prueba', beneficiario_cedula: '1000000009', geographic_unit_id: 'm-3', prioritaria: false, entidad: null });
        expect(c.request_token).toMatch(/^[0-9a-f-]{36}$/);
    });

    it('un error 422 se muestra por campo y conserva lo escrito; el reintento usa el mismo token', async () => {
        let n = 0;
        const f = mockFetch([[(u, m) => u === '/ayudas' && m === 'POST', () => (++n === 1
            ? resp(422, { message: 'La cédula no es válida.', errors: { beneficiario_cedula: ['La cédula no es válida.'] } })
            : resp(201, { data: ayuda(9) }))]]);
        const { onSaved } = montar();
        llenarMinimo();
        fireEvent.change(document.getElementById('ayuda-descripcion'), { target: { value: 'Necesita cita' } });
        fireEvent.change(document.getElementById('ayuda-beneficiario_cedula'), { target: { value: 'abc' } });
        guardar();
        expect(await screen.findByText('La cédula no es válida.', { selector: 'p#ayuda-beneficiario_cedula-error' })).toBeInTheDocument();
        expect(screen.getAllByRole('alert').some(a => a.textContent === 'La cédula no es válida.')).toBe(true);
        expect(document.getElementById('ayuda-beneficiario_cedula')).toHaveAttribute('aria-invalid', 'true');
        expect(document.getElementById('ayuda-descripcion')).toHaveValue('Necesita cita');
        expect(screen.getByRole('button', { name: 'Guardar' })).toBeEnabled();
        fireEvent.change(document.getElementById('ayuda-beneficiario_cedula'), { target: { value: '1000000009' } });
        guardar();
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(cuerpo(f, 1).request_token).toBe(cuerpo(f, 0).request_token);
    });

    it('teléfonos y cédula viajan sin espacios ni puntos; el error municipio_id del servidor cae en el campo Municipio', async () => {
        let n = 0;
        const f = mockFetch([[(u, m) => u === '/ayudas' && m === 'POST', () => (++n === 1
            ? resp(422, { message: 'Elija un municipio de la lista.', errors: { municipio_id: ['Elija un municipio de la lista.'] } })
            : resp(201, { data: ayuda(9) }))]]);
        montar();
        llenarMinimo();
        fireEvent.change(document.getElementById('ayuda-solicitante_telefono'), { target: { value: '300 000-0001' } });
        fireEvent.change(document.getElementById('ayuda-beneficiario_cedula'), { target: { value: '1.000.000.009' } });
        guardar();
        expect(await screen.findByText('Elija un municipio de la lista.', { selector: 'p#ayuda-geographic_unit_id-error' })).toBeInTheDocument();
        expect(cuerpo(f)).toMatchObject({ solicitante_telefono: '3000000001', beneficiario_cedula: '1000000009' });
    });

    it('un 409 pregunta y «Guardar de todos modos» reenvía con confirmar_duplicado y el mismo token', async () => {
        const f = mockFetch([[(u, m) => u === '/ayudas' && m === 'POST', (u, o) => (JSON.parse(o.body).confirmar_duplicado
            ? resp(201, { data: ayuda(9) })
            : resp(409, { message: 'Ya hay una ayuda abierta para esta persona', duplicado: { id: 'a7' } }))]]);
        const { onSaved } = montar();
        llenarMinimo();
        guardar();
        const dialogo = await screen.findByRole('alertdialog');
        expect(within(dialogo).getByText('Ya hay una ayuda abierta para esta persona')).toBeInTheDocument();
        fireEvent.click(within(dialogo).getByRole('button', { name: 'Cancelar' }));
        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(llamadas(f, 'POST')).toHaveLength(1);
        expect(screen.getByLabelText(/Tipo de ayuda/)).toHaveValue('salud');
        expect(onSaved).not.toHaveBeenCalled();
        guardar();
        fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Guardar de todos modos' }));
        await waitFor(() => expect(onSaved).toHaveBeenCalledTimes(1));
        expect(cuerpo(f, 2)).toMatchObject({ confirmar_duplicado: true });
        expect(cuerpo(f, 0).confirmar_duplicado).toBeUndefined();
        expect(cuerpo(f, 2).request_token).toBe(cuerpo(f, 0).request_token);
    });

    it('un 403 o una caída de red se dicen con palabras y no cierran el formulario', async () => {
        mockFetch([[(u, m) => m === 'POST', () => resp(403, { message: 'No tiene permiso para registrar ayudas.' })]]);
        const { onSaved } = montar();
        llenarMinimo();
        guardar();
        expect(await screen.findByText('No tiene permiso para registrar ayudas.')).toBeInTheDocument();
        expect(onSaved).not.toHaveBeenCalled();
        globalThis.fetch = vi.fn(() => Promise.reject(new TypeError('network')));
        guardar();
        expect(await screen.findByText('No hay conexión con el servidor. Intente de nuevo.')).toBeInTheDocument();
    });

    it('buscar una persona registrada la vincula y se puede quitar el vínculo', async () => {
        mockFetch([
            ['/mapa-politico/search-lideres', () => resp(200, { data: [{ id: 'l1', nombre: 'Ana Registrada Ficticia', cedula: '1000000077', municipio: 'Valleverde', telefono: '3000000077' }] })],
            [(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })],
        ]);
        const f = globalThis.fetch;
        montar();
        fireEvent.change(screen.getAllByLabelText('Buscar una persona ya registrada')[0], { target: { value: 'Ana Reg' } });
        fireEvent.click(await screen.findByRole('button', { name: /Ana Registrada Ficticia/ }));
        expect(document.getElementById('ayuda-solicitante_nombre')).toHaveValue('Ana Registrada Ficticia');
        expect(screen.getByText(/Ficha registrada:/)).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'otra' } });
        guardar();
        await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
        expect(JSON.parse(llamadas(f, 'POST')[0][1].body)).toMatchObject({ solicitante_lider_id: 'l1', solicitante_telefono: '3000000077' });
        fireEvent.click(screen.getByRole('button', { name: 'Quitar vínculo' }));
        expect(screen.queryByText(/Ficha registrada:/)).toBeNull();
    });

    it('cerrar con datos sin guardar pregunta «¿Salir sin guardar?»; sin datos cierra directo', () => {
        mockFetch([]);
        const { onClose } = montar();
        fireEvent.click(screen.getByRole('button', { name: 'Cerrar' }));
        expect(onClose).toHaveBeenCalledTimes(1);
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
        fireEvent.keyDown(screen.getByRole('dialog', { name: 'Nueva ayuda' }), { key: 'Escape' });
        const d = screen.getByRole('alertdialog');
        expect(within(d).getByText('¿Salir sin guardar?')).toBeInTheDocument();
        fireEvent.click(within(d).getByRole('button', { name: 'Cancelar' }));
        expect(onClose).toHaveBeenCalledTimes(1);
        expect(screen.getByLabelText(/Tipo de ayuda/)).toHaveValue('salud');
        fireEvent.click(document.querySelector('[class*="bg-black/50"]'));
        fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Salir' }));
        expect(onClose).toHaveBeenCalledTimes(2);
    });

    it('al cerrar el aviso de duplicado con Escape el foco vuelve al formulario y el siguiente Escape sigue funcionando', async () => {
        mockFetch([[(u, m) => m === 'POST', () => resp(409, { message: 'Ya hay una ayuda abierta para esta persona.', duplicado: { id: 'a7' } })]]);
        montar();
        llenarMinimo();
        guardar();
        const d = await screen.findByRole('alertdialog');
        fireEvent.keyDown(d, { key: 'Escape' });
        expect(screen.queryByRole('alertdialog')).toBeNull();
        await waitFor(() => expect(screen.getByRole('button', { name: 'Guardar' })).toHaveFocus());
        fireEvent.keyDown(document.activeElement, { key: 'Escape' });
        expect(await screen.findByText('¿Salir sin guardar?')).toBeInTheDocument();
    });

    it('el título del aviso de duplicado no se repite aunque el servidor ponga punto final', async () => {
        mockFetch([[(u, m) => m === 'POST', () => resp(409, { message: 'Ya hay una ayuda abierta para esta persona.', duplicado: { id: 'a7' } })]]);
        montar();
        llenarMinimo();
        guardar();
        const d = await screen.findByRole('alertdialog');
        expect(within(d).getAllByText(/Ya hay una ayuda abierta/)).toHaveLength(1);
        expect(within(d).getByText('¿Desea guardar esta ayuda de todos modos?')).toBeInTheDocument();
    });

    it('con territorio limitado el municipio es obligatorio y se avisa con claridad', async () => {
        const f = mockFetch([]);
        montar({ municipios, territorioLimitado: true });
        expect(screen.getByLabelText(/Municipio/)).toBeInTheDocument();
        expect(screen.getByText(/Su territorio es limitado/)).toBeInTheDocument();
        expect(within(document.getElementById('ayuda-geographic_unit_id')).queryByText('Sin municipio')).toBeNull();
        expect(within(document.getElementById('ayuda-geographic_unit_id')).getByText('Valleverde')).toBeInTheDocument();
        llenarMinimo();
        guardar();
        expect(await screen.findByText(/Elija el municipio: su territorio es limitado/)).toBeInTheDocument();
        expect(llamadas(f, 'POST')).toHaveLength(0);
    });

    it('sin el aviso de territorio limitado el municipio es opcional aunque la lista sea corta', async () => {
        const f = mockFetch([[(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })]]);
        const { onSaved } = montar({ municipios });
        expect(within(document.getElementById('ayuda-geographic_unit_id')).getByText('Sin municipio')).toBeInTheDocument();
        llenarMinimo();
        guardar();
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(cuerpo(f).geographic_unit_id).toBeNull();
    });

    it('al editar no ofrece estado (se cambia con «Cambiar estado») y manda PUT', async () => {
        const f = mockFetch([[(u, m) => u === '/ayudas/a1' && m === 'PUT', () => resp(200, { data: ayuda(1) })]]);
        const { onSaved } = montar({ ayuda: ayuda(1) });
        expect(screen.getByRole('dialog', { name: 'Editar ayuda' })).toBeInTheDocument();
        expect(document.getElementById('ayuda-estado')).toBeNull();
        expect(document.getElementById('ayuda-solicitante_nombre')).toHaveValue('Carla Ejemplo Prueba');
        fireEvent.change(document.getElementById('ayuda-descripcion'), { target: { value: '' } });
        guardar();
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        const [, o] = llamadas(f, 'PUT')[0];
        const c = JSON.parse(o.body);
        expect(c.estado).toBeUndefined();
        expect(c.descripcion).toBeNull();
    });
});
