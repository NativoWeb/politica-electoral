# Módulo Ayudas (solicitudes de ayuda y traslados)

Registro de las solicitudes que llegan a la campaña (formato «AYUDAS - TRASLADOS 2026»): ayudas de salud o educación y traslados de policías. Se captura **a mano** con formulario (no hay importador). Se ve en su propia pantalla (`/ayudas`), por municipio y en la ficha de la persona.

Decisiones de negocio (Marly): sin casilla de autorización; quien tiene `view.ayudas` ve **todos** los datos (no hay permiso aparte de «sensibles»); **un solo municipio** por ayuda (donde vive el beneficiario, o el destino en un traslado); la tabla es independiente (no toca `lideres`, `event_compromisos` ni las vistas `agent_ro`).

## Permisos y cómo se otorgan

| Permiso | Para qué |
|---|---|
| `view.ayudas` | Ver la pantalla, la lista, el detalle, la ficha y exportar. |
| `manage.ayudas` | Crear, editar, cambiar estado, anotar seguimientos y borrar. Requiere también `view.ayudas` (las rutas de lectura piden `view.ayudas`) y un rol que pueda escribir datos (`can.write`: R01, R02, R03, R07, R08, R09). |

- Se otorgan desde **Admin → Usuarios** (grupo «Ayudas» de la lista de permisos, `AdminController::PERMISSIONS`). Se guardan en `users.permissions` (JSON).
- **La migración NO se los da a ningún rol ni usuario.** El superadmin (`R01_SUPERADMIN`) tiene `*` implícito (`User::resolvedPermissions()`), así que los tiene sin hacer nada; los demás usuarios solo si un administrador se los marca.
- Exportar con cédula, teléfonos y detalle exige además `export.datos_personales` (igual que el resto de exportaciones).

## Alcance

- **Grupo político:** se leen las del grupo propio y las de sus subgrupos (el CD lee las de Alejandro). Escribir solo en el grupo propio: sobre una ayuda de un subgrupo → **403**. Una ayuda de un grupo que el usuario no ve → **404**.
- **Territorio:** un usuario con territorio limitado solo ve las ayudas de sus municipios (lista, resumen, detalle, ficha y export). Una ayuda de otro municipio → **404** (no se confirma que exista). Una ayuda **sin municipio** solo la ve quien no tiene territorio limitado; por eso un usuario con territorio limitado debe elegir municipio al crear (sin municipio o fuera de su territorio → 403).
- **Ficha por alcance político:** `GET /ayudas/persona/{liderId}` autoriza como la ficha (`authorizeLiderView`): también abre una ficha cuyo origen está fuera del territorio pero tiene alcance político en él. Eso **no amplía** el acceso a las ayudas: siguen filtradas por su propio municipio.
- Toda respuesta de `/ayudas*` (también 403/404/422 y el Excel) lleva `Cache-Control: no-store` (middleware `NoStoreResponse`; el servidor puede añadir `private`).

## Modelo

`ayudas` (uuid, `SoftDeletes`): `campaign_id` (lo pone el servidor, nunca el request), `tipo` (código de catálogo), `fecha_solicitud` (date, null), `solicitante_lider_id` (null), `solicitante_nombre` (200, obligatorio), `solicitante_telefono` (30), `geographic_unit_id` (municipio, null), `descripcion` (300, «qué se pidió»), `beneficiario_nombre` (200), `beneficiario_cedula` (20, solo dígitos 5–11), `beneficiario_telefono` (30), `beneficiario_lider_id` (null; **solo vincula una ficha existente, nunca crea fichas**), `detalle` (text ≤ 4000: EPS, clínica, motivo, acompañante; grado/placa/unidad/destino en traslados), `entidad` (código de catálogo, null), `entidad_detalle` (200), `estado` (`solicitada|en_tramite|realizada|no_concedida`, CHECK en PostgreSQL, por defecto `solicitada`), `fecha_cierre` (se fija sola al pasar a realizada/no_concedida, se borra al reabrir), `prioritaria` (bool), `request_token` (uuid, único por campaña), `created_by`, `updated_by`, timestamps, `deleted_at`.
Índices: `(campaign_id, estado)`, `geographic_unit_id`, `solicitante_lider_id`, `beneficiario_lider_id`, `beneficiario_cedula`, `deleted_at`, `fecha_solicitud`, único `(campaign_id, request_token)`.

