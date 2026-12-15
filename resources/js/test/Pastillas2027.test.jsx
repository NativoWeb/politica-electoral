import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, cleanup } from '@testing-library/react';
import Pastillas2027 from '@/Components/Pastillas2027';
import { CARGOS_2027, pastillaActiva, lineasVisibles } from '@/lib/vista2027';

afterEach(cleanup);

describe('Pastillas 2027', () => {
    it('Todos y cada cargo: un clic deja solo ese cargo; Todos vuelve a los cinco', () => {
        const onElegir = vi.fn();
        render(<Pastillas2027 cargos={CARGOS_2027} onElegir={onElegir} />);
        expect(screen.getAllByRole('button').map(b => b.textContent.trim())).toEqual(['Todos', 'Alcaldía', 'Concejo', 'Asamblea', 'Edil', 'Directorio']);

        fireEvent.click(screen.getByRole('button', { name: 'Alcaldía' }));
        expect(onElegir).toHaveBeenLastCalledWith(['Candidato Alcaldía 2027']);
        fireEvent.click(screen.getByRole('button', { name: 'Concejo' }));
        expect(onElegir).toHaveBeenLastCalledWith(['Candidato Concejo 2027']);
        fireEvent.click(screen.getByRole('button', { name: 'Todos' }));
        expect(onElegir).toHaveBeenLastCalledWith(CARGOS_2027);
    });

    it('la pastilla activa lleva aria-pressed (también con otras mayúsculas o tildes)', () => {
        const { rerender } = render(<Pastillas2027 cargos={CARGOS_2027} onElegir={vi.fn()} />);
        expect(screen.getByRole('button', { name: 'Todos' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Alcaldía' })).toHaveAttribute('aria-pressed', 'false');

        rerender(<Pastillas2027 cargos={['candidato alcaldia 2027']} onElegir={vi.fn()} />);
        expect(screen.getByRole('button', { name: 'Alcaldía' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Todos' })).toHaveAttribute('aria-pressed', 'false');

        rerender(<Pastillas2027 cargos={['Candidato Alcaldía 2027', 'Candidato Concejo 2027']} onElegir={vi.fn()} />);
        expect(screen.getAllByRole('button').filter(b => b.getAttribute('aria-pressed') === 'true')).toHaveLength(0);
    });

    it('objetivos de 44 px y el grupo tiene nombre', () => {
        render(<Pastillas2027 cargos={CARGOS_2027} onElegir={vi.fn()} />);
        screen.getAllByRole('button').forEach(b => expect(b.className).toContain('min-h-[44px]'));
        expect(screen.getByRole('group', { name: 'Ver candidatos 2027 por cargo' })).toBeInTheDocument();
    });

    it('helpers', () => {
        expect(pastillaActiva(CARGOS_2027)).toBe('todos');
        expect(pastillaActiva(['Candidato Edil 2027'])).toBe('edil');
        expect(pastillaActiva(['Líder'])).toBeNull();
        const lineas = ['alcaldia', 'concejo', 'asamblea', 'edil', 'directorio'].map(clave => ({ clave }));
        expect(lineasVisibles(lineas, ['CANDIDATO concejo 2027']).map(l => l.clave)).toEqual(['concejo']);
        expect(lineasVisibles(lineas, []).length).toBe(5);
    });
});
