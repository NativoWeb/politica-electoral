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

## Carga desde Excel: `alcance:importar-excel`

Carga el Excel «lideres provincia comunera.xlsx» (hoja `COMUNERA`; columnas PROVINCIA, MUNICIPIO, NOMBRE, CARGO, CONTACTO, VOTOS,
PARTIDO, OBSERVACION) como alcance político. **El Excel tiene datos personales: guárdalo fuera del repositorio (que es público),
y los reportes CSV van a `storage/app/private/` (ignorado por git) o a otra carpeta fuera de `public/` y del repositorio.**

```bash
# Ensayo (siempre, si no pones --apply): no escribe nada en la base de datos; deja los CSV y un resumen de conteos
php artisan alcance:importar-excel "D:/ruta/fuera/del/repo/lideres provincia comunera.xlsx" --campaign=centro-democratico

# Aplicar (después de revisar los CSV)
php artisan alcance:importar-excel "D:/ruta/fuera/del/repo/lideres provincia comunera.xlsx" --campaign=centro-democratico --apply

# Deshacer una carga (la marca sale impresa al aplicar; sin --apply solo cuenta)
php artisan alcance:importar-excel --campaign=centro-democratico --revert=alcance-excel-20261210-153000-ab12 --apply
```

Opciones: `--campaign=<slug|id>` **obligatoria** (solo busca y crea fichas de ese grupo; nunca cruza grupos), `--apply`,
`--out=<carpeta>` de los CSV (por defecto `storage/app/private/alcance-excel/<marca>`; se resuelve contra la carpeta actual y sin `..`, y se rechaza todo lo que caiga en `public/` o en el repositorio fuera de `storage/app/private`), `--hoja=COMUNERA`, `--revert=<marca>`.

**Cruce** (todo en memoria, una pasada por las fichas del grupo: teléfono — 10 dígitos, con o sin 57, o 7 de fijo —, de
`lideres.telefono` y de `lider_contactos`, y las palabras del nombre sin tildes ni «DE/DEL/LA/LOS», en cualquier orden;
similitud tipo `pg_trgm`). Un número que no es de 7 o 10 dígitos no es teléfono y no se «arma» con dígitos vecinos
(`300888000000` no es `8880000000`; `3009990001 6001234` son dos números; `3009990001-3001234567` son dos; `300-999-0001` es uno; `3.00999E+9` y `3009990001.5` son números dañados por Excel). Un contacto con dígitos que no se puede interpretar **nunca confirma por nombre** (queda ambigua si hay ficha) y, si no hay ficha, **no crea una nueva**: va a `revisar_manual.csv` con el texto crudo:

