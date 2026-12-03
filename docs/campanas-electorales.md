# Campañas electorales (Fase 4: núcleo)

Contiendas que un grupo político prepara (Gobernación 2027, Alcaldía de Bucaramanga 2027…). No confundir con el grupo
político (`campaigns`, modelo `Campaign`): aquí el modelo es `ElectoralCampaign`.

Todo está detrás de `feature:campanas` (ajuste `modulos.campanas_electorales` del Centro de configuración + beta users
del `.env`): apagado, **todas** las rutas responden 404, también al superadmin, y la casilla «Es líder» no se muestra
ni se guarda.

## Tablas

| Tabla | Qué guarda |
|-------|-----------|
| `electoral_campaigns` | Una campaña por grupo dueño (`campaign_id`, lo pone el servidor). Cargo, año, candidato (ficha electoral o texto), partido, alcance (`department`, `municipality`, `comuna`), factores de sugerencia y estado `active`/`archived`. Nombre único (sin mayúsculas) entre las activas del grupo. No se borran. |
| `electoral_campaign_organizations` | Los partidos de la campaña (coaliciones), en orden (`orden` 0 = principal). `electoral_campaigns.political_organization_id` guarda siempre el principal (el primero marcado), que es el que usan las sugerencias de metas. Ninguno = «Sin partido». Máximo `campanas_electorales.partidos_max` (20). |
| `electoral_campaign_territories` | Las unidades del alcance: el departamento, los municipios o la comuna/corregimiento. |
| `electoral_campaign_goals` | Meta por unidad (municipio, comuna o corregimiento): `votos_meta`, `lideres_meta`, `votantes_meta` (enteros ≥ 0 o null). Un municipio lleva meta propia **o** metas en sus comunas, nunca ambas. |
| `lideres.es_lider` | Casilla manual «Es líder (cuenta para las metas)», para quien no tiene el cargo «Líder». Quién cuenta como líder: ver «Quién cuenta como líder». |

Reversa: `php artisan migrate:rollback --step=2` (quita las tres tablas y la columna `es_lider` con sus índices).

## Acceso (`ElectoralCampaignAccess`)

- **Ver**: el grupo dueño está en `CurrentCampaign::visibleIds()` (respeta el selector del superadmin). Fuera de eso → 404.
- **Editar**: además `manage.campanas`, grupo propio (`isOwn`), usuario sin `territory_scope` y campaña activa
  (archivada → 422 al editar o cargar metas). Un subgrupo se ve en solo lectura → 403 al escribir.
- **Usuario con territorio**: solo lectura; ve las campañas que cruzan sus municipios y solo las filas de sus
  municipios (y sus comunas).
- **Grupo sin resultados electorales** (`seesElectoralResults()` falso): ninguna fila trae la clave `sugerencia`, el
  buscador de candidatos responde 403 y no puede elegir `candidate_person_id` (422).

## Territorio por cargo

| cargo | scope_level | territorio_ids |
|-------|-------------|----------------|
| `alcaldia`, `concejo` | `municipality` | exactamente 1 municipio de Santander |
| `jal` | `comuna` | exactamente 1 comuna o corregimiento |
| `gobernacion`, `asamblea` | `department` | vacío (el servidor pone Santander) |
| `senado`, `camara` | `department` o `municipality` | vacío con `department`; 1 o más municipios con `municipality` |

Filas de la tabla de metas: con `department`, los 87 municipios de Santander; con `municipality`, los municipios
elegidos; en ambos casos, debajo de cada municipio, sus comunas y corregimientos (hoy solo Bucaramanga: 17 + 3).
Con `comuna`, solo esa comuna.

## Sugerencia de metas

Al vuelo, nunca guardada ni impuesta: el campo de meta queda vacío hasta que la persona escribe o pulsa «Usar sugerido».

1. Elección comparable: la más reciente con contienda del mismo cargo (Alcaldía, Concejo y Asamblea 2023; Senado y
   Cámara 2026). Gobernación: el total del departamento sale de Gobernación 2023; por municipio no hay resultados de
   Gobernación, así que se usan los votos del partido a Asamblea 2023 y el texto lo dice. JAL y comunas: «Sin
   sugerencia: los resultados solo existen por municipio».
2. Base: los votos del candidato en esa contienda y municipio si su ficha electoral tiene esa candidatura; si no, los
   del partido. Votos del partido por corporación (igual que las pantallas):
   - Asamblea: votos solo por la lista + votos de todos sus candidatos; el texto dice «a Asamblea 2023 (lista y
     candidatos)». Ojo: `/asamblea/{id}` solo lista los 30
     candidatos con más votos, así que su suma en pantalla puede quedar por debajo (Girón 2023: 5.548 en pantalla,
     6.769 del partido).
   - Senado y Cámara: el «TOTAL» del partido cargado del Excel (ya incluye a sus candidatos); sin ese total, la suma
     de sus candidatos.
   - Alcaldía, Concejo y Gobernación: suma de sus candidatos (aval principal `is_primary`), como `/concejo/{id}`.
3. `votos = round(base × factor_votos)`; `votantes = round(meta_votos_o_sugerida × factor_registro)`;
   `lideres = ceil(meta_votos_o_sugerida / votos_por_lider)`.

Factores por campaña (por defecto y límites en `config/campanas_electorales.php`): `factor_votos` 1,10 (0,50–3,00),
`factor_registro` 1,00 (0,10–3,00), `votos_por_lider` 50 (5–1.000).

## Avance

Solo fichas del grupo dueño (sin subgrupos), activas y no fallecidas: **votantes** = fichas en el territorio
(municipio por `geographic_unit_id`, comuna por `comuna_id`); **líderes** = las mismas que cuentan como líder (abajo).
En un municipio con comunas se añade «Sin comuna asignada: N fichas».

### Quién cuenta como líder (decisión de Marly, 2026-11-26)

En producción nadie tenía la casilla `es_lider` marcada, pero las fichas ya decían en el cargo que eran líderes. Cuenta
como líder una ficha **no fallecida** que cumpla una de estas:

1. Su `cargo` tiene la palabra **«líder»**, con o sin tilde y en cualquier mayúscula, como palabra suelta (antes y
   después: inicio o fin del texto, espacio, coma, punto, punto y coma, dos puntos, guion, barra, paréntesis o
   comillas). Cuentan «Líder», «LIDER», «Lider», «LIDER COLONIAL», «Líder, Candidato Directorio 2027, Directorio
   Municipal», «Coordinador/Líder». **No** cuentan «Directorio Municipal», «Concejal», «Juventudes», «Liderazgo
   juvenil», «Lideresa», «Líderes comunitarios» ni «COLIDER» (otra palabra, aunque la contenga).
2. Su `tipo` es `lider` o `nuevo_lider` (el tipo `directorio` no basta: cuenta si su cargo dice «Líder»).
3. La casilla `es_lider` está marcada (queda para marcar a alguien sin ese cargo).

Una sola definición: `App\Support\EsLider::sql()` (expresión SQL con bindings, igual en PostgreSQL y SQLite: reemplaza
«Í»/«í» por «i» antes de `lower()`, porque el `lower()` de SQLite no baja letras con tilde) y `EsLider::de()` /
`EsLider::porCargo()` para una ficha en PHP. La usan el avance (F4), el tablero y sus exportes (F5), la tarjeta y el
filtro «Líderes» de Votantes (`?es_lider=1`, también su exporte) y la marca «Líderes» / «Es líder» de Reportes. Activa
o no la decide cada pantalla (el tablero y Reportes por defecto solo activas; Votantes según su filtro de estado).

En la ficha (Votantes y Mapa Político) el servidor manda además `es_lider_por_cargo` (solo con el módulo encendido):
si es true, la casilla se ve marcada y bloqueada con «Cuenta como líder por su cargo», y no se guarda `es_lider` por
eso. Si se quita «Líder» del cargo, la ficha deja de contar salvo que tenga la casilla.

## Rutas

Todas con `auth` + `feature:campanas`. JSON: `{success, message, data}`; errores de validación 422
`{message, errors: {campo: [texto]}}`; reglas de negocio 422 (archivada, ya archivada/activa, nombre repetido al
reactivar) `{success: false, message}`; 403 y 404 `{message}` en JSON y la página de error en una visita normal (sin
permiso de la ruta, una visita normal vuelve a `/`).

| Método y ruta | Permiso | Qué hace |
|---------------|---------|----------|
| `GET /campanas-electorales` (`?archivadas=1`) | view o manage | Lista (Inertia `CampanasElectorales/Lista`; JSON con `Accept: application/json`) |
| `GET /campanas-electorales/nueva` | manage | Formulario (Inertia `CampanasElectorales/Formulario`) |
| `GET /campanas-electorales/opciones/candidatos?q=` | manage | Buscador de candidatos (403 sin resultados electorales) |
| `POST /campanas-electorales` | manage + `grupo.propio` | Crear → 201 |
| `GET /campanas-electorales/{id}` | view o manage | Detalle (Inertia `CampanasElectorales/Detalle`; JSON igual en `data`) |
| `GET /campanas-electorales/{id}/editar` | manage + editar | Formulario con la campaña |
| `PUT /campanas-electorales/{id}` | manage + editar | Guardar cambios |
| `POST /campanas-electorales/{id}/archivar` | manage + grupo propio | Archivar |
| `POST /campanas-electorales/{id}/reactivar` | manage + grupo propio | Reactivar (422 si ya hay una activa con ese nombre) |
| `PUT /campanas-electorales/{id}/metas` | manage + editar | Lote de metas (≤ 300 filas, todo o nada) |
| `GET /campanas-electorales/{id}/metas/plantilla` | manage + grupo propio | Plantilla .xlsx |
| `POST /campanas-electorales/{id}/metas/importar` | manage + editar | Cargar el .xlsx (todo o nada) |
| `GET /campanas-electorales/{id}/historial` | view o manage | Cambios (audit_logs), los 100 más recientes |

