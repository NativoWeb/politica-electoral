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

    it('barra unida: grupo «Ver», 44 px, texto de 15 px, sin pastillas separadas, esquinas solo en los extremos', () => {
        render(<Pastillas2027 cargos={CARGOS_2027} onElegir={vi.fn()} />);
        const grupo = screen.getByRole('group', { name: 'Ver' });
        const botones = screen.getAllByRole('button');
        expect(botones).toHaveLength(6);
        botones.forEach(b => {
            expect(b.className).toContain('min-h-[44px]');
            expect(b.className).not.toContain('min-h-[52px]');
            expect(b.className).toContain('text-[15px]');
            expect(b.className).toContain('font-semibold');
            expect(b.className).toContain('px-3');
            expect(b.className).toContain('md:px-2.5');
            expect(b.className).toContain('lg:px-4');
            expect(b.className).not.toContain('rounded');
            expect(b.className).not.toContain('shadow');
        });
        // One container joins them: 1 px separators, clipped corners; on a phone 3 columns x 2 rows, from sm one row.
        expect(grupo.className).toContain('overflow-hidden');
        expect(grupo.className).toContain('gap-px');
        expect(grupo.className).toContain('rounded-lg');
        expect(grupo.className).toContain('grid-cols-3');
        expect(grupo.className).toContain('sm:inline-flex');
        expect(grupo.className).not.toContain('flex-wrap');
        expect(botones.every(b => b.parentElement === grupo)).toBe(true);
    });

    it('el seleccionado va de lleno con check; los demás, blancos y sin check', () => {
        render(<Pastillas2027 cargos={['Candidato Edil 2027']} onElegir={vi.fn()} />);
        const edil = screen.getByRole('button', { name: 'Edil' });
        expect(edil.className).toContain('bg-[var(--color-primary)]');
        expect(edil.className).toContain('text-white');
        expect(edil.querySelector('svg')).toBeTruthy();
        const otro = screen.getByRole('button', { name: 'Concejo' });
        expect(otro.className).toContain('bg-white');
        expect(otro.querySelector('svg')).toBeNull();
    });

    it('teclado: los botones son botones nativos (Tab, Enter y Espacio) con foco visible', () => {
        const onElegir = vi.fn();
        render(<Pastillas2027 cargos={CARGOS_2027} onElegir={onElegir} />);
        const b = screen.getByRole('button', { name: 'Asamblea' });
        expect(b.tagName).toBe('BUTTON');
        expect(b.className).toContain('focus-visible:ring-2');
        expect(b.getAttribute('tabindex')).toBeNull();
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