| Resultado | Cuándo | Qué hace con `--apply` |
|-----------|--------|------------------------|
| confirmada | **(a)** un teléfono del Excel coincide con UNA ficha y el nombre es el mismo conjunto de palabras, tiene similitud ≥ 0,9 o es un nombre incompleto (criterio `telefono+nombre_contenido`: todas las palabras de uno están dentro de las del otro, mínimo 2 palabras, sin JR/SR/II/III/HIJO/PADRE en ninguno; y SOLO si además: (a) ese teléfono es de UNA sola ficha en toda la campaña (activa o no, principal o contacto); (b) el nombre más largo tiene 3 palabras o más y el contenido 2 o más; (c) comparten la primera palabra o la última; (d) ninguna otra ficha de la campaña tiene las mismas palabras ni las contiene o está contenida en ellas, aunque sea con otro teléfono. En la duda es ambigua («varias fichas posibles» o «nombre incompleto sin respaldo suficiente»): «ZZANA SALAS» ↔ «ZZANA MILENA SALAS CORZO»; el contenido nunca confirma sin teléfono). La similitud exige ≥ 0,9 (un familiar con el mismo teléfono, «MARIA/JUAN PEREZ GOMEZ», no basta; tampoco «… RUIZ» frente a «… RUIZ JR/SR/II/III/HIJO/PADRE», ni nombres que difieren en una sola palabra corta); **(b)** sin teléfono en común: el mismo conjunto de palabras en UNA sola ficha, con nombre de 3 o más palabras, y la fila del Excel sin teléfono o la ficha sin ningún teléfono (ni en contactos). Una ficha que esta misma carga creó se reencuentra por nombre | agrega el alcance (`alcance_politico = true`, `created_by` nulo, nota «Carga Excel {marca}») sin quitar nada; si es el municipio de origen → `ya_viven_alli`; ficha inactiva o fallecida → se omite |
| ambigua | varias fichas posibles; mismo teléfono con otro nombre (o parecido 0,5–0,8); mismo nombre con otro teléfono (ambos tienen y no coinciden); nombre de solo 2 palabras sin teléfono que lo respalde; nombre parecido (≥ 0,5) sin teléfono | **nunca se aplica**: queda en `ambiguas.csv` con las fichas candidatas |
| nueva | nada se le parece | crea la ficha activa en ese grupo, `municipio` vacío y sin municipio de origen (`migracion_flags.sin_municipio`), `origen = 'excel_alcance'`, `origen_meta.alcance_excel = {marca, archivo, fecha, filas}`, los demás teléfonos como contactos, y su alcance |
| revisar manual | el «nombre» es texto libre (coma, dígitos, paréntesis, `/`, `:`, `;`, « - algo», «esposo/hijo/amigo… de», «Y ESPOSA», «ESPOSA X», 6 palabras o más sin contar DE/DEL/LA/LOS/LAS/Y, o restos de codificación rota); o la persona es nueva pero su contacto no se pudo interpretar | **no se cruza ni se crea nada**: `revisar_manual.csv` (fila, municipio, nombre original, teléfono crudo, motivo) para resolverlo a mano; cuenta aparte |
| sin resolver | municipio vacío, «SUAITA-BUCARAMANGA», con codificación rota u otro que no es un municipio de Santander | no se toca: `sin_resolver.csv` |

Dos filas del Excel con las mismas palabras en el nombre (y sin teléfonos distintos) son una persona con dos municipios. Los
municipios se comparan sin tildes ni mayúsculas. La codificación doble («CONTRATACIÃ“N», «PEÃ‘A») se arregla leyendo el texto
como Windows-1252 (o ISO-8859-1); si después aún queda «Ã», «Â» o «�», el texto NO se usa (va a `sin_resolver` o a
`revisar_manual`). Nunca se cambia el nombre, el teléfono ni ningún dato de una ficha existente. Repetir la carga no duplica
nada. Cada ficha que cambia deja una fila en `audit_logs` (`action = ALCANCE_EXCEL`, sin usuario, solo ids y la marca).

**Revisar las ambiguas.** Cada corrida escribe `ambiguas_revisar.csv`: UNA línea por fila del Excel (`fila_excel`, `municipio`,
`nombre_excel`, `telefono_excel`, `razon`), hasta 5 candidatas en `candidata_1…5` («id | nombre | teléfono | municipio de origen», la
mejor coincidencia primero: mismo teléfono, luego nombre más parecido) y una columna `decision` vacía. Quien revisa llena `decision`
con el **id de una ficha** (se le agrega el alcance; debe ser de la campaña, activa y no fallecida; puede no estar entre las
candidatas), `nueva` (se crea como las nuevas) u `omitir`/vacío (nada), y se aplica:

```bash
# ensayo: solo cuenta las decisiones (a_ficha, nueva, omitidas, invalidas_*); no escribe nada
php artisan alcance:importar-excel "<excel>" --campaign=<slug|id> --decisiones="<ambiguas_revisar revisado>.csv"
# aplicar SOLO esas decisiones (no repite la carga automática); imprime la marca para la reversa
php artisan alcance:importar-excel "<excel>" --campaign=<slug|id> --decisiones="<csv>" --apply
```

El CSV puede venir de Excel: se detecta `;` o `,`, se quita el BOM y se acepta UTF-8 o Windows-1252 (los saltos de línea entre comillas se respetan). Para revisar: **abre `ambiguas_revisar.csv` con Excel, escribe en la columna `decision` y guarda como «CSV UTF-8»**; un archivo sin las columnas `fila_excel`, `nombre_excel` y `decision` se rechaza con un mensaje sin datos personales.

**Formato del CSV de decisiones** (el más simple; las demás columnas de `ambiguas_revisar.csv` se ignoran):

