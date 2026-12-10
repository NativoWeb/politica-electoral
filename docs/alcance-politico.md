# Alcance político de los líderes

Una ficha (`lideres`) pertenece a UN municipio de origen (`lideres.geographic_unit_id`). El **alcance político** son los
municipios adicionales, marcados a mano en la ficha, donde esa persona **también aparece** en listas y filtros y se
**abre en solo lectura**. Decidido por Marly el 2026-12-09.

Estado de esta entrega (pasos 1 a 3 del plan): solo backend. Sin filas con `alcance_politico = true` no cambia nada visible,
ni el SQL de las listas.

## Decisión (ADR)

- **Contexto.** La visibilidad por territorio se decide por el municipio de origen. Se necesita que un líder aparezca
  también en otros municipios sin duplicarlo en las cifras.
- **Decisión.** Se reutiliza `lider_municipios_influencia` (ya existía, con unicidad `lider_id + geographic_unit_id` y
  borrado en cascada) y se le agrega una marca explícita `alcance_politico` y `created_by`. El alcance da visibilidad de
  **lectura** en Votantes, Mapa Político (secciones de personas) y Reportes (más sus descargas web); nunca edición ni
  conteo. Todo lo demás sigue por municipio de origen.
- **Descartado.** Tabla nueva (duplica el concepto, exige `REFERENCES` al usuario `electoral` y replicar unificar/mover
  de grupo); array en `lideres` (no se indexa bien con 128 mil fichas y `agent_ro.v_lideres` depende de esa tabla);
  ampliar `scopeToTerritory` (60+ usos, incluidas escrituras).
- **Consecuencias.** Una usuaria con territorio limitado puede ver fichas de otros municipios (solo si el alcance cae en
  su territorio y la ficha es de su grupo político). Quien agregue un módulo que liste personas por municipio debe
  decidir expresamente si usa el alcance (`App\Support\AlcancePolitico`).

## Reglas

| Tema | Regla |
|------|-------|
| Qué es alcance | Fila con `alcance_politico = true`. Las filas del importador de Electo (`origen = 'electo'`) quedan en `false` (informativas) y nunca pasan a `true` solas. Las filas sin `origen` (hechas a mano antes) pasan a `true` en la migración. |
| Grupo político | Nunca cruza `campaign_id`: la tabla no tiene `campaign_id` y nunca decide visibilidad por sí sola; solo agrega filas a consultas que ya vienen filtradas por grupo. |
| Leer | Quien tiene territorio limitado ve y abre (solo lectura) las fichas de su grupo cuyo origen está fuera de su territorio pero tienen alcance en un municipio suyo. Sin territorio limitado, el alcance solo se nota al filtrar por municipio. |
| Editar | Nada cambia: toda ruta de escritura sigue exigiendo grupo propio y origen en el territorio (`authorizeLiderRow(write: true)`). Quien ve una ficha solo por alcance recibe **403** en editar, contactos, info política, nexos, referidos, comuna, unificar, desactivar y en el propio PUT de alcance. |
| Quién asigna | La puerta de editar la ficha (`write.data`, rol de escritura, grupo propio, origen en su territorio). Sin territorio limitado: cualquier municipio (`type = municipality`) distinto del origen. Con territorio limitado: solo municipios dentro del suyo; lo que la ficha ya tenga fuera de su territorio **se conserva** (no lo ve ni lo quita). |
| Origen = alcance | No puede ser a la vez origen y alcance: 422 al asignar; al cambiar el origen de una ficha (Mapa) o unificar, la fila de alcance igual al nuevo origen se borra (si era de Electo vuelve a informativa). |
| No cuenta | Tarjetas de Votantes, metas, tablero, avance, comparativo, confirmaciones y personas de Campañas electorales; agente de WhatsApp (`/api/agent/*`), envíos masivos, descarga offline (`/api/offline/download`), búsqueda global, `/lideres/{municipio}`, vistas `agent_ro`. Una petición armada por código (sin ruta) queda en modo `origen` salvo que pida otro: así el agente no se amplía por accidente. |
| Referidos | Quien abre una ficha por alcance ve solo los referidos de **su** territorio (como siempre). |
| Importar | Electo y los demás importadores insertan con `alcance_politico = false` (valor por defecto) y no tocan lo marcado a mano. |
| Inactivar | Las filas se conservan (reactivar recupera el alcance); inactiva, la ficha ya no aparece. |
| Mover de grupo | `data:move-lideres-grupo`: el alcance acompaña a la ficha (la tabla ya sigue por `lider_id`). La visibilidad la sigue decidiendo el `campaign_id` de la ficha. |
| Unificar | `MergeLideres`: unión de ambos alcances, una fila por municipio; si un municipio es alcance marcado en la ficha que desaparece y fila de Electo en la que queda, queda marcado; el alcance igual al origen final se elimina. |
| Auditoría | El PUT deja una fila en `audit_logs` (`entity_type = votante`) con `before_state` y `after_state` = `{"alcance_politico": [ids de municipios]}`; `created_by` guarda quién marcó cada fila. |
| Interruptor | `ALCANCE_POLITICO_ACTIVO=false` en `.env` (+ `php artisan config:clear` si la config está en caché): todo vuelve a leer solo el origen y el PUT responde 503. No toca datos. |