`campaign_id` del cuerpo se ignora siempre.

## Contrato para el frontend

### Objeto `campana` (tarjeta de la Lista, cabecera del Detalle)

```json
{
  "id": "uuid",
  "name": "Gobernación 2027",
  "cargo": "gobernacion",
  "cargo_label": "Gobernación",
  "election_year": 2027,
  "election_date": "2027-10-31",
  "status": "active",
  "archived_at": null,
  "candidato": {"person_id": "uuid|null", "nombre": "Nombre del candidato|null"},
  "partido": {"id": "uuid", "nombre": "Centro Democrático"},
  "partidos": [{"id": "uuid", "nombre": "Centro Democrático"}, {"id": "uuid", "nombre": "Alianza Verde"}],
  "scope_level": "department",
  "territorio": {"resumen": "87 municipios", "unidades": [{"id": "uuid", "nombre": "Santander", "tipo": "department"}]},
  "metas": {"cargadas": 12, "total": 87},
  "factores": {"factor_votos": 1.1, "factor_registro": 1.0, "votos_por_lider": 50},
  "grupo": {"id": "uuid", "nombre": "Centro Democrático", "propio": true},
  "solo_lectura": false,
  "created_at": "2026-11-23T10:00:00-05:00",
  "updated_at": "2026-11-23T10:00:00-05:00"
}
```

`partido` (el principal, igual a `partidos[0]`) y `candidato.nombre` pueden ser null; `partidos` puede ser `[]`. `metas.total` = territorios de primer nivel (municipios, o 1 con
alcance de comuna); `metas.cargadas` = cuántos tienen alguna meta (propia o en sus comunas).

### Lista — props de `CampanasElectorales/Lista`

```json
{
  "campanas": ["campana…"],
  "filtros": {"archivadas": false},
  "can": {"manage": true},
  "createBlocked": "Estás viendo «Alejandro Cárdenas». Para crear, incluye tu grupo… | null",
  "truncated": false
}
```

JSON (`GET` con `Accept: application/json`): `{success: true, data: {campanas, filtros, can, createBlocked, truncated}}`.
Textos de pantalla: vacío con manage «Aún no hay campañas. Crea la primera con "Nueva campaña".», sin manage «Aún no
hay campañas.»; subgrupo «Grupo político: X · Solo lectura» (`grupo.propio = false`).

### Formulario — props de `CampanasElectorales/Formulario`

```json
{
  "campana": null,
  "opciones": {
    "cargos": [{"value": "gobernacion", "label": "Gobernación", "scopes": ["department"]},
               {"value": "senado", "label": "Senado", "scopes": ["department", "municipality"]}],
    "anio": {"min": 2024, "max": 2040, "defecto": 2027},
    "departamento": {"id": "uuid", "nombre": "Santander"},
    "municipios": [{"id": "uuid", "nombre": "Bucaramanga", "provincia": "Soto"}],
    "comunas": [{"id": "uuid", "nombre": "Comuna 1 Norte", "tipo": "comuna", "municipio_id": "uuid", "municipio": "Bucaramanga"}],
    "partidos": [{"id": "uuid", "nombre": "Centro Democrático"}],  // solo los que avalaron una candidatura, uno por nombre
    "factores": {"factor_votos": {"defecto": 1.1, "min": 0.5, "max": 3}, "factor_registro": {"defecto": 1, "min": 0.1, "max": 3},
                 "votos_por_lider": {"defecto": 50, "min": 5, "max": 1000}}
  },
  "puedeBuscarCandidatos": true,
  "createBlocked": null
}
```

En edición `campana` trae además los campos del formulario: `{id, name, cargo, election_year, election_date,
candidate_person_id, candidate_name, candidato_nombre, political_organization_id, political_organization_ids, scope_level, territorio_ids,
factor_votos, factor_registro, votos_por_lider, status}`.

**Cuerpo de `POST` y `PUT /campanas-electorales/{id}`**

```json
{
  "name": "Gobernación 2027", "cargo": "gobernacion", "election_year": 2027, "election_date": null,
  "candidate_person_id": null, "candidate_name": "Nombre escrito a mano",
  "political_organization_ids": ["uuid", "uuid"], "scope_level": "department", "territorio_ids": []
}
```

`political_organization_ids` (hasta 20, sin repetir, el primero es el principal) reemplaza al antiguo
`political_organization_id`, que se sigue aceptando como un solo partido si no llega la lista. Los factores
(`factor_votos`, `factor_registro`, `votos_por_lider`) son opcionales: el formulario ya no los muestra ni los envía; si
no llegan se conservan los guardados (o los valores por defecto al crear).

Respuesta: 201 (crear) / 200 `{success: true, message: "Campaña creada." | "Cambios guardados.", data: {campana}}`.
Errores 422 bajo cada campo: `name` «Escribe el nombre» / «Ya tienes una campaña activa con ese nombre»; `cargo`
«Elige el cargo»; `territorio_ids` «Elige un municipio» / «Para Alcaldía elige un solo municipio» / «Elige una comuna o
corregimiento» (también si llega un municipio) / «Ese territorio no está en Santander»; `election_year`; `election_date` «La fecha debe ser del año de
la elección»; `candidate_person_id`; `political_organization_id`; `political_organization_ids` «Elige los partidos de la lista» /
«Puedes marcar hasta 20 partidos» / `political_organization_ids.N` «Marcaste el mismo partido dos veces»; factores; `grupo` (selector del superadmin,
`CurrentCampaign::CREAR_EN_OTRO_GRUPO`); `territorio` «Hay metas en territorios que quedarían fuera…» al reducir el
territorio de una campaña con metas.

**Buscador** `GET /campanas-electorales/opciones/candidatos?q=ana` (mínimo 2 letras, 20 resultados):
`{success: true, data: [{id, nombre, candidaturas: [{cargo: "Alcaldía", anio: 2023, territorio: "Bucaramanga", partido: "…"}]}]}`.

### Detalle — props de `CampanasElectorales/Detalle` (y `data` del JSON de `GET /{id}`)

```json
{
  "campana": "campana…",
  "can": {"edit": true, "archive": true, "reactivate": false, "plantilla": true},
  "soloLectura": null,
  "sugerencias": {"disponible": true, "aviso": null, "comparable": "Gobernación 2023"},
  "filas": [
    {
      "id": "uuid de la unidad", "nombre": "Bucaramanga", "tipo": "municipality", "codigo": "68001",
      "padre_id": null, "comunas": 20,
      "meta": {"votos_meta": 1000, "lideres_meta": null, "votantes_meta": null},
      "editable": true,
      "suma_comunas": null,
      "sugerencia": {"votos": 1100, "lideres": 22, "votantes": 1100, "base": 1000,
                     "texto": "Sugerido: 1.100 (1.000 votos de Centro Democrático a Asamblea 2023 × 1,10) (no hay Gobernación por municipio)"},
      "sin_sugerencia": null,
      "avance": {"votantes": 38821, "lideres": 0},
      "avance_por_origen": {"auto": 30, "texto": 4, "direccion": 0, "puesto": 2200, "manual": 5},
      "sin_comuna": {"votantes": 12, "lideres": 0}
    },
    {
      "id": "uuid", "nombre": "Comuna 1 Norte", "tipo": "comuna", "codigo": "68001-C01", "padre_id": "uuid de Bucaramanga",
      "comunas": 0, "meta": null, "editable": true, "suma_comunas": null,
      "sugerencia": null, "sin_sugerencia": "Sin sugerencia: los resultados solo existen por municipio",
      "avance": {"votantes": 3, "lideres": 0},
      "avance_por_origen": {"auto": 1, "texto": 0, "direccion": 0, "puesto": 2, "manual": 0}, "sin_comuna": null
    }
  ],
  "totales": {"votos_meta": 1000, "lideres_meta": 0, "votantes_meta": 0, "avance": {"votantes": 38833, "lideres": 0},
              "sugerencia": {"votos": 143696, "base": 130633, "texto": "Sugerido: 143.696 (130.633 votos de … × 1,10)"}}
}
```

- `meta`: null si no hay meta guardada para la unidad.
- `editable` false en un municipio cuyas comunas tienen metas: muestra `suma_comunas` y no se edita.
- `sugerencia`: **la clave no existe** cuando `sugerencias.disponible` es false (grupo sin resultados electorales; el
  `aviso` dice «Tu grupo no tiene acceso a resultados electorales: escribe las metas a mano»). Con acceso, es null
  cuando no hay sugerencia y `sin_sugerencia` dice por qué. `lideres` y `votantes` se calculan con la meta de votos
  escrita si la hay, si no con los votos sugeridos.
- `sin_comuna`: solo en municipios que tienen comunas (fichas sin comuna asignada). Las comunas más `sin_comuna`
  suman el `avance.votantes` del municipio.
- `avance_por_origen` (cifras de 1 a 4 → `null`, k = 5 como el Tablero): los votantes de la unidad que tienen comuna, por cómo se encontró (`auto` = barrio, `texto` =
  «COMUNA N» escrito, `direccion` = fase B, `puesto` = puesto de votación, `manual`; docs/geografia.md). La pantalla
  muestra «incluye N por puesto de votación».