| Columna | Contenido |
|---------|-----------|
| `fila_excel` | la fila del Excel, tal como la trae `ambiguas_revisar.csv` (puede ser «12,40» si dos filas eran la misma persona) |
| `nombre_excel` | el nombre de esa fila (debe coincidir) |
| `decision` | el id de una ficha, `nueva`, u `omitir`/vacío |
| `municipios` | **opcional**: nombres de municipios de Santander separados por `;` o `,` (p. ej. `Socorro; Oiba; Suaita`), sin importar tildes ni mayúsculas |

Si `municipios` trae valor, **reemplaza** el municipio de la fila del Excel y la persona queda con alcance en **cada** municipio de la
lista; si viene vacío (o no existe la columna), se usa el de la fila. La ficha elegida (o la nueva) recibe el alcance en todos los
de la lista salvo su municipio de origen (cuenta como `ya_viven_alli`). Un nombre que no es un municipio de Santander cuenta como
`municipios_invalidos` y no se aplica, sin afectar los demás; si ninguno vale (`sin_municipios_validos`) no se hace nada con esa decisión
(no se usa el municipio de la fila). El ensayo cuenta además los `alcances_por_agregar`. Es idempotente, deja una auditoría por ficha
con los ids de los municipios y la reversa por marca la deshace.

Una decisión solo vale si su `fila_excel` y su `nombre_excel` corresponden a una ambigua de ESTE Excel (si no, `invalidas_no_coincide`);
un id que no es una ficha activa de la campaña es `invalidas_ficha`. Misma auditoría (`ALCANCE_EXCEL`) y misma reversa por marca;
repetir no duplica (el alcance se agrega una vez y la ficha `nueva` ya creada se reencuentra por su nombre).

**Cargo y partido de las fichas nuevas.** La columna CARGO del Excel suele ser texto libre («Abogada», «Amigo de…»). Solo se
guarda como cargo si es uno del catálogo (`cargo_categories`, más Concejal/Líder…: «LIDER» → «Líder», «CONCEJAL» → «Concejal»; un
texto con la palabra «líder» cuenta como «Líder»; «Ex concejal» no es «Concejal»). Los demás no son cargo (el Mapa lista todos
los distintos): la ficha queda sin cargo y el texto va a la observación («Cargo (Excel): …»). El partido se guarda solo si es
un partido o sigla conocido de `political_organizations` («CD» → «Centro Democrático»); si no, va a la observación.

**«Es líder» (Campañas electorales).** Las fichas nuevas NO marcan la casilla `es_lider`: la regla existente (`EsLider`) ya cuenta
como líder a quien tenga la palabra «líder» en el cargo, y las demás no cuentan para metas hasta que alguien decida marcarlas.
Además, sin municipio de origen no entran en el universo de ningún municipio de Campañas.

Reportes (`confirmadas.csv`, `ya_viven_alli.csv`, `ambiguas.csv`, `nuevas.csv`, `sin_resolver.csv`): llevan nombres y teléfonos;
el resumen que imprime el comando solo lleva conteos.

**Reversa** (`--revert=<marca> --apply`, solo fichas del `--campaign` indicado; las de otra campaña y las que ya no existen se cuentan aparte, y sin cambios no se escribe auditoría): quita las filas de alcance que esa carga insertó, devuelve a informativa las asignaciones de
Electo que tomó y borra las fichas que creó **solo si siguen igual** (sin editar desde la carga, sin otro alcance ni referencias:
referidos, nexos, seguimientos, eventos, y sin más contactos que los que cargó). Las demás se conservan y se cuentan.

Medido con 129.000 fichas sintéticas y 600 filas: ~1,8 s y ~280 MB de pico (`AlcanceImportarExcelPostgresTest`).

## Cambiar el municipio de una ficha (Votantes, «Ubicación»)

`PUT /votantes/{id}` acepta la clave opcional **`municipio_id`** (uuid de una unidad `municipality`). Es el mismo cambio que hace el Mapa
Político en `updatePersona`: actualiza `geographic_unit_id`, `municipio` (nombre) y `provincia` (nombre de la provincia, o vacío).

- **Quién:** `write.data` y rol de escritura, como el resto del update; la ficha debe ser del grupo propio y su municipio ACTUAL
  estar en su territorio, y el DESTINO también (403 si no; nunca saca una ficha de su territorio ni mete una ajena). Una ficha vista
  solo por alcance político (solo lectura) no se puede mover (403, ni siquiera cambiando otros campos). Otro grupo: 404.