`ayuda_seguimientos` (bitácora, patrón de `event_compromiso_avances` sin archivos): `id`, `ayuda_id` (FK, cascade), `nota`, `estado_anterior`, `estado_nuevo`, `user_id`, `created_at`.

Sin llaves foráneas a `users`, `lideres` ni `campaigns` (en producción esas tablas pertenecen a otro rol de PostgreSQL). Cuando se unifican dos fichas (`MergeLideres`), los vínculos de las ayudas pasan a la ficha que sobrevive. `votantes:mover-grupo` (`MoveLideresGrupo`) deja las ayudas donde están.

### Catálogos (Centro de configuración → Listas)

Sembrados por la migración (una lista sin filas devolvería `[]`); el superadmin los edita; el código guardado es un slug de la etiqueta (`codigo`).

- `ayuda_tipos`: `salud` Salud: traslado o atención · `educacion` Educación: ubicación docente · `traslado_policial` Traslado de policía · `otro` Otra.
- `ayuda_entidades`: `gobernacion` Gobernación de Santander · `hospital` Hospital o clínica · `gestor` Médico o gestor · `policia` Policía Nacional · `otra` Otra.
- Estados: fijos en el código (`Ayuda::ESTADOS`), no editables.

Una opción apagada en el Centro deja de aceptarse en ayudas nuevas, pero las ayudas que ya la tienen la conservan (y se pueden seguir editando sin cambiarla).

## Contrato de rutas

Todas bajo sesión web (`auth`, `password.changed`, `audit`). JSON salvo la página. Todas las respuestas JSON de éxito llevan `success: true`. Errores:

- `422 {message, errors:{campo:[...]}}` en español.
- `403` sin permiso / subgrupo / fuera de territorio al crear: `{message}` (el middleware de rol sin escritura responde `{error}`).
- `404` ayuda inexistente, borrada, de otro grupo o de otro territorio.
- `409 {success:false, message:"Ya hay una ayuda abierta para esta persona.", duplicado:{id}}`.
- Una página sin permiso redirige a `/` (GET HTML); un JSON sin permiso da 403; sin sesión, 401 (JSON) o redirect a `/login`.

| Método y ruta | Permisos | Respuesta |
|---|---|---|
| `GET /ayudas` | `view.ayudas` | Página Inertia `Ayudas/Index` |
| `GET /ayudas/lista` | `view.ayudas` | `{success, data:[recurso], meta, resumen}` |
| `GET /ayudas/exportar` | `view.ayudas` | `ayudas.xlsx` (por `DescargaGuard`) |
| `GET /ayudas/persona/{liderId}` | `view.ayudas` | `{success, data:[recurso]}` (máx. 200) |
| `GET /ayudas/{id}` | `view.ayudas` | `{success, data: recurso + seguimientos}` |
| `POST /ayudas` | `can.write` + `manage.ayudas` + `grupo.propio` | `201 {success, message, data}` (o `200` si el `request_token` ya existía) |
| `PUT /ayudas/{id}` | idem | `200 {success, message, data}` |
| `PUT /ayudas/{id}/estado` | idem | `200 {success, message, data}` |
| `POST /ayudas/{id}/seguimientos` | idem | `201 {success, message, data}` |
| `DELETE /ayudas/{id}` | idem | `200 {success, message}` (borrado lógico) |

`{id}` y `{liderId}` son uuid (otra cosa → 404).

