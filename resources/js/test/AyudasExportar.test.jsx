import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor, within, act } from '@testing-library/react';
import ExportarAyudas from '@/Components/Ayudas/ExportarAyudas';

const descargar = vi.hoisted(() => vi.fn());
vi.mock('@/lib/exportDownload', () => ({ descargarExportacion: descargar }));
const guardar = vi.hoisted(() => vi.fn(() => 'guardado'));
vi.mock('@/lib/descargaArchivo', () => ({ guardarOAbrir: guardar, esAppInstalada: () => false, irA: vi.fn() }));

const filtros = { estado: 'en_tramite', municipio: 'm1', q: 'ana', prioritaria: '1', page: '3' };
const pdf = (nombre = 'ayudas-2026-12-18.pdf') => ({
    ok: true, status: 200,
    headers: { get: h => ({ 'content-type': 'application/pdf', 'content-disposition': `attachment; filename="${nombre}"` })[h.toLowerCase()] ?? null },
    blob: () => Promise.resolve(new Blob(['%PDF'])), json: () => Promise.reject(new Error('no json')),
});
const json = (status, body) => ({ ok: status < 300, status, headers: { get: h => (h.toLowerCase() === 'content-type' ? 'application/json' : null) }, json: () => Promise.resolve(body), blob: () => Promise.resolve(new Blob()) });
const boton = () => screen.getByRole('button', { name: /Exportar|Generando PDF/ });
const elegirPdf = () => {
    fireEvent.click(boton());
    fireEvent.click(screen.getByRole('menuitem', { name: 'PDF (.pdf)' }));
};

