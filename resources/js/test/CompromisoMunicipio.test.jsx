import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import ActaCompromisos from '@/Components/Eventos/ActaCompromisos';
import { compromisoMunicipio, correctionSummary, emptyCompromiso, rowError, toForm, toPayload } from '@/lib/actas';

const MUNICIPIOS = [{ id: 'g1', nombre: 'Girón' }, { id: 'g2', nombre: 'Lebrija' }];

describe('municipio de un compromiso', () => {
    it('goes from what was read to the payload, and an unknown one stays empty with what was written', () => {
        const form = toForm({ titulo: 'Acta', compromisos: [
            { descripcion: 'Vía', geographic_unit_id: 'g2', municipio: 'Lebrija', municipio_texto: null, responsables: [] },
            { descripcion: 'Puente', geographic_unit_id: null, municipio: null, municipio_texto: 'Narnia', responsables: [] },
        ] });
        expect(form.compromisos[1].geographic_unit_id).toBeNull();
        expect(form.compromisos[1].municipio_texto).toBe('Narnia');
        const payload = toPayload(form);
        expect(payload.compromisos.map(c => c.geographic_unit_id)).toEqual(['g2', null]);
        expect(payload.compromisos[1]).not.toHaveProperty('municipio_texto');
    });

    it('counts a changed municipio as an edited compromiso in a correction', () => {
        const acta = { titulo: 'Acta', compromisos: [{ id: 'c1', descripcion: 'Vía', geographic_unit_id: 'g1', responsables: [] }] };
        const form = toForm(acta);
        expect(correctionSummary(acta, toPayload(form)).changed).toBe(false);
        form.compromisos[0].geographic_unit_id = 'g2';
        expect(correctionSummary(acta, toPayload(form)).compromisosEditados).toBe(1);
    });

    it('marks the select when the server refuses the municipio', () => {
        const form = toForm({ titulo: 'Acta', compromisos: [{ descripcion: 'Vía', responsables: [] }] });
        const err = rowError({ errors: { 'compromisos.0.geographic_unit_id': ['Ese municipio no existe o está fuera de su territorio: elija otro de la lista.'] } }, form);
        expect(err.field).toBe('geographic_unit_id');
        render(<ActaCompromisos items={form.compromisos} onChange={() => {}} municipios={MUNICIPIOS} error={err} />);
        expect(screen.getByLabelText('Municipio (opcional)').getAttribute('aria-invalid')).toBe('true');
    });

    it('shows «—» without one and says when it is the event\'s', () => {
        expect(compromisoMunicipio(null)).toBe('—');
        expect(compromisoMunicipio({ nombre: 'Girón', propio: true })).toBe('Girón');
        expect(compromisoMunicipio({ nombre: 'Girón', propio: false })).toBe('Girón (del evento)');
        expect(compromisoMunicipio({ nombre: 'Girón', propio: false }, 'organizacion')).toBe('Girón (de la organización)');
    });

    it('chooses the municipio from the list, keeps one outside it and warns about what the Excel said', () => {
        const onChange = vi.fn();
        const leido = { ...emptyCompromiso(), descripcion: 'Puente', municipio_texto: 'Narnia' };
        const ajeno = { ...emptyCompromiso(), descripcion: 'Otro', geographic_unit_id: 'g9', municipio: 'Vélez' };
        render(<ActaCompromisos items={[leido, ajeno]} onChange={onChange} municipios={MUNICIPIOS} />);

        expect(screen.getByText(/En el Excel decía «Narnia» y no se pudo usar/)).toBeTruthy();
        const [primero, segundo] = screen.getAllByLabelText('Municipio (opcional)');
        expect(primero.value).toBe('');
        expect([...primero.options].map(o => o.textContent)).toEqual(['— Sin municipio —', 'Girón', 'Lebrija']);
        expect(segundo.value).toBe('g9');
        expect([...segundo.options].map(o => o.textContent)).toContain('Vélez');

        fireEvent.change(primero, { target: { value: 'g2' } });
        expect(onChange.mock.calls[0][0][0]).toMatchObject({ geographic_unit_id: 'g2', municipio: 'Lebrija', municipio_texto: '' });
    });
});
