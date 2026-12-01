import { describe, expect, it } from 'vitest';
import { cedulaMatches, searchedCedula } from './cedulaSearch';

describe('searchedCedula', () => {
    it('reads the digits of a cédula written with dots, spaces or dashes', () => {
        expect(searchedCedula('1.098.639.719')).toBe('1098639719');
        expect(searchedCedula(' 1098 639-719 ')).toBe('1098639719');
        expect(searchedCedula('123')).toBe('123');
    });

    it('is null for a name, a mix of letters and digits, or nothing', () => {
        expect(searchedCedula('Ana Pérez')).toBeNull();
        expect(searchedCedula('Ana 123')).toBeNull();
        expect(searchedCedula('')).toBeNull();
        expect(searchedCedula('  ')).toBeNull();
        expect(searchedCedula(null)).toBeNull();
    });
});

describe('cedulaMatches', () => {
    it('matches the exact cédula and, from 6 digits on, a prefix', () => {
        expect(cedulaMatches('1098639719', '1098639719')).toBe(true);
        expect(cedulaMatches('1098639719', '109863')).toBe(true);
        expect(cedulaMatches('1098639719', '10986')).toBe(false);
        expect(cedulaMatches('123', '123')).toBe(true);
    });

    it('never matches inside the cédula or a missing one', () => {
        expect(cedulaMatches('1098639719', '639719')).toBe(false);
        expect(cedulaMatches(null, '109863')).toBe(false);
        expect(cedulaMatches('', '123')).toBe(false);
    });
});
