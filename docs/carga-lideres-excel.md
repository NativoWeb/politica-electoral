# Carga de líderes desde Excel: `lideres:importar-excel`

Carga el «Equipo base» de líderes de UN municipio (primera entrega: Girón, 2026-12) en la tabla `lideres`. Es siempre un
**ensayo** salvo que se pase `--aplicar`. Reglas decididas por Marly: llenar solo vacíos, todo al Centro Democrático,
nada de lo inactivo se reactiva solo, nada se crea sin cédula.

## Uso

```bash
# 1) Ensayo (no escribe nada) y reporte para revisar. El .xlsx lleva datos personales: bórralo al terminar.
php artisan lideres:importar-excel "ruta/Equipo base.xlsx" --revisar="C:/ruta/fuera/del/repo/revision.xlsx"
# 2) Resolver filas dudosas (opcional): CSV fila,decision  (crear | vincular:<id de la ficha> | omitir)
php artisan lideres:importar-excel "ruta/Equipo base.xlsx" --decisiones=decisiones.csv --revisar=...
# 3) Aplicar (exige escribir --grupo a propósito)
php artisan lideres:importar-excel "ruta/Equipo base.xlsx" --aplicar --grupo=centro-democratico
# 4) Deshacer una carga por su marca (sin --aplicar solo cuenta)
php artisan lideres:importar-excel --revertir=lideres-excel-AAAAMMDD-HHMMSS-xxxx --grupo=centro-democratico --aplicar
```

Opciones: `--municipio=Girón` (por nombre sin tildes; aborta si no existe o es ambiguo), `--grupo` (slug o id; por defecto
`centro-democratico`), `--hoja` (por defecto la primera), `--ensayo` (explícito; es el modo por defecto).
La consola solo imprime **conteos**. `--revisar` solo se escribe en la ruta dada y nunca dentro del repositorio ni de `public/`.

## Columnas del Excel

Fila de encabezados = la primera que tenga `NOMBRE` y `CEDULA` (tolera tildes y espacios). Se leen `CELULAR`, `DIRECCIÓN`,
`BARRIO`, `FECHA DE CUMPLEAÑOS` y `PROFESIÓN/ACTIVIDAD...` (cualquier texto que empiece por PROFESIÓN). Las filas sin datos
(solo el número) se ignoran.

## Reglas

| Tema | Regla |
|------|-------|
| Coincidencia | 1.º por cédula normalizada exacta dentro del grupo. Sin cédula válida, o cédula que no está: por **nombre exacto** (sin tildes ni mayúsculas) dentro del municipio. Una coincidencia **solo por nombre nunca se aplica sola**: va a «Revisar». Cédula en varias fichas, o cédula igual con nombre muy distinto (menos de 2 palabras en común y parecido < 0,5): «Revisar». |
| Ya existe | Solo llena campos **vacíos** (celular, dirección, barrio, cumpleaños, profesión), agrega `Líder` a `lideres.cargo` (lista por comas, sin duplicar; cuenta cualquier cargo con la palabra «líder») y completa el municipio si falta. Un dato distinto del Excel no cambia nada: queda como nota informativa en «Revisar». |
| Inactiva / fallecida | No se escribe nada de esa fila: «Revisar» con el motivo. |
| No existe | Se crea: cargo `Líder`, `tipo = directorio`, municipio del archivo, activa, del grupo. **Sin cédula válida no se crea.** |
| Celular | Debe quedar `^3\d{9}$` (se aceptan espacios, guiones y prefijo 57). Si no, no se guarda, la persona se crea igual y la fila queda en «Revisar». Varios números: se usa el primero. |
| Cumpleaños | Acepta fecha de Excel y texto `dd/mm/aaaa`. Se descarta (vacío + nota) si no tiene año, es «-», no es fecha, tiene año ≥ 2020 (parece fecha de captura) o < 1920, o la persona tendría menos de 14 años. Umbrales en `config/lideres_excel.php`. |
| Nombre | Se recorta y colapsa; todo en mayúsculas o todo en minúsculas pasa a «Nombre Propio» (de/del/la en minúscula). Si no, se conserva. |
| Barrio | Si hay catálogo `barrios` del municipio y el texto normalizado (`BarrioNormalizer`) coincide exacto, se usa el nombre del catálogo. Si no, el texto en formato «Nombre Propio». No se asigna comuna ni zona. |
| Duplicados en el archivo | La 2.ª fila con la misma cédula va a «Revisar». |

## Decisiones (`--decisiones`)

CSV con `fila,decision` (la fila es la del Excel). `omitir` siempre vale. `vincular:<id>` aplica la regla «ya existe» a esa
ficha (inactiva o con otra cédula no se permite; si la ficha no tiene cédula y la fila sí, se la llena). `crear` solo vale para
las filas con cédula cuyo único problema es que el nombre ya existe. Cualquier decisión inválida aborta **antes** de escribir.

## Escritura, auditoría y reversa

- Una transacción por lote (`config('lideres_excel.lote')`, 500); una falla deshace el lote y el comando termina con error.
  Con la fila bloqueada se vuelve a mirar el estado (cambió, se desactivó, cédula ya usada: se cuenta y se salta).
- Auditoría por ficha (`audit_logs.action = LIDERES_EXCEL`, `entity_type = votante`): `marca`, `creada`, **nombres** de los campos
  tocados y el cargo/municipio previos. Sin valores personales. No se notifica ni se envía WhatsApp; no se tocan otras tablas.
- Las fichas creadas llevan `origen = excel_lideres` y `origen_meta.lideres_excel.marca`.
- **Reversa** (`--revertir=<marca>`): borra las creadas solo si siguen intactas (sin guardar desde la carga, sin referencias) y
  devuelve a vacío lo llenado solo si nadie guardó la ficha después. Lo demás se cuenta como «conservada».
- Idempotente: la 2.ª corrida no escribe ni audita nada.

## Pruebas

`tests/Feature/LideresImportarExcelTest.php` (SQLite, Excel sintético) y, opt-in, `LideresImportarExcelPostgresTest`
(`RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=LideresImportarExcelPostgresTest`).

## Fuera de alcance / pendiente

- No consulta `persons` (candidatos): una persona que fue candidata y es líder se crea como ficha de `lideres`, como en las otras cargas.
- No marca `autoriza_datos` ni asigna comuna (`AsignarComunas` aparte). No importa correos, redes ni referidos.
