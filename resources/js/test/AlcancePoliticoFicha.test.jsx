import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, within, cleanup } from '@testing-library/react';

const page = { props: {} };
const routerMock = vi.hoisted(() => ({ reload: vi.fn() }));

vi.mock('@inertiajs/react', () => ({ usePage: () => page, router: routerMock }));
vi.mock('@/lib/offlineDb', () => ({
    getOfflinePersona: vi.fn().mockResolvedValue(null),
    offlineUpdatePersona: vi.fn(),
    offlineCreateNexo: vi.fn(),
    offlineDeleteNexo: vi.fn(),
}));

import VotanteDetail from '@/Components/VotanteDetail';
import PersonaPanel from '@/Components/PersonaPanel';
import { resetAllMunicipiosCache } from '@/lib/useAllMunicipios';

const CD = { id: 'cd', name: 'Centro Democrático', whatsapp_enabled: true, is_subcampaign: false };
const MUNICIPIOS = [
    { id: 'm-pie', name: 'Piedecuesta', provincia: 'Metropolitana' },
    { id: 'm-flo', name: 'Floridablanca', provincia: 'Metropolitana' },
    { id: 'm-giron', name: 'Girón', provincia: 'Metropolitana' },
];
const AVISO = 'Ves esta ficha por su alcance político en tu territorio: no puedes editarla.';

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));

