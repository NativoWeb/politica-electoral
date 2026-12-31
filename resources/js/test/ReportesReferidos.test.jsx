import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, act, cleanup, within } from '@testing-library/react';
import BotonDescarga from '@/Components/Reportes/BotonDescarga';

describe('BotonDescarga: Excel con personas referidas', () => {
    const spec = { v: 1, fuente: 'personas', filtros: {}, columnas: ['nombre'], orden: { campo: 'nombre', dir: 'asc' }, busqueda: '' };
    const chips = [{ id: 'm', texto: 'Bucaramanga' }];
    const xlsx = (n, m) => new Response(new Blob(['x']), { status: 200, headers: {
        'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition': `attachment; filename="Reporte parte ${n} de ${m}.xlsx"`,
    } });
    const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
    const plan = (partes) => json(200, {
        success: true,
        total: partes.reduce((s, p) => s + p.filas, 0),
        referidos: 7,
        partes: partes.map((p, i) => ({ desde: i, referentes: 1, hijos_desde: 0, ...p })),
    });
    const url = (i) => globalThis.fetch.mock.calls[i][0];
    const cuerpo = (i) => JSON.parse(globalThis.fetch.mock.calls[i][1].body);
    const casilla = () => screen.getByRole('checkbox', { name: /Incluir las personas referidas/ });
    const montar = (props = {}) => render(<BotonDescarga spec={spec} total={120} tope={50000} chips={chips} {...props} />);
    const tocarExcel = () => fireEvent.click(screen.getByRole('button', { name: /Descargar Excel/ }));

    beforeEach(() => {
        URL.createObjectURL = vi.fn(() => 'blob:x');
        URL.revokeObjectURL = vi.fn();
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    });
    afterEach(() => { cleanup(); vi.restoreAllMocks(); });

    it('la casilla avisa qué incluye y que los datos salen según el permiso; solo existe en personas', () => {
        globalThis.fetch = vi.fn();
        montar();
        expect(casilla()).not.toBeChecked();
        expect(screen.getByText(/Incluye también a las personas que cada una refirió; sus datos personales saldrán según tu permiso\./)).toBeInTheDocument();
        expect(screen.getByText(/aparece de nuevo resaltada con su propio grupo debajo; por eso una persona puede repetirse\./)).toBeInTheDocument();
        cleanup();
        montar({ spec: { ...spec, fuente: 'asistencias' } });
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    });

    it('con la casilla pide el plan y, si cabe en un archivo, descarga con incluir_referidos', async () => {
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(plan([{ filas: 130 }]))
            .mockResolvedValueOnce(xlsx(1, 1));
        montar();
        fireEvent.click(casilla());
        tocarExcel();
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(2));
        expect(url(0)).toBe('/reportes/personas/plan-excel-referidos');
        expect(cuerpo(0)).toEqual({ spec });
        expect(url(1)).toBe('/reportes/personas/excel');
        expect(cuerpo(1)).toEqual({ spec, incluir_referidos: true });
        await waitFor(() => expect(screen.getByText(/Listo\. Se descargó/)).toBeInTheDocument());
    });

    it('sin la casilla no hay plan y el cuerpo es el de siempre', async () => {
        globalThis.fetch = vi.fn().mockResolvedValueOnce(xlsx(1, 1));
        montar();
        tocarExcel();
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(url(0)).toBe('/reportes/personas/excel');
        expect(cuerpo(0)).toEqual({ spec });
    });

    it('mientras se calcula el plan: «Preparando…», todo bloqueado y el doble clic manda una sola petición', async () => {
        let soltar;
        globalThis.fetch = vi.fn()
            .mockImplementationOnce(() => new Promise(r => { soltar = () => r(plan([{ filas: 130 }])); }))
            .mockResolvedValueOnce(xlsx(1, 1));
        montar();
        fireEvent.click(casilla());
        const excel = screen.getByRole('button', { name: /Descargar Excel/ });
        fireEvent.click(excel);
        fireEvent.click(excel);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        const preparando = screen.getByRole('button', { name: /Preparando tu archivo…/ });
        expect(preparando).toBeDisabled();
        expect(preparando).toHaveAttribute('aria-busy', 'true');
        expect(screen.getByRole('button', { name: /Descargar PDF/ })).toBeDisabled();
        expect(casilla()).toBeDisabled();
        expect(screen.getByText(/Preparando… calculando/).closest('[aria-live]')).toHaveAttribute('aria-live', 'polite');
        await act(async () => { soltar(); });
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(2));
        await waitFor(() => expect(screen.getByText(/Listo\. Se descargó/)).toBeInTheDocument());
        expect(screen.queryByText(/Preparando… calculando/)).not.toBeInTheDocument();
    });

    it.each([
        ['403', () => json(403, { success: false }), 'No tienes permiso para descargar estos datos.'],
        ['422', () => json(422, { success: false, message: 'Algo no es válido en tu reporte.' }), 'Algo no es válido en tu reporte.'],
        ['429', () => json(429, { success: false, motivo: 'seguidas', message: 'Pediste demasiadas veces.' }), 'Pediste varias descargas seguidas. Espera un minuto y vuelve a intentarlo.'],
        ['500', () => json(500, { success: false }), 'No pudimos preparar el archivo. Prueba con menos filas.'],
    ])('si el plan falla (%s) el error se ve fuera del diálogo y se puede reintentar', async (_n, resp, texto) => {
        globalThis.fetch = vi.fn()
            .mockImplementationOnce(() => Promise.resolve(resp()))
            .mockResolvedValueOnce(plan([{ filas: 130 }]))
            .mockResolvedValueOnce(xlsx(1, 1));
        montar();
        fireEvent.click(casilla());
        tocarExcel();
        const alerta = await screen.findByRole('alert');
        expect(alerta).toHaveTextContent(texto);
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Descargar Excel/ })).toBeEnabled();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);

        tocarExcel();
        await waitFor(() => expect(screen.getByText(/Listo\. Se descargó/)).toBeInTheDocument());
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('red caída al pedir el plan: mensaje visible', async () => {
        globalThis.fetch = vi.fn().mockRejectedValueOnce(new TypeError('net'));
        montar();
        fireEvent.click(casilla());
        tocarExcel();
        expect(await screen.findByRole('alert')).toHaveTextContent('No se pudo descargar. Revisa tu conexión e intenta de nuevo.');
    });

    it('el diálogo muestra el número REAL de partes del plan y sus filas, ni una más ni una menos', async () => {
        // The list alone (total/tope) would say 2 files; the plan, with the referidos, says 3.
        globalThis.fetch = vi.fn().mockResolvedValueOnce(plan([{ filas: 49990 }, { filas: 50000, hijosDesde: 0 }, { filas: 12010 }]));
        montar({ total: 60000, tope: 50000 });
        fireEvent.click(casilla());
        tocarExcel();
        const d = await screen.findByRole('dialog');
        const botones = within(d).getAllByRole('button').map(b => b.textContent).filter(t => /Descargar parte/.test(t));
        expect(botones).toEqual([
            'Descargar parte 1 de 3 · filas 1 a 49.990',
            'Descargar parte 2 de 3 · filas 49.991 a 99.990',
            'Descargar parte 3 de 3 · filas 99.991 a 112.000',
        ]);
        expect(d).toHaveTextContent('La exportación incluye 112.000 filas');
        expect(d).toHaveTextContent('en 3 partes');
        expect(d).not.toHaveTextContent('se repite al inicio');
    });

    it('un grupo partido lo explica, y cada parte se pide con parte e incluir_referidos', async () => {
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(plan([{ filas: 1000 }, { filas: 502, hijos_desde: 999 }]))
            .mockResolvedValueOnce(xlsx(2, 2));
        montar({ total: 1200, tope: 1000 });
        fireEvent.click(casilla());
        tocarExcel();
        const d = await screen.findByRole('dialog');
        expect(d).toHaveTextContent('la persona se repite al inicio de cada parte');
        fireEvent.click(within(d).getByRole('button', { name: /parte 2 de 2/ }));
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(2));
        expect(url(1)).toBe('/reportes/personas/excel');
        expect(cuerpo(1)).toEqual({ spec, parte: 2, incluir_referidos: true });
        await waitFor(() => expect(d).toHaveTextContent('Parte 2 de 2 descargada'));
    });

    it('una parte que el servidor rechaza (422) se dice dentro del diálogo y se puede reintentar', async () => {
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(plan([{ filas: 10 }, { filas: 10 }]))
            .mockResolvedValueOnce(json(422, { success: false, message: 'Esa parte no existe: la lista tiene 1 parte.' }));
        montar({ total: 20, tope: 10 });
        fireEvent.click(casilla());
        tocarExcel();
        const d = await screen.findByRole('dialog');
        fireEvent.click(within(d).getByRole('button', { name: /parte 2 de 2/ }));
        await waitFor(() => expect(within(d).getByRole('alert')).toHaveTextContent('Esa parte no existe: la lista tiene 1 parte.'));
        expect(within(d).getByRole('button', { name: /parte 2 de 2/ })).toBeEnabled();
    });

    it('el PDF no manda incluir_referidos aunque la casilla esté marcada, y el Excel de su diálogo sí la usa', async () => {
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(new Response(new Blob(['p']), { status: 200, headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="r.pdf"' } }));
        montar();
        fireEvent.click(casilla());
        fireEvent.click(screen.getByRole('button', { name: /Descargar PDF/ }));
        await waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(1));
        expect(url(0)).toBe('/reportes/personas/pdf');
        expect(cuerpo(0)).toEqual({ spec });
        expect(screen.getByText(/solo en el Excel/)).toBeInTheDocument();
    });

    it('desde el diálogo del PDF, «Descargar Excel» con la casilla pide el plan y su error se ve (no queda tapado)', async () => {
        globalThis.fetch = vi.fn().mockResolvedValueOnce(json(500, { success: false }));
        montar({ total: 900, topePdf: 500 });
        fireEvent.click(casilla());
        fireEvent.click(screen.getByRole('button', { name: /Descargar PDF/ }));
        const d = await screen.findByRole('dialog');
        fireEvent.click(within(d).getByRole('button', { name: 'Descargar Excel' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('No pudimos preparar el archivo.');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(url(0)).toBe('/reportes/personas/plan-excel-referidos');
    });
});