- `totales`: suma de los municipios (meta propia o suma de comunas); `totales.sugerencia` igual que `sugerencia`.
- `soloLectura`: null o `{"motivo": "subgrupo" | "territorio" | "archivada" | "permiso", "texto": "Solo lectura: …"}`
  (`subgrupo` = la campaña es de otro grupo político, también el superadmin fuera del suyo).
- `can.plantilla`: manage + grupo propio + sin territorio (también en una archivada); `can.archive` /
  `can.reactivate` según el estado.

### Lote de metas — `PUT /campanas-electorales/{id}/metas`

```json
{"metas": [{"geographic_unit_id": "uuid", "votos_meta": 1200, "lideres_meta": null, "votantes_meta": 1300}]}
```

Una clave ausente no cambia ese valor; `null` lo borra (si las tres quedan vacías se quita la meta). Máximo 300
filas, todo o nada. 200 → `{success: true, message: "Metas guardadas", data: {filas, totales, campana}}`.
422 → `errors["metas.3.votos_meta"] = ["Escribe un número entero, 0 o más"]` (también para "abc", -5 y 1,5; más de 10.000.000 → «Escribe un número entero entre 0 y 10.000.000.»); `errors.metas = ["Bucaramanga tiene metas por comuna: …"]` si el municipio y sus comunas quedarían con
metas a la vez; `errors["metas.0.geographic_unit_id"]` si la unidad no es de la campaña; 422 si la campaña está
archivada.

### Plantilla y carga de Excel

- `GET /{id}/metas/plantilla` → `metas-<campaña>.xlsx`, una fila por territorio. Columnas: `CÓDIGO` (DANE del
  municipio o `68001-C01` de la comuna), `TERRITORIO`, `MUNICIPIO`, `VOTOS SUGERIDOS`, `LÍDERES SUGERIDOS`,
  `VOTANTES SUGERIDOS` (vacías sin resultados electorales), `VOTOS META`, `LÍDERES META`, `VOTANTES META` (vacías).
- `POST /{id}/metas/importar` (multipart, campo `archivo`, solo .xlsx, ≤ 2 MB). Celda vacía = sin cambio. Todo o nada.
  200 → `{success: true, message: "Se cargaron 37 metas", data: {cargadas: 37, filas, totales, campana}}`.
  422 → `{success: false, message: "No se cargó nada. Corrige estas filas:", errors: {archivo: ["Fila 4: \"abc\" no es un número", …]}}`.

### Historial — `GET /{id}/historial`

```json
{"success": true, "data": [
  {"id": "uuid", "fecha": "2026-11-23T10:00:00-05:00", "usuario": "Ana", "accion": "electoral_campaign.goals.updated",
   "accion_label": "Metas guardadas",
   "cambios": [{"territorio": "Bucaramanga", "campo": "votos_meta", "campo_label": "Votos meta", "antes": null, "despues": 1200}]}
]}
```

Acciones: `electoral_campaign.created`, `.updated`, `.archived`, `.reactivated`, `.goals.updated`, `.goals.imported`.

### «Es líder» en las fichas (solo con el módulo encendido)

- `POST /votantes`, `PUT /votantes/{id}`, `POST /mapa-politico/crear-lider`, `PUT /mapa-politico/persona/{id}`: aceptan
  `es_lider` (boolean). Se cambia **solo si la clave viene** con true/false; ausente o null no toca el valor. Con el
  módulo apagado se ignora.
- `GET /votantes/{id}` y `GET /mapa-politico/persona/{id}` devuelven `es_lider` solo con el módulo encendido.
- Prop compartida `features.esLider` (todas las páginas): true si el módulo está encendido para el usuario, sin exigir
  permiso de campañas; los formularios de fichas (CrearLiderModal, PersonaPanel, Votantes) muestran la casilla con ella.
- `GET /votantes/{id}` y `GET /mapa-politico/persona/{id}` devuelven también `es_lider_por_cargo` (cargo o tipo).
- Filtro de Votantes: `?es_lider=1`, una tarjeta «Líderes» como «Gran elector» (cuenta con `EsLider`; prop `filters.es_lider`; contador
  `counters.es_lider` sobre la misma base que las otras tarjetas, sin contar el filtro de tarjeta). La prop
  `campanasActivas` (boolean) dice si mostrar la casilla, la tarjeta y el filtro; con el módulo apagado no llega
  `counters.es_lider` ni `es_lider` en las filas.
- Reportes (Personas): filtro «Líderes» (en Marcas); en la columna Marcas de cada persona, «Es líder». Ambos con `EsLider`.
- Unificar fichas: si cualquiera de las dos es líder, la que queda es líder.


# Fase 5: Tablero de la campaña

Sin migraciones; detrás del mismo `feature:campanas`. Servicio `App\Services\CampanasElectorales\TableroCampana`
(reutiliza `AvanceCampana::calcular` + una consulta agrupada por día). Constantes en `config/campanas_electorales.php`,
clave `tablero` (no en el Centro de configuración).

## ADR-F5 — decisiones

| # | Decisión | Por qué |
|---|----------|---------|
| F5-1 | El tablero se calcula al vuelo (sin tablas nuevas) con caché de 5 min. | 122.848 fichas: la consulta agrupada tarda ~190 ms; no hace falta materializar. |
| F5-2 | Clave de caché `campanas:tablero:v2:{id}:{huella}:{sha1(municipios permitidos o "todos")}`. La huella es sha1 de `updated_at`, estado, fecha, factores y alcance de la campaña **más el contenido de sus metas** (unidad y los tres valores). | Con solo `max(updated_at)`, borrar una meta o dos cambios en el mismo segundo reusarían cifras viejas; leer las metas es una consulta de pocas filas. El acceso (`ElectoralCampaignAccess::find`) se valida **antes** de leer la caché, y lo que depende de quién mira (`campana`, `soloLectura`, `can`) se arma fuera de ella. Las fichas nuevas aparecen a los 5 min o con `?actualizar=1`. `v2` desde 2026-11-26: cambió quién cuenta como líder y las cifras guardadas con `v1` no se reusan. `v3` desde 2026-12-01 (Fase B): la huella suma `[COUNT(*), SUM(version)]` de las confirmaciones de la campaña, así que marcar o desmarcar a alguien se ve en la siguiente carga sin esperar los 5 min. |
| F5-3 | Nunca se usan las sugerencias: la meta es la escrita o la calculada desde la meta de votos. Ninguna respuesta del tablero trae la clave `sugerencia`. | El tablero mide contra lo que la campaña se propuso. |
| F5-4 | (Limitada por ADR-F7: las personas solo se listan aparte, con `view.votantes`; los totales y archivos siguen sin personas.) k = 5: las cifras de 1 a 4 salen `null` («menos de 5») en el desglose por origen de una comuna, en **todas** las semanas (de la campaña y de un territorio, también `antes`) y en esas celdas de los archivos. Los registrados y líderes contra la meta por territorio son exactos. | No señalar a pocas personas; los totales contra la meta son el dato de trabajo. La evolución de la campaña también lleva k para que el Excel sea igual al JSON, y porque una JAL es un solo territorio. |
| F5-5 | Totales: `registrados` cuenta todas las fichas de los territorios visibles; `pct` e `indice` del total se calculan solo con los territorios que tienen esa meta (`registrados_con_meta`), con totales (no promedio). `falta` es la **suma de lo que falta en cada territorio** (un territorio que pasó su meta no cubre a otro), y el ritmo usa esa suma (QA 2026-11-25, BUG-08). | Si no, las fichas de los territorios sin meta inflarían el avance (122.000 fichas contra 1.000 de meta), y los excedentes taparían lo que falta («Faltan 36» cuando por territorio faltan 68). |
| F5-9 | Un municipio con metas en sus comunas mide contra esa meta **solo las fichas de las comunas que tienen esa meta**; las fichas sin comuna y las de comunas sin meta van aparte (`sin_comuna`, `otras_comunas`). La tarjeta total sigue la misma regla (QA 2026-11-25, BUG-02). | Con el total del municipio, la Alcaldía salía «Meta cumplida» con la Comuna 3 en 0 de 30. |
| F5-10 | k = 5 también en el `avance_por_origen` del Detalle de F4 («incluye N por puesto de votación»), para que Detalle y Tablero digan lo mismo (BUG-06). | Mismo criterio de privacidad en las dos pantallas. |
| F5-6 | (Reemplazada por la Fase C.) Semanas de lunes a domingo en hora de Bogotá (UTC−5). Antes contaban fichas nuevas desde el 2025-09-22; ahora cuentan confirmaciones vigentes desde el lunes de la primera confirmación. | La carga de Electo fue el 2025-09-18. |
| F5-7 | El mapa usa los GeoJSON existentes; su permiso pasa a `view.mapa`, `view.campanas` o `manage.campanas`. Los colores se ponen en el cliente por `id`. | Ya tienen caché de 24 h + ETag, y nginx de producción comprime `application/geo+json` (`/etc/nginx/conf.d/gzip-electoral.conf`, revisado el 2026-11-25). |
| F5-8 | Exportes por `DescargaGuard` (acciones `campanas.tablero.excel` / `campanas.tablero.pdf`): auditoría antes del primer byte, 5 por minuto, una a la vez. No llevan datos personales, así que no exigen `export.datos_personales`. | El mismo control que el resto de descargas. |

## Fórmulas

- **Universo**: las fichas de F4 (grupo dueño sin subgrupos, `is_active`, no fallecidas), solo de los territorios que
  el usuario ve.