## Modo `alcance`

Parámetro `?alcance=` en Votantes y en el Mapa Político (y `filtros.alcance` en Reportes, ver abajo):

| Valor | Qué lista |
|-------|-----------|
| `ambos` | Origen + alcance, sin repetidos (**predeterminado en las pantallas web**; ausente o inválido = `ambos`). |
| `origen` | Solo las fichas del municipio / territorio, como hoy. Es el que usan los contadores. |
| `solo` | Solo las que aparecen únicamente por alcance. |

Solo hay brazo de alcance cuando la lista está restringida por municipio (filtro o territorio de la usuaria). Sin esa
restricción cada ficha ya sale una vez: `ambos` = `origen` y `solo` = vacío. Un filtro de **comuna** descarta el alcance
(la comuna pertenece al origen).

## Contrato JSON

### `PUT /votantes/{id}/alcance`

Permisos: `view.mapa` o `view.votantes`, más `write.data` y rol de escritura. Reemplaza el conjunto de alcance de la ficha.

```json
{ "municipios": ["<uuid municipio>", "..."] }
```

- `municipios`: obligatorio (puede ser `[]`), arreglo de hasta 100 uuid de unidades `municipality`. Repetidos se guardan una vez.
- Enviar un municipio que ya es alcance no cambia nada; uno que era fila de Electo pasa a alcance; quitarlo de la lista lo
  borra (si venía de Electo vuelve a informativa). `[]` borra todo el alcance marcado (las filas de Electo siguen).

Respuesta 200:

```json
{
  "success": true,
  "message": "Alcance político guardado.",
  "alcance_politico": [{ "id": "<uuid municipio>", "nombre": "Floridablanca", "provincia": "Área Metropolitana" }],
  "asignaciones_electo": [{ "id": "<uuid municipio>", "nombre": "Girón", "provincia": "…", "nota": "Asignación de líder en Electo…" }],
  "alcance_fuera_de_territorio": 0
}
```

`alcance_politico` solo trae los municipios dentro del territorio de quien consulta; `alcance_fuera_de_territorio` cuenta los
que existen y esa usuaria no ve. `asignaciones_electo` es informativo (solo lectura; «Usar como alcance» = mandar ese `id`
en el mismo PUT).

Errores: `403` (sin permiso de escritura, ficha de un subgrupo, origen fuera del territorio, municipio nuevo fuera del
territorio), `404` (id no uuid, ficha inexistente o de un grupo no visible), `422` (`errors.municipios`: no es un municipio,
no existe, es el municipio de origen, más de 100, valores no uuid, falta la clave), `503` (migración sin aplicar o interruptor apagado).

### Ficha: `GET /votantes/{id}` (`data.*`) y `GET /mapa-politico/persona/{id}` (raíz)

Campos nuevos (ambas respuestas):