### `GET /ayudas` (props de la página)

```
catalogos: { tipos:[{codigo,etiqueta}], entidades:[{codigo,etiqueta}], estados:[{codigo,etiqueta}] }   // solo opciones activas
municipios: [{id, nombre, provincia, santander:bool}]   // los que el usuario puede ver (su territorio)
permisos: { gestionar: bool }                            // manage.ayudas + rol que escribe
territorio_limitado: bool                                // el usuario tiene territorio limitado (obligatorio elegir municipio al crear; no ve ayudas sin municipio)
filtros: { municipio, estado, tipo, entidad, desde, hasta, q, prioritaria, page }   // los de la URL, saneados (null = sin filtro); page = entero >= 1 (1 por defecto), para que recargar /ayudas?page=3 conserve la página
```

### `GET /ayudas/lista`

Query: `municipio` (uuid, o `sin` = sin municipio) · `estado` · `tipo` · `entidad` (códigos) · `desde`/`hasta` (`YYYY-MM-DD`, sobre `fecha_solicitud`, ambos inclusivos; las que no tienen fecha quedan fuera si se usa alguno) · `q` (solicitante, beneficiario, cédula y descripción; sin tildes ni mayúsculas; `%` y `_` son texto literal; máx. 100 caracteres) · `prioritaria=1` · `page` (25 por página). Un filtro inválido se ignora.

```
{ success, data:[recurso],
  meta:{page, per_page:25, total, last_page},
  resumen:{ total, por_estado:{solicitada,en_tramite,realizada,no_concedida},
            por_municipio:[{municipio_id, nombre, total, por_estado:{...}}] } }   // sobre TODO el conjunto filtrado
```

`por_municipio` va de mayor a menor total; las ayudas sin municipio son una fila con `municipio_id: null` y `nombre: "Sin municipio"`. Orden de `data`: abiertas primero, luego prioritarias, luego la solicitud más reciente (sin fecha al final).

### Recurso

```
{ id,
  tipo:{codigo,etiqueta}, estado:{codigo,etiqueta}, entidad:{codigo,etiqueta}|null, entidad_detalle,
  fecha_solicitud:'YYYY-MM-DD'|null, fecha_cierre:'YYYY-MM-DD'|null, prioritaria, descripcion, detalle,
  solicitante:{nombre, telefono, lider_id, lider_nombre},
  beneficiario:{nombre, cedula, telefono, lider_id, lider_nombre},
  municipio:{id, nombre, provincia}|null,
  creada_por, creada_en, actualizada_en,        // ISO 8601, hora de Bogotá
  puede_editar:bool }
```

El detalle (`GET /ayudas/{id}` y la respuesta de toda escritura) añade `seguimientos:[{id, nota, estado_anterior, estado_nuevo, usuario, creada_en}]` (la más antigua primero). `lider_nombre` solo se da si el usuario podría abrir esa ficha (grupo visible y su municipio dentro de su territorio); si no, es `null` y quedan `nombre` y `lider_id`.

### `POST /ayudas` y `PUT /ayudas/{id}` (cuerpo)

Nombres planos: `tipo`*, `solicitante_nombre`*, `estado` (solo POST; por defecto `solicitada`), `fecha_solicitud`, `solicitante_lider_id`, `solicitante_telefono`, `municipio_id` (alias: `geographic_unit_id`), `descripcion`, `beneficiario_nombre`, `beneficiario_cedula`, `beneficiario_telefono`, `beneficiario_lider_id`, `detalle`, `entidad`, `entidad_detalle`, `prioritaria`, `request_token` (solo POST, uuid que genera el formulario al abrirse), `confirmar_duplicado` (bool). (*) = obligatorio en POST.