- **Meta efectiva**: `MV` = `votantes_meta`; si no hay, `round(votos_meta × factor_registro)` con
  `meta_calculada: true`; si tampoco, null. `ML` = `lideres_meta`; si no, `ceil(votos_meta / votos_por_lider)` con
  `meta_calculada: true`; si no, null. Un municipio con metas en sus comunas: su meta es la suma de las metas efectivas
  de las comunas; contra ella cuentan solo las fichas de las comunas con esa meta, y su `falta` es la suma de lo que
  falta en cada una de esas comunas. Las fichas sin comuna y las de comunas sin esa meta salen aparte en `sin_comuna` y
  `otras_comunas`.
- `pct = registrados / meta` (sin tope, 4 decimales; `null` si la meta es null o 0); `falta = max(meta − registrados, 0)`.
  Una meta de 0 cuenta como cumplida en el índice.
- **Índice** (0–100, entero): con las dos metas `round(100 × (0,6·min(pV,1) + 0,4·min(pL,1)))`; con una sola
  `round(100 × min(p,1))`; sin metas `null`.
- **Estado**: `sin_meta` (MV y ML null) → `insuficiente` (comuna o corregimiento cuyo municipio tiene menos del 30 % de (Marly, 2026-11-26; antes 60 %)
  sus fichas con comuna; un municipio nunca lo es; un municipio sin fichas no vuelve insuficientes a sus comunas) → `ok`.
- **Tramos** (0–4) por medida: `0` = 0–24, `1` = 25–49, `2` = 50–74, `3` = 75–99, `4` = 100 o más (el % entero hacia
  abajo); `null` si la medida es null.
- **Ranking**: entre los territorios de la capa del mapa (los municipios; las comunas en una campaña de un solo
  municipio con comunas) con estado `ok`, índice, y `MV ≥ 20` o `ML ≥ 3`. «Van mejor»: los 5 de mayor índice;
  «Necesitan apoyo»: los 5 de menor. Empate: más `falta` de votantes primero, luego el nombre. Con 10 o menos, una sola
  lista (`una_lista: true`, todos en `mejores` y `por_apoyar` vacío).

## Rutas del tablero

Todas con `auth` + `feature:campanas` + `permission:view.campanas|manage.campanas` + `ElectoralCampaignAccess::find`
(404 si el grupo no es visible o la campaña no cruza el territorio del usuario). Sin permiso: 403 `{message}` en JSON,
una visita normal vuelve a `/`.

| Método y ruta | Qué hace |
|---------------|----------|
| `GET /campanas-electorales/{id}/tablero` (`?actualizar=1`) | Inertia `CampanasElectorales/Tablero` (props = `data`) o JSON `{success: true, data}`. `?actualizar=1` salta la caché: 6 por minuto por usuario, la 7.ª → 429 `{success: false, message}`. |
| `GET /campanas-electorales/{id}/tablero/territorio/{unitId}` | JSON `{success: true, data}` con el detalle de un territorio (404 si no es de la campaña o el usuario no lo ve). |
| `GET /campanas-electorales/{id}/tablero/territorio/{unitId}/personas` | Personas del territorio (Fase B, ver abajo): además `view.votantes`. |
| `PUT /campanas-electorales/{id}/confirmaciones/{liderId}` | Marca Confirmado / Descripción (Fase B): además `can.write`, `write.data` y `view.votantes`. |
| `GET /campanas-electorales/{id}/confirmaciones/{liderId}/historial` | Últimos 10 cambios de esa persona en la campaña (Fase B): además `view.votantes`. |
| `GET /campanas-electorales/{id}/tablero/exportar.xlsx` | Excel (hojas Resumen, Territorios, Evolución). |
| `GET /campanas-electorales/{id}/tablero/exportar.pdf` | PDF (encabezado, 3 tarjetas, ranking, tabla con estado; sin mapa). |
| `GET /api/geo/municipios.geojson`, `GET /api/geo/comunas.geojson?municipio=68001` | Los de siempre; ahora con `view.mapa`, `view.campanas` o `manage.campanas`. |

Exportes: 429 `{message}` con «Pediste varias descargas seguidas…» (la 6.ª en un minuto) o «Ya estamos preparando una
descarga…» (dos a la vez, `motivo: en_curso`). Son GET para que funcionen en la PWA del iPhone.

## Contrato `data` del tablero

```json
{
  "campana": "objeto campana (igual que en Lista y Detalle)",
  "soloLectura": null,
  "can": {"edit": true, "ver_personas": true, "confirmar": true},
  "generado_at": "2026-11-25T10:00:00-05:00",
  "formula": {"texto": "El índice va de 0 a 100: el 60 % sale del avance en votantes registrados y el 40 % del avance en líderes. Pasar la meta no suma más.",
              "peso_votantes": 0.6, "peso_lideres": 0.4},
  "umbrales": {"k": 5, "cobertura_comuna_min": 0.3, "ranking_min_votantes": 20, "ranking_min_lideres": 3, "pocos_registros": 50},
  "totales": {
    "votantes": {"registrados": 270, "registrados_con_meta": 270, "meta": 300, "meta_calculada": true, "pct": 0.9, "falta": 30},
    "lideres":  {"registrados": 5, "registrados_con_meta": 5, "meta": 14, "meta_calculada": true, "pct": 0.3571, "falta": 9},
    "indice": 68,
    "confirmados": {"total": 1240, "fichas": 37055, "pct": 0.0335, "lideres": 85, "lideres_fichas": 410},
    "territorios": {"total": 87, "con_meta": 2, "sin_meta": 85, "insuficientes": 0}
  },
  "territorios": [
    {
      "id": "uuid", "nombre": "Girón", "tipo": "municipality", "padre_id": null, "codigo": "68307",
      "votantes": {"registrados": 50, "meta": 100, "meta_calculada": false, "pct": 0.5, "falta": 50},
      "lideres":  {"registrados": 5, "meta": 10, "meta_calculada": false, "pct": 0.5, "falta": 5},
      "indice": 50,
      "tramo": {"indice": 2, "votantes": 2, "lideres": 2},
      "estado": "ok", "motivo": null,
      "confirmados": {"total": 12, "lideres": 1}
    },
    {
      "id": "uuid", "nombre": "Bucaramanga", "tipo": "municipality", "padre_id": null, "codigo": "68001",
      "votantes": {"registrados": 30, "meta": 100, "meta_calculada": false, "pct": 0.3, "falta": 70},
      "lideres": {"registrados": 0, "meta": null, "meta_calculada": false, "pct": null, "falta": null},
      "indice": 30, "tramo": {"indice": 1, "votantes": 1, "lideres": null},
      "estado": "ok", "motivo": null,
      "cobertura_comuna": {"con": 50, "total": 100},
      "sin_comuna": {"votantes": 50, "lideres": null},
      "otras_comunas": {"votantes": 20, "lideres": null}
    },
    {
      "id": "uuid", "nombre": "Comuna 1 - Norte", "tipo": "comuna", "padre_id": "uuid de Bucaramanga", "codigo": "68001-C01",
      "votantes": {"registrados": 40, "meta": 100, "meta_calculada": false, "pct": 0.4, "falta": 60},
      "lideres": {"registrados": 0, "meta": null, "meta_calculada": false, "pct": null, "falta": null},
      "indice": 40, "tramo": {"indice": 1, "votantes": 1, "lideres": null},
      "estado": "insuficiente", "motivo": "Solo 50 de 100 fichas de Bucaramanga (50 %) tienen comuna",
      "por_origen": {"auto": 30, "texto": null, "direccion": 0, "puesto": 7, "manual": null}
    }
  ],
  "ranking": {"mejores": ["uuid"], "por_apoyar": ["uuid"], "una_lista": false,
              "nota": "Las metas muy pequeñas no entran al ranking"},
  "evolucion": {
    "tipo": "confirmados", "desde": "2026-12-07", "hay_confirmados": true, "semanas_defecto": 26,
    "vigentes_texto": "Cuenta las confirmaciones vigentes: si alguien deja de estar confirmado, sale de su semana.",
    "semanas": [{"inicio": "2026-12-07", "confirmados": 812}, {"inicio": "2026-12-14", "confirmados": null}],
    "promedio_4": 150,
    "ritmo_necesario": {"semanas": 46, "por_semana": 20,
                        "texto": "Faltan 46 semanas para el 31 oct 2027: hay que confirmar 20 por semana. Las últimas 4 semanas: 150 por semana."}
  },
  "avisos": [{"tipo": "archivada | territorio_usuario | sin_metas | sin_lideres | cobertura_comuna", "texto": "…"}],
  "mapa": {"capa": "municipios | comunas | null", "con_comunas": [{"id": "uuid", "codigo": "68001", "nombre": "Bucaramanga"}],
           "sin_poligono": ["Nombre"], "texto": null}
}
```

- `territorios`: las filas que el usuario ve, en el orden de la tabla de metas (cada municipio y debajo sus comunas).
  Una usuaria con territorio solo recibe sus municipios y sus comunas, y los totales son solo de ellos.
- `cobertura_comuna` solo en municipios con comunas; `por_origen` solo en comunas y corregimientos (con k).
- `sin_comuna` y `otras_comunas` (`{votantes, lideres}`) solo en municipios cuya meta sale de sus comunas: fichas sin
  comuna y fichas de comunas sin esa meta, que **no** cuentan en `registrados`. Por medida, `registrados + sin_comuna +
  otras_comunas` = todas las fichas del municipio; en una medida sin meta valen `null` y `registrados` es el total.
  `totales.*.registrados` sí las suma (todas las fichas).
- `totales.territorios`: `total`, `con_meta` y `sin_meta` cuentan los territorios de primer nivel (municipios, o la
  comuna sola en una JAL); `insuficientes` cuenta comunas y corregimientos.
