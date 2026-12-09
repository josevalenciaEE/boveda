# Bóveda de contraseñas

Gestor de contraseñas por producto (Zoom, banco, plataformas, etc.) con **cifrado de conocimiento cero**,
pensado para instalarse **una vez por empresa y dominio** en Hostinger (Business Web Hosting) y alineado
con la **Ley 21.719** de protección de datos personales (vigente desde el 1 de diciembre de 2026).

Este repositorio es una **capa** que se aplica sobre un proyecto Laravel recién creado.

## Qué incluye la Fase 1

| Área | Estado |
|---|---|
| Módulo de cifrado en el navegador (PBKDF2 + HKDF, AES-256-GCM, RSA-OAEP 3072) | ✅ |
| Estructura de datos: usuarios, llave de organización, registros, accesos compartidos, consentimientos, auditoría | ✅ |
| `php artisan empresa:configurar` (marca, datos legales, dominio, BD, correo, primer admin) | ✅ |
| `php artisan usuarios:invitar` | ✅ |
| Invitación por correo → contraseña maestra → clave de recuperación → Google Authenticator | ✅ |
| Inicio de sesión en dos pasos sin enviar la contraseña al servidor | ✅ |
| Recuperación por correo + 2FA + clave de recuperación; solicitud de recuperación asistida | ✅ |
| Correos: invitación, activación, nuevo dispositivo, bloqueo por intentos, recuperación, cambio de contraseña, aviso a admins | ✅ |
| Bloqueo por intentos, CSP estricta, sesiones cifradas, auditoría con plazo de conservación | ✅ |
| Página pública de política de tratamiento (art. 14 ter) | ✅ plantilla |
| Productos: crear, editar, buscar, ver/copiar contraseña, generador, comentarios | ✅ Fase 2 |
| Compartir productos (solo ver / ver y editar) y quitar acceso con rotación de llave | ✅ Fase 2 |
| Panel de usuarios: invitar (correo), editar, suspender/reactivar, reenviar invitación, eliminar | ✅ Fase 2 |
| Mi perfil: cambiar nombre y contraseña maestra, transferir la bóveda, eliminar la cuenta | ✅ |
| Auditoría (solo administradores): bitácora con filtros y CSV, estadísticas del servidor, seguridad con alertas e incidentes Ley 21.719 | ✅ |
| Barra lateral colapsable y diseño adaptado a móviles | ✅ |
| Subtareas (un nivel) con responsables, notas, adjuntos y avance en la tarea principal | ✅ |
| Calendario sin conexión: app instalable (PWA) para Android, dispositivos de confianza (30 días), sincronización automática con aviso "Realizado / Con errores" | ✅ |
| Asignar módulos por persona (Mis claves de aplicación, Calendario, Bases de datos, Usuarios, Auditoría; ampliable en `config/modulos.php`) | ✅ |
| Cuentas de prueba: `php artisan usuarios:prueba` | ✅ |
| Calendario: agenda personal compartible, tareas cifradas con responsables, estados y etiquetas de color, filtros, vistas mes/semana/día/lista, adjuntos cifrados (14 días), avisos por correo, invitación externa con aprobación, exportar CSV/TXT/PDF | ✅ |
| Bases de datos internas: listas cifradas, formulario con campos estándar y personalizados, pegar desde Excel, importar CSV/TXT/XLSX, exportar CSV/TXT/PDF, compartir | ✅ |
| Derechos del titular (Ley 21.719): buscar una persona en todas las bases (correo, RUT, teléfono o nombre), rectificar, suprimir o exportar en todas a la vez, solicitudes con folio y plazo legal, aviso al equipo, certificado PDF con anexo cifrado y lista de exclusión al importar | ✅ 1.2 |
| Mercado Público (ChileCompra): búsqueda de licitaciones, análisis de mercado (21 filtros, 4 secciones), alertas por correo, recordatorio de cierre, lenguaje natural con históricas, exportar Excel/PDF; se habilita por persona | ✅ 1.1 |
| Recuperación asistida en pantalla y entrega de custodia a otro administrador | Fase 3 |
| Derechos del titular en pantalla (exportar, eliminar cuenta), re-aceptación de política | Fase 4 |

## Instalación local

Requisitos: PHP 8.3+, Composer, Node 20+.

```bash
bash scripts/instalar-local.sh ../boveda-app
cd ../boveda-app
php artisan empresa:configurar      # elige entorno local, SQLite y correo "log"
php artisan serve
```