function votante(extra = {}) {
    return {
        id: 'v1', nombre: 'Beto Pérez', cedula: '222', municipio: 'Piedecuesta', geographic_unit_id: 'm-pie', campaign_id: 'cd',
        contactos: [], info_politica: [], nexos: [], referidos: [],
        via_alcance: false,
        alcance_politico: [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }],
        asignaciones_electo: [{ id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana', nota: 'Asignación de líder en Electo' }],
        alcance_fuera_de_territorio: 0,
        ...extra,
    };
}

function montarDetalle(data, props = {}) {
    const onAlcanceSaved = vi.fn();
    render(
        <VotanteDetail
            data={data}
            loading={false}
            creating={false}
            onClose={vi.fn()}
            onSaved={vi.fn()}
            onDeleted={vi.fn()}
            apiFetch={vi.fn()}
            municipios={MUNICIPIOS}
            showToast={vi.fn()}
            onAlcanceSaved={onAlcanceSaved}
            {...props}
        />,
    );
    return { onAlcanceSaved };
}

describe('VotanteDetail: alcance político', () => {
    const original = globalThis.fetch;
    beforeEach(() => {
        resetAllMunicipiosCache();
        page.props = { auth: { user: { campaign: CD, canWrite: true } }, visibleCampaigns: [CD] };
        globalThis.fetch = vi.fn(() => json({ data: MUNICIPIOS }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('una ficha propia con permiso: el acordeón abre con el alcance como chips editables y guarda con PUT /votantes/{id}/alcance', async () => {
        const { onAlcanceSaved } = montarDetalle(votante());
        globalThis.fetch.mockImplementation((url, o) => (o?.method === 'PUT'
            ? json({ success: true, message: 'Alcance político guardado.', alcance_politico: [], asignaciones_electo: [], alcance_fuera_de_territorio: 0 })
            : json({ data: MUNICIPIOS })));

        const chips = screen.getByRole('list', { name: 'Municipios de alcance político elegidos' });
        expect(within(chips).getByText(/Floridablanca/)).toBeInTheDocument();
        expect(screen.queryByRole('note')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Quitar Floridablanca' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        await waitFor(() => expect(onAlcanceSaved).toHaveBeenCalled());
        const put = globalThis.fetch.mock.calls.find(([, o]) => o?.method === 'PUT');
        expect(put[0]).toBe('/votantes/v1/alcance');
        expect(JSON.parse(put[1].body)).toEqual({ municipios: [] });
        expect(await screen.findByText('Sin alcance político marcado.')).toBeInTheDocument();
    });

    it('via_alcance: aviso de solo lectura, sin Editar ni Unificar, y el alcance se ve sin controles', () => {
        montarDetalle(votante({ via_alcance: true, municipio: 'Piedecuesta' }));

        expect(screen.getByRole('note')).toHaveTextContent(AVISO);
        expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Unificar con otra persona' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Quitar/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar alcance' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Agregar municipio' })).not.toBeInTheDocument();
        expect(screen.getByText('Floridablanca (Metropolitana)')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Usar .* como alcance/ })).not.toBeInTheDocument();
    });

    it('sin permiso de escritura: ve el alcance sin controles y con el aviso de siempre', () => {
        page.props = { auth: { user: { campaign: CD, canWrite: false } }, visibleCampaigns: [CD] };
        montarDetalle(votante());

        expect(screen.getByRole('note')).toHaveTextContent('Puedes ver esta ficha, pero no tienes permiso para editarla.');
        expect(screen.queryByRole('button', { name: 'Guardar alcance' })).not.toBeInTheDocument();
        expect(screen.getByText('Floridablanca (Metropolitana)')).toBeInTheDocument();
    });

    it('muestra aparte las asignaciones de Electo y el aviso de alcance fuera del territorio', () => {
        montarDetalle(votante({ alcance_fuera_de_territorio: 3 }));

        expect(screen.getByRole('heading', { name: 'Asignaciones de Electo' })).toBeInTheDocument();
        expect(screen.getByText('Tiene alcance en 3 municipios fuera de tu territorio (se conservan).')).toBeInTheDocument();
    });

    it('alcance_disponible=false: no hay acordeón ni selector; las asignaciones de Electo siguen en lectura; sin ellas no hay sección', () => {
        const { unmount } = render(
            <VotanteDetail data={votante({ alcance_disponible: false })} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={MUNICIPIOS} showToast={vi.fn()} />,
        );
        expect(screen.queryByRole('heading', { name: 'Municipios de alcance político' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar alcance' })).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Asignaciones de Electo' })).toBeInTheDocument();
        unmount();

        montarDetalle(votante({ alcance_disponible: false, asignaciones_electo: [] }));
        expect(screen.queryByText('Alcance político')).not.toBeInTheDocument();
    });

    it('VotanteDetail: con asignables limitados no ofrece municipios fuera de ellos', () => {
        montarDetalle(votante({ alcance_politico: [], asignaciones_electo: [], alcance_municipios_asignables: ['m-pie', 'm-giron'] }));
        fireEvent.click(screen.getByRole('button', { name: 'Alcance político' }));
        fireEvent.click(screen.getByRole('button', { name: 'Agregar municipio' }));
        expect(screen.getByRole('checkbox', { name: /Girón/ })).toBeInTheDocument();
        expect(screen.queryByRole('checkbox', { name: /Floridablanca/ })).not.toBeInTheDocument();
    });

    it('un servidor sin alcance político (sin los campos nuevos) no muestra el acordeón', () => {
        const d = votante();
        delete d.alcance_politico;
        montarDetalle(d);
        expect(screen.queryByText('Alcance político')).not.toBeInTheDocument();
    });

    it('al cambiar de ficha se ve el alcance de la nueva, no el borrador de la anterior', () => {
        const { rerender } = render(
            <VotanteDetail data={votante()} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={MUNICIPIOS} showToast={vi.fn()} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Quitar Floridablanca' }));
        expect(screen.getByText('Sin alcance político marcado.')).toBeInTheDocument();

        rerender(
            <VotanteDetail data={votante({ id: 'v2', nombre: 'Carla', alcance_politico: [{ id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana' }], asignaciones_electo: [] })} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={MUNICIPIOS} showToast={vi.fn()} />,
        );
        expect(screen.getByText('Girón (Metropolitana)')).toBeInTheDocument();
    });
});

describe('PersonaPanel: alcance político', () => {
    const original = globalThis.fetch;

    function persona(extra = {}) {
        return {
            id: 'l1', source: 'lider', campaign_id: 'cd', nombre: 'Beto Pérez', municipio: 'Piedecuesta', municipio_id: 'm-pie', cargo: 'Líder',
            nexos: [], contactos: [], info_politica: [], referidos: [], municipios_influencia: [], partidos: [],
            via_alcance: false,
            alcance_politico: [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }],
            asignaciones_electo: [], alcance_fuera_de_territorio: 0,
            ...extra,
        };
    }

    function mockFetch(record, write = () => json({ success: true })) {
        globalThis.fetch = vi.fn((url, options = {}) => {
            if ((options.method || 'GET') !== 'GET') return write(url, options);
            if (url.includes('posibles-duplicados')) return json({ data: [] });
            if (url.includes('municipios-todos')) return json({ data: MUNICIPIOS });
            return json(record);
        });
    }

    const irAUbicacion = async () => fireEvent.click(await screen.findByRole('button', { name: /Ubicacion/i }));

    beforeEach(() => {
        resetAllMunicipiosCache();
        page.props = { auth: { user: { campaign: CD, canWrite: true } }, visibleCampaigns: [CD] };
        Element.prototype.scrollIntoView = vi.fn();
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('una ficha editable muestra el selector en Ubicación y guarda; reemplaza el bloque viejo de influencia', async () => {
        mockFetch(persona(), (url, o) => json({
            success: true, message: 'Alcance político guardado.',
            alcance_politico: [{ id: 'm-flo', nombre: 'Floridablanca', provincia: 'Metropolitana' }, { id: 'm-giron', nombre: 'Girón', provincia: 'Metropolitana' }],
            asignaciones_electo: [], alcance_fuera_de_territorio: 0,
        }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} municipios={MUNICIPIOS} />);
        await irAUbicacion();

        expect(screen.getByRole('heading', { name: 'Municipios de alcance político' })).toBeInTheDocument();
        expect(screen.queryByText('Municipios de influencia política')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Agregar municipio' }));
        fireEvent.click(screen.getByRole('checkbox', { name: /Girón/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar alcance' }));

        await waitFor(() => expect(routerMock.reload).toHaveBeenCalled());
        const put = globalThis.fetch.mock.calls.find(([, o]) => o?.method === 'PUT');
        expect(put[0]).toBe('/votantes/l1/alcance');
        expect(JSON.parse(put[1].body)).toEqual({ municipios: ['m-flo', 'm-giron'] });
        expect(within(screen.getByRole('list', { name: 'Municipios de alcance político elegidos' })).getByText(/Girón/)).toBeInTheDocument();
    });

    it('via_alcance: solo lectura con el aviso, sin Editar/Unificar/Desactivar y con el alcance sin controles', async () => {
        mockFetch(persona({ via_alcance: true }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} municipios={MUNICIPIOS} />);

        expect(await screen.findByRole('note')).toHaveTextContent(AVISO);
        expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Unificar con otra persona' })).not.toBeInTheDocument();
        expect(screen.queryByTitle('Desactivar persona')).not.toBeInTheDocument();
        expect(globalThis.fetch.mock.calls.some(([u]) => String(u).includes('posibles-duplicados'))).toBe(false);

        await irAUbicacion();
        expect(screen.getByText('Floridablanca (Metropolitana)')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Quitar/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar alcance' })).not.toBeInTheDocument();
    });

    it('alcance_disponible=false: el selector no se pinta en Ubicación', async () => {
        mockFetch(persona({ alcance_disponible: false }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} municipios={MUNICIPIOS} />);
        await irAUbicacion();
        expect(screen.queryByRole('heading', { name: 'Municipios de alcance político' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Agregar municipio' })).not.toBeInTheDocument();
    });

    it('la usuaria limitada solo ve en la lista los municipios que el servidor le deja asignar', async () => {
        mockFetch(persona({ alcance_municipios_asignables: ['m-pie', 'm-giron'], alcance_politico: [], asignaciones_electo: [] }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} municipios={MUNICIPIOS} />);
        await irAUbicacion();
        fireEvent.click(screen.getByRole('button', { name: 'Agregar municipio' }));

        expect(screen.getByRole('checkbox', { name: /Girón/ })).toBeInTheDocument();
        expect(screen.queryByRole('checkbox', { name: /Floridablanca/ })).not.toBeInTheDocument();
    });

    it('un candidato sin ficha (no es lider) no muestra el selector', async () => {
        mockFetch(persona({ source: 'persona', alcance_politico: undefined }));
        render(<PersonaPanel personId="l1" onClose={vi.fn()} municipios={MUNICIPIOS} />);
        await irAUbicacion();
        expect(screen.queryByRole('heading', { name: 'Municipios de alcance político' })).not.toBeInTheDocument();
    });
});

describe('VotanteDetail: cambiar el municipio al editar', () => {
    const original = globalThis.fetch;
    const MUNIS = [...MUNICIPIOS, { id: 'm-bga', name: 'Bucaramanga', provincia: 'Metropolitana' }];
    const base = () => ({
        id: 'v1', nombre: 'Beto Pérez', cedula: '222', municipio: 'Piedecuesta', geographic_unit_id: 'm-pie', campaign_id: 'cd',
        contactos: [], info_politica: [], nexos: [], referidos: [], via_alcance: false, alcance_politico: [], asignaciones_electo: [],
    });

    beforeEach(() => {
        resetAllMunicipiosCache();
        page.props = { auth: { user: { campaign: CD, canWrite: true } }, visibleCampaigns: [CD] };
        globalThis.fetch = vi.fn(() => json({ data: MUNIS }));
    });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    function montar(data, apiFetch = vi.fn().mockResolvedValue({ success: true })) {
        const showToast = vi.fn();
        render(<VotanteDetail data={data} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={apiFetch} municipios={MUNIS} showToast={showToast} />);
        return { apiFetch, showToast };
    }
    const putBody = (apiFetch) => JSON.parse(apiFetch.mock.calls.find(([, o]) => o?.method === 'PUT')[1].body);
    const municipioSelect = () => screen.getAllByRole('combobox').find(s => [...s.options].some(o => /Bucaramanga/.test(o.textContent)));

    it('al editar, el municipio es un select con el actual elegido; cambiarlo avisa y envía municipio_id', async () => {
        const { apiFetch } = montar(base());
        expect(screen.queryAllByRole('combobox').find(s => s.value === 'm-pie')).toBeUndefined();
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));

        const sel = municipioSelect();
        expect(sel).toHaveValue('m-pie');
        expect(screen.queryByText('Al cambiar el municipio se vuelve a calcular la comuna.')).not.toBeInTheDocument();
        fireEvent.change(sel, { target: { value: 'm-bga' } });
        expect(screen.getByRole('note', { name: '' })).toHaveTextContent('Al cambiar el municipio se vuelve a calcular la comuna.');

        fireEvent.click(screen.getByRole('button', { name: 'Guardar Cambios' }));
        await waitFor(() => expect(apiFetch).toHaveBeenCalled());
        expect(putBody(apiFetch)).toMatchObject({ municipio_id: 'm-bga' });
    });

    it('una ficha sin municipio ofrece «Seleccionar municipio» en vez de mostrar el primero de la lista', () => {
        montar({ ...base(), geographic_unit_id: null, municipio: '' });
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));
        const sel = municipioSelect();
        expect(sel).toHaveValue('');
        expect(sel.options[0]).toHaveTextContent('Seleccionar municipio');
    });

    it('un error del servidor que no es del municipio no se pinta bajo el select', async () => {
        const apiFetch = vi.fn().mockRejectedValue(Object.assign(new Error('La cédula ya existe'), { status: 422, errors: { cedula: ['La cédula ya existe'] } }));
        montar(base(), apiFetch);
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));
        fireEvent.change(municipioSelect(), { target: { value: 'm-bga' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar Cambios' }));
        await waitFor(() => expect(apiFetch).toHaveBeenCalled());
        expect(document.getElementById('votante-municipio-error')).toBeNull();
    });

    it('sin cambiar el municipio no envía municipio_id', async () => {
        const { apiFetch } = montar(base());
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar Cambios' }));
        await waitFor(() => expect(apiFetch).toHaveBeenCalled());
        expect(putBody(apiFetch)).not.toHaveProperty('municipio_id');
    });

    it('un error 403 muestra el mensaje junto al municipio y conserva lo escrito', async () => {
        const apiFetch = vi.fn().mockRejectedValue({ status: 403, message: 'Ese municipio está fuera de tu territorio.' });
        const { showToast } = montar(base(), apiFetch);
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));
        fireEvent.change(screen.getByDisplayValue('Piedecuesta (Metropolitana)'), { target: { value: 'm-bga' } });
        fireEvent.change(screen.getByDisplayValue('Beto Pérez'), { target: { value: 'Beto Pérez Nuevo' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar Cambios' }));

        expect(await screen.findByRole('alert')).toHaveTextContent('Ese municipio está fuera de tu territorio.');
        expect(showToast).toHaveBeenCalledWith('Ese municipio está fuera de tu territorio.', 'error');
        expect(screen.getByDisplayValue('Beto Pérez Nuevo')).toBeInTheDocument();
        expect(municipioSelect()).toHaveValue('m-bga');
        expect(screen.getByRole('button', { name: 'Guardar Cambios' })).toBeEnabled();
    });

    it('territorio limitado: solo ofrece los asignables (y el actual)', () => {
        montar({ ...base(), alcance_municipios_asignables: ['m-flo'] });
        fireEvent.click(screen.getByRole('button', { name: 'Editar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));
        const sel = screen.getAllByRole('combobox').find(s => s.value === 'm-pie');
        expect([...sel.options].map(o => o.value).sort()).toEqual(['m-flo', 'm-pie']);
    });

    it('via_alcance o sin write.data: el municipio sigue siendo solo texto', () => {
        const { unmount } = render(<VotanteDetail data={{ ...base(), via_alcance: true }} loading={false} creating={false} onClose={vi.fn()} onSaved={vi.fn()} onDeleted={vi.fn()} apiFetch={vi.fn()} municipios={MUNIS} showToast={vi.fn()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Ubicacion' }));
        expect(screen.queryAllByRole('combobox').find(s => s.value === 'm-pie')).toBeUndefined();
        expect(screen.getAllByText('Piedecuesta').length).toBeGreaterThan(0);
        unmount();

        page.props = { auth: { user: { campaign: CD, canWrite: false } }, visibleCampaigns: [CD] };
        montar(base());
        expect(screen.queryByRole('button', { name: 'Editar' })).not.toBeInTheDocument();
    });
});
