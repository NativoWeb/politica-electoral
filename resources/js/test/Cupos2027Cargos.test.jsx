import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent } from '@testing-library/react';
import Cupos2027 from '@/Components/Cupos2027';

const linea = (extra) => ({ clave: 'concejo', etiqueta: 'Concejo', unidad: 'candidatos', cupos: 18, tenemos: 5, faltan: 13, excedido: 0, ...extra });
const resumen = (lineas, extra = {}) => ({
    alcance: { tipo: 'departamento', nombre: 'Santander' },
    fuente: 'Cupos provisionales según Elecciones territoriales 2023',
    lineas,
    ...extra,
});
const SIN_TOPES = [
    { clave: 'edil', etiqueta: 'Edil', unidad: 'candidatos', cupos: null, tenemos: 4, faltan: null, excedido: 0 },
    { clave: 'directorio', etiqueta: 'Directorio', unidad: 'candidatos', cupos: null, tenemos: 1, faltan: null, excedido: 0 },
];
const CINCO = [
    linea({ clave: 'alcaldia', etiqueta: 'Alcaldías', cupos: 87, tenemos: 36, faltan: 51, candidatos: 40 }),
    linea(),
    linea({ clave: 'asamblea', etiqueta: 'Asamblea', ambito: 'departamento', cupos: 16, tenemos: 3, faltan: 13 }),
    ...SIN_TOPES,
];
const CARGOS = ['Candidato Alcaldía 2027', 'Candidato Concejo 2027', 'Candidato Asamblea 2027', 'Candidato Edil 2027', 'Candidato Directorio 2027'];
const pintar = (cargos, extra = {}) => render(<Cupos2027 resumen={resumen(CINCO, extra)} cargosActivos={cargos} />);
const claves = () => [...document.querySelectorAll('[data-linea]')].map(e => e.getAttribute('data-linea'));

afterEach(cleanup);

describe('Cupos 2027: solo las líneas de los cargos elegidos', () => {
    it('con los 5 cargos: 3 tarjetas y la fila compacta', () => {
        pintar(CARGOS);
        expect(claves()).toEqual(['alcaldia', 'concejo', 'asamblea']);
        const fila = screen.getByRole('list', { name: 'Cargos sin tope' });
        expect(fila).toHaveTextContent('Edil');
        expect(fila).toHaveTextContent('Directorio');
    });

    it('solo Alcaldía: solo la tarjeta de Alcaldías', () => {
        pintar(['Candidato Alcaldía 2027']);
        expect(claves()).toEqual(['alcaldia']);
        expect(screen.queryByRole('list', { name: 'Cargos sin tope' })).not.toBeInTheDocument();
    });

    it('Concejo + Asamblea: esas dos', () => {
        pintar(['Candidato Concejo 2027', 'Candidato Asamblea 2027']);
        expect(claves()).toEqual(['concejo', 'asamblea']);
    });

    it('solo Edil: la fila compacta sin tarjetas; Directorio solo igual', () => {
        const { unmount } = pintar(['Candidato Edil 2027']);
        expect(claves()).toEqual([]);
        const fila = screen.getByRole('list', { name: 'Cargos sin tope' });
        expect(fila).toHaveTextContent('Edil');
        expect(fila).not.toHaveTextContent('Directorio');
        unmount();
        pintar(['candidato directorio 2027']);
        expect(screen.getByRole('list', { name: 'Cargos sin tope' })).toHaveTextContent('Directorio');
    });

    it('mayúsculas y tildes distintas valen igual', () => {
        pintar(['CANDIDATO ALCALDIA 2027']);
        expect(claves()).toEqual(['alcaldia']);
    });

    it('el pie no habla de municipios sin dato si solo se ve Asamblea; sí con Alcaldía o Concejo', () => {
        const { unmount } = pintar(['Candidato Asamblea 2027'], { incompletos: 13 });
        expect(screen.queryByText(/sin dato de cupos/)).not.toBeInTheDocument();
        unmount();
        pintar(['Candidato Concejo 2027'], { incompletos: 13 });
        expect(screen.getByText(/13 municipios sin dato de cupos/)).toBeInTheDocument();
    });

    it('encabezado, «Provisional», fuente y región se mantienen con una sola línea', () => {
        pintar(['Candidato Alcaldía 2027']);
        expect(screen.getByRole('region', { name: 'Cupos 2027' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Cupos 2027 · Santander' })).toBeInTheDocument();
        expect(screen.getByText('Provisional')).toBeInTheDocument();
        expect(screen.getByText(/Cupos provisionales según Elecciones territoriales 2023/)).toBeInTheDocument();
    });

    it('la tarjeta es un atajo: un clic deja solo ese cargo', () => {
        const onElegir = vi.fn();
        render(<Cupos2027 resumen={resumen(CINCO)} cargosActivos={CARGOS} onElegirCargo={onElegir} />);
        fireEvent.click(screen.getByRole('button', { name: 'Ver solo candidatos de Concejo' }));
        expect(onElegir).toHaveBeenCalledWith(['Candidato Concejo 2027']);
    });
});
