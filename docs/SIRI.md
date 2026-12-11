# Atajos de Siri

Frase de ejemplo: **"Oye Siri, nuevo préstamo"** → te pregunta nombre, monto e interés y lo registra.

En la app **Atajos** (iPhone) crea un atajo llamado *Nuevo préstamo*:

1. **Solicitar entrada** (Texto) → "¿A quién le prestas?"  → variable `Persona`
2. **Solicitar entrada** (Número) → "¿Cuánto?" → `Monto`
3. **Solicitar entrada** (Número) → "¿Interés mensual %?" → `Interes`
4. **Obtener contenido de URL**
   - URL: `https://TU-DOMINIO/cobro/api/index.php?r=loans`
   - Método: `POST`
   - Encabezados: `Authorization` = `Bearer TU_CLAVE_API` · `Content-Type` = `application/json`
   - Cuerpo (JSON): `persona` = Persona (Texto) · `monto` = Monto (Número) · `interes` = Interes (Número)
5. **Obtener valor de diccionario** → clave `texto`
6. **Decir** (o *Mostrar resultado*) → ese texto ("Creé a Carlos y registré un préstamo de $500.000…").

Para **consultar** ("Oye Siri, cuánto me debe alguien"): *Solicitar entrada* (nombre) → *Obtener contenido de URL* `GET …/api/index.php?r=query&name=<nombre>` con el mismo encabezado `Authorization` → *Obtener valor* `texto` → *Decir*.

Para **abonar**: `POST ?r=payments` con `persona` y `abono`.

> La clave de API queda guardada dentro del atajo en tu iPhone: no lo compartas. Si se pierde el teléfono, regenera la clave con `php bin/setup.php --force` (invalida la anterior).
