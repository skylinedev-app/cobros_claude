# Finalizar web: auditoría (2026-12-30, v1.8.0)

✅ ya cumplía · 🔧 arreglado en esta pasada · ➖ no aplica · 👤 falta el usuario

## Legal
| # | Punto | Estado | Detalle |
|---|---|---|---|
| 1 | Política de datos | 🔧 👤 | `legal.php?p=privacidad`. Faltan los datos del responsable (`config.php` → `legal`). Es un borrador: conviene que lo revise un abogado |
| 2 | Términos | 🔧 👤 | `legal.php?p=terminos`, público, enlazado en el login y en Más |
| 3 | Precio total | ➖ | No hay pagos |
| 4 | Cookies | 🔧 | Solo la de sesión: aviso en el login. Las librerías de CDN están declaradas en la política |
| 5 | Consentimiento | 🔧 | Casilla desmarcada; guarda `spaces.terms_at` y `terms_version`. Quien ya tenía espacio acepta una vez al entrar |
| 6 | Eliminar cuenta | 🔧 | Más → Eliminar mi cuenta (pide contraseña). Borra la base del espacio y sus copias locales. Las copias enviadas a correo o Drive se borran a mano |
| 7 | Aviso de IA | ➖ | No hay bot en la app |
| 8 | Patrones oscuros | ✅ | |
| 9 | Baja de correos | ➖ | Solo correos de invitación y contraseña |
| 10 | Licencias | 🔧 | `docs/LICENCIAS_TERCEROS.md` |
| 11 | Responsable en el pie | 🔧 👤 | Pie del login y páginas legales; usa los mismos datos del punto 1 |
| 12 | RNBD (SIC) | ➖ | Si el responsable es persona natural. Revisar si pasa a ser empresa |
| 13 | Menores | 🔧 | Solo mayores de 18 |

## Seguridad
| # | Punto | Estado | Detalle |
|---|---|---|---|
| 1 | HTTPS y HSTS | 🔧 | El sitio ya redirige a HTTPS; HSTS de 180 días, solo por HTTPS |
| 2 | Cabeceras | 🔧 | Se agregaron `object-src 'none'`, `Permissions-Policy` y `Cross-Origin-Resource-Policy` |
| 3 | Cookie de sesión | ✅ | `src/Auth.php` |
| 4 | Archivos privados | ✅ 🔧 | En producción `.git`, `.env`, `config.php`, base y tests dan 403. Ahora también hay regla propia en `.htaccess` |
| 5 | Secretos y datos fuera del repo | 🔧 | `storage/spaces/` no estaba en `.gitignore`. Nunca se subió nada |
| 6 | CDN | 🔧 | Versión fija con `integrity` |
| 7 | Subida de archivos | ➖ | |

## Back
| # | Punto | Estado | Detalle |
|---|---|---|---|
| 1-6 | Permisos, validación, CSRF, contraseñas, errores, migraciones | ✅ | Migración v9 con copia previa |
| 7 | Auditoría | 🔧 | Tabla `audit`: administración, términos, claves por enlace, cuentas eliminadas y borrados. Se conserva un año. No tiene pantalla |
| 8 | Minimización | ✅ | |

## Front
| # | Punto | Estado | Detalle |
|---|---|---|---|
| 1, 4, 6, 12 | Jerarquía, portada, luz, identidad | ✅ | |
| 2 | Espaciado | 🔧 | `padding`, `margin` y `gap` en múltiplos de 4 u 8, con `--sp-*` |
| 3 | Tipografía | 🔧 | De 28 tamaños a 5 (`--fs-*`), más el texto de los ejes de la gráfica |
| 5 | Vidrio | 🔧 | Respaldo opaco con `@supports` |
| 7 | Contra clonación | 🔧 👤 | `LICENSE`, pie, `allowed_hosts` opcional en `config.php`. Sin minificar: no hay paso de compilación |
| 8 | Accesibilidad | 🔧 | Controles de las vistas a 44 px. No se midió el contraste con herramienta |
| 9 | Móvil | ✅ 🔧 | 8 vistas a 375, 1366 y 1920: sin desborde ni scroll anidado |
| 10 | Estados y 404 | 🔧 | `404.html` |
| 11 | Caché | ✅ 🔧 | El service worker ya no guarda otras páginas como si fueran la app |