- **Errores:** `422` con `errors.municipio_id` si no es un uuid, no existe o no es un municipio (provincia, comuna…); nada cambia.
- **Mismo municipio** (o `municipio_id` nulo): no hay movimiento, `movido: false`. Doble envío: idempotente.
- **Comuna:** la comuna pertenece al municipio anterior; el modelo `Lider` recalcula la cascada (barrio, «COMUNA N», puesto de
  votación) al cambiar de municipio, así que una comuna del municipio viejo no se queda (queda vacía, o la que corresponda al
  nuevo municipio por barrio/dirección/puesto). La comuna elegida a mano se cambia con `PATCH /votantes/{id}/comuna`.
- **Alcance político:** se borra la fila de alcance igual al NUEVO origen (si era de Electo vuelve a informativa); las demás quedan.
- **Bandera «Sin municipio»** (`migracion_flags.sin_municipio` y «municipio» pendiente): se limpian al tener municipio.
- **No cambia:** el puesto y el municipio de votación (donde vota), los referidos, los nexos ni la unificación. Los contadores, las
  listas y las confirmaciones de Campañas leen `geographic_unit_id` en cada consulta (`CachedQueries` solo guarda el catálogo de municipios y los resultados electorales; la excepción es el tablero de
  Campañas, cuyos totales por municipio tienen un caché de unos 5 minutos y pueden tardar ese tiempo en reflejar el movimiento: QA 2026-12-11, BUG-01), así que la ficha pasa de lista sola.
  Una confirmación de Campañas queda con la ficha, que aparece en el universo del municipio nuevo.
- **Auditoría:** la fila normal del PUT, con `before_state` y `after_state` = `{municipio_id, comuna_id}` (solo ids) cuando hubo movimiento.

Respuesta (cuando se envía `municipio_id`; si no, la de siempre):

```json
{
  "success": true, "message": "Votante actualizado.", "movido": true,
  "ubicacion": {
    "municipio_id": "<uuid>", "municipio": "Floridablanca", "provincia": "Soto",
    "comuna_id": null, "comuna_source": null, "comuna_nombre": null,
    "comunas": [{"id": "<uuid>", "nombre": "…", "tipo": "comuna"}]
  }
}
```

`ubicacion` trae lo que la pantalla necesita para refrescar el acordeón (`comunas` son las del municipio nuevo, para su selector).

## Marcar funcionarios desde un Excel: `votantes:marcar-funcionarios`

Marca `lideres.funcionario = true` a las personas de «Funcionarios Segundo Semestre» (hoja `Activos`; columnas CEDULA, NOMBRE, PERFIL,
CONTACTO, PROVINCIA, MUNICIPIO POLITICO, BARRIO, DIRECCION, MUNICIPIO LABORAL, ENTIDAD, PROGRAMA, edad) que ya son fichas de la campaña, y
**crea la ficha de quien no está** (nunca la de una dudosa). El Excel y los CSV tienen datos personales: fuera del repositorio.

```bash
# Ensayo (siempre, si no pones --apply): no escribe nada; deja los CSV y un resumen de conteos
php artisan votantes:marcar-funcionarios "D:/ruta/fuera/del/repo/funcionarios.xlsx" --campaign=<slug|id>
# Aplicar (después de revisar los CSV)
php artisan votantes:marcar-funcionarios "<excel>" --campaign=<slug|id> --apply
# Deshacer una carga (la marca sale impresa al aplicar; sin --apply solo cuenta)
php artisan votantes:marcar-funcionarios --campaign=<slug|id> --revert=funcionarios-excel-20261214-153000-ab12 --apply
```

Opciones: `--campaign` **obligatoria** (solo busca y crea en ese grupo), `--hoja=Activos`, `--out=<carpeta>` (por defecto
`storage/app/private/funcionarios-excel/<marca>`; misma guarda que `alcance:importar-excel`).

