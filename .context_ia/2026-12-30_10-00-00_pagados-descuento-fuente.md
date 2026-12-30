# Pagados plegados, saldar con descuento y detalle de fuente (v1.7.0)
- Fecha: 2026-12-30 · Opus 5.5 · J:\www\cobro_claude · implementación
## 1. Consulta del usuario
"los créditos que ya están cerrados… aparezcan en la parte de abajo y más… minimizados"; "hacer un descuento… debe 150 y al final se quieren recibir solo 120,000 y ahí va a quedar saldado"; "La fuente… cuando la toque debería aparecerme… todos los movimientos que tiene ella asociados… debería editarla". Luego: "al terminar con eso aplica /finalizar-web".
## 2. Contexto previo
Ver ESTADO.md (9ª tanda, v1.6.0). Movimientos por cuenta ya existían en `GET movements?account_id=&month=all`.
## 3. Decisiones
- Descuento = fila en `payments` con `kind='descuento'` (migración v8) → recalcula igual que un abono, pero no entra a cuentas ni a "cobrado". Alternativa descartada: columna discount en el abono (complica borrar y el historial).
- El descuento se calcula a la fecha del pago (`summarize(..., $date)`), así no siguen corriendo intereses después.
- Pagados en `<details>` al final; detalle de cuenta como ruta propia `#/cuenta/<id>` (funciona offline con la caché de GET).
- `numify()` en `api()`: en Laragon/Apache el PHP devuelve ids como texto y las comparaciones `===` fallaban (el formulario de abono no encontraba el préstamo).
## 4. Qué se hizo
src/Db.php (v8), Repo::addPayment(kind), Calculator (descontado, log/historial con descuento), Api payments `saldar`, summary/stats sin descuentos, Ledger (recordatorios, historyText); assets/app.js (pay, abonosTl, closedCard, drawPerson, mvItem, accountView, refreshMoney, numify, rutas), app.css; tests/run.php (+9); README, ESTADO. Commit f4673f4 (push por ssh.github.com:443; el puerto 22 daba timeout).
## 5. Respuesta
Resumen de los tres cambios y el aviso del git pull.
## 6. Verificación
186 pruebas OK. Navegador 375×812 con copia aislada J:/www/cobro_e2e (datos sintéticos): pagados plegados con descuento en ámbar, casilla saldar con cálculo en vivo y texto "le descontaste…", detalle de TC con avance/comisión/préstamo/abono y edición. NO verificado en el hosting real.
## 7. Pendientes
git pull en el servidor (migra a v8 sola, con copia .pre-v8.bak).
## 8. Próximo paso
Aplicar /finalizar-web.