| Campo | Tipo | Significado |
|-------|------|-------------|
| `via_alcance` | boolean | `true` si la ficha se abre solo por su alcance (origen fuera del territorio): el front debe mostrarla en **solo lectura** con el aviso «Ves esta ficha por su alcance político en tu territorio: no puedes editarla.». En el Mapa vale `false` para una persona electoral. |
| `alcance_politico` | `[{id, nombre, provincia}]` | Alcance marcado visible para quien consulta. |
| `asignaciones_electo` | `[{id, nombre, provincia, nota}]` | Asignaciones de Electo (no cuentan para listas). |
| `alcance_fuera_de_territorio` | integer | Alcance marcado que la usuaria no ve ni puede quitar. |
| `alcance_municipios_asignables` | `null` o `[uuid]` | Municipios que quien consulta puede asignar como alcance (lo que acepta el PUT): `null` = cualquier municipio (sin territorio limitado); un arreglo = solo los ids de su territorio que son municipios (puede ser `[]`). El front ofrece solo esos. También viene en la respuesta del PUT. Nunca trae ids fuera del territorio propio. |
| `alcance_disponible` | boolean | `false` si la migración no está aplicada o `ALCANCE_POLITICO_ACTIVO=false`: el front oculta el selector y los avisos (el PUT respondería 503). Va en `data.*` de Votantes y en la raíz de `persona/{id}`. |

En el Mapa, cada elemento de `municipios_influencia[]` (bloque viejo) ahora trae además `alcance_politico` (boolean), y con territorio limitado la lista trae **solo** las filas dentro del territorio (las demás solo cuentan en `alcance_fuera_de_territorio`).

El agente de WhatsApp (`/api/agent/v1/personas/{id}/ficha` y su PDF) **nunca** abre una ficha por alcance: responde 403 y no cobra cupo; si la ficha es de su origen, la respuesta no trae ninguno de estos campos nuevos.
`GET /votantes/{id}/referidos` y `GET /mapa-politico/persona/{id}` aceptan la ficha por alcance (403 si no hay relación).

### Endpoints viejos (siguen y quedan como el mismo alcance)

`POST /mapa-politico/persona/{id}/municipios-influencia` (`geographic_unit_id`, `nota`) agrega **un** municipio como alcance
con las reglas nuevas (municipio real, distinto del origen, dentro del territorio si es limitado; 422/403 si no) y
`DELETE …/municipios-influencia/{influenciaId}` lo quita (una usuaria con territorio limitado no quita alcance de fuera de su
territorio: 403). Respuesta como antes. Sin la columna `alcance_politico` (migración sin aplicar, interruptor apagado) el POST vuelve a agregar solo una asignación informativa, como antes.

### Votantes: `GET /votantes?alcance=ambos|origen|solo`

Props de Inertia:

| Prop | Cambio |
|------|--------|
| `votantes.data[]` | Solo las filas que aparecen por alcance traen `por_alcance: true` y `municipio_origen` (nombre del municipio de origen, mismo valor de `municipio`). Las demás no traen la clave. La paginación y `votantes.total` cuentan origen + alcance. |
| `counters.total`, `gran_elector`, `con_referidos`, `es_lider` | **Sin cambios**: siempre por origen. |
| `counters.por_alcance` | Nuevo, **solo existe si es > 0** (sin alcance los contadores son exactamente los de antes; el front lo trata como 0): filas que salen solo por alcance con los mismos filtros activos (incluye el de la tarjeta presionada). Línea «+N por alcance político» bajo la tarjeta Total cuando `> 0` y el modo no es `origen`. |
| `filters.alcance` | Solo si el modo no es `ambos`. |

Al presionar una tarjeta, la tabla incluye también las de alcance que cumplan ese filtro (excepción documentada a la
invariante «tarjeta = tabla con solo ese filtro»).

### Mapa Político: `GET /mapa-politico?alcance=…` y `GET /mapa-politico/seccion?…&alcance=…`

- Solo las **secciones de personas** (Líderes, Nuevos Líderes, Directorio Municipal, Asistentes a evento, Votantes). Las filas
  electorales (Alcaldía, Concejo, Senado, Cámara, Asamblea) y los candidatos nunca llevan alcance.
- Filas por alcance: `por_alcance: true` y `municipio_origen`.
- Prop nueva `sectionAlcance`: `{ "Líderes": 2, … }` = cuántas filas de cada sección aparecen solo por alcance (`{}` si ninguna).
  `sectionCounts` y `sectionPaging[label].total` **incluyen** esas filas: el conteo por origen es `valor − sectionAlcance[label]`.
