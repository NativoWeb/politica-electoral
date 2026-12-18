import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within, act } from '@testing-library/react';
import { ayuda, catalogos as base, llamadas, mockFetch, municipiosSantander, resp } from './ayudasFixtures';
import AyudaFormModal from '@/Components/Ayudas/AyudaFormModal';

const catalogos = { ...base, entidades: [...base.entidades, { codigo: 'otra', etiqueta: 'Otra' }] };

const montar = (props = {}) => {
    const onSaved = vi.fn();
    const onClose = vi.fn();
    const onCatalogoCreado = vi.fn();
    render(<AyudaFormModal catalogos={catalogos} municipios={municipiosSantander} onSaved={onSaved} onClose={onClose} onCatalogoCreado={onCatalogoCreado} {...props} />);
    return { onSaved, onClose, onCatalogoCreado };
};
const selEntidad = () => document.getElementById('ayuda-entidad');
const selTipo = () => document.getElementById('ayuda-tipo');
const opciones = sel => [...sel.querySelectorAll('option')].map(o => o.textContent);
const campo = nombre => screen.getByLabelText(nombre);
const post = (f, i = 0) => llamadas(f, 'POST').filter(([u]) => String(u).startsWith('/ayudas/catalogos'))[i];
const ruta = (clase, handler) => [(u, m) => u === `/ayudas/catalogos/${clase}` && m === 'POST', handler];

