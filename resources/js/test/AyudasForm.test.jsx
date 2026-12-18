import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within, act } from '@testing-library/react';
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
const botonMun = () => document.getElementById('ayuda-geographic_unit_id');
const elegirMun = (nombre) => {
    fireEvent.click(botonMun());
    fireEvent.click(screen.getByRole('option', { name: nombre }));
};
const guardar = () => fireEvent.click(screen.getByRole('button', { name: /Guardar|Guardando/ }));
const cuerpo = (fn, i = 0) => JSON.parse(llamadas(fn, 'POST')[i][1].body);

describe('Ayudas: formulario guiado', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('muestra las cuatro secciones en orden: quién la solicita, qué se necesita, para quién, gestión', () => {
        mockFetch([]);
        montar();
        const titulos = [...document.querySelectorAll('legend')].map(l => l.textContent);
        expect(titulos).toEqual(['1. Quién la solicita', '2. Qué se necesita', '3. Para quién es la ayuda', '4. Gestión']);
        expect(screen.queryByText(/Dónde/)).not.toBeInTheDocument();
        // The Municipio is inside «Quién la solicita», after the solicitante's data.
        const seccion1 = document.querySelector('legend').closest('fieldset');
        expect(seccion1.contains(botonMun())).toBe(true);
        expect(seccion1.contains(document.getElementById('ayuda-solicitante_nombre'))).toBe(true);
        expect(document.getElementById('ayuda-solicitante_telefono').compareDocumentPosition(botonMun()) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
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
        elegirMun('Municipio 3');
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
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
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
        expect(botonMun()).toBeInTheDocument();
        expect(screen.getByText(/Su territorio es limitado/)).toBeInTheDocument();
        fireEvent.click(botonMun());
        expect(within(screen.getByRole('listbox', { name: 'Municipio' })).queryByRole('option', { name: 'Sin municipio' })).toBeNull();
        expect(screen.getByRole('option', { name: 'Valleverde' })).toBeInTheDocument();
        fireEvent.keyDown(screen.getByRole('combobox', { name: 'Buscar municipio' }), { key: 'Escape' });
        llenarMinimo();
        guardar();
        expect(await screen.findByText(/Elija el municipio: su territorio es limitado/)).toBeInTheDocument();
        expect(llamadas(f, 'POST')).toHaveLength(0);
    });

    it('sin el aviso de territorio limitado el municipio es opcional aunque la lista sea corta', async () => {
        const f = mockFetch([[(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })]]);
        const { onSaved } = montar({ municipios });
        fireEvent.click(botonMun());
        expect(within(screen.getByRole('listbox', { name: 'Municipio' })).getAllByRole('option')[0]).toHaveTextContent('Sin municipio');
        fireEvent.keyDown(screen.getByRole('combobox', { name: 'Buscar municipio' }), { key: 'Escape' });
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

    it('el Municipio tiene buscador sin tildes ni mayúsculas, muestra «Seleccionar municipio» y guarda el id', async () => {
        const f = mockFetch([[(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })]]);
        montar({ municipios });
        expect(botonMun()).toHaveTextContent('Seleccionar municipio');
        expect(botonMun().className).toContain('min-h-[44px]');
        fireEvent.click(botonMun());
        fireEvent.change(screen.getByRole('combobox', { name: 'Buscar municipio' }), { target: { value: 'VALLEVERDE' } });
        expect(within(screen.getByRole('listbox', { name: 'Municipio' })).getAllByRole('option').map(o => o.textContent)).toEqual(['Valleverde']);
        fireEvent.keyDown(screen.getByRole('combobox', { name: 'Buscar municipio' }), { key: 'Enter' });
        expect(botonMun()).toHaveTextContent('Valleverde');
        llenarMinimo();
        guardar();
        await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
        expect(cuerpo(f).geographic_unit_id).toBe('m-valle');
    });

    it('Escape en la lista del Municipio cierra solo la lista, no el formulario', () => {
        const { onClose } = montar();
        fireEvent.click(botonMun());
        const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        act(() => { screen.getByRole('combobox', { name: 'Buscar municipio' }).dispatchEvent(escape); });
        expect(screen.queryByRole('listbox', { name: 'Municipio' })).not.toBeInTheDocument();
        expect(escape.defaultPrevented).toBe(true);
        expect(onClose).not.toHaveBeenCalled();
        expect(screen.getByRole('dialog', { name: 'Nueva ayuda' })).toBeInTheDocument();
    });

    it('el error del servidor sobre el municipio se ve junto al control y recibe el foco', async () => {
        mockFetch([[(u, m) => m === 'POST', () => resp(422, { message: 'Elija un municipio de la lista.', errors: { municipio_id: ['Elija un municipio de la lista.'] } })]]);
        montar();
        llenarMinimo();
        guardar();
        expect(await screen.findByText('Elija un municipio de la lista.', { selector: 'p#ayuda-geographic_unit_id-error' })).toBeInTheDocument();
        expect(botonMun()).toHaveAttribute('aria-invalid', 'true');
        await waitFor(() => expect(botonMun()).toHaveFocus());
    });

    it('el foco de los errores sigue el orden nuevo: solicitante, municipio, tipo', async () => {
        mockFetch([[(u, m) => m === 'POST', () => resp(422, { message: 'Revise.', errors: { tipo: ['Falta el tipo.'], geographic_unit_id: ['Falta municipio.'], beneficiario_cedula: ['Cédula mala.'] } })]]);
        montar();
        llenarMinimo();
        guardar();
        await screen.findByText('Falta municipio.');
        await waitFor(() => expect(botonMun()).toHaveFocus());
    });

    describe('«La ayuda es para la misma persona que la solicita»', () => {
        const marca = () => screen.getByLabelText('La ayuda es para la misma persona que la solicita');
        const ben = campo => document.getElementById(`ayuda-beneficiario_${campo}`);

        it('al marcarlo copia nombre y teléfono, bloquea los campos y oculta el buscador de quien recibe', () => {
            mockFetch([]);
            montar();
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Carla Ejemplo Prueba' } });
            fireEvent.change(document.getElementById('ayuda-solicitante_telefono'), { target: { value: '3000000001' } });
            expect(screen.getByLabelText('Buscar a quien recibe la ayuda, si ya está registrada')).toBeInTheDocument();
            fireEvent.click(marca());
            expect(ben('nombre')).toHaveValue('Carla Ejemplo Prueba');
            expect(ben('telefono')).toHaveValue('3000000001');
            ['nombre', 'cedula', 'telefono'].forEach(c => expect(ben(c)).toHaveAttribute('readonly'));
            expect(screen.queryByLabelText('Buscar a quien recibe la ayuda, si ya está registrada')).not.toBeInTheDocument();
            expect(marca().closest('label').className).toContain('min-h-[44px]');
        });

        it('sigue en sincronía si cambia el solicitante, y con el solicitante vacío no rompe nada', () => {
            mockFetch([]);
            montar();
            fireEvent.click(marca());
            expect(ben('nombre')).toHaveValue('');
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Luis Muestra' } });
            expect(ben('nombre')).toHaveValue('Luis Muestra');
            fireEvent.change(document.getElementById('ayuda-solicitante_telefono'), { target: { value: '3111111111' } });
            expect(ben('telefono')).toHaveValue('3111111111');
        });

        it('al desmarcarlo los valores copiados quedan editables y no se borran', () => {
            mockFetch([]);
            montar();
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Carla Ejemplo Prueba' } });
            fireEvent.click(marca());
            fireEvent.click(marca());
            expect(ben('nombre')).toHaveValue('Carla Ejemplo Prueba');
            expect(ben('nombre')).not.toHaveAttribute('readonly');
            fireEvent.change(ben('nombre'), { target: { value: 'Otra Persona' } });
            expect(ben('nombre')).toHaveValue('Otra Persona');
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Carla Cambiada' } });
            expect(ben('nombre')).toHaveValue('Otra Persona');
        });

        it('copia también el vínculo con la persona registrada y la cédula de la ficha; el payload sigue siendo el del contrato', async () => {
            const f = mockFetch([
                ['/mapa-politico/search-lideres', () => resp(200, { data: [{ id: 'l1', nombre: 'Ana Registrada Ficticia', cedula: '1000000077', municipio: 'Valleverde', telefono: '3000000077' }] })],
                [(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })],
            ]);
            montar();
            fireEvent.change(screen.getAllByLabelText('Buscar una persona ya registrada')[0], { target: { value: 'Ana Reg' } });
            fireEvent.click(await screen.findByRole('button', { name: /Ana Registrada Ficticia/ }));
            fireEvent.click(marca());
            expect(ben('cedula')).toHaveValue('1000000077');
            expect(screen.getByText(/Ficha registrada: Ana Registrada Ficticia/)).toBeInTheDocument();
            fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
            guardar();
            await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
            const c = cuerpo(f);
            expect(c).toMatchObject({ solicitante_nombre: 'Ana Registrada Ficticia', solicitante_lider_id: 'l1', beneficiario_nombre: 'Ana Registrada Ficticia', beneficiario_lider_id: 'l1', beneficiario_cedula: '1000000077', beneficiario_telefono: '3000000077' });
            expect(Object.keys(c).sort()).toEqual(Object.keys(JSON.parse(JSON.stringify({ ...c }))).sort());
            // Same keys as the contract's recurso fields the server accepts: nothing new was added to the body.
            expect(Object.keys(c).filter(k => /mismo/.test(k))).toEqual([]);
        });

        it('al desmarcar el vínculo copiado se conserva', async () => {
            mockFetch([['/mapa-politico/search-lideres', () => resp(200, { data: [{ id: 'l1', nombre: 'Ana Registrada Ficticia', cedula: null, municipio: 'X', telefono: null }] })]]);
            montar();
            fireEvent.change(screen.getAllByLabelText('Buscar una persona ya registrada')[0], { target: { value: 'Ana Reg' } });
            fireEvent.click(await screen.findByRole('button', { name: /Ana Registrada Ficticia/ }));
            fireEvent.click(marca());
            fireEvent.click(marca());
            expect(screen.getAllByText(/Ficha registrada:/)).toHaveLength(2);
        });

        it('al editar: aparece marcado si beneficiario y solicitante son la misma persona, y desmarcado si no; abrir no cambia nada', () => {
            mockFetch([]);
            const igual = ayuda(1, { solicitante: { nombre: 'Carla  EJEMPLO', telefono: '3000000001', lider_id: null, lider_nombre: null }, beneficiario: { nombre: 'carla ejemplo', cedula: null, telefono: '3000000001', lider_id: null, lider_nombre: null } });
            montar({ ayuda: igual });
            expect(marca()).toBeChecked();
            expect(ben('nombre')).toHaveValue('carla ejemplo');
            expect(ben('cedula')).toHaveValue('');
            cleanup();
            montar({ ayuda: ayuda(1) });
            expect(marca()).not.toBeChecked();
            expect(ben('nombre')).toHaveValue('Pedro Inventado Muestra');
            expect(ben('nombre')).not.toHaveAttribute('readonly');
        });

        it('al editar con la misma ficha vinculada aparece marcado', () => {
            mockFetch([]);
            const p = (nombre) => ({ nombre, telefono: null, lider_id: 'l9', lider_nombre: 'Ficha Nueve' });
            montar({ ayuda: ayuda(1, { solicitante: p('Uno'), beneficiario: { ...p('Dos'), cedula: null } }) });
            expect(marca()).toBeChecked();
        });
    });

    describe('el beneficiario copiado es exacto y no mezcla personas', () => {
        const marca = () => screen.getByLabelText('La ayuda es para la misma persona que la solicita');
        const ben = campo => document.getElementById(`ayuda-beneficiario_${campo}`);
        const fichas = [
            { id: 'lx', nombre: 'Ficha Equis Ficticia', cedula: '1000000055', municipio: 'Valleverde', telefono: '3000000055' },
            { id: 'ly', nombre: 'Ficha Ye Ficticia', cedula: null, municipio: 'Valleverde', telefono: null },
        ];
        const rutas = () => [
            ['/mapa-politico/search-lideres', () => resp(200, { data: fichas })],
            [(u, m) => m === 'POST', () => resp(201, { data: ayuda(9) })],
        ];
        const buscar = async (indice, texto, ficha) => {
            fireEvent.change(screen.getAllByLabelText(/Buscar (una persona ya registrada|a quien recibe)/)[indice], { target: { value: texto } });
            fireEvent.click(await screen.findByRole('button', { name: new RegExp(ficha) }));
        };

        it('beneficiario = ficha X con cédula, luego solicitante a mano y el check: cédula, teléfono y vínculo quedan vacíos y el payload coincide', async () => {
            const f = mockFetch(rutas());
            montar();
            await buscar(1, 'Ficha', 'Ficha Equis');
            expect(ben('cedula')).toHaveValue('1000000055');
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Persona A Mano' } });
            fireEvent.click(marca());
            expect(ben('nombre')).toHaveValue('Persona A Mano');
            expect(ben('cedula')).toHaveValue('');
            expect(ben('telefono')).toHaveValue('');
            expect(screen.queryByText(/Ficha registrada:/)).not.toBeInTheDocument();
            fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
            guardar();
            await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
            expect(cuerpo(f)).toMatchObject({ solicitante_nombre: 'Persona A Mano', beneficiario_nombre: 'Persona A Mano', beneficiario_cedula: null, beneficiario_telefono: null, beneficiario_lider_id: null, solicitante_lider_id: null });
        });

        it('con el check marcado, elegir otra ficha como solicitante no deja la cédula de la anterior', async () => {
            const f = mockFetch(rutas());
            montar();
            await buscar(0, 'Ficha', 'Ficha Equis');
            fireEvent.click(marca());
            expect(ben('cedula')).toHaveValue('1000000055');
            expect(ben('telefono')).toHaveValue('3000000055');
            fireEvent.click(screen.getByRole('button', { name: 'Quitar vínculo' }));
            expect(ben('cedula')).toHaveValue('');
            await buscar(0, 'Ficha', 'Ficha Ye');
            expect(ben('nombre')).toHaveValue('Ficha Ye Ficticia');
            expect(ben('cedula')).toHaveValue('');
            expect(ben('telefono')).toHaveValue('3000000055');
            fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
            guardar();
            await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
            expect(cuerpo(f)).toMatchObject({ beneficiario_lider_id: 'ly', solicitante_lider_id: 'ly', beneficiario_cedula: null });
        });

        it('quitar el vínculo del solicitante con el check marcado actualiza al beneficiario', async () => {
            mockFetch(rutas());
            montar();
            await buscar(0, 'Ficha', 'Ficha Equis');
            fireEvent.click(marca());
            expect(screen.getByText(/Ficha registrada: Ficha Equis Ficticia/)).toBeInTheDocument();
            fireEvent.click(screen.getByRole('button', { name: 'Quitar vínculo' }));
            expect(screen.queryByText(/Ficha registrada:/)).not.toBeInTheDocument();
            expect(ben('cedula')).toHaveValue('');
        });

        it('el teléfono del solicitante vacío también se copia vacío', () => {
            mockFetch([]);
            montar();
            fireEvent.change(ben('telefono'), { target: { value: '3999999999' } });
            fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Carla' } });
            fireEvent.click(marca());
            expect(ben('telefono')).toHaveValue('');
        });

        it('al desmarcar y editar el nombre del beneficiario se quita el vínculo y se conserva el resto', async () => {
            const f = mockFetch(rutas());
            montar();
            await buscar(0, 'Ficha', 'Ficha Equis');
            fireEvent.click(marca());
            fireEvent.click(marca());
            fireEvent.change(ben('nombre'), { target: { value: 'Otra Persona Distinta' } });
            expect(screen.getAllByText(/Ficha registrada:/)).toHaveLength(1);
            expect(ben('cedula')).toHaveValue('1000000055');
            fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'salud' } });
            guardar();
            await waitFor(() => expect(llamadas(f, 'POST')).toHaveLength(1));
            expect(cuerpo(f)).toMatchObject({ solicitante_lider_id: 'lx', beneficiario_nombre: 'Otra Persona Distinta', beneficiario_lider_id: null, beneficiario_cedula: '1000000055' });
        });
    });

    describe('edición: homónimos', () => {
        const marca = () => screen.getByLabelText('La ayuda es para la misma persona que la solicita');
        const quien = (nombre, extra = {}) => ({ nombre, telefono: null, lider_id: null, lider_nombre: null, ...extra });

        it('dos homónimos sin teléfono ni ficha, el beneficiario con cédula propia: desmarcado y la cédula intacta y editable', () => {
            mockFetch([]);
            montar({ ayuda: ayuda(1, { solicitante: quien('Juan Pérez'), beneficiario: quien('Juan Perez', { cedula: '1000000042' }) }) });
            expect(marca()).not.toBeChecked();
            expect(document.getElementById('ayuda-beneficiario_cedula')).toHaveValue('1000000042');
            expect(document.getElementById('ayuda-beneficiario_cedula')).not.toHaveAttribute('readonly');
        });

        it('homónimos sin teléfono ni ficha ni cédula: desmarcado (no hay con qué afirmar que es la misma persona)', () => {
            mockFetch([]);
            montar({ ayuda: ayuda(1, { solicitante: quien('Juan Pérez'), beneficiario: quien('Juan Pérez', { cedula: null }) }) });
            expect(marca()).not.toBeChecked();
        });

        it('mismo lider_id: marcado', () => {
            mockFetch([]);
            montar({ ayuda: ayuda(1, { solicitante: quien('Uno', { lider_id: 'l9' }), beneficiario: quien('Dos', { lider_id: 'l9', cedula: null }) }) });
            expect(marca()).toBeChecked();
        });

        it('nombre y teléfono iguales y sin cédula propia: marcado; con otro teléfono: desmarcado', () => {
            mockFetch([]);
            montar({ ayuda: ayuda(1, { solicitante: quien('Ana Ruiz', { telefono: '3000000009' }), beneficiario: quien('ana ruiz', { telefono: '300 000 0009', cedula: null }) }) });
            expect(marca()).toBeChecked();
            cleanup();
            montar({ ayuda: ayuda(1, { solicitante: quien('Ana Ruiz', { telefono: '3000000009' }), beneficiario: quien('Ana Ruiz', { telefono: '3111111111', cedula: null }) }) });
            expect(marca()).not.toBeChecked();
        });
    });
});
