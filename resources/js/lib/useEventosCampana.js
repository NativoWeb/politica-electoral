import { useCallback, useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api';

// GET /campanas-electorales/{id}/tablero/eventos, loaded once for the whole board: the «Eventos» section, the line of
// the territory panel and the «Eventos» column of the table read the same answer. A null id loads nothing.

export function mensajeErrorEventos(status) {
    if (status === 403) return 'No tienes permiso para ver las estadísticas de eventos de esta campaña.';
    if (status === 404) return 'La campaña no existe o no está en tu grupo político ni en tu territorio.';
    if (status === 0) return 'No hay conexión con el servidor. Intenta de nuevo.';

    return 'No se pudieron cargar los eventos de la campaña. Intenta de nuevo.';
}

export default function useEventosCampana(campanaId) {
    const [estado, setEstado] = useState({ cargando: !!campanaId, error: null, datos: null });
    // Only the latest request may write: an older answer (another campaign, a slow «Actualizar») is dropped.
    const ultima = useRef(0);

    const cargar = useCallback(async () => {
        if (!campanaId) return;
        const pedido = ++ultima.current;
        setEstado(e => ({ ...e, cargando: true, error: null }));
        try {
            const res = await apiFetch(`/campanas-electorales/${campanaId}/tablero/eventos`);
            const body = await res.json().catch(() => null);
            if (pedido !== ultima.current) return;
            if (!res.ok || !body?.success) {
                setEstado({ cargando: false, error: mensajeErrorEventos(res.status), datos: null });
                return;
            }
            setEstado({ cargando: false, error: null, datos: body.data });
        } catch {
            if (pedido !== ultima.current) return;
            setEstado({ cargando: false, error: mensajeErrorEventos(0), datos: null });
        }
    }, [campanaId]);

    // Another campaign: what was on screen is not its data.
    useEffect(() => { setEstado({ cargando: !!campanaId, error: null, datos: null }); }, [campanaId]);
    useEffect(() => { cargar(); }, [cargar]);

    return { ...estado, cargar };
}

const plural = (n, uno, varios) => `${(n ?? 0).toLocaleString('es-CO')} ${n === 1 ? uno : varios}`;

// «Eventos: 2 realizados · 1 compromiso · 31 asistentes» for the panel of one territory. Events are registered by
// municipio, so a comuna only carries its compromisos (and its attendees). Attendees only when the server sent them
// (who sees Eventos); null while there is nothing to say (no associated events).
export function textoEventosTerritorio(datos, territorio) {
    if (!datos?.hay_eventos || !territorio) return null;
    const f = datos.por_territorio?.[territorio.id] ?? {};
    const comuna = territorio.tipo === 'comuna' || territorio.tipo === 'corregimiento';
    const partes = [];
    if (!comuna) partes.push(plural(f.eventos ?? 0, 'realizado', 'realizados'));
    partes.push(plural(f.compromisos ?? 0, 'compromiso', 'compromisos'));
    if (datos.ver_eventos) partes.push(plural(f.asistentes ?? 0, 'asistente', 'asistentes'));

    return `Eventos: ${partes.join(' · ')}`;
}

// The «Eventos» cell of the table: realised events of a municipio; a comuna has none of its own («—»).
export function eventosDeTerritorio(datos, territorio) {
    if (territorio.tipo === 'comuna' || territorio.tipo === 'corregimiento') return null;
    return datos?.por_territorio?.[territorio.id]?.eventos ?? 0;
}