**Cruce** (una pasada por las fichas de la campaña, con índices en memoria):
1. **Cédula:** los dígitos de CEDULA (sin puntos, espacios ni `.0`; con letras —un pasaporte—, de menos de 5 o más de 11 dígitos no es cédula) contra
   `lideres.cedula`; exactamente una ficha **y un nombre compatible** (al menos una palabra en común y similitud ≥ 0,4, o uno contenido en el otro) →
   confirmada; con la cédula de una ficha pero otro nombre, es dudosa («cédula coincide, nombre distinto»). Dos filas con la misma cédula son una persona
   (la primera fila manda); con otro nombre, la segunda va a dudosas.
2. **Nombre + teléfono** (filas sin cédula o con una cédula que no existe): las mismas palabras del nombre (sin tildes ni DE/DEL/LA/LOS/LAS/Y) Y el
   mismo teléfono (últimos 10 dígitos de CONTACTO contra `lideres.telefono` o `lider_contactos`) en UNA sola ficha → confirmada. Si la ficha tiene
   OTRA cédula, es dudosa.
3. **Dudosas** (`dudosas.csv`, hasta 3 candidatas «id | nombre | cédula | municipio»; no se aplican ni se crean): nombre igual con teléfono distinto o
   sin teléfono, varias fichas, mismo teléfono con otro nombre, nombre parecido (similitud ≥ 0,5 o palabras contenidas; en nombres de 2 palabras basta una
   palabra en común, así una errata cuenta), la cédula está en otra campaña, fila sin nombre, «nombre no válido para crear» (una sola palabra, VACANTE, N/A,
   «SIN NOMBRE», dígitos, texto libre como «hijo de…», caracteres rotos) y «misma persona repetida en el Excel» (mismo nombre, o mismo teléfono con nombres
   compatibles, en varias filas nuevas: se crea una sola, la que tiene cédula o la primera). `confirmadas.csv` trae `nombre_ficha` y `municipio_ficha` para revisarlas.
4. **Omitidas** (`omitidas.csv`, con motivo; no se tocan): `exfuncionario` (ese estado no se cambia sin decisión), inactiva, fallecida.
   Las que ya son funcionario cuentan como `ya_eran` (sin cambio ni auditoría).
5. **Nuevas** (`nuevas.csv`: fila, nombre, cédula, municipio y `similar_a` —la ficha existente más parecida, si su similitud es ≥ 0,3, para ver si se duplica—; se ven en el ensayo): nada se les parece. Se crea la ficha activa de la campaña con
   `funcionario = true`, `tipo = directorio`, `es_lider = false`: nombre en mayúsculas sin espacios dobles y con la codificación arreglada; cédula
   solo si tiene 5 a 11 dígitos; teléfono principal = el primer teléfono válido de CONTACTO y los demás como contactos; municipio = MUNICIPIO POLITICO resuelto
   a un municipio de Santander (sin tildes; la provincia sale del municipio y se ignora la columna PROVINCIA) o, si no se reconoce o viene vacío, ficha
   «Sin municipio» (`migracion_flags.sin_municipio`, municipio vacío); barrio y dirección limpios; **cargo solo si PERFIL es un cargo del catálogo**
   (PERFIL es el oficio, p. ej. «FISIOTERAPEUTA», no un cargo político: queda sin cargo); observación «Funcionario 2.º semestre 2026 · Perfil: … · Entidad: … ·
   Programa: … · Municipio laboral: …» (sin las partes vacías); la edad no se guarda; `origen = excel_funcionarios` y `origen_meta.funcionarios_excel =
   {marca, archivo, fecha, filas}`.

Resumen en consola (solo conteos): `filas_excel`, `cedulas_distintas`, `confirmadas_cedula`, `confirmadas_nombre_telefono`, `ya_eran`, `por_marcar`,
`omitidas`, `dudosas`, `creadas`, `creadas_sin_municipio` (en el ensayo, lo que se crearía).

**Qué escribe `--apply`:** por ficha y en transacción (con bloqueo y revisión de que sigue activa, viva, sin `exfuncionario`), `funcionario = true`
(y las fichas nuevas); una fila en `audit_logs` (`action = FUNCIONARIOS_EXCEL`, sin usuario, `before/after {funcionario}`, la marca; sin datos personales).
Es idempotente: repetir no cambia nada (la ficha creada se reencuentra por cédula, o por nombre y teléfono; una creada sin cédula ni teléfono queda como
«nombre igual» dudosa, nunca se duplica). `funcionario` es solo la casilla: no hay otro campo, caché ni vista que dependa de ella (los filtros de
Votantes/Reportes la leen en cada consulta; «cuenta como líder» de Campañas depende del cargo/tipo/casilla `es_lider`, no de `funcionario`).

