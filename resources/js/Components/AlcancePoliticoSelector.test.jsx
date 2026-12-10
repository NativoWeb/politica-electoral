import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within, cleanup } from '@testing-library/react';

import AlcancePoliticoSelector from './AlcancePoliticoSelector';
import { resetAllMunicipiosCache } from '@/lib/useAllMunicipios';

const MUNICIPIOS = [
    { id: 'm-pie', name: 'Piedecuesta', provincia: 'Metropolitana' },
    { id: 'm-flo', name: 'Floridablanca', provincia: 'Metropolitana' },
    { id: 'm-giron', name: 'Girón', provincia: 'Metropolitana' },
    { id: 'm-bga', name: 'Bucaramanga', provincia: 'Metropolitana' },
];

function json(body, status = 200) {
    return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
}

const respuestaOk = (ids) => ({
    success: true,
    message: 'Alcance político guardado.',
    alcance_politico: ids.map(id => ({ id, nombre: MUNICIPIOS.find(m => m.id === id).name, provincia: 'Metropolitana' })),
    asignaciones_electo: [],
    alcance_fuera_de_territorio: 0,
});

function montar(props = {}) {
    const onSaved = vi.fn();
    const onMensaje = vi.fn();
    render(
        <AlcancePoliticoSelector
            liderId="l1"
            origenId="m-pie"
            origenNombre="Piedecuesta"
            alcance={[]}
            editable
            municipios={MUNICIPIOS}
            onSaved={onSaved}
            onMensaje={onMensaje}
            {...props}
        />,
    );
    return { onSaved, onMensaje };
}

const abrirLista = () => fireEvent.click(screen.getByRole('button', { name: 'Agregar municipio' }));
const puts = () => globalThis.fetch.mock.calls.filter(([, o]) => o?.method === 'PUT');