- `confirmados` (Fase B) en cada territorio y en `totales`: personas del universo con `confirmado = true` en esta
  campaña (un municipio cuenta todas sus fichas, una comuna las de su `comuna_id`). Cifras exactas, como los
  registrados; nunca nombres. `totales.confirmados.fichas` = `totales.votantes.registrados`.
- `evolucion` (Fase C): `semanas` cuenta las confirmaciones **vigentes** por la semana de `confirmado_at` en hora de
  Bogotá (lunes a domingo), desde el lunes de la primera confirmación visible (o la semana actual si no hay ninguna,
  con `hay_confirmados: false`) hasta la actual, también las de 0. `confirmados` con k. Ya no hay `antes`, `antes_texto`
  ni `masiva`. `promedio_4` solo existe con 4 semanas completas y ninguna de 1 a 4 (si no, null: un promedio delataría las semanas
  ocultas), y también pasa por k; el texto «Las últimas 4 semanas: N por semana» solo aparece entonces (QA 2026-12-01,
  BUG-03). `ritmo_necesario` es null sin `election_date`, sin meta de votantes o con la elección ya pasada; `falta` = suma por
  territorio con meta de votantes de `max(meta − confirmados, 0)`; `semanas = ceil(días hasta la elección / 7)`,
  `por_semana = ceil(falta / semanas)`. Con `falta = 0`: `por_semana = 0` y `texto` = «Ya están confirmados tantos
  votantes como pide la meta.».
- `avisos` (en este orden, solo los que aplican):
  - `archivada`: «Campaña archivada: el tablero muestra los datos de hoy.»
  - `territorio_usuario`: «Ves solo tus municipios: Girón, Lebrija.»
  - `sin_metas` (unos territorios con meta y otros sin): «75 de 87 territorios no tienen meta: aparecen en gris.»
  - `sin_lideres` (ninguna ficha del universo cuenta como líder): «Aún no hay fichas con cargo Líder en este
    territorio. Escribe «Líder» en el cargo de la ficha o marca la casilla "Es líder". Mientras tanto, el índice llega
    como máximo a 60.»
  - `cobertura_comuna` (uno por municipio bajo el 30 % con comunas visibles): «Solo 1.948 de 37.055 fichas de
    Bucaramanga (5 %) tienen comuna: las comunas se ven rayadas hasta que haya más datos.»
  - Sin ninguna meta (`totales.territorios.con_meta = 0`) no hay aviso: la pantalla muestra el estado vacío «Esta
    campaña aún no tiene metas…» y el botón [Ir a las metas] solo con `can.edit`.
- `mapa.capa`: `municipios` con dos o más municipios visibles; `comunas` con un solo municipio visible que tiene comunas
  (Alcaldía de Bucaramanga); `null` en una JAL o un municipio sin comunas, y entonces `texto` = «Esta campaña es de un
  solo territorio: mira el avance arriba.». `con_comunas`: los municipios visibles con comunas (para «Ver comunas de X»
  se pide `/api/geo/comunas.geojson?municipio={codigo}`). `sin_poligono`: nombres de los territorios de la capa sin
  polígono en la base (la pantalla dice «Sin mapa: X (N fichas)» con las cifras de `territorios`).

### Detalle de un territorio — `GET /{id}/tablero/territorio/{unitId}`

```json
{"success": true, "data": {
  "territorio": "el mismo objeto de territorios[]",
  "semanas": [{"inicio": "2026-11-09", "confirmados": 12}],
  "pocos_registros": false,
  "pocos_registros_texto": "Muy pocos registros para ver la evolución",
  "por_puesto_texto": "Incluye 12 por puesto de votación",
  "comunas": ["uuid"]
}}
```

`semanas`: confirmados vigentes del territorio desde el `desde` de la campaña hasta la actual, con k; `pocos_registros` = el territorio tiene menos de 50
fichas (la pantalla no dibuja semanas). `por_puesto_texto` solo en comunas con `por_origen.puesto` mayor que 0 (null en
otro caso). `comunas`: ids de sus comunas visibles (vacío si no tiene).

### Archivos

- Excel `tablero-<campaña>.xlsx`: **Resumen** (campaña, fecha y hora de Bogotá, totales, índice, fórmula),
  **Territorios** (Municipio, Comuna, Meta votantes, Registrados, %, Faltan, Meta líderes, Líderes, %, Faltan,
  Confirmados, Líderes confirmados, Índice, Estado, Meta calculada), **Evolución** (Semana, Confirmados). Resumen suma
  Confirmados, Fichas y Líderes confirmados. Las celdas de 1 a 4 dicen «menos de
  5». Fuentes al pie. Las cifras son las del JSON.
- PDF `tablero-<campaña>.pdf`: encabezado institucional, las 4 tarjetas (con Confirmados), una columna Confirmados, «Van mejor» / «Necesitan apoyo» y la tabla con
  el estado. Sin mapa.

Reversa de la fase: revertir el commit (no hay migraciones ni datos nuevos; la caché vence sola en 5 min).

# Fase B + C: Personas y confirmaciones del tablero (2026-12-01)

Los operadores llaman a las personas de cada territorio y marcan, **por campaña**, quién quedó confirmado. Detrás del
mismo `feature:campanas`. Servicio `App\Services\CampanasElectorales\ConfirmacionesCampana`; tabla
`electoral_campaign_confirmaciones` (migración `2026_12_01_100001`).

## ADR-F7 — Personas y confirmaciones en el tablero (cambia F5-4)

- **Contexto:** los operadores confirman por teléfono a las personas de cada territorio para una campaña concreta, y
  hasta ahora no había dónde marcarlo.
- **Decisión:**
  - Tabla `electoral_campaign_confirmaciones`, única por (campaña electoral, ficha), con `version` que sube en cada
    cambio real y auditoría por cambio (`audit_logs`, `electoral_campaign.confirmacion.updated`, antes/después de
    `confirmado` y `descripcion`). No hay fila hasta que alguien la toca: sin fila = sin confirmar.
  - **Ver personas:** `view.votantes` + (`view.campanas` o `manage.campanas`), campaña visible y solo fichas del
    territorio del usuario. **Confirmar o escribir la descripción:** además `can.write` y `write.data`, campaña del
    **grupo propio** y activa. No se usa `manage.campanas` (daría a la operadora el poder de cambiar metas). A
    diferencia de las metas, un usuario con territorio **sí** confirma, dentro de su territorio.
  - Universo de la lista: el de F4 (grupo dueño sin subgrupos, activas, no fallecidas) dentro del territorio de la
    campaña y del usuario. Una ficha fuera de él → 404.
  - Los eventos **nunca** confirman: aprobar asistentes no escribe en esta tabla.
  - Dos operadoras sobre la misma fila: el `PUT` lleva la `version` que vio; si cambió → 409 sin cambios. Repetir el
    mismo valor (doble clic) → 200 sin escribir ni auditar.
  - Unificar fichas (`MergeLideres`, que usan «Unificar con otra persona» y el Mapa): las confirmaciones pasan a la
    ficha que queda; si las dos tenían fila en la misma campaña, queda confirmada si cualquiera lo estaba (con la
    confirmación más antigua) y las descripciones se unen con « · » hasta 280 caracteres. El `merge_history` guarda las
    filas de antes. El «Historial» de la persona **no** se pasa: los cambios auditados de la ficha que desaparece
    siguen en `audit_logs` con su `lider_id` (append-only) y ya no se ven desde la ficha que queda.
  - Un `PUT` que solo pide los valores por defecto (no confirmado, sin descripción) sobre una persona sin fila
    responde 200 sin crear la fila (no invalida la caché del tablero).
  - En la pantalla, un cambio pedido mientras otro se guarda (clic en la casilla justo después de escribir la
    descripción) espera y se envía después con la versión nueva: no se pierde ni da 409.
  - La gráfica semanal pasa a **confirmados vigentes** por `confirmado_at` (Bogotá): desconfirmar saca a la persona
    de su semana (Fase C).
  - Totales, semanas y archivos (Excel/PDF) siguen agregados y **sin personas** (ni nombre, ni cédula, ni descripción).
- **Descartadas:** una columna en `lideres` (no es por campaña); escribir con `manage.campanas`; confirmar a los
  asistentes de eventos automáticamente (no es una confirmación real).
- **Consecuencias:** la regla «nunca aparece una persona en el tablero» queda limitada a los totales y archivos; la
  caché del tablero sube a `v3`; el historial general de la campaña **no** lista cada confirmación (serían miles y
  taparían los cambios de metas): cada persona tiene su propio «Historial».

## Rutas (todas con `auth` + `feature:campanas` + `view.campanas|manage.campanas` + `view.votantes`)

| Método y ruta | Respuesta |
|---|---|
| `GET /{id}/tablero/territorio/{unitId}/personas?tipo=lideres\|votantes&estado=confirmados\|sin_confirmar&sin_comuna=1&q=&page=` | `{success, data: [{id, nombre, cedula, celular, barrio, puesto_votacion, es_lider, confirmado, descripcion, confirmado_por_nombre, confirmado_at, version}], meta: {total, page, per_page: 25}, can: {confirmar}}`. Orden por nombre. `q`: solo dígitos (sin puntos, espacios ni guiones) = cédula exacta o por prefijo desde 6 dígitos; con letras = nombre sin tildes ni mayúsculas (`public.f_unaccent(nombre) ILIKE public.f_unaccent(?)` con el índice trigram `lideres_nombre_unaccent_trgm`, migración `2026_12_01_200001`; sin esa función cae a ILIKE con tildes; también en el «Buscar» de Votantes). Una página pasada del final responde la última (`meta.page` dice cuál) y la pantalla corrige `p` en la URL. `unitId` fuera del tablero del usuario → 404. |
| `PUT /{id}/confirmaciones/{liderId}` (+ `can.write`, `write.data`) | Cuerpo `{confirmado?: bool, descripcion?: string\|null, version?: int}`; clave ausente = sin cambio; ninguna → 422. Descripción: espacios colapsados, vacía → null, más de 280 → 422. 200 `{success, data: fila, cambio, conteos: {unidad: {total, lideres}}}` (municipio y comuna de la ficha). Campaña de otro grupo → 403; archivada → 422; ficha fuera del universo → 404; `version` vieja → 409 «Otra persona cambió esta fila hace un momento: revisa antes de guardar.» |
| `GET /{id}/confirmaciones/{liderId}/historial` | Los últimos 10 cambios de esa persona en esa campaña: `[{id, fecha, usuario, antes: {confirmado, descripcion}, despues: {…}}]`. |