**Reversa** (`--revert=<marca> --apply`, solo la campaña indicada): `funcionario = false` en las fichas que esa carga marcó y no se han vuelto a guardar
desde entonces; borra las fichas que creó solo si siguen sin editar, sin referencias (referidos, nexos, seguimientos, eventos…) y sin más contactos que
los que cargó. Lo demás se conserva y se cuenta (`tocadas_despues_conservadas`, `creadas_conservadas`).

## Cupos 2027: cómo reemplazar la fuente

La tarjeta «cupos 2027» del Mapa Político (prop `resumen2027`, vista con filtro `cargo` solo de cargos «Candidato … 2027») compara cupos contra fichas activas del grupo. De dónde salen los cupos:

- **Concejo: OFICIALES** cuando la tabla `cupos_oficiales` tiene filas de `corporacion = 'concejo'`: se usa el periodo más reciente (`max(periodo)`), por municipio. Mientras la tabla tenga datos de concejo, el concejo sale **solo de ella**: un municipio sin fila no tiene dato (no se mezcla con `contests`).
- **Concejo PROVISIONAL** (la tabla no existe o no tiene filas de concejo): `contests.seats` del evento territorial más reciente con contests de Alcaldía, Concejo o Asamblea (hoy «Elecciones territoriales 2023»). Es el comportamiento anterior, intacto.
- **Alcaldía y Asamblea**: siempre de `contests` del evento 2023 (no hay documento nuevo). Decisión: **no cuentan como provisionales** (la alcaldía es 1 por municipio y la Asamblea 16 por mandato constitucional); por eso `provisional` depende solo del concejo. La nota de la tarjeta dice de dónde salen.

Contrato de `CuposElectorales::cupos()`: `['fuente' => texto sin punto final (la tarjeta lo agrega), 'provisional' => bool, 'periodo' => '2024-2027'|null, 'concejo' => [municipio_id => cupos], 'alcaldia' => [...], 'asamblea' => cupos|null]`. `resumen2027` expone `fuente` y `provisional`: la tarjeta (`resources/js/Components/Cupos2027.jsx`) muestra «Provisional» solo si `provisional` es `true` y «Oficial» si es `false` (sin la bandera, por compatibilidad, lee la palabra «provisional» de `fuente`). Con concejo oficial `fuente` = «Cupos de concejo: oficiales (periodo 2024-2027). Alcaldías y Asamblea: según Elecciones territoriales 2023». La nota «N municipios sin dato de cupos» solo sale si `incompletos > 0` (con los 87 municipios cargados no sale). No hay caché de cupos (ni Redis ni `CachedQueries`): un cambio en la tabla se ve en la lectura siguiente, no hay nada que invalidar.

Piezas:
- `app/Support/Cargos2027.php`: los 5 cargos (un test lo compara con `CargoCategorySeeder` y con `resources/js/lib/vista2027.js`).
- `app/Services/Cupos/CuposElectorales.php`: **la única clase que conoce la fuente**.
- `app/Services/Cupos/Resumen2027.php`: aritmética pura (tenemos, faltan, excedido); no sabe de dónde vienen los cupos.
- `app/Services/Cupos/ImportadorCuposOficiales.php` + `php artisan cupos:importar-excel`: carga el documento oficial.
- `MapaPoliticoController::resumen2027()`: cuenta fichas activas del grupo en el territorio visible (no depende de search, partido ni estado).

### Cupos oficiales: la tabla y el comando

Tabla `cupos_oficiales` (migración `2026_12_21_000001_create_cupos_oficiales_table`, idempotente con `Schema::hasTable`): `id` uuid, `corporacion` (`'concejo'`; abierto a `'asamblea'`/`'alcaldia'`), `geographic_unit_id` (FK a `geographic_units`, `restrict`), `cupos` entero sin signo, `periodo` (`'2024-2027'`), `fuente` (texto), timestamps; único `(corporacion, geographic_unit_id, periodo)`. No toca `contests.seats` ni los datos históricos de 2023 (otras pantallas los usan).

