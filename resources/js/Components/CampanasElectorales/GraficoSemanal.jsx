import { useMemo, useState } from 'react';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Chip, tarjetaCls, tituloSeccionCls } from '@/Components/CampanasElectorales/ui';
import { SEMANAS_POR_DEFECTO, TEXTO_MENOS_DE_5, TEXTO_SIN_CONFIRMADOS, TEXTO_VIGENTES, cuantos, falta, fechaCorta, numero, textoSemana } from '@/lib/campanas';

const COLOR_BARRA = '#3d74bb';
const COLOR_EJE = '#4A4A68';
const COLOR_REJILLA = '#E8E8EE';

function Globo({ active, payload }) {
    const s = active && payload?.[0]?.payload;
    if (!s) return null;
    return (
        <div className="bg-panel border border-line-strong rounded-md px-3 py-2 shadow-lg text-sm text-ink max-w-xs">
            <p className="font-semibold">{textoSemana(s)}</p>
        </div>
    );
}

function Barras({ semanas, alto, mini }) {
    const datos = semanas.map(s => ({ ...s, valor: s.confirmados ?? 0 }));
    return (
        <div style={{ height: alto }} className="w-full">
            <ResponsiveContainer width="100%" height="100%">
                <BarChart data={datos} margin={{ top: mini ? 8 : 24, right: 8, bottom: 0, left: mini ? 8 : 0 }} barCategoryGap={2}>
                    {!mini && <CartesianGrid vertical={false} stroke={COLOR_REJILLA} />}
                    <XAxis dataKey="inicio" tickFormatter={v => fechaCorta(v)} tick={{ fill: COLOR_EJE, fontSize: 12 }} tickLine={false} axisLine={{ stroke: COLOR_REJILLA }} minTickGap={24} hide={mini} />
                    {!mini && <YAxis allowDecimals={false} tickFormatter={v => numero(v)} tick={{ fill: COLOR_EJE, fontSize: 12 }} tickLine={false} axisLine={false} width={48} />}
                    <Tooltip content={<Globo />} cursor={{ fill: 'rgba(0,59,113,0.08)' }} />
                    <Bar dataKey="valor" fill={COLOR_BARRA} radius={[4, 4, 0, 0]} maxBarSize={24} isAnimationActive={false} />
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}

function TablaSemanas({ semanas }) {
    return (
        <details className="mt-3 group">
            <summary className="min-h-11 sm:min-h-8 inline-flex items-center cursor-pointer text-sm font-semibold text-primary underline underline-offset-4">Ver los números de cada semana</summary>
            <div className="mt-2 max-h-80 overflow-y-auto">
                <table className="w-full text-sm tabular-nums">
                    <caption className="sr-only">Confirmados por semana</caption>
                    <thead><tr className="border-b border-line text-left text-xs font-bold uppercase tracking-wider text-ink-soft"><th scope="col" className="py-2">Semana del</th><th scope="col" className="py-2 text-right">Confirmados</th></tr></thead>
                    <tbody>
                        {semanas.map(s => (
                            <tr key={s.inicio} className="border-b border-line">
                                <th scope="row" className="py-1.5 text-left font-normal">{fechaCorta(s.inicio, true)}</th>
                                <td className="py-1.5 text-right">{s.confirmados === null ? TEXTO_MENOS_DE_5 : numero(s.confirmados)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </details>
    );
}

// Mini: the bars of one territory inside its detail (no axes, no range switch).
export function MiniSemanas({ semanas, cuantas = SEMANAS_POR_DEFECTO }) {
    const ultimas = semanas.slice(-cuantas);
    return (
        <div>
            <p className="text-[13px] text-ink-soft">Últimas {ultimas.length} semanas</p>
            <Barras semanas={ultimas} alto={110} mini />
            <TablaSemanas semanas={ultimas} />
        </div>
    );
}

// Confirmations in force per week (ADR-F7). Default: the last 26 weeks; «Desde el inicio» shows them all.
export default function GraficoSemanal({ evolucion, fechaEleccion = null }) {
    const [todas, setTodas] = useState(false);
    const { semanas, hayConfirmados, promedio4, ritmo, vigentesTexto } = evolucion;
    const porDefecto = evolucion.semanasDefecto ?? SEMANAS_POR_DEFECTO;
    const visibles = useMemo(() => (todas ? semanas : semanas.slice(-porDefecto)), [semanas, todas, porDefecto]);

    return (
        <section aria-labelledby="titulo-semanas" className={`${tarjetaCls} p-4`}>
            <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                <div>
                    <h2 id="titulo-semanas" className={tituloSeccionCls}>Confirmados por semana</h2>
                    <p className="mt-0.5 text-[13px] text-ink-soft">Personas confirmadas cada semana (lunes a domingo, hora de Colombia). {vigentesTexto || TEXTO_VIGENTES}</p>
                </div>
                {semanas.length > porDefecto && (
                    <div role="group" aria-label="Qué semanas ver" className="flex flex-wrap gap-2">
                        <Chip activo={!todas} onClick={() => setTodas(false)}>Últimas {porDefecto} semanas</Chip>
                        <Chip activo={todas} onClick={() => setTodas(true)}>Desde el inicio</Chip>
                    </div>
                )}
            </div>

            {ritmo && (ritmo.texto || ritmo.semanas > 0) && (
                <p className="mt-3 p-3 rounded-md bg-bg border border-line text-sm text-ink text-pretty">
                    {ritmo.texto || <>{falta(ritmo.semanas)} <strong className="font-semibold">{cuantos(ritmo.semanas, 'semanas')}</strong>{fechaEleccion ? ` para el ${fechaCorta(fechaEleccion, true)}` : ''}: hay que confirmar <strong className="font-semibold">{numero(ritmo.porSemana)} por semana</strong>.
                    {promedio4 !== null && <> Las últimas 4 semanas: {numero(promedio4)} por semana.</>}</>}
                </p>
            )}

            {!hayConfirmados || visibles.length === 0
                ? <p className="mt-3 text-sm text-ink-soft">{TEXTO_SIN_CONFIRMADOS}</p>
                : <>
                    <div className="mt-3"><Barras semanas={visibles} alto={220} /></div>
                    <TablaSemanas semanas={visibles} />
                </>}
        </section>
    );
}