- `PUT` actualiza solo los campos enviados (`tipo` y `solicitante_nombre`, si van, no pueden ir vacíos). `estado` y `request_token` en un PUT se ignoran: el estado tiene su ruta.
- Normalización: cédula solo dígitos (`90.000.099` → `90000099`; 5–11 dígitos, si no 422); teléfonos solo dígitos con `+` inicial opcional (7–15 dígitos); nombres sin espacios repetidos; `fecha_solicitud` vacía → `null`, inválida (`2026-02-31`, `01/12/2026`) → 422; `tipo`/`entidad` deben ser opciones activas del catálogo.
- `municipio_id` debe ser un municipio (`type = municipality`) y estar en el territorio del usuario (422 si no existe; 403 si está fuera). **Con territorio limitado el municipio es obligatorio al crear**: sin la clave o con `null` → **422** `errors.municipio_id: «Elige el municipio de la ayuda.»` (una ayuda sin municipio sería invisible para todos en su territorio). En un PUT, dejarlo vacío también es 422; no enviarlo no lo toca. Un municipio fuera del territorio sigue siendo 403.
- `solicitante_lider_id` / `beneficiario_lider_id` deben ser fichas del grupo propio dentro del territorio (422 si no); nunca se crea una ficha. En un PUT solo se validan los vínculos nuevos o que cambian (editar una ayuda ya vinculada a una ficha de otro municipio no da 422).
- En un PUT/estado/seguimientos/DELETE el grupo y el territorio se resuelven **antes** de validar: otro grupo o territorio → 404 y subgrupo → 403, nunca un 422.
- **Doble envío:** el mismo `request_token` en el mismo grupo devuelve la ayuda ya guardada con `200` (no crea otra). Si esa ayuda se borró después, 422.
- **Duplicado:** misma `beneficiario_cedula` + mismo `tipo` con una ayuda **abierta** (solicitada/en_trámite) del grupo propio y del territorio del usuario → `409` con el `id` de la existente, salvo `confirmar_duplicado: true`. En un PUT solo se comprueba si cambia la cédula o el tipo.

### `PUT /ayudas/{id}/estado` `{estado, nota?}`

Escribe un seguimiento con `estado_anterior`/`estado_nuevo` y la nota (≤ 4000). Mismo estado que el actual → 422 (`errors.estado`). **Reabrir** una cerrada (realizada/no_concedida → solicitada/en_tramite) sin nota → 422 (`errors.nota`). `fecha_cierre` = hoy (Bogotá) al quedar cerrada, `null` al reabrir. Dos personas a la vez: la segunda ve el estado que dejó la primera.

### `POST /ayudas/{id}/seguimientos` `{nota}`

Nota obligatoria (≤ 4000); crea un seguimiento sin cambio de estado.

### `GET /ayudas/exportar`

Mismos filtros de la lista (sin paginar). Se escribe fila por fila (openspout, en trozos de 1 000: memoria plana; 5 000 filas ≈ 2,8 s y ≈ 96 MB de pico del proceso de prueba, antes 9,3 s y 198 MB). **Tope 20 000 filas**: si el conjunto filtrado lo pasa, `422 {success:false, message:"Hay 20.001 ayudas; filtra para exportar menos de 20.000."}` (o la página de error si es un enlace del navegador), sin gastar cupo ni escribir auditoría. Pasa por `DescargaGuard` (un Excel a la vez, 5 por minuto / 30 por hora, auditoría antes del archivo). Sin `export.datos_personales` se quitan `CELULAR SOLICITANTE`, `CÉDULA BENEFICIARIO`, `TELÉFONO BENEFICIARIO` y `DETALLE`, el archivo trae el aviso y la respuesta lleva `X-Columnas-Quitadas`.

## Auditoría