```
php artisan cupos:importar-excel "<ruta>/concejos municipales Santander.xlsx"            # ENSAYO: no escribe nada
php artisan cupos:importar-excel "<ruta>/concejos municipales Santander.xlsx" --aplicar  # escribe en una transacción
   [--periodo=2024-2027] [--fuente="texto"] [--hoja="Concejales Santander 2023"]
```

- Formato esperado: hoja «Concejales Santander 2023»; encabezados `Departamento | Municipio | Curules` (en las primeras 15 filas); una fila por municipio (departamento Santander, curules entero 1–99, aunque venga como texto) y, opcional, una fila `TOTAL DE CURULES` (en la columna Municipio) que debe ser igual a la suma.
- El ensayo muestra: municipios resueltos, suma, total declarado, y las diferencias contra `contests.seats` (coinciden / difieren / sin dato) y contra `cupos_oficiales` del mismo periodo (nuevas / sin cambio / se actualizarían).
- **Aborta sin escribir nada** si: la hoja o los encabezados no están; un municipio está vacío, repetido, no existe entre los municipios de Santander (`geographic_units` tipo `municipality`, comparado sin tildes ni mayúsculas) o es ambiguo (dos coincidencias); las curules no son un entero 1–99; el total no cuadra; el periodo no es `AAAA-AAAA`.
- Idempotente: reaplicar el mismo archivo = 0 cambios y no audita; un archivo con cifras distintas actualiza solo esas filas y las lista. Audita `CUPOS_OFICIALES_IMPORTADOS` (corporación, periodo, nombre base del archivo, conteos; sin rutas ni datos personales). Las filas del periodo que no están en el archivo no se borran.
- **Cómo deshacer**: `delete from cupos_oficiales where corporacion = 'concejo' and periodo = '2024-2027';` (la tarjeta vuelve a la fuente provisional) o `php artisan migrate:rollback --path=database/migrations/2026_12_21_000001_create_cupos_oficiales_table.php`.

**Cargar otro periodo** (p. ej. 2028-2031): mismo comando con `--periodo=2028-2031`; la tarjeta usa el periodo más reciente. **Otra corporación** (Asamblea, Alcaldía): la tabla ya la admite, pero hay que (1) generalizar `ImportadorCuposOficiales::CORPORACION` (hoy fija en `concejo`) y (2) leerla en `CuposElectorales::cupos()` para esa corporación; `Edil` y `Directorio` siguen sin cupos hasta que haya documento.

### Cupos 2027: contrato de línea y límites de la fuente provisional (concejo sin `cupos_oficiales`)

Cada línea de `resumen2027.lineas`: `{clave, etiqueta, unidad, cupos:int|null, tenemos:int, faltan:int|null, excedido:int|null, sin_dato:bool, parcial:bool, candidatos?, ambito?}`.
- `sin_dato:true` (no hay contest del que sacar el cupo): `cupos`, `faltan` y `excedido` son `null`; nunca un 0 que parezca dato. Concejo: ningún municipio del alcance con contest. Alcaldías: ninguno con contest de Alcaldía (cupos = nº de contests de Alcaldía de los municipios del alcance, de `CuposElectorales`). Asamblea: sin contest departamental.
- `parcial:true` (Asamblea con usuario de territorio limitado): `cupos` es el del departamento, `tenemos` lo que ve el usuario, `faltan` y `excedido` son `null` (el grupo puede tener más fichas fuera de su vista).
- Asamblea suma solo fichas de municipios de Santander. Edil y Directorio: `cupos`/`faltan` null y `sin_dato:false` (no tienen cupos por diseño).
- Municipio o provincia «Fuera de Santander»: `resumen2027 = null` (no hay tarjeta).
- Una persona con dos fichas cuenta dos veces (el contrato cuenta fichas).

La fuente provisional toma, entre los **dos eventos más recientes** con contests de Alcaldía, Concejo o Asamblea, el que tiene MÁS contests; así un evento parcial cargado después no reemplaza al completo. Aun así, dos eventos parciales seguidos o uno parcial con más contests la romperían: es una de las razones para reemplazarla por el documento oficial.