- `filters.alcance` solo si el modo no es `ambos`.
- `rows()` (usada por los exportes y por el agente) acepta el mismo parámetro y devuelve además `alcancePorSeccion`.

### Exportes web (`/exportar/excel`, `/exportar/pdf`)

Siguen lo que se ve: reciben el mismo `alcance` que la pantalla (ausente = `ambos`). `source=votantes` y `source=mapa-politico`
aceptan la columna `por_alcance` en `columns` (valores `Sí` / `No`). Con `alcance=origen` el archivo es el de antes.

### Reportes (fuente `personas`)

- Filtro `alcance` (una opción, `multiple: false`, `porDefecto: "origen"`), solo si la migración está aplicada:
  `origen` («De este municipio», sin cambios), `ambos` («Incluir alcance político»), `solo` («Solo alcance político»).
  Un spec viejo sin la clave corre como `origen`. En `ambos` y `solo` el municipio/provincia/territorio decide dónde se busca.
- Columnas nuevas (grupo «Ubicación»): `municipios_alcance` («Municipios de alcance», nombres separados por coma, no sensible)
  y `por_alcance` («Por alcance político», `Sí`/`No`). El preset «Completo» las incluye.
- `describir()` agrega «Incluye alcance político» / «Solo por alcance político» solo cuando aplica.
- `porMunicipio()` (desglose del PDF) y «otros» siguen **por origen** y agregan `por_alcance: N` solo si N > 0; el PDF muestra entonces la fila «Por alcance político (viven en otro municipio): N». El Excel de Reportes no lleva desglose.
- Quien tiene territorio limitado ve en `municipios_alcance` (lista, Excel y PDF) solo los municipios de alcance de su territorio; sin restricción, todos.
- Una ficha con alcance en varios de los municipios filtrados sale una sola vez (semiunión, nunca JOIN).

## Datos y rendimiento

- Migración `2026_12_10_000001_add_alcance_politico_to_lider_municipios_influencia`: `alcance_politico boolean NOT NULL DEFAULT false`,
  `created_by uuid NULL` e índice parcial `lider_muni_alcance_geo_lider_idx (geographic_unit_id, lider_id) WHERE alcance_politico`
  (`CONCURRENTLY`, fuera de transacción). Si el usuario de la app no es dueño de la tabla (el esquema de producción difiere de
  las migraciones), no cambia nada e imprime el SQL para correr como `postgres`; mientras la columna no exista la función queda apagada.
- Forma de la consulta: `(origen) OR lideres.id IN (SELECT lider_id FROM lider_municipios_influencia WHERE alcance_politico AND geographic_unit_id IN (…))`
  → «hashed SubPlan» (se evalúa una vez). Antes de agregar el brazo se hace una consulta `exists` barata; sin filas de alcance en
  los municipios listados el SQL es idéntico al anterior.
- Medido con 128.000 fichas y 500 filas de alcance (`AlcancePoliticoPostgresTest`, base local): página + conteo con filtro de municipio
  ~33 ms (origen) contra ~60-75 ms (con alcance); la página sola ejecuta en ~2 ms.

## Cómo deshacerlo

1. Inmediato, sin migración: `ALCANCE_POLITICO_ACTIVO=false` (y `php artisan config:clear`).
2. Código: `git revert` de los commits de la fase.
3. Datos: `php artisan migrate:rollback --step=1` quita `alcance_politico`, `created_by` y el índice; las filas de Electo y las
   antiguas manuales quedan (la tabla no se borra). Antes, exportar `lider_id, geographic_unit_id` de las filas con `alcance_politico`
   por si se quiere reaplicar.
4. Respaldo: `pg_dump` diario 03:30 UTC en `/root/backups`; tomar uno manual antes de migrar en producción.

## Pruebas

`tests/Feature/AlcancePoliticoTest.php` (SQLite) y `tests/Feature/AlcancePoliticoPostgresTest.php` (opt-in, esquema real, paridad con
Reportes, EXPLAIN y 128 mil fichas sintéticas); `MergeLideresTest` (unificar); `ElectoImportPostgresTest` (Electo queda en `false`).