Con correo `log`, el enlace de activación se muestra en la consola y todos los correos quedan en
`storage/logs/laravel.log`.

**Windows (PowerShell):**

```powershell
cd C:\ruta\a\boveda
powershell -ExecutionPolicy Bypass -File scripts\instalar-local.ps1 ..\misaccesos
cd ..\misaccesos
php artisan empresa:configurar
php artisan serve
```

## Primer uso

1. `empresa:configurar` invita al administrador. Al activar su cuenta, el navegador crea la **llave de la
   organización** (recuperación asistida).
2. Recién entonces se puede invitar al resto:
   `php artisan usuarios:invitar ana@empresa.cl "Ana Pérez"` (agrega `--admin` para otro administrador).
3. Cada persona activa su cuenta desde el correo: contraseña maestra → guarda su clave de recuperación →
   escanea el QR con Google Authenticator.

## Tests

```bash
npm install -D jsdom fake-indexeddb   # una vez
node --test tests/js/*.test.mjs   # cifrado, páginas y bases de datos de extremo a extremo
php artisan test                  # cuentas, productos y panel de usuarios con material criptográfico real
```

`tests/Fixtures/crypto.json` contiene llaves reales generadas por el módulo del navegador; se regenera con
`node scripts/generar-fixture-cripto.mjs`.

## Cuentas de prueba

Con el administrador ya activado:

```bash
php artisan usuarios:prueba                 # 5 cuentas: prueba1@prueba.cl … prueba5@prueba.cl
php artisan usuarios:prueba --cantidad=3 --clave="Otra-Clave-2026!" --dominio=empresa.cl
php artisan usuarios:prueba --eliminar      # borra solo las cuentas de prueba y sus datos
```

Todas quedan activadas, con la misma contraseña maestra (por defecto `Prueba-Boveda-2026!`) y **el mismo
código de Google Authenticator** (una sola entrada en el teléfono; el comando muestra la clave y guarda un
QR en `storage/app/private/usuarios-prueba-2fa.svg`). Las llaves se generan con el mismo módulo de cifrado del
navegador, vía Node. En producción el comando exige `--force`.

## Módulos

Cada persona ve solo los módulos que un administrador le asigna en **Administración → Asignar módulos**.
Usuarios y Auditoría solo se pueden asignar a cuentas con rol Administrador. Quitar un módulo oculta la
sección y bloquea sus rutas (403), sin borrar datos. Para un módulo nuevo: agregarlo en `config/modulos.php`
y proteger sus rutas con `->middleware('modulo:<clave>')`.

### Ventas

Prospectos cifrados en la base "Leads" de cada vendedor, tablero por etapa, seguimientos al Calendario y
reasignación por supervisor o con la llave de la organización. Se activa por persona en *Asignar módulos*
(rol Vendedor o Supervisor) o con `php artisan ventas:configurar`, que también fija monedas y países. Los campos
propios de la ficha se editan en `config/ventas.php → campos`. Detalle en `DESPLIEGUE.md → 11` y `SEGURIDAD.md`.

### Cotizaciones y reportes

Catálogo de productos con precio por moneda, cotizaciones desde la ficha con aprobación sobre un descuento, PDF con el
diseño de la empresa y reportes del embudo. Configuración del emisor en `.env` (`VENTAS_COT_*`). Ver `DESPLIEGUE.md → 13`.

### Buzón de prospectos

Formulario de contacto para pegar en WordPress u otros sitios (`<iframe>`); cifra en el navegador del visitante y
entrega a *Ventas → Bandeja de entrada* para que un supervisor asigne. Sitios: `php artisan buzon:sitios`.
Ver `DESPLIEGUE.md → 12`. El asistente de **Ayuda** y su administración (*ChatBot*) están en `DESPLIEGUE.md → 16`. Los seguimientos automáticos por correo al cliente están en `DESPLIEGUE.md → 15`. Para formularios propios de WordPress (WPForms) está el plugin de
`integraciones/wordpress/boveda-buzon` (paso 12.7).

## Nueva empresa / nuevo dominio

Mismo código, otra carpeta y otra base de datos, y `php artisan empresa:configurar`. Ver `DESPLIEGUE.md`.

## Documentos

- `SEGURIDAD.md` — diseño criptográfico, qué ve el administrador, amenazas cubiertas y no cubiertas, Ley 21.719.
- `DESPLIEGUE.md` — paso a paso en Hostinger.