describe('Ayudas: crear entidad o tipo desde «Otra/Otro»', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('al elegir «Otra» en la entidad aparece el campo con su botón, y en el tipo (Otra ayuda) el de tipo de ayuda', () => {
        mockFetch([]);
        montar();
        expect(screen.queryByLabelText('Escriba el nombre de la entidad')).toBeNull();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        expect(campo('Escriba el nombre de la entidad')).toHaveFocus();
        expect(selEntidad()).toHaveValue('otra');
        const crear = screen.getByRole('button', { name: 'Crear y usar' });
        expect(crear.className).toContain('min-h-[44px]');
        expect(crear.className).toContain('text-[15px]');
        fireEvent.change(selTipo(), { target: { value: 'otra' } });
        expect(campo('Escriba el nombre del tipo de ayuda')).toBeInTheDocument();
    });

    it('201: agrega el ítem antes de «Otra», lo deja seleccionado, cierra el campo y avisa; el payload de la ayuda lleva su clave', async () => {
        const f = mockFetch([
            ruta('entidades', () => resp(201, { item: { id: 'e9', clave: 'defensoria', etiqueta: 'Defensoría Ficticia' } })),
            [(u, m) => u === '/ayudas' && m === 'POST', () => resp(201, { data: ayuda(9) })],
        ]);
        const { onCatalogoCreado, onSaved } = montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        fireEvent.change(campo('Escriba el nombre de la entidad'), { target: { value: '  Defensoría Ficticia ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        await waitFor(() => expect(selEntidad()).toHaveValue('defensoria'));
        expect(JSON.parse(post(f)[1].body)).toEqual({ nombre: 'Defensoría Ficticia' });
        const lista = opciones(selEntidad());
        expect(lista.at(-1)).toBe('Otra');
        expect(lista.at(-2)).toBe('Defensoría Ficticia');
        expect(screen.queryByLabelText('Escriba el nombre de la entidad')).toBeNull();
        expect(screen.getByText('Entidad creada: Defensoría Ficticia')).toBeInTheDocument();
        expect(onCatalogoCreado).toHaveBeenCalledWith('entidades', { codigo: 'defensoria', etiqueta: 'Defensoría Ficticia' });
        await waitFor(() => expect(selEntidad()).toHaveFocus());

        fireEvent.change(selTipo(), { target: { value: 'salud' } });
        fireEvent.change(document.getElementById('ayuda-solicitante_nombre'), { target: { value: 'Carla Ejemplo' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar' }));
        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        const c = JSON.parse(llamadas(f, 'POST').find(([u]) => u === '/ayudas')[1].body);
        expect(c.entidad).toBe('defensoria');
        expect(Object.keys(c).sort()).toEqual(['beneficiario_cedula', 'beneficiario_lider_id', 'beneficiario_nombre', 'beneficiario_telefono', 'descripcion', 'detalle', 'entidad', 'entidad_detalle', 'estado', 'fecha_solicitud', 'geographic_unit_id', 'prioritaria', 'request_token', 'solicitante_lider_id', 'solicitante_nombre', 'solicitante_telefono', 'tipo'].sort());
    });

    it('tipo: crea con 201 en /ayudas/catalogos/tipos, lo selecciona y avisa «Tipo de ayuda creado»', async () => {
        const f = mockFetch([ruta('tipos', () => resp(201, { item: { id: 't9', clave: 'vivienda', etiqueta: 'Vivienda Ficticia' } }))]);
        montar();
        fireEvent.change(selTipo(), { target: { value: 'otra' } });
        const caja = campo('Escriba el nombre del tipo de ayuda');
        fireEvent.change(caja, { target: { value: 'Vivienda Ficticia' } });
        fireEvent.keyDown(caja, { key: 'Enter' });
        await waitFor(() => expect(selTipo()).toHaveValue('vivienda'));
        expect(post(f)[0]).toBe('/ayudas/catalogos/tipos');
        expect(screen.getByText('Tipo de ayuda creado: Vivienda Ficticia')).toBeInTheDocument();
        expect(opciones(selTipo()).at(-1)).toBe('Otra ayuda');
    });

    it('409: no duplica, selecciona el existente y lo dice', async () => {
        mockFetch([ruta('entidades', () => resp(409, { message: 'Ya existe.', existente: { id: 'e2', clave: 'hospital', etiqueta: 'Hospital o clínica' } }))]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        fireEvent.change(campo('Escriba el nombre de la entidad'), { target: { value: 'Hospital  clinica de la region' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        await waitFor(() => expect(selEntidad()).toHaveValue('hospital'));
        expect(screen.getByText('Ya existe «Hospital o clínica». Se usó la existente.')).toBeInTheDocument();
        expect(opciones(selEntidad()).filter(t => t === 'Hospital o clínica')).toHaveLength(1);
        expect(screen.queryByLabelText('Escriba el nombre de la entidad')).toBeNull();
    });

    it('409 de un ítem inactivo: muestra el mensaje del servidor y no lo selecciona', async () => {
        mockFetch([ruta('entidades', () => resp(409, { message: 'La entidad «Antigua» existe pero está inactiva.', existente: { id: 'e5', clave: 'antigua', etiqueta: 'Antigua' }, inactivo: true }))]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        fireEvent.change(campo('Escriba el nombre de la entidad'), { target: { value: 'Antigua' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        expect(await screen.findByText('La entidad «Antigua» existe pero está inactiva.')).toBeInTheDocument();
        expect(selEntidad()).toHaveValue('otra');
        expect(campo('Escriba el nombre de la entidad')).toHaveValue('Antigua');
    });

    it('comprobación en vivo: tildes, mayúsculas, espacios y puntuación; «Usar la existente» no llama al servidor', () => {
        const f = mockFetch([]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        const caja = campo('Escriba el nombre de la entidad');
        for (const v of ['  policia   NACIONAL ', 'Policía, Nacional.', 'POLICÍA-NACIONAL!!']) {
            fireEvent.change(caja, { target: { value: v } });
            expect(screen.getByText('Ya existe: Policía Nacional')).toBeInTheDocument();
        }
        fireEvent.change(caja, { target: { value: 'Policía Regional' } });
        expect(screen.queryByText(/Ya existe:/)).toBeNull();
        expect(screen.getByRole('button', { name: 'Crear y usar' })).toBeInTheDocument();
        fireEvent.change(caja, { target: { value: 'policia nacional' } });
        fireEvent.click(screen.getByRole('button', { name: 'Usar la existente' }));
        expect(selEntidad()).toHaveValue('policia');
        expect(llamadas(f, 'POST')).toHaveLength(0);
        expect(screen.getByText('Ya existe «Policía Nacional». Se usó la existente.')).toBeInTheDocument();
    });

    it('doble clic en «Crear y usar»: una sola petición y el botón queda deshabilitado', async () => {
        let soltar;
        const f = mockFetch([ruta('entidades', () => new Promise(r => { soltar = () => r(resp(201, { item: { id: 'e9', clave: 'nueva', etiqueta: 'Nueva Ficticia' } })); }))]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        fireEvent.change(campo('Escriba el nombre de la entidad'), { target: { value: 'Nueva Ficticia' } });
        const b = screen.getByRole('button', { name: 'Crear y usar' });
        fireEvent.click(b);
        fireEvent.click(b);
        expect(screen.getByRole('button', { name: 'Creando…' })).toBeDisabled();
        expect(llamadas(f, 'POST')).toHaveLength(1);
        await act(async () => { soltar(); });
        await waitFor(() => expect(selEntidad()).toHaveValue('nueva'));
    });

    it('422 junto al campo con foco; 403 con su mensaje; 429 y red caída sin perder lo escrito', async () => {
        let n = 0;
        const respuestas = [
            () => resp(422, { message: 'El nombre no es válido.', errors: { nombre: ['El nombre no es válido.'] } }),
            () => resp(403, { message: 'No.' }),
            () => resp(429, {}),
        ];
        mockFetch([ruta('entidades', () => respuestas[n++]())]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        const caja = () => campo('Escriba el nombre de la entidad');
        fireEvent.change(caja(), { target: { value: 'X' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        expect(await screen.findByText('El nombre no es válido.')).toBeInTheDocument();
        await waitFor(() => expect(caja()).toHaveFocus());
        expect(caja()).toHaveAttribute('aria-invalid', 'true');
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        expect(await screen.findByText('No tiene permiso para crear entidades nuevas')).toBeInTheDocument();
        expect(caja()).toHaveValue('X');
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        expect(await screen.findByText(/Demasiados intentos/)).toBeInTheDocument();
        globalThis.fetch = vi.fn(() => Promise.reject(new TypeError('network')));
        fireEvent.click(screen.getByRole('button', { name: 'Crear y usar' }));
        expect(await screen.findByText('No hay conexión con el servidor. Intente de nuevo.')).toBeInTheDocument();
        expect(caja()).toHaveValue('X');
        expect(selEntidad()).toHaveValue('otra');
    });

    it('cancelar vuelve a la opción anterior y devuelve el foco; Escape cierra solo el campo, no el modal', async () => {
        mockFetch([]);
        const { onClose } = montar();
        fireEvent.change(selEntidad(), { target: { value: 'secretaria_salud' } });
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        fireEvent.change(campo('Escriba el nombre de la entidad'), { target: { value: 'algo' } });
        fireEvent.click(screen.getAllByRole('button', { name: 'Cancelar' })[0]);
        expect(selEntidad()).toHaveValue('secretaria_salud');
        expect(screen.queryByLabelText('Escriba el nombre de la entidad')).toBeNull();
        await waitFor(() => expect(selEntidad()).toHaveFocus());

        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        act(() => { campo('Escriba el nombre de la entidad').dispatchEvent(escape); });
        expect(escape.defaultPrevented).toBe(true);
        expect(screen.queryByLabelText('Escriba el nombre de la entidad')).toBeNull();
        expect(selEntidad()).toHaveValue('secretaria_salud');
        expect(onClose).not.toHaveBeenCalled();
        expect(screen.getByRole('dialog', { name: 'Nueva ayuda' })).toBeInTheDocument();
    });

    it('Enter en el campo crea y no envía el formulario de la ayuda', async () => {
        const f = mockFetch([ruta('entidades', () => resp(201, { item: { id: 'e9', clave: 'nueva', etiqueta: 'Nueva Ficticia' } }))]);
        montar();
        fireEvent.change(selEntidad(), { target: { value: 'otra' } });
        const caja = campo('Escriba el nombre de la entidad');
        fireEvent.change(caja, { target: { value: 'Nueva Ficticia' } });
        fireEvent.keyDown(caja, { key: 'Enter' });
        await waitFor(() => expect(selEntidad()).toHaveValue('nueva'));
        expect(llamadas(f, 'POST').filter(([u]) => u === '/ayudas')).toHaveLength(0);
    });

    it('edición: una ayuda con una entidad o tipo creado lo muestra seleccionado', () => {
        mockFetch([]);
        const cat = { ...catalogos, entidades: [{ codigo: 'defensoria', etiqueta: 'Defensoría Ficticia' }, ...catalogos.entidades], tipos: [{ codigo: 'vivienda', etiqueta: 'Vivienda Ficticia' }, ...catalogos.tipos] };
        montar({ catalogos: cat, ayuda: ayuda(1, { entidad: { codigo: 'defensoria', etiqueta: 'Defensoría Ficticia' }, tipo: { codigo: 'vivienda', etiqueta: 'Vivienda Ficticia' } }) });
        expect(selEntidad()).toHaveValue('defensoria');
        expect(selTipo()).toHaveValue('vivienda');
        expect(within(selEntidad()).getByRole('option', { name: 'Defensoría Ficticia' }).selected).toBe(true);
    });
});