describe('Ayudas: «Exportar» con menú Excel / PDF', () => {
    const original = globalThis.fetch;
    beforeEach(() => { descargar.mockClear(); guardar.mockClear(); });
    afterEach(() => { cleanup(); globalThis.fetch = original; });

    it('el botón es de menú (aria-haspopup, aria-expanded) y abre role=menu con dos opciones de 48 px con ícono', () => {
        render(<ExportarAyudas filtros={{}} />);
        expect(boton()).toHaveAttribute('aria-haspopup', 'menu');
        expect(boton()).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByRole('menu')).toBeNull();
        fireEvent.click(boton());
        expect(boton()).toHaveAttribute('aria-expanded', 'true');
        const items = within(screen.getByRole('menu')).getAllByRole('menuitem');
        expect(items.map(i => i.textContent)).toEqual(['Excel (.xlsx)', 'PDF (.pdf)']);
        items.forEach(i => {
            expect(i.className).toContain('min-h-[48px]');
            expect(i.className).toContain('text-[15px]');
            expect(i.querySelector('svg')).toBeTruthy();
        });
    });

    it('se ve completo en celular: el botón y el menú se limitan al ancho de la pantalla', () => {
        render(<ExportarAyudas filtros={{}} />);
        expect(boton().className).toContain('max-w-full');
        fireEvent.click(boton());
        expect(screen.getByRole('menu').className).toContain('max-w-[calc(100vw-2rem)]');
    });

    it('teclado: flecha abajo abre y enfoca la primera; flechas mueven; Escape cierra solo el menú y devuelve el foco', async () => {
        render(<ExportarAyudas filtros={{}} />);
        fireEvent.keyDown(boton(), { key: 'ArrowDown' });
        const items = screen.getAllByRole('menuitem');
        await waitFor(() => expect(items[0]).toHaveFocus());
        fireEvent.keyDown(items[0], { key: 'ArrowDown' });
        await waitFor(() => expect(items[1]).toHaveFocus());
        fireEvent.keyDown(items[1], { key: 'ArrowDown' });
        await waitFor(() => expect(items[0]).toHaveFocus());
        fireEvent.keyDown(items[0], { key: 'ArrowUp' });
        await waitFor(() => expect(items[1]).toHaveFocus());
        const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        act(() => { items[1].dispatchEvent(escape); });
        expect(escape.defaultPrevented).toBe(true);
        expect(screen.queryByRole('menu')).toBeNull();
        await waitFor(() => expect(boton()).toHaveFocus());
    });

    it('un clic fuera cierra el menú', () => {
        render(<ExportarAyudas filtros={{}} />);
        fireEvent.click(boton());
        fireEvent.click(document.querySelector('[aria-hidden="true"].fixed'));
        expect(screen.queryByRole('menu')).toBeNull();
    });

    it('Excel usa la misma URL de siempre con los filtros (sin página)', () => {
        render(<ExportarAyudas filtros={filtros} />);
        fireEvent.click(boton());
        fireEvent.click(screen.getByRole('menuitem', { name: 'Excel (.xlsx)' }));
        expect(descargar).toHaveBeenCalledWith('/ayudas/exportar?municipio=m1&estado=en_tramite&q=ana&prioritaria=1', 'Ayudas');
        expect(screen.queryByRole('menu')).toBeNull();
    });

    it('PDF pide formato=pdf con los mismos filtros, guarda con el nombre del servidor y no toca el Excel', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve(pdf('ayudas-fijo.pdf')));
        render(<ExportarAyudas filtros={filtros} />);
        elegirPdf();
        await waitFor(() => expect(guardar).toHaveBeenCalled());
        expect(globalThis.fetch.mock.calls[0][0]).toBe('/ayudas/exportar?municipio=m1&estado=en_tramite&q=ana&prioritaria=1&formato=pdf');
        expect(guardar.mock.calls[0][1]).toBe('ayudas-fijo.pdf');
        expect(descargar).not.toHaveBeenCalled();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('sin filtros el PDF pide solo formato=pdf y, sin Content-Disposition, usa ayudas-AAAA-MM-DD.pdf', async () => {
        globalThis.fetch = vi.fn(() => Promise.resolve({ ...pdf(), headers: { get: h => (h.toLowerCase() === 'content-type' ? 'application/pdf' : null) } }));
        render(<ExportarAyudas filtros={{}} />);
        elegirPdf();
        await waitFor(() => expect(guardar).toHaveBeenCalled());
        expect(globalThis.fetch.mock.calls[0][0]).toBe('/ayudas/exportar?formato=pdf');
        expect(guardar.mock.calls[0][1]).toMatch(/^ayudas-\d{4}-\d{2}-\d{2}\.pdf$/);
    });

    it('422: muestra el mensaje del servidor en un aviso (role=alert), no descarga y deja el botón disponible', async () => {
        const msg = 'Hay 2.500 ayudas con estos filtros; el PDF admite hasta 2.000. Filtre más o use Excel.';
        globalThis.fetch = vi.fn(() => Promise.resolve(json(422, { message: msg })));
        render(<ExportarAyudas filtros={filtros} />);
        elegirPdf();
        expect(await screen.findByText(msg)).toBeInTheDocument();
        expect(screen.getByRole('alert')).toHaveTextContent(msg);
        expect(guardar).not.toHaveBeenCalled();
        expect(boton()).toBeEnabled();
        expect(boton()).toHaveTextContent('Exportar');
    });

    it('«Generando PDF…» deshabilita el botón y el doble clic pide una sola vez; se restablece al terminar', async () => {
        let soltar;
        globalThis.fetch = vi.fn(() => new Promise(r => { soltar = () => r(pdf()); }));
        render(<ExportarAyudas filtros={{}} />);
        fireEvent.click(boton());
        const item = screen.getByRole('menuitem', { name: 'PDF (.pdf)' });
        fireEvent.click(item);
        fireEvent.click(item);
        expect(boton()).toHaveTextContent('Generando PDF…');
        expect(boton()).toBeDisabled();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        await act(async () => { soltar(); });
        await waitFor(() => expect(boton()).toBeEnabled());
        expect(boton()).toHaveTextContent('Exportar');
    });

    it.each([
        [403, 'No tiene permiso para exportar estos datos.'],
        [429, 'Pidió varias descargas seguidas. Espere un minuto e intente de nuevo.'],
        [500, 'No se pudo generar el PDF. Intente de nuevo en un momento.'],
    ])('error %s se dice con palabras y el botón se restablece', async (status, texto) => {
        globalThis.fetch = vi.fn(() => Promise.resolve(json(status, {})));
        render(<ExportarAyudas filtros={{}} />);
        elegirPdf();
        expect(await screen.findByText(texto)).toBeInTheDocument();
        expect(boton()).toBeEnabled();
    });

    it('red caída: mensaje claro y el botón se restablece', async () => {
        globalThis.fetch = vi.fn(() => Promise.reject(new TypeError('network')));
        render(<ExportarAyudas filtros={{}} />);
        elegirPdf();
        expect(await screen.findByText('No hay conexión con el servidor. Intente de nuevo.')).toBeInTheDocument();
        expect(boton()).toBeEnabled();
    });
});
