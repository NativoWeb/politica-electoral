import { describe, it, expect, vi } from 'vitest';
import { render, screen, fireEvent } from '@testing-library/react';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: {} }),
    router: { get: vi.fn(), reload: vi.fn() },
}));
vi.mock('@/lib/useAllMunicipios', () => ({ useAllMunicipios: list => list }));
vi.mock('@/Components/SearchableDropdown', () => ({ default: () => null }));

import VotanteFilters from '@/Components/VotanteFilters';

describe('Votantes: casilla «Funcionario»', () => {
    it('sends the filter, starts from the URL and Limpiar clears it', () => {
        const onApply = vi.fn();
        render(<VotanteFilters filters={{}} municipios={[]} onApply={onApply} onClear={vi.fn()} />);

        fireEvent.click(screen.getByLabelText('Funcionario'));
        fireEvent.click(screen.getByRole('button', { name: /aplicar/i }));
        expect(onApply).toHaveBeenLastCalledWith(expect.objectContaining({ funcionario: '1' }));

        fireEvent.click(screen.getByRole('button', { name: /limpiar/i }));
        expect(screen.getByLabelText('Funcionario')).not.toBeChecked();
    });

    it('is checked when it comes in the URL and does not send the key when it is off', () => {
        const onApply = vi.fn();
        render(<VotanteFilters filters={{ funcionario: '1' }} municipios={[]} onApply={onApply} onClear={vi.fn()} />);
        expect(screen.getByLabelText('Funcionario')).toBeChecked();
        fireEvent.click(screen.getByLabelText('Funcionario'));
        fireEvent.click(screen.getByRole('button', { name: /aplicar/i }));
        expect(onApply.mock.calls.at(-1)[0]).not.toHaveProperty('funcionario');
    });
});
