import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, act, cleanup, within } from '@testing-library/react';
import BotonDescarga from '@/Components/Reportes/BotonDescarga';

describe('BotonDescarga: lista grande por partes', () => {
    const spec = { v: 1, fuente: 'personas', filtros: {}, columnas: ['nombre'], orden: { campo: 'nombre', dir: 'asc' }, busqueda: '' };
    const chips = [{ id: 'm', texto: 'Bucaramanga' }];
    const xlsx = (n, m) => new Response(new Blob(['x']), { status: 200, headers: {
        'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition': `attachment; filename="Reporte parte ${n} de ${m}.xlsx"`,
        'X-Reporte-Parte': String(n), 'X-Reporte-Partes': String(m),
    } });
    const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
    const abrir = (total = 79781) => {
        render(<BotonDescarga spec={spec} total={total} tope={50000} chips={chips} />);
        fireEvent.click(screen.getByRole('button', { name: /Descargar Excel/ }));
        return screen.getByRole('dialog');
    };
    const cuerpo = (i) => JSON.parse(globalThis.fetch.mock.calls[i][1].body);
    const hecha = (d, n) => within(d).getByRole('button', { name: new RegExp(`✓ Descargada · Descargar parte ${n}`) });

    beforeEach(() => {
        URL.createObjectURL = vi.fn(() => 'blob:x');
        URL.revokeObjectURL = vi.fn();
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    });
    afterEach(() => { cleanup(); vi.restoreAllMocks(); });

    it('sin recorte no abre diálogo y el cuerpo es el de siempre (sin parte)', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve(xlsx(1, 1)));
        render(<BotonDescarga spec={spec} total={100} tope={50000} chips={chips} />);
        fireEvent.click(screen.getByRole('button', { name: /Descargar Excel/ }));
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(cuerpo(0)).toEqual({ spec });
    });

    it('2 y 3 partes muestran un botón por parte con su rango en es-CO', () => {
        globalThis.fetch = vi.fn();
        let d = abrir(79781);
        const nombres = within(d).getAllByRole('button').map(b => b.textContent);
        expect(nombres).toContain('Descargar parte 1 de 2 · filas 1 a 50.000');
        expect(nombres).toContain('Descargar parte 2 de 2 · filas 50.001 a 79.781');
        expect(d).toHaveTextContent('Descarga las partes seguidas');
        cleanup();
        d = abrir(120500);
        expect(within(d).getByRole('button', { name: 'Descargar parte 3 de 3 · filas 100.001 a 120.500' })).toBeInTheDocument();
        within(d).getAllByRole('button').filter(b => /Descargar parte/.test(b.textContent)).forEach(b => expect(b.className).toContain('min-h-12'));
    });

    it('la parte 2 pide parte: 2 fuera del spec y no la 1; el foco inicial es la primera pendiente', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve(xlsx(2, 2)));
        const d = abrir();
        expect(within(d).getByRole('button', { name: /parte 1 de 2/ })).toHaveFocus();
        fireEvent.click(within(d).getByRole('button', { name: /parte 2 de 2/ }));
        await waitFor(() => expect(hecha(d, 2)).toBeInTheDocument());
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(cuerpo(0)).toEqual({ spec, parte: 2 });
        expect(within(d).getByRole('button', { name: /^Descargar parte 1 de 2/ })).toBeEnabled();
        expect(d).toHaveTextContent('Parte 2 de 2 descargada');
    });

    it('mientras se prepara: «Preparando…», las demás bloqueadas y el doble clic manda una sola petición', async () => {
        let soltar;
        globalThis.fetch = vi.fn(() => new Promise(r => { soltar = () => r(xlsx(1, 2)); }));
        const d = abrir();
        const b1 = within(d).getByRole('button', { name: /parte 1 de 2/ });
        fireEvent.click(b1);
        fireEvent.click(b1);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(within(d).getByRole('button', { name: /Preparando parte 1 de 2…/ })).toBeDisabled();
        const b2 = within(d).getByRole('button', { name: /^Descargar parte 2 de 2/ });
        expect(b2).toBeDisabled();
        fireEvent.click(b2);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        await act(async () => { soltar(); });
        await waitFor(() => expect(hecha(d, 1)).toBeInTheDocument());
        expect(within(d).getByRole('button', { name: /^Descargar parte 2 de 2/ })).toBeEnabled();
    });

    it('al terminar la última dice «Listo. Descargaste las 2 partes» y el botón pasa a Cerrar', async () => {
        globalThis.fetch = vi.fn().mockResolvedValueOnce(xlsx(1, 2)).mockResolvedValueOnce(xlsx(2, 2));
        const d = abrir();
        fireEvent.click(within(d).getByRole('button', { name: /parte 1 de 2/ }));
        await waitFor(() => expect(hecha(d, 1)).toBeInTheDocument());
        fireEvent.click(within(d).getByRole('button', { name: /^Descargar parte 2 de 2/ }));
        await waitFor(() => expect(d).toHaveTextContent('Listo. Descargaste las 2 partes'));
        fireEvent.click(within(d).getByRole('button', { name: 'Cerrar' }));
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    it.each([
        ['422', () => json(422, { message: 'Esa parte no existe: la lista tiene 1 partes.' }), 'Esa parte no existe: la lista tiene 1 partes.'],
        ['429', () => json(429, { message: 'Ya estamos preparando una descarga.', motivo: 'en_curso' }), 'Ya estamos preparando una descarga. Espera a que termine.'],
        ['403', () => json(403, {}), 'No tienes permiso para descargar estos datos.'],
        ['401', () => json(401, {}), 'La página estuvo abierta mucho tiempo. Recárgala e intenta de nuevo.'],
    ])('error %s en una parte: mensaje en el diálogo, otras partes intactas y reintento', async (_n, resp, texto) => {
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(xlsx(1, 2))
            .mockImplementationOnce(() => Promise.resolve(resp()))
            .mockResolvedValueOnce(xlsx(2, 2));
        const d = abrir();
        fireEvent.click(within(d).getByRole('button', { name: /parte 1 de 2/ }));
        await waitFor(() => expect(hecha(d, 1)).toBeInTheDocument());
        fireEvent.click(within(d).getByRole('button', { name: /^Descargar parte 2 de 2/ }));
        await waitFor(() => expect(within(d).getByRole('alert')).toHaveTextContent(texto));
        expect(hecha(d, 1)).toBeInTheDocument();
        fireEvent.click(within(d).getByRole('button', { name: /^Descargar parte 2 de 2/ }));
        await waitFor(() => expect(d).toHaveTextContent('Listo. Descargaste las 2 partes'));
        expect(within(d).queryByRole('alert')).toBeNull();
    });

    it('red caída: mensaje y se puede reintentar', async () => {
        globalThis.fetch = vi.fn().mockRejectedValueOnce(new TypeError('net')).mockResolvedValueOnce(xlsx(1, 2));
        const d = abrir();
        fireEvent.click(within(d).getByRole('button', { name: /parte 1 de 2/ }));
        await waitFor(() => expect(within(d).getByRole('alert')).toHaveTextContent('No se pudo descargar. Revisa tu conexión e intenta de nuevo.'));
        fireEvent.click(within(d).getByRole('button', { name: /parte 1 de 2/ }));
        await waitFor(() => expect(hecha(d, 1)).toBeInTheDocument());
    });

    it('Escape cierra el diálogo; es modal y se adapta al celular', () => {
        globalThis.fetch = vi.fn();
        const d = abrir();
        expect(d).toHaveAttribute('aria-modal', 'true');
        expect(d.className).toContain('w-full');
        expect(d.className).toContain('overflow-y-auto');
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});
