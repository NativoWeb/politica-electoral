import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent } from '@testing-library/react';
import { catalogos, mockFetch, municipiosSantander } from './ayudasFixtures';
import AyudaFormModal from '@/Components/Ayudas/AyudaFormModal';
import { tipoClave, textosTipo } from '@/lib/ayudas';

// Tipos tal como los siembra el Centro de configuración (códigos y etiquetas reales).
const tipos = [
    { codigo: 'salud', etiqueta: 'Salud: traslado o atención' },
    { codigo: 'educacion', etiqueta: 'Educación: ubicación docente' },
    { codigo: 'traslado_policial', etiqueta: 'Traslado de policía' },
    { codigo: 'educacion_cupo_beca', etiqueta: 'Educación: cupo en entidad educativa o beca' },
    { codigo: 'otro', etiqueta: 'Otra' },
];
const porCodigo = c => tipos.find(t => t.codigo === c);

describe('Ayudas: tipo «Educación: cupo en entidad educativa o beca»', () => {
    const original = globalThis.fetch;
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('clasifica cada tipo en su familia sin mover los existentes', () => {
        expect(tipoClave(porCodigo('salud'))).toBe('salud');
        expect(tipoClave(porCodigo('educacion'))).toBe('docente');
        expect(tipoClave(porCodigo('traslado_policial'))).toBe('policia');
        expect(tipoClave(porCodigo('educacion_cupo_beca'))).toBe('educacion');
        expect(tipoClave(porCodigo('otro'))).toBe('otra');
        expect(tipoClave(undefined)).toBe('otra');
    });

    it('«cupo» suelto no basta: un tipo creado por un usuario como «Cupo deportivo» sigue en la familia genérica', () => {
        expect(tipoClave({ codigo: 'otro_cupo_deportivo', etiqueta: 'Cupo deportivo' })).toBe('otra');
        expect(tipoClave({ codigo: 'otro_cupo_en_colegio', etiqueta: 'Cupo en colegio' })).toBe('educacion');
    });

    it('un tipo de salud nunca cae en educación aunque diga cupo o educación', () => {
        expect(tipoClave({ codigo: 'salud_cupo', etiqueta: 'Salud: cupo en hospital' })).toBe('salud');
        expect(tipoClave({ codigo: 'otro_x', etiqueta: 'Salud: educación sanitaria' })).toBe('salud');
    });

    it('solo por código o solo por etiqueta también llega a educación', () => {
        expect(tipoClave({ codigo: 'educacion_cupo_beca' })).toBe('educacion');
        expect(tipoClave({ etiqueta: 'Beca universitaria' })).toBe('educacion');
    });

    it('tiene exactamente las mismas claves de textos que las demás familias', () => {
        const claves = Object.keys(textosTipo(porCodigo('salud'))).sort();
        expect(Object.keys(textosTipo(porCodigo('educacion_cupo_beca'))).sort()).toEqual(claves);
        expect(textosTipo(porCodigo('educacion_cupo_beca')).beneficiario).toBe('Estudiante (para quién es la ayuda)');
        expect(textosTipo(porCodigo('educacion'))).toBe(textosTipo({ etiqueta: 'ubicación docente' }));
    });

    it('el formulario con el tipo nuevo pide al estudiante y lo que necesita', () => {
        mockFetch([]);
        render(<AyudaFormModal catalogos={{ ...catalogos, tipos }} municipios={municipiosSantander} onSaved={vi.fn()} onClose={vi.fn()} />);
        expect(screen.getByRole('option', { name: 'Educación: cupo en entidad educativa o beca' })).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'educacion_cupo_beca' } });
        expect(screen.getByLabelText(/Estudiante \(para quién es la ayuda\)/)).toBeInTheDocument();
        expect(screen.getByLabelText(/Qué necesita el estudiante/)).toBeInTheDocument();
        expect(screen.getByLabelText('Colegio, universidad o entidad educativa')).toBeInTheDocument();
        expect(screen.getByLabelText('Detalle de la gestión')).toHaveAttribute('placeholder', 'Grado o carrera, institución y tipo de apoyo');
        // El tipo docente existente sigue con sus rótulos.
        fireEvent.change(screen.getByLabelText(/Tipo de ayuda/), { target: { value: 'educacion' } });
        expect(screen.getByLabelText(/Docente \(para quién es la ayuda\)/)).toBeInTheDocument();
    });
});