- Ruta `ayudas.*` en `AuditActivity`: la fila genérica (`POST ayudas.store`, `PUT ayudas.estado`, …) guarda **solo los nombres de los campos enviados** (`metadata.campos`) y el id de la ayuda en la URL. Nunca nombres, cédula, teléfonos, descripción, detalle ni notas. La nota de seguimiento solo vive en `ayuda_seguimientos`.
- Filas propias (`AuditLog`): `AYUDA_CREADA {ayuda_id, tipo, estado}`, `AYUDA_ESTADO {ayuda_id, de, a}`, `AYUDA_ELIMINADA {ayuda_id}` (solo ids y códigos).
- `config/audit.php` enmascara además `beneficiario_cedula`, `beneficiario_telefono` y `solicitante_telefono` (últimos 4) por si otro escritor los envía.
- Las ediciones de `PUT /ayudas/{id}` no guardan estado anterior/nuevo de los campos (por la misma razón).
- **Unificar fichas:** `merge_history.snapshot` (`UnifyRecords`) guarda, de las ayudas, **solo `id` y las columnas de vínculo** (`solicitante_lider_id`, `beneficiario_lider_id`), nunca descripción, detalle ni cédula (datos de salud). Para el resto de tablas guarda las filas completas, como antes.

## Riesgos aceptados (decisión de Marly)

- `q` viaja en la query string (`/ayudas/lista?q=...`): puede quedar en logs del servidor o del navegador. `AuditActivity` solo registra POST/PUT/PATCH/DELETE, así que no llega a `audit_logs`.
- El Excel sin `export.datos_personales` conserva nombres, `descripcion` y `entidad_detalle`; solo quita celular del solicitante, cédula y teléfono del beneficiario y detalle.

## Service worker / offline

Ayudas no es offline: `public/sw.js` no la precachea (el precache lo decide el cliente: solo `/mapa-politico`, `/gobernador` y las pantallas de operador de eventos) y las respuestas JSON no pasan por el SW. Ojo: el SW sí guarda cualquier **navegación** HTML 200 del usuario, así que la página `/ayudas` puede quedar en su caché de páginas; por eso las props de la página **no llevan datos de personas** (solo catálogos y municipios) y la lista se carga por `GET /ayudas/lista`.

## Prueba de forma del contrato

`tests/Fixtures/ayudas-contrato.json` (datos inventados) guarda la forma de las props de la página, de `GET /ayudas/lista` y de `GET /ayudas/{id}`. `AyudasTest::test_the_response_shapes_match_the_shared_contract_fixture` compara las **claves exactas** (no los valores) de la respuesta real contra ese archivo, y el frontend lo lee en `AyudasContrato.test.js`: cualquier cambio de contrato rompe un test del servidor y uno del cliente.

## Probar y deshacer

- Tests: `php artisan test --filter=AyudasTest` (SQLite). PostgreSQL (opt-in, solo local): `RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral DB_URL= php artisan test --filter=AyudasPostgresTest`.
- **Quitar el acceso sin tocar datos:** desmarcar `view.ayudas`/`manage.ayudas` a los usuarios (las rutas dejan de responder; los datos quedan).
- **Deshacer del todo:** `php artisan migrate:rollback --step=1` borra `ayuda_seguimientos`, `ayudas` y las opciones de `ayuda_tipos`/`ayuda_entidades` (**destruye las ayudas capturadas**: sacar un respaldo antes). Después revertir el commit del código.
- Despliegue: `migrate --force` (crea las tablas y siembra las listas) y `optimize:clear`. Marcar los permisos a los usuarios que corresponda.

## Fase 2 (no implementada)

Registrar una ayuda **desde un compromiso de acta**: columna `compromiso_id` uuid nullable (índice, sin FK a `event_compromisos` por el mismo motivo de dueños) en `ayudas`, y un botón «Registrar como ayuda» en el seguimiento de compromisos que abre el formulario con `descripcion` = texto del compromiso, municipio = el del compromiso y `solicitante` = el responsable. `POST /ayudas` aceptaría `compromiso_id` (validando que el compromiso sea visible para el usuario) y el recurso lo devolvería para mostrar el enlace de vuelta. Nada de esto existe todavía.
