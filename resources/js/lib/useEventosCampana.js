import { useCallback, useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api';

// GET /campanas-electorales/{id}/tablero/eventos, loaded once for the whole board: the «Eventos» section and the cards
// above the map read the same answer. A null id loads nothing.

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