## Pantalla

- `TablaTerritorios`: columna «Confirmados» y, con `can.ver_personas`, «Ver personas» por fila, que despliega
  `PersonasTerritorio` debajo: chips Todos/Líderes/Votantes, Todos/Confirmados/Sin confirmar (y «Sin comuna» en un
  municipio con comunas), buscador «Nombre o cédula…», «N personas», lista de 25 con casilla «Confirmado», nombre
  (abre la ficha), celular con `tel:`, barrio · puesto, descripción de una línea (se guarda al salir o con Enter),
  «Confirmó Ana · 3 dic» e «Historial»; «Anterior / Siguiente». En el teléfono cada persona ocupa 2-3 líneas: casilla
  de 44 px + nombre + cédula; celular · barrio · puesto en una línea truncada; quién confirmó y «Nota/Historial», que
  despliega la descripción y el historial.
- Tarjeta «Confirmados»: «1.240 de 37.055 fichas (3,3 %)» y «Líderes confirmados 85 de 410». Al marcar, la tarjeta y la
  columna se actualizan sin recargar (conteos del `PUT`); la siguiente carga del tablero ya trae las cifras (huella v3).
- Ficha: el nombre abre `VotanteDetail` (vía `FichaPersona`) en un panel sobre el tablero; guarda con las rutas de
  siempre. Al cerrarla se vuelve a la misma fila, filtro y página.
- Estado en la URL con `history.replaceState` (sin pedir el tablero otra vez): `?t={unitId}&tipo=&estado=&sin_comuna=1&q=&p=2&ficha={liderId}`.
  Recargar reabre lo mismo; un `t` que el usuario ya no ve se ignora y una `ficha` que ya no puede abrir se quita.
- «Fichas nuevas por semana» pasa a **«Confirmados por semana»** (tablero, detalle del territorio y hoja Evolución).

## Cómo deshacer

`git revert` del commit y `php artisan migrate:rollback --step=1`, con `pg_dump` previo. Perder la tabla borra el
trabajo de los operadores: antes del rollback, `\copy electoral_campaign_confirmaciones TO '…csv' CSV HEADER`. La caché
del tablero vence sola en 5 min.

# Fase 6: Elecciones de referencia (R1 datos y API, R2 digitación y Excel)

Una campaña tiene hasta 10 elecciones de referencia (`config campanas_electorales.referencias.max`) con su
participación por municipio, comuna/corregimiento y puesto de votación. El equipo las digita o las carga con Excel; no
se importan de `electoral_results` ni de `turnout_metrics`. El comparativo con las metas (R3) y el «tenemos» por puesto
(R4) vienen después.

## ADR-F6 — decisiones

- **Tablas:** `electoral_campaign_references` (`nombre` único por campaña sin importar mayúsculas, `anio` 2000–2040,
  `fecha`, `fuente`, `es_principal` con índice único parcial: exactamente una principal mientras haya alguna) y
  `electoral_campaign_reference_values` (una fila por territorio **o** por puesto, CHECK de exclusión; `puestos` solo
  en territorio; cifras enteras ≥ 0 o NULL). Vacío = sin dato = NULL, nunca 0. Una fila con las 6 cifras vacías se borra.
- **Reglas que bloquean (422):** `hombres + mujeres = habilitados` (si las tres tienen valor) y `votaron ≤ habilitados`
  (si las dos), sobre los valores finales (lo guardado más lo que llega) de lo que se digita (puestos y territorios que
  no son suma).
- **Suma de abajo hacia arriba (cambia el ADR el 2026-12-03, pedido de Marly: «que todo concuerde»; antes las sumas
  que no cuadraban solo avisaban):**
  - Una **comuna** (o un **municipio sin comunas**) con cifras en al menos uno de sus puestos **es la suma de sus
    puestos**; un **municipio con comunas** con cifras en alguna comuna **es la suma de sus comunas**. Cada campo suma
    solo los hijos que lo tienen (`null` si ninguno); `puestos` = puestos con alguna cifra (el municipio suma el
    `puestos` de sus comunas). Sin hijos con cifras, el territorio se digita directo, como antes.
  - Misma regla en `SumasReferencia` (PHP) y en `sumasPantalla` (`lib/referencias.js`, en vivo).
  - **Persistencia:** `guardarDatos` recalcula y guarda las filas de suma en la **misma transacción** del lote
    (todas las de la campaña, así un guardado arregla también filas viejas que no cuadraban). Una comuna que deja de
    ser suma (se vaciaron sus puestos) y no se digita en ese lote pierde la suma vieja; la suma vieja nunca vuelve como
    «digitado». Así Detalle, comparativo, tablero, Excel y PDF leen cifras que cuadran (el comparativo además usa
    `SumasReferencia` al leer, con `calculado`, `suma {con, de, nivel, campos}` y `parcial` como en R3).
  - **422** si un lote escribe a mano una comuna o municipio que es suma con otra cifra: «Comuna 1 - Norte suma 22
    mesas en sus puestos, no 98. Esa fila se calcula sola: deja vacía la casilla o corrige los puestos.» Repetir la suma
    no es error. Un puesto **sin comuna** en un municipio **con** comunas no suma en ninguna: **cambiarle** cifras →
    422; las que ya tuviera se pueden dejar igual o quitar («Quitar cifras» en pantalla) y la plantilla no las trae
    (hoy hay 0 en producción y en local).
  - **Votaron exige habilitados (QA 2026-12-03, BUG-02):** una fila digitada (puesto o territorio) con `votaron` debe
    traer `habilitados` o hombres y mujeres; si no → 422 «Escribe los habilitados (o hombres y mujeres) para poder
    escribir los que votaron.» (pantalla en vivo, API y «Fila N: …» en Excel). Red de seguridad: una suma con votaron >
    habilitados → 422 general «Comuna X: la suma de los que votaron (…) pasa la de habilitados (…)».
  - **Participación con su denominador (BUG-01):** cuando no todas las filas con habilitados tienen votaron, la tarjeta
    y la fila dicen `participacion_texto` «participación 65,7 % en 2 de 3 puestos con habilitados y votaron (6.500 de
    9.900)»; un solo municipio sumado de parte de sus comunas lleva la nota «en 1 de 20 comunas de Bucaramanga con datos».
  - **Excel con sumas viejas (OBS-10):** las filas de suma que no coinciden dan un solo mensaje «La plantilla está
    desactualizada: descárgala de nuevo. Las filas …», no un error por fila.
  - **Habilitados = hombres + mujeres en el servidor:** si una fila (API, Excel o pantalla) queda con hombres y mujeres
    y sin habilitados, se guarda la suma. No se puede dejar habilitados vacío mientras haya hombres y mujeres.
  - Datos existentes (revisado el 2026-12-03): producción tiene 1 referencia y **0 cifras**; no hubo que migrar nada.
- **Pantalla guiada:** la fila de una suma queda bloqueada con «Se calcula sola: suma de N puestos/comunas» y, si algún
  campo suma solo parte, «Σ parcial: 5 de 7 puestos con mesas»; progreso «5 de 7 puestos con datos» / «12 de 20
  comunas con datos»; «puestos» escrito distinto a los de la lista → aviso con «Agregar puesto»; con hombres y mujeres
  los habilitados se calculan solos (si ya había otro número, dice cuánto sobra o falta); votaron > habilitados en
  rojo y no deja guardar; al guardar con errores abre la sección y pone el foco en el primero; un municipio o comuna
  con cifras escritas a mano que pasa a ser suma lo avisa antes de guardar («Bucaramanga tenía 1.450 mesas escritas a
  mano; al digitar comunas pasa a ser la suma de sus comunas.»). Todo en vivo; una sola región `aria-live` anuncia la
  suma del territorio de la fila con el foco.
- **Puestos nuevos:** van a la lista común `puestos_votacion` (la ven todos los grupos y ayuda a asignar comunas) con
  `fuente = 'digitado campañas'` y `anio` de la referencia; quién lo creó queda en `audit_logs`
  (`electoral_campaign.reference.puesto_created`, con `puesto_id`). En un municipio con comunas la comuna es
  obligatoria y debe ser de la campaña (en una JAL, la suya). Un nombre igual (o alias) a uno existente es ese puesto, y
  si se le da otra comuna → 422 (nunca se cambia desde Campañas). Un nombre parecido (trigrama ≥ 0,6 o el mismo núcleo
  sin «IE/COL…») → 422 «¿Es «X»? Escribe ese nombre exacto».
- **Acceso:** ver con `view.campanas|manage.campanas` y la campaña visible (territorio: solo sus filas). Escribir con
  `manage.campanas`, grupo propio y sin territorio (403); campaña archivada → 422; `{refId}` de otra campaña → 404.