describe('AlcancePoliticoSelector', () => {
    const original = globalThis.fetch;
    beforeEach(() => {
        resetAllMunicipiosCache();
        globalThis.fetch = vi.fn((url) => (String(url).includes('municipios-todos') ? json({ data: MUNICIPIOS }) : json({}, 404)));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('marca municipios con el buscador, los muestra como chips y guarda el conjunto con un solo PUT', async () => {
        const { onSaved, onMensaje } = montar();
        globalThis.fetch.mockImplementation((url, o) => (o?.method === 'PUT' ? json(respuestaOk(['m-flo', 'm-giron'])) : json({ data: MUNICIPIOS })));

        expect(screen.getByText('Sin alcance político marcado.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Guardar alcance' })).toBeDisabled();

        abrirLista();
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar municipio' }), { target: { value: 'florida' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /Floridablanca/ }));
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar municipio' }), { target: { value: 'giron' } });
        fireEvent.click(screen.getByRole('checkbox', { name: /Girón/ }));

        const chips = screen.getByRole('list', { name: 'Municipios de alcance político elegidos' });
        expect(within(chips).getByText(/Floridablanca/)).toBeInTheDocument();
        expect(within(chips).getByText(/Girón/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(puts()).toHaveLength(1);
        const [url, opts] = puts()[0];
        expect(url).toBe('/votantes/l1/alcance');
        expect(JSON.parse(opts.body)).toEqual({ municipios: ['m-flo', 'm-giron'] });
        expect(onMensaje).toHaveBeenCalledWith('Alcance político guardado.');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('no ofrece el municipio de origen y filtra por nombre sin tildes', async () => {
        montar();
        abrirLista();
        await waitFor(() => expect(screen.getAllByRole('checkbox').length).toBe(3));
        expect(screen.queryByRole('checkbox', { name: /Piedecuesta/ })).not.toBeInTheDocument();

        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar municipio' }), { target: { value: 'giron' } });
        expect(screen.getAllByRole('checkbox')).toHaveLength(1);
        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar municipio' }), { target: { value: 'zzz' } });
        expect(screen.getByText('Ningún municipio se llama así.')).toBeInTheDocument();
    });

    it('quita un municipio con un clic en su chip y guarda el arreglo restante', async () => {
        const alcance = [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }, { id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana' }];
        const { onSaved } = montar({ alcance });
        globalThis.fetch.mockImplementation(() => json(respuestaOk(['m-giron'])));

        fireEvent.click(screen.getByRole('button', { name: 'Quitar Floridablanca' }));
        expect(screen.queryByText(/Floridablanca/)).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        await waitFor(() => expect(onSaved).toHaveBeenCalled());
        expect(JSON.parse(puts()[0][1].body)).toEqual({ municipios: ['m-giron'] });
    });

    it('doble clic en Guardar: un solo PUT y el botón queda deshabilitado mientras guarda', async () => {
        const alcance = [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }];
        let soltar;
        const { onSaved } = montar({ alcance });
        globalThis.fetch.mockImplementation(() => new Promise(r => { soltar = () => r(new Response(JSON.stringify(respuestaOk([])), { status: 200 })); }));

        fireEvent.click(screen.getByRole('button', { name: 'Quitar Floridablanca' }));
        const boton = screen.getByRole('button', { name: 'Guardar alcance' });
        fireEvent.click(boton);
        fireEvent.click(boton);
        expect(await screen.findByRole('button', { name: 'Guardando...' })).toBeDisabled();
        soltar();
        await waitFor(() => expect(onSaved).toHaveBeenCalledTimes(1));
        expect(puts()).toHaveLength(1);
    });

    it.each([
        [403, { message: 'Ese municipio está fuera de tu territorio.' }, 'Ese municipio está fuera de tu territorio.'],
        [403, {}, 'No tienes permiso para cambiar el alcance de esta ficha o de ese municipio.'],
        [404, {}, 'Esta ficha ya no está disponible. Ciérrala y vuelve a abrirla.'],
        [422, { errors: { municipios: ['Piedecuesta ya es el municipio de origen.'] } }, 'Piedecuesta ya es el municipio de origen.'],
        [503, {}, 'El alcance político no está disponible por ahora. Intenta más tarde.'],
        [500, {}, 'No se pudo guardar el alcance. Intenta de nuevo y, si sigue fallando, avisa al administrador.'],
    ])('error %i: muestra el mensaje, avisa y conserva lo elegido', async (status, body, esperado) => {
        const { onSaved, onMensaje } = montar();
        globalThis.fetch.mockImplementation((url, o) => (o?.method === 'PUT' ? json({ success: false, ...body }, status) : json({ data: MUNICIPIOS })));

        abrirLista();
        fireEvent.click(await screen.findByRole('checkbox', { name: /Floridablanca/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(esperado);
        expect(onMensaje).toHaveBeenCalledWith(esperado, 'error');
        expect(onSaved).not.toHaveBeenCalled();
        expect(screen.getByRole('checkbox', { name: /Floridablanca/ })).toBeChecked();
        expect(screen.getByRole('button', { name: 'Guardar alcance' })).toBeEnabled();
    });

    it('sin conexión: avisa y deja reintentar', async () => {
        const { onMensaje } = montar();
        globalThis.fetch.mockImplementation((url, o) => (o?.method === 'PUT' ? Promise.reject(new TypeError('Failed to fetch')) : json({ data: MUNICIPIOS })));

        abrirLista();
        fireEvent.click(await screen.findByRole('checkbox', { name: /Floridablanca/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        expect(await screen.findByRole('alert')).toHaveTextContent('Sin conexión');
        expect(onMensaje).toHaveBeenCalledWith(expect.stringContaining('Sin conexión'), 'error');
        expect(screen.getByRole('button', { name: 'Guardar alcance' })).toBeEnabled();
    });

    it('descartar cambios vuelve a lo guardado', () => {
        montar({ alcance: [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }] });
        fireEvent.click(screen.getByRole('button', { name: 'Quitar Floridablanca' }));
        expect(screen.getByText('Sin alcance político marcado.')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Descartar cambios' }));
        expect(screen.getByText('Floridablanca (Metropolitana)')).toBeInTheDocument();
    });

    it('solo lectura: muestra los municipios sin controles ni buscador y sin llamar al servidor', () => {
        montar({ editable: false, alcance: [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }], fueraDeTerritorio: 2 });

        expect(screen.getByText('Floridablanca (Metropolitana)')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
        expect(screen.queryByText(/no cuenta en los totales/)).not.toBeInTheDocument();
        expect(screen.getByRole('note')).toHaveTextContent('Tiene alcance en 2 municipios fuera de tu territorio (se conservan).');
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('editable muestra el texto de ayuda y el aviso de 1 municipio fuera del territorio', () => {
        montar({ fueraDeTerritorio: 1 });
        expect(screen.getByText('Municipios donde esta persona tiene influencia además de su municipio de origen. Aparecerá al buscar o filtrar por esos municipios; no cuenta en los totales.')).toBeInTheDocument();
        expect(screen.getByRole('note')).toHaveTextContent('Tiene alcance en 1 municipio fuera de tu territorio (se conserva).');
    });

    it('asignaciones de Electo: aparte, informativas; «Usar como alcance» las pasa al borrador sin guardar', () => {
        montar({ asignacionesElecto: [{ id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana', nota: 'Asignación de líder en Electo' }] });

        expect(screen.getByRole('heading', { name: 'Asignaciones de Electo' })).toBeInTheDocument();
        expect(screen.getByText(/no cuentan para listas ni filtros/)).toBeInTheDocument();
        expect(screen.queryByRole('list', { name: 'Municipios de alcance político elegidos' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Usar Girón como alcance' }));
        const chips = screen.getByRole('list', { name: 'Municipios de alcance político elegidos' });
        expect(within(chips).getByText(/Girón/)).toBeInTheDocument();
        expect(screen.getByText('Marcado: falta guardar')).toBeInTheDocument();
        expect(puts()).toHaveLength(0);
        expect(screen.getByRole('button', { name: 'Guardar alcance' })).toBeEnabled();
    });

    it('en solo lectura las asignaciones de Electo no ofrecen botón', () => {
        montar({ editable: false, asignacionesElecto: [{ id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana' }] });
        expect(screen.getByText('Girón')).toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('sin otros municipios en el territorio y sin búsqueda: «No hay otros municipios en tu territorio.»; con texto buscado: «Ningún municipio se llama así.»', () => {
        montar({ municipios: [MUNICIPIOS[0]] });
        globalThis.fetch.mockImplementation(() => json({ data: [MUNICIPIOS[0]] }));
        abrirLista();

        expect(screen.getByText('No hay otros municipios en tu territorio.')).toBeInTheDocument();
        expect(screen.queryByText('Ningún municipio se llama así.')).not.toBeInTheDocument();

        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar municipio' }), { target: { value: 'zzz' } });
        expect(screen.getByText('Ningún municipio se llama así.')).toBeInTheDocument();
        expect(screen.queryByText('No hay otros municipios en tu territorio.')).not.toBeInTheDocument();
    });

    it('interruptor apagado (disponible=false): no pinta el selector; las asignaciones de Electo quedan como lectura', () => {
        montar({ disponible: false, asignacionesElecto: [{ id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana' }] });
        expect(screen.queryByRole('heading', { name: 'Municipios de alcance político' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Asignaciones de Electo' })).toBeInTheDocument();
        expect(screen.getByText('Girón')).toBeInTheDocument();
    });

    it('interruptor apagado y sin asignaciones de Electo: no pinta nada', () => {
        montar({ disponible: false });
        expect(screen.queryByTestId('alcance-politico')).not.toBeInTheDocument();
    });

    it('con territorio limitado ofrece solo los municipios asignables; sin restricción (null) ofrece todos', async () => {
        const { unmount } = render(
            <AlcancePoliticoSelector liderId="l1" origenId="m-pie" origenNombre="Piedecuesta" alcance={[]} editable municipios={MUNICIPIOS} asignables={['m-pie', 'm-flo']} />,
        );
        abrirLista();
        await waitFor(() => expect(screen.getAllByRole('checkbox')).toHaveLength(1));
        expect(screen.getByRole('checkbox', { name: /Floridablanca/ })).toBeInTheDocument();
        expect(screen.queryByRole('checkbox', { name: /Bucaramanga/ })).not.toBeInTheDocument();
        unmount();

        montar({ asignables: null });
        abrirLista();
        expect(screen.getAllByRole('checkbox')).toHaveLength(3);
    });

    it('territorio limitado a solo el origen: sin opciones y sin búsqueda dice «No hay otros municipios en tu territorio.»', () => {
        montar({ asignables: ['m-pie'] });
        abrirLista();
        expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
        expect(screen.getByText('No hay otros municipios en tu territorio.')).toBeInTheDocument();
    });
});
