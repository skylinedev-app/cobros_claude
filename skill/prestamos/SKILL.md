---
name: prestamos
description: Use when the user asks to register, edit or query loans made to friends (e.g. "crea un préstamo a Juan", "cuánto me debe María", "registra un abono", "importa estos préstamos de WhatsApp", "resumen de cobros"). Talks to the user's own Cobro API (PHP + SQLite) with curl.
---

# Préstamos (Cobro)

Operas el sistema de préstamos de Julio por su API. Nunca imprimas ni guardes la clave de API en respuestas, memoria o archivos del repo.

## Configuración (una vez)
Lee `~/.claude/prestamos.env` (en Windows `C:\Users\<usuario>\.claude\prestamos.env`) con dos líneas:
```
PRESTAMOS_URL=https://TU-DOMINIO/cobro/api/index.php
PRESTAMOS_KEY=<clave generada por bin/setup.php>
```
Si el archivo no existe, dile al usuario que lo cree (no le pidas la clave por chat). Carga las variables en cada llamada sin mostrarlas.

Llamada base (Bash):
```
source ~/.claude/prestamos.env
curl -s -X POST "$PRESTAMOS_URL?r=loans" -H "Authorization: Bearer $PRESTAMOS_KEY" -H "Content-Type: application/json" -d '{"persona":"…","monto":…}'
```
Siempre usa `curl -s` y muestra al usuario el campo `texto` de la respuesta (viene redactado para leerse en voz alta) más lo que aporte el detalle.

## Qué hacer según lo que pida
| Pedido | Llamada |
|---|---|
| "Crea un préstamo a X de N" | `POST ?r=loans` `{persona, monto, interes?, fecha?, vence?, notas?, telefono?}` — **si X no existe se crea; si existe se reutiliza** |
| "¿Cuánto debe X?" / intereses | `GET ?r=query&name=X` → lee `texto` |
| "X abonó N" | `POST ?r=payments` `{persona, abono, fecha?, nota?}` (si tiene varios préstamos abiertos responde 409: pregunta cuál y usa `loan_id`) |
| Resumen general / vencidos | `GET ?r=summary` |
| Editar persona/préstamo | `PUT ?r=persons/ID` / `PUT ?r=loans/ID` (busca antes el ID con `query`) |
| Migrar de WhatsApp u otro sistema | Extrae los préstamos del texto, **muéstrale una tabla para confirmar**, luego `POST ?r=import` `{items:[…]}` con `ref` estable (ej. `wa-carlos-2025-11-01-500000`) para poder repetir sin duplicar |

## Reglas
- Montos en pesos enteros; interés = **% mensual por mes completo** (si el préstamo empezó, ya debe el mes entero); el interés impago pasa a capital el mes siguiente; un abono paga primero interés y, si el del mes ya está pagado, va a capital. Si el usuario no dice interés, el servidor aplica el interés por defecto (10% salvo que se cambie en `PUT ?r=settings`); **dilo en la respuesta**.
- Cuotas: por defecto 2 meses (`cuotas`, `periodicidad` semanal|quincenal|mensual; `cuotas:0` = sin plan). Dilo en la respuesta (el `texto` ya lo menciona).
- Fuente del dinero: `cuenta` (nombre/id) en préstamos y `account_id` en abonos. Recordatorios: `GET ?r=reminders&solo=atrasados` lista quién no abonó este mes y trae `mensaje` listo para WhatsApp; `POST ?r=reminders {person_id}` lo marca como recordado. Dinero propio: `GET ?r=finance`, `POST ?r=movements`.
- Agrega `"cid":"<id único>"` a los POST si puedes reintentar (no duplica).
- Si falta el monto o el nombre, pregunta solo eso. Fecha por defecto: hoy.
- Si `query` devuelve varias personas, pregunta cuál.
- Antes de **DELETE** (préstamo, abono, persona) pide confirmación explícita.
- Errores: muestra el campo `error` tal cual; 401 = clave mala o vencida (pide regenerar con `php bin/setup.php --force`).
- Para importar muchos datos en bloque, valida primero (el import es todo-o-nada y reporta `errores` por índice).