- **Descartadas:** `turnout_metrics` (global, ligada a contest, sin puesto); referencias compartidas entre campañas;
  persistir `lideres.puesto_votacion_id`.

## Rutas de referencias (detrás de `feature:campanas` y `permission:manage.campanas`)

| Método y ruta | Qué hace |
|---|---|
| `GET /{id}?referencia={refId}` | (ruta del Detalle, view o manage) suma `referencias[]` y `referencia` |
| `POST /{id}/referencias` | Crear `{nombre, anio, fecha?, fuente?, es_principal?}` → 201. La primera queda principal |
| `PUT /{id}/referencias/{refId}` | Editar la cabecera; `es_principal: true` desmarca la anterior; `false` en la principal → 422 |
| `DELETE /{id}/referencias/{refId}` | Borra la referencia y sus cifras (todas en `before_state`); la más reciente pasa a principal |
| `GET /{id}/referencias/{refId}/editar` | Inertia `CampanasElectorales/Referencia` (archivada → vuelve al Detalle) |
| `PUT /{id}/referencias/{refId}/datos` | Lote todo o nada de hasta 300: `{datos: [{geographic_unit_id \| puesto_votacion_id \| puesto_nuevo: {nombre, municipio_id, comuna_id?}, puestos?, mesas?, habilitados?, hombres?, mujeres?, votaron?}]}`. Clave ausente = sin cambio; null = borrar. 422 en `errors["datos.N.campo"]` |
| `GET /{id}/referencias/{refId}/plantilla` | `.xlsx` prellenado |
| `POST /{id}/referencias/{refId}/importar` | `archivo` .xlsx ≤ 2 MB, ≤ 2000 filas, todo o nada; 422 `errors.archivo` = «Fila N: …» de todas las filas malas |

## Contrato de referencias

- **Detalle:** `referencias: [{id, nombre, anio, fecha, fuente, es_principal, updated_at}]` (principal primero) y
  `referencia: {…cabecera, filas_por_unidad: {unitId: {puestos, mesas, habilitados, hombres, mujeres, votaron}}}` o
  `null`. Solo filas visibles; sin puestos. (`avisos` se quitó el 2026-12-03: las sumas ya cuadran.)
- **Digitación** (props, y `data` del 200 de `/datos` e `/importar`): `campana`, `referencia`, `referencias`,
  `filas: [{id, nombre, tipo, codigo, padre_id, municipio_id, con_comunas, valores|null, calculado, suma|null}]` (en
  una suma, `valores` es la suma), `puestos: [{id, nombre, municipio_id, comuna_id, digitado, valores|null}]`,
  `limites`; el 200 suma `cambiadas`, `recalculadas` (sumas que cambiaron) y `puestos_creados`.
- **Excel** (hoja «Datos»): `NIVEL` (MUNICIPIO / COMUNA / PUESTO) · `CÓDIGO` (DANE del municipio, `68001-C05` de la
  comuna; en un puesto, el de su comuna o su municipio) · `MUNICIPIO` · `TERRITORIO / PUESTO` · `PUESTOS` · `MESAS` ·
  `HABILITADOS` · `HOMBRES` · `MUJERES` · `VOTARON` · `NOTA`. Celda vacía = sin cambio. Un PUESTO que no está en la lista
  se crea con las reglas de arriba. Las filas que son suma salen en gris con su suma y la NOTA «Se calcula sola: suma de
  N puestos…»; al cargar, una fila de comuna o municipio que es suma solo puede traer la suma nueva o la suma vigente
  antes de la carga (sin cambiar nada); otra cifra → «Fila N: Comuna 1 - Norte suma 22 mesas en sus puestos, no 30. …» y no se
  guarda nada. No se usan fórmulas SUM: una suma de celdas vacías daría 0 y vacío no es 0. `NOTA` se ignora al leer.
- **Historial:** «Referencia creada / editada / borrada», «Datos de referencia guardados / cargados desde Excel» y
  «Puesto de votación agregado a la lista común», cada una con « · <referencia>».

Reversa de la suma de abajo hacia arriba (2026-12-03, sin migraciones): `git revert` del commit. Las filas de suma ya
guardadas quedan como cifras digitadas (cuadran con sus hijos); no hay que corregir datos.

Reversa: `git revert` + `php artisan migrate:rollback --step=1` (con `pg_dump` de las 2 tablas antes). Los puestos
creados se quedan; quitarlos es aparte y con aprobación: revertir antes las comunas que tomaron
(`geo:revertir-comunas`, `docs/geografia.md`) y luego `DELETE FROM puestos_votacion WHERE fuente = 'digitado campañas'`.

# Fase D: Eventos asociados a campañas electorales

Un evento especial se puede asociar, de forma opcional, a una o varias campañas electorales de **su mismo grupo
político**. Asociarlo no confirma a nadie: los asistentes no cuentan como confirmados ni como fichas registradas de la
campaña.

## ADR-FD — decisiones

- **Tabla:** pivote `electoral_campaign_events` (migración `2026_12_03_000001_create_electoral_campaign_events_table`):
  `electoral_campaign_id` + `event_id` como llave compuesta (un doble envío no duplica), `created_by`, `created_at`,
  índice por `event_id`. Borrar la campaña o el evento borra la fila (cascade). No se toca la tabla `events`.
- **Quién asocia:** quien puede editar el evento (`manage.eventos`, grupo propio), y solo con el módulo encendido y
  `view.campanas` o `manage.campanas`. Sin eso, el campo no aparece y la clave `electoral_campaign_ids` se ignora.
- **Validación (422 bajo `electoral_campaign_ids`):** campaña de otro grupo, inexistente, fuera del territorio del
  usuario, id inválido o repetido. Una campaña **archivada** no se puede asociar de nuevo; si ya estaba, se conserva o se
  quita. Un usuario con territorio no borra las asociaciones a campañas que no ve.
- **Eventos regionales (decisión del coordinador, no de Marly):** un evento se puede asociar a una campaña aunque su
  municipio esté **fuera del territorio de la campaña** (por ejemplo, un evento en Girón para la Alcaldía de
  Bucaramanga). No se valida.
- **Auditoría:** `event.electoral_campaigns.updated` (entidad `evento`) con `before_state`/`after_state` de los ids y,
  en `metadata`, las agregadas y quitadas. Solo cuando algo cambia.
- **Formulario:** `EventoFormModal` recibe `campanasElectorales` (campañas activas del grupo; `null` = sin campo). Clave
  ausente = sin cambio; `[]` = quitar todas. El detalle del evento muestra `evento.campanas_electorales`.

## Estadísticas — `GET /campanas-electorales/{id}/tablero/eventos`

Mismos middlewares que el tablero (`feature:campanas` + `view.campanas|manage.campanas`) y el mismo acceso
(`ElectoralCampaignAccess::find`: otro grupo o fuera del territorio = 404). Sin caché.

- **Eventos contados:** asociados, del grupo de la campaña, no borrados, no cancelados y dentro del territorio del
  usuario. Realizados = `starts_at <= ahora`; los demás son «próximos».
- **Asistentes** (de los realizados, sin `descartado`), **personas distintas** (misma ficha o cédula una vez),
  **nuevos** (`aprobado`: ficha creada desde el evento) y **por aprobar** (`pendiente`).
- **Por territorio:** municipio = el del evento; comuna = la del asistente. Compromisos: el municipio propio del
  compromiso o, si no tiene, el del evento.
- **Quien ve Eventos** (`view.eventos` o `manage.eventos`): todas las cifras de personas **exactas**, sin k: totales
  (asistentes, personas distintas, nuevos, por aprobar), desglose por municipio y comuna (`asistentes`, `nuevos`) y la
  `lista` (máximo 50 eventos, con sus asistentes). Ya ve esos asistentes, uno por uno, en el módulo de Eventos;
  esconderle cifras aquí no protege nada. `desglose_personas: true`.
- **Quien no ve Eventos:** **ninguna cifra de personas**, ni totales: el JSON no trae `asistentes`, `personas`,
  `nuevos` ni `por_aprobar`. Solo actividades: eventos realizados, próximos y compromisos (totales y por territorio),
  sin filas de comuna (las comunas salen de los asistentes). `desglose_personas: false`, `lista: null`, y la pantalla
  dice «Las cifras de asistentes las ve quien maneja Eventos.».
- **Eventos y compromisos** son actividades, no personas: siempre exactos.

**Por qué no hay k ni supresión secundaria (decisión de la revisión):** se probó ocultar con k cada celda por territorio
y, para que no se despejaran por resta, ocultar además la siguiente más pequeña (supresión secundaria). La revisión
mostró agujeros seguidos: (1) el total exacto menos los territorios visibles daba la celda oculta; (2) distinguir «menos
de 5» de «oculta para proteger otra» la despejaba (Girón 1, Floridablanca 5, Bucaramanga 100, total 106); (3) aun con
una sola etiqueta, varias celdas pequeñas que suman menos de k se despejan (1/1/100); (4) aun dejando solo totales con
k, se restan entre campañas o vistas (la campaña A con los eventos E1 y E2 menos la B con solo E1 da los asistentes de
E2; igual entre dos usuarios con territorios distintos). En vez de seguir parchando, se quita la clase de problema: sin
permiso de Eventos no sale ninguna cifra de personas; con permiso, todo exacto porque esas personas ya se ven en
Eventos. Los tests lo comprueban: sin `view.eventos` el JSON no trae ninguna cifra de personas (también con 1/1/100 y con
un usuario de un solo municipio), y con `view.eventos` o `manage.eventos` todo es exacto.

```json
{"success": true, "data": {
  "hay_eventos": true, "realizados": 2, "proximos": 1,
  "compromisos": {"pendiente": 1, "en_curso": 0, "cumplido": 1, "no_cumplido": 0, "total": 2},
  "por_territorio": {"uuid": {"id": "uuid", "nombre": "Bucaramanga", "tipo": "municipality", "municipio_id": "uuid",
    "eventos": 1, "proximos": 1, "compromisos": 1}},
  "desglose_personas": false, "lista": null, "lista_max": 50, "ver_eventos": false,
  "nota": "Las cifras de asistentes las ve quien maneja Eventos."
}}
```

Con `view.eventos` o `manage.eventos` llegan además `"asistentes"`, `"personas"`, `"nuevos"` y `"por_aprobar"` (exactos),
cada fila trae `"asistentes"` y `"nuevos"`, aparecen las comunas (con `eventos` y `proximos` en `null`) y llega la
`lista`: `[{"id", "nombre", "fecha", "municipio", "realizado", "asistentes"}]`.
Componente listo para montar: `Components/CampanasElectorales/EventosCampana.jsx` (`campanaId`); no se muestra si la
campaña no tiene eventos.

Reversa de la fase: revertir los commits y `php artisan migrate:rollback --path=database/migrations/2026_12_03_000001_create_electoral_campaign_events_table.php`
(borra las asociaciones; exportar antes la tabla si tiene datos).


# Fases A, R3, R4: mapa siempre coloreado, comparativo con la referencia y puestos (2026-12-01)

Sin migraciones. Todo detrás de `feature:campanas`. Huella de caché del tablero `v4`.

## ADR-F8 — Mapa siempre coloreado (A)

- **Contexto:** con metas solo en el municipio y poca cobertura de comuna, las comunas de Bucaramanga salían grises o
  rayadas.
- **Decisión:**
  - Cada territorio se pinta, en este orden: **% de la meta** (azul) si tiene meta; si no, **densidad** = sus fichas en 5
    tramos por cuantiles de su capa (violeta, otra paleta para no confundir «mucho» con «cumplido») con **borde
    punteado**; con la referencia principal, el chip **«% de los que votaron»** (verde azulado) y, sin `votaron`,
    densidad con borde punteado.
  - Cuantiles: con `n` territorios con fichas, uno con `x` fichas va al tramo `ceil(5 · (# con fichas ≤ x) / n) − 1`
    (el de más fichas siempre es 4; empates comparten tramo; 0 fichas = tramo 0). Con pocos territorios quedan tramos
    vacíos y la leyenda muestra los rangos reales (`mapa.densidad.{municipios|comunas}: [{tramo, min, max, cuantos}]`).
  - «% de los que votaron»: fichas / votaron, tramos con los cortes `tablero.votaron_tramos` (config, `[5, 10, 15, 20]`).
  - Cobertura baja de comuna (< 30 %): **borde discontinuo ámbar** y línea en el panel (`cobertura_baja`, con o sin
    meta). Se acabaron el gris y las rayas como relleno. La regla `insuficiente` del ranking **no cambia**.
  - **Panel fijo** (`DetalleTerritorio`): ya no es diálogo. En escritorio es la columna derecha (`lg:col-span-4`,
    sticky) junto al mapa; en móvil va **debajo del mapa** (sin hoja). Secciones: Meta, Lo nuestro, Referencia (con
    «Ver puestos»), Confirmados por semana, «Ver comunas» y «Ver personas». El ranking baja bajo el mapa.
  - El territorio del panel va en la URL como **`?sel=`** (no `?t=`, que ya es la lista de personas de B).
- **Descartadas:** mantener el gris; rayas como relleno; hoja inferior en móvil (Marly pidió el panel bajo el mapa).

## R3 — Comparativo con la referencia (Detalle y tablero)

- `ComparativoReferencia` calcula por territorio visible: la **suma** de sus comunas o puestos cuando alguno tiene
  cifras (`calculado: true`, `suma: {con, de, nivel, campos}` → «Σ 1 de 3 comunas»; desde 2026-12-03 manda la suma
  aunque haya una fila propia, ver ADR-F6) o, si no, sus cifras propias, y el comparativo contra lo nuestro
  (fichas de `AvanceCampana`) y la meta efectiva de votantes del tablero.
- Frase: «En Comuna 5 votaron 23.000; tenemos 2.000 votantes → 8,7 %; la meta es 10.000 → vamos en 20 %.» Porcentajes
  con un decimal; denominador nulo o 0 → `null` («—»), nunca 0.
- **Comparar lo comparable:**
  - Un municipio sumado de **parte** de sus comunas (`parcial: true`) se compara solo con las comunas que tienen
    `votaron` (fichas y meta de esas comunas; meta `null` si alguna no tiene).
  - La participación usa solo lo que tiene `votaron` **y** `habilitados` (`pares`).
  - Las tarjetas suman los territorios de arriba con cada dato y dicen «en N de M municipios con datos».
- Contrato: `referencia` del Detalle suma `unidades: {unitId: {valores, calculado, parcial, suma, pares, comparativo:
  {votaron, habilitados, votantes, lideres, meta, pct_votaron, meta_pct_votaron, avance, participacion, frase}}}` y
  `tarjetas: {con_datos, total, nivel, mesas, habilitados, hombres, mujeres, pct_hombres, pct_mujeres, votaron,
  participacion, votantes, lideres, pct_votaron, meta, meta_pct_votaron, avance, nota, frase}`.
- Tablero: `referencia` (principal + `tarjetas`, o `null`), `territorios[].referencia` (lo mismo por unidad),
  `territorios[].fichas`, `cobertura_baja`, `tramo.densidad`, `tramo.votaron`, `umbrales.votaron_tramos`,
  `mapa.densidad`. La huella de la caché suma la referencia principal **y el hash de sus cifras** (dos guardados en el
  mismo segundo no comparten clave).
- Pantalla: Detalle con 4 tarjetas (Habilitados, Votaron, Tenemos, Meta) y en cada fila «Referencia ▸» (cifras, frase y
  puestos). Tablero con la tarjeta «Elección de referencia» y la sección Referencia en el panel.
- Exportes del tablero (solo agregados, sin personas): Excel «Resumen» suma las filas de la referencia y «Territorios»
  las columnas `Habilitados (referencia)`, `Votaron (referencia)`, `Fichas`, `% de los que votaron`, `Referencia sumada`
  (solo si hay referencia principal); el PDF suma una franja y 2 columnas.

## R4 — Puestos de votación

- `GET /campanas-electorales/{id}/referencias/{refId}/puestos?unidad={uuid}` (`view.campanas|manage.campanas`):
  campaña visible, `{refId}` de esa campaña y `unidad` entre las filas que el usuario ve; si no → 404.
  - Comuna → sus puestos. Municipio sin comunas → sus puestos. Municipio con comunas → sus puestos sin comuna y los
    baldes `no_cruza`.
  - `{nuestro, puestos: [{id, nombre, digitado, valores, participacion, tenemos?: {votantes, lideres}, pct_votaron?}],
    no_cruza: [{clave, etiqueta, votantes, lideres}] | null, cobertura: {con_puesto, fichas, pct} | null, nota}`.
  - **Lo nuestro por puesto solo con `view.votantes`, exacto y sin k** (decisión 2026-12-01, tras la revisión): un k por
    celda se despeja restando (`sin_puesto = fichas − con_puesto`; `total − puestos − baldes`), y la supresión
    secundaria siempre deja un hueco. Quien tiene `view.votantes` ya ve a esas personas en Votantes y en la lista del
    tablero. Sin ese permiso la respuesta trae solo las cifras de la referencia por puesto (`nuestro: false`, sin
    `tenemos`, `pct_votaron`, `no_cruza` ni `cobertura`) y la nota «Las fichas por puesto las ve quien tiene acceso a
    Votantes.».
  - **JAL:** `cobertura` es `null` (hablaría del municipio entero, fuera del territorio de la campaña); los puestos de
    su comuna sí traen `tenemos` (quien vota ahí, viva donde viva).
- «Tenemos» por puesto (`PuestosReferencia`): fichas del grupo dueño, activas y vivas, del municipio, agrupadas en SQL
  por `puesto_votacion` y `municipio_votacion`.
  - Cada texto pasa una vez por `ComunaAssigner::votaEn` (antes `votesHere`, ahora público, misma lógica) y
    `PuestoMatcher`; cuenta si da `puesto_id`.
  - Baldes: sin puesto, vota en otro municipio o no lo dice, ambiguo, no reconocido. Puestos más baldes = fichas del
    municipio.
  - La pantalla dice cuántas fichas tienen puesto escrito (solo con `view.votantes`).
  - Caché de 5 min por grupo, municipio y huella del catálogo de puestos (un puesto nuevo la invalida; una ficha nueva
    se ve a los 5 min).
- **Rendimiento:** con 130.000 fichas sintéticas en Bucaramanga y 5.704 textos distintos (PG local):
  - sin caché 1.064 ms; con caché 18 ms (tope 1,5 s / 100 ms);
  - Detalle 96 ms; tablero 107 ms.
  - Se logró memorizando `Trigram::trigrams` y `PuestoNormalizer::core` (funciones puras, memoria acotada a 5.000 y
    vaciada al terminar `PuestosReferencia::calcular` y `geo:asignar-comunas`); la lógica del matcher no cambia. El plan B (persistir `lideres.puesto_votacion_id`) no hizo falta.

## Cómo deshacer A, R3 y R4

`git revert` del commit. No hay migraciones; la caché del tablero (`v4`) y la de puestos vencen en 5 minutos.
