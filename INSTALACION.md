# Instalar la Bóveda en Hostinger, desde cero

Guía para instalar la Bóveda para **una empresa nueva** en un plan de **Hostinger** (Business Web Hosting o superior,
o Cloud). No hace falta saber programar. Escribirás algunos comandos, todos copiados de esta guía.

**Tiempo estimado:** 1 a 2 horas (más la espera de DNS y SSL si el dominio es nuevo).

> **Contenido del paquete**
>
> | Archivo o carpeta | Qué es |
> |---|---|
> | `INSTALACION.md` / `INSTALACION.html` | Esta guía (la versión `.html` se abre con doble clic en el navegador) |
> | `boveda/` | La aplicación, con la interfaz ya compilada y el instalador `scripts/instalar-servidor.sh` |
> | `wordpress/boveda-buzon-wordpress.zip` | Plugin de WordPress para conectar formularios WPForms (paso 14) |
> | `boveda/DESPLIEGUE.md` | Referencia detallada (configuración avanzada, actualizaciones, problemas) |
> | `boveda/SEGURIDAD.md` | Cómo protege los datos la Bóveda (para el encargado de datos o un auditor) |

---

## Índice

0. [Antes de empezar](#0-antes-de-empezar)
1. [Entrar a Hostinger y protegerlo](#1-entrar-a-hostinger-y-protegerlo)
2. [Dominio o subdominio con SSL](#2-dominio-o-subdominio-con-ssl)
3. [PHP 8.3 y sus extensiones](#3-php-83-y-sus-extensiones)
4. [Base de datos](#4-base-de-datos)
5. [Cuenta de correo para los envíos](#5-cuenta-de-correo-para-los-envios)
6. [Acceso SSH desde tu computador](#6-acceso-ssh-desde-tu-computador)
7. [Subir el paquete y ejecutar el instalador](#7-subir-el-paquete-y-ejecutar-el-instalador)
8. [Tareas programadas (cron)](#8-tareas-programadas-cron)
9. [Mercado Público (opcional)](#9-mercado-publico-opcional)
10. [Activar la cuenta del administrador](#10-activar-la-cuenta-del-administrador)
11. [Verificación de seguridad](#11-verificacion-de-seguridad)
12. [Crear los perfiles de las personas](#12-crear-los-perfiles-de-las-personas)
13. [Ventas, cotizaciones y fichas técnicas](#13-ventas-cotizaciones-y-fichas-tecnicas)
14. [Formularios de los sitios web (buzón y WordPress)](#14-formularios-de-los-sitios-web-buzon-y-wordpress)
15. [Seguimientos automáticos y Ayuda](#15-seguimientos-automaticos-y-ayuda)
16. [Logo y colores](#16-logo-y-colores)
17. [Respaldos, mantenimiento y actualizaciones](#17-respaldos-mantenimiento-y-actualizaciones)
18. [Problemas frecuentes](#18-problemas-frecuentes)
19. [Lista final](#19-lista-final)

---

## 0. Antes de empezar

### Lo que necesitas

- [ ] Acceso a **hPanel** (el panel de Hostinger) del plan donde se instalará.
- [ ] Un **dominio** de la empresa (por ejemplo `empresa.cl`) y decidir la dirección de la bóveda. Lo recomendado es
      un **subdominio**: `boveda.empresa.cl`.
- [ ] Una **cuenta de correo** desde la cual la bóveda enviará invitaciones y avisos (paso 5).
- [ ] Un **computador** con Windows 10/11, macOS o Linux. No se instala nada: se usa la terminal que ya trae.
- [ ] Un **teléfono** con **Google Authenticator** (o Microsoft Authenticator, Authy) para el administrador.
- [ ] Los **datos legales** de la empresa: razón social, RUT, representante legal, encargado/a de datos personales,
      domicilio y un correo para que las personas ejerzan sus derechos (Ley 21.719).
- [ ] Un **lugar seguro para guardar secretos**, por ejemplo un gestor de contraseñas de la gerencia. Ahí guardarás
      la contraseña de la base de datos, la del correo y la `APP_KEY`.

### Reglas que no se rompen

1. El **código va fuera de `public_html`**. Así nadie puede descargarlo desde internet; el instalador lo hace solo.
2. **Nunca** envíes por chat ni por correo contraseñas, la `APP_KEY` ni la llave SSH privada.
3. **No cambies los registros MX** del dominio (los del correo de la empresa) ni toques otros sitios del plan.
4. Antes de empezar, haz un **respaldo** si el plan ya tiene otros sitios: hPanel → *Archivos* → *Copias de seguridad*.

### Cómo leer los comandos

Los comandos aparecen en recuadros grises. Cópialos **una línea a la vez**, pégalos en la terminal y presiona
**Enter**. Las palabras en MAYÚSCULAS son **marcadores** que debes reemplazar:

| Marcador | Qué es | Ejemplo |
|---|---|---|
| `USUARIO` | Usuario SSH del plan (paso 6) | `u123456789` |
| `IP` | IP del servidor (paso 6) | `147.93.10.20` |
| `DOMINIO` | Dirección de la bóveda | `boveda.empresa.cl` |

- Si la línea de la terminal empieza con `PS C:\…>` o `tu-mac:~ tú$`, estás en **tu computador**.
- Si empieza con `[u123456789@servidor ~]$`, estás **conectado al servidor** (SSH).

> **hPanel cambia de nombres y menús con el tiempo.** Si no encuentras una opción, usa el **buscador** de la parte
> superior de hPanel (por ejemplo, escribe "SSH" o "Cron").

---

## 1. Entrar a Hostinger y protegerlo

1. Entra a [hpanel.hostinger.com](https://hpanel.hostinger.com).
2. Activa la **verificación en dos pasos** de la cuenta Hostinger: clic en tu perfil (arriba a la derecha) →
   *Seguridad* → *Autenticación de dos factores*.
3. En *Sitios web*, ubica el sitio principal del plan y presiona **Administrar**. Casi todo lo que sigue se hace
   desde ese panel.
4. En *Seguridad* → **Escáner de malware**, comprueba que esté activo.

## 2. Dominio o subdominio con SSL

Elige **una** de estas situaciones:

### A. El dominio de la empresa ya está en este plan de Hostinger (lo más común)

Crea un subdominio:

1. hPanel → *Sitios web* → **Administrar** (el sitio de `empresa.cl`) → *Dominios* → **Subdominios**.
2. En *Crear un nuevo subdominio* escribe `boveda` y presiona **Crear**.
3. Hostinger crea la carpeta `domains/empresa.cl/public_html/boveda`. El instalador la encontrará sola.

### B. El dominio está en otro proveedor (NIC Chile, GoDaddy, Cloudflare…)

1. Agrega primero el dominio al plan: hPanel → *Sitios web* → **Agregar sitio web** → *Usar un dominio existente*.
   Hostinger muestra las instrucciones de DNS.
2. Lo más simple es **no cambiar los nameservers** (así el correo y el sitio actual siguen igual) y crear **un solo
   registro DNS** en el proveedor actual:
   - Tipo **A**, nombre **`boveda`**, valor: la **IP del sitio** que muestra hPanel (*Detalles del plan* o
     *Información del sitio*), TTL 3600.
   - No toques los registros **MX** ni los demás.
3. En hPanel crea el subdominio `boveda` como en A.
4. La propagación del DNS demora de minutos a unas horas. Compruébala abriendo `http://boveda.empresa.cl`: debe
   aparecer una página de Hostinger (o un error 403), no "no se puede encontrar el sitio".

### Certificado SSL (candado https)

1. hPanel → *Seguridad* → **SSL**.
2. Busca `boveda.empresa.cl` en la lista. Si dice **Activo**, listo. Si no, presiona **Instalar SSL** y elige el
   certificado gratuito (Let's Encrypt / SSL de por vida).
3. Puede tardar hasta 30 minutos (más si el DNS es nuevo). Comprueba que `https://boveda.empresa.cl` abra **con
   candado** y sin advertencias.

> No actives "Forzar HTTPS" en hPanel para este subdominio. La bóveda ya lo fuerza con su `.htaccess`, y tenerlo
> doble no causa daño, pero tampoco hace falta.

## 3. PHP 8.3 y sus extensiones

1. hPanel → *Avanzado* → **Configuración de PHP** → pestaña *Versión de PHP*: elige **8.3** y guarda.
   - **Importante:** un subdominio usa la versión de PHP del **sitio principal**. Si el principal tiene WordPress,
     revisa después que siga funcionando (portada y `/wp-admin`). WordPress actual funciona con PHP 8.3.
   - Espera 2 minutos y vuelve a abrir la página para confirmar que quedó en 8.3.
2. Pestaña **Extensiones de PHP**: marca (las que no estén marcadas) `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`,
   `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql` (o `nd_pdo_mysql`), `sodium`, `tokenizer`, `xml`, `zip`.
   Guarda.
3. Pestaña **Opciones de PHP**: `upload_max_filesize` = **16M** o más y `post_max_size` = **20M** o más. Guarda.

El instalador revisa todo esto y te avisa si falta algo.

## 4. Base de datos

1. hPanel → *Bases de datos* → **Administración** (Bases de datos MySQL).
2. En *Crear una nueva base de datos MySQL*:
   - **Nombre de la base:** `boveda` (Hostinger antepone tu usuario: queda `u123456789_boveda`).
   - **Usuario:** `boveda` (queda `u123456789_boveda`).
   - **Contraseña:** usa el generador de hPanel y **guárdala en tu gestor de contraseñas**.
3. Presiona **Crear**. Anota el **nombre completo** de la base y del usuario, tal como aparecen en la lista.

El servidor de la base es `localhost` y el puerto `3306`.

## 5. Cuenta de correo para los envíos

La bóveda envía invitaciones, avisos de seguridad, resúmenes diarios y, si se activan, correos a clientes. Necesita
**una** cuenta que pueda enviar por SMTP. Elige según **dónde está hoy el correo de la empresa**. Para saberlo,
pregúntale a quien administra los correos, o mira en hPanel → *Dominios* → *Editor de zona DNS*: los registros
**MX** dicen dónde está (Hostinger, Google, Microsoft).

### Opción A. El correo de la empresa está en Hostinger (o la empresa no tiene correo)

1. hPanel → **Correos electrónicos** → elige el dominio → *Cuentas de correo* → **Crear cuenta de correo**.
2. Nombre: `no-responder@empresa.cl` (o `boveda@empresa.cl`). Genera una contraseña y **guárdala**.
3. Datos para la bóveda (paso 7):

   | Dato | Valor |
   |---|---|
   | Servidor SMTP | `smtp.hostinger.com` |
   | Puerto | `465` |
   | Usuario | `no-responder@empresa.cl` (la dirección completa) |
   | Contraseña | la de esa cuenta |
   | Remitente | la misma dirección |

4. En *Correos electrónicos* → *Configuración DNS* (o *Autenticación de correo*), comprueba que **SPF, DKIM y DMARC**
   estén en verde. Si el DNS está en Hostinger se configuran solos; si está en otro proveedor, copia ahí los
   registros que indica hPanel. Sin eso, los correos pueden caer en spam.

### Opción B. El correo de la empresa está en Google Workspace o Gmail

No crees cuentas en Hostinger ni toques los MX.

1. Usa (o crea) una cuenta de Google para los envíos, por ejemplo `servicios@empresa.cl`.
2. En esa cuenta activa la **verificación en dos pasos**: [myaccount.google.com](https://myaccount.google.com) →
   *Seguridad*.
3. Crea una **contraseña de aplicación**: [myaccount.google.com/apppasswords](https://myaccount.google.com/apppasswords)
   → nombre "Bóveda" → **Crear**. Copia los 16 caracteres **sin espacios** y guárdalos.
4. Datos para la bóveda:

   | Dato | Valor |
   |---|---|
   | Servidor SMTP | `smtp.gmail.com` |
   | Puerto | `587` |
   | Usuario | la dirección completa de esa cuenta |
   | Contraseña | la contraseña de aplicación (16 caracteres) |
   | Remitente | **la misma dirección** (Gmail rechaza otras) |

   Gmail permite unos 500 correos al día; para una empresa pequeña sobra.

### Opción C. El correo está en Microsoft 365

Servidor `smtp.office365.com`, puerto `587`, usuario y contraseña de una cuenta con **SMTP autenticado** habilitado
(lo activa el administrador de Microsoft 365). Remitente: la misma dirección.

## 6. Acceso SSH desde tu computador

SSH es una conexión segura a la consola del servidor. Se usa una **llave** en vez de contraseña.

### 6.1 Activar SSH y anotar los datos

hPanel → *Avanzado* → **Acceso SSH** → **Activar**. Anota:
- **IP** (por ejemplo `147.93.10.20`),
- **Puerto** (Hostinger usa `65002`),
- **Usuario** (por ejemplo `u123456789`).

### 6.2 Crear tu llave (en tu computador, una sola vez)

Abre la terminal:
- **Windows:** menú Inicio → escribe **PowerShell** → abrir.
- **macOS:** Aplicaciones → Utilidades → **Terminal**.

Escribe:
```
ssh-keygen -t ed25519 -C "boveda"
```
Presiona **Enter** tres veces: acepta la ubicación y, si quieres, deja la frase vacía o escribe una. Luego muestra
la llave **pública** (la que termina en `.pub`; esa sí se puede compartir):

Windows:
```
Get-Content $HOME\.ssh\id_ed25519.pub
```
macOS / Linux:
```
cat ~/.ssh/id_ed25519.pub
```
Copia la línea completa (empieza con `ssh-ed25519`).

> El archivo **sin** `.pub` es tu llave **privada**: nunca sale de tu computador.

### 6.3 Agregar la llave en hPanel y conectarte

1. hPanel → *Acceso SSH* → **Agregar llave SSH** → pega la línea → guardar.
2. En la terminal (cambia USUARIO e IP):
   ```
   ssh -p 65002 USUARIO@IP
   ```
3. La primera vez pregunta *"Are you sure you want to continue connecting?"*: escribe `yes` y Enter.
4. Si ves `[u123456789@… ~]$`, estás dentro del servidor. Para salir: `exit`.

## 7. Subir el paquete y ejecutar el instalador

### 7.1 Subir el paquete (desde tu computador)

Abre **otra** terminal en tu computador (no la conectada al servidor). Ve a la carpeta donde está el zip y súbelo.
Windows, si está en *Descargas*:
```
cd $HOME\Downloads
```
```
scp -P 65002 boveda-instalador-v1.9.1.zip USUARIO@IP:~/
```
(Cambia el nombre si tu zip tiene otra versión.) Se sube a tu carpeta personal del servidor, **no** a `public_html`.

### 7.2 Descomprimir y ejecutar (en el servidor)

En la terminal conectada por SSH:
```
cd ~ && unzip -q boveda-instalador-v1.9.1.zip -d boveda-instalador
```
```
bash ~/boveda-instalador/boveda/scripts/instalar-servidor.sh
```

El instalador:

1. **Revisa el servidor** (PHP 8.3, extensiones, Composer). Si falta algo, te dice qué activar en hPanel. Hazlo y
   vuelve a ejecutar la misma línea.
2. **Pregunta dos cosas:**
   - *Carpeta del proyecto:* presiona **Enter** para aceptar `~/boveda-app`.
   - *Dominio:* escribe `boveda.empresa.cl`. Luego propone la **carpeta pública**
     (`/home/u123456789/domains/empresa.cl/public_html/boveda`): presiona **Enter** si es correcta.
3. **Instala** (2 a 5 minutos). Verás mucho texto de Composer: es normal.
4. **Abre el asistente de configuración de la empresa.** Responde así:

| Pregunta | Qué responder |
|---|---|
| Nombre de la empresa, RUT, representante legal | Datos reales |
| Encargado/a de datos, domicilio | Datos reales |
| Correo para ejercer derechos | Un correo que la empresa revise |
| Ubicación de los servidores | La del plan: el nombre del servidor lo indica (`us-bos-…` = *Estados Unidos (Boston, Hostinger)*; `br-…` = Brasil, `nl-…` = Países Bajos) |
| Color de marca / logo | `#RRGGBB` (por ejemplo `#1f5fbf`) / deja el logo **vacío** por ahora (paso 16) |
| Entorno | **Producción (Hostinger)** |
| URL completa | `https://boveda.empresa.cl` |
| Ruta absoluta de public_html | La que mostró el instalador (cópiala de la pantalla) |
| Motor / Host / Puerto | **MySQL** / `localhost` / `3306` |
| Base de datos / Usuario / Contraseña | Los del paso 4 (la contraseña no se ve al escribir: es normal) |
| Envío de correos | **SMTP**, con los datos del paso 5 |
| ¿Crear o actualizar las tablas? | **Sí** |
| Administrador | Nombre y correo de quien activará la primera cuenta (paso 10) |

5. Al final, muestra las **tareas programadas** que debes crear (paso 8) con tus rutas reales. **Déjalas a la vista**
   o cópialas a un documento.

Si la instalación se corta (por ejemplo, se cierra la conexión), borra la carpeta a medias y repite 7.2:
```
rm -rf ~/boveda-app
```

### 7.3 Guardar la APP_KEY (muy importante)

La `APP_KEY` cifra los correos guardados y los secretos de Google Authenticator. **Sin ella no se recupera la
bóveda** si hay que reinstalar. Muéstrala y cópiala a tu gestor de contraseñas:
```
grep APP_KEY ~/boveda-app/.env
```
No la envíes por chat ni correo.

## 8. Tareas programadas (cron)

Las tareas programadas hacen el trabajo de fondo: enviar correos, limpiar datos vencidos, resúmenes diarios y
seguimientos. **Sin la primera, no sale ningún correo.**

### 8.1 Cómo crear cada una

1. hPanel → *Avanzado* → **Cron Jobs**.
2. Tipo: **Personalizado** (o "Comando PHP personalizado").
3. Pega el **comando** de la tabla y completa **Minuto** y **Hora** según la tabla. Día, Mes y Día de la semana: `*`.
4. **Guardar.** Repite con cada fila.

Usa la ruta de PHP que mostró el instalador (normalmente `/opt/alt/php83/usr/bin/php`) y la carpeta del proyecto
(`/home/USUARIO/boveda-app`). En los ejemplos:

| Tarea | Minuto | Hora | Comando |
|---|---|---|---|
| **Cola de correos** (obligatoria) | `*` | `*` | `/opt/alt/php83/usr/bin/php /home/USUARIO/boveda-app/artisan queue:work --stop-when-empty --max-time=50` |
| Limpieza diaria (03:15) | `15` | `6` | `/opt/alt/php83/usr/bin/php /home/USUARIO/boveda-app/artisan boveda:podar` |
| Resúmenes de la mañana (07:30) | `30` | `10` | `/opt/alt/php83/usr/bin/php /home/USUARIO/boveda-app/artisan boveda:resumen-calendario` |
| Seguimientos a clientes (Ventas) | `*/30` | `*` | `/opt/alt/php83/usr/bin/php /home/USUARIO/boveda-app/artisan ventas:seguimientos` |

### 8.2 Las horas están en UTC

El reloj del servidor usa **UTC**. La tabla está calculada para **Chile en horario de verano** (UTC−3, de
septiembre a abril). Regla: **hora en la tabla = hora local deseada + diferencia con UTC**.

| País / época | Diferencia | Limpieza 03:15 | Resúmenes 07:30 |
|---|---|---|---|
| Chile, verano (sep–abr) | +3 | Hora `6` | Hora `10` |
| Chile, invierno (abr–sep) | +4 | Hora `7` | Hora `11` |
| Perú, Colombia, Ecuador | +5 | Hora `8` | Hora `12` |
| México (centro) | +6 | Hora `9` | Hora `13` |
| Puerto Rico | +4 | Hora `7` | Hora `11` |

- Cuando Chile cambia de horario, **ajusta la hora** de las dos tareas con hora fija (o acepta que lleguen una hora
  antes o después).
- Si la empresa no está en Chile, cambia también la zona horaria de la bóveda (ver *Cambiar un ajuste del .env* en el
  paso 13.2), por ejemplo: `php artisan boveda:env BOVEDA_ZONA_HORARIA America/Lima`.

### 8.3 Revisar después de guardar

hPanel a veces reescribe los minutos (por ejemplo `30` como `0,30`). Revisa la lista: **solo la cola de correos**
puede quedar como `* * * * *`. Las demás se protegen solas contra ejecuciones repetidas.

Dos minutos después, comprueba en el servidor que la cola funciona:
```
cd ~/boveda-app && php artisan queue:failed
```
Debe decir *No failed jobs found*.

## 9. Mercado Público (opcional)

Solo para empresas que venden al Estado de Chile y usarán la búsqueda de licitaciones.

1. Solicita un **ticket de la API** de ChileCompra (en el sitio de Mercado Público, sección de desarrolladores/API).
   El ticket es propio de esta instalación.
2. Guárdalo en el servidor **sin mostrarlo**. Cuando pregunte el valor, pega el ticket y presiona Enter (no se ve
   al pegarlo: es normal):
   ```
   cd ~/boveda-app && php artisan boveda:env CHILECOMPRA_TICKET --secreto
   ```
3. Agrega estas tareas programadas (horas para Chile en verano):

   | Tarea | Minuto | Hora | Comando (`…/artisan` = `/opt/alt/php83/usr/bin/php /home/USUARIO/boveda-app/artisan`) |
   |---|---|---|---|
   | Sincronizar el día (23:30) | `30` | `2` | `…/artisan mercado:sincronizar` |
   | Alertas (08:30) | `30` | `11` | `…/artisan mercado:alertas` |
   | Recordatorios de cierre (09:00) | `0` | `12` | `…/artisan mercado:recordatorios` |
   | Históricos | `*/30` | `*` | `…/artisan mercado:historicos` |

4. Para tener datos desde el primer día, sigue `boveda/DESPLIEGUE.md` → *10. Mercado Público: primeros datos*.

## 10. Activar la cuenta del administrador

1. Al administrador le llega el correo **"Activa tu cuenta"**. Si no llega en 5 minutos, revisa spam y el paso 8
   (cola de correos). El instalador también mostró el enlace en pantalla: es de **un solo uso** y no se comparte.
2. Al abrir el enlace:
   1. Crea la **contraseña maestra** (mínimo 12 caracteres; mejor una frase larga). **No se puede recuperar** sin la
      clave de recuperación: no la olvides.
   2. Acepta la política de datos personales.
   3. **Guarda la clave de recuperación** (descárgala o imprímela y guárdala fuera del computador).
   4. Escanea el **código QR** con Google Authenticator y escribe el código de 6 dígitos.
3. Este primer administrador queda como **custodio de la llave de la organización**: la que permite recuperar
   prospectos de Ventas de alguien que se fue. Por eso es importante que exista un **segundo administrador** (paso 12).
4. Revisa `https://boveda.empresa.cl/privacidad`: debe mostrar los datos reales de la empresa. Pide al asesor legal
   que la revise.

## 11. Verificación de seguridad

En el servidor (cambia DOMINIO):
```
D=https://DOMINIO; for u in /.env /.htaccess /build/manifest.json /login; do printf "%-22s " $u; curl -s -o /dev/null -w "%{http_code}\n" $D$u; done
```
Resultado esperado:
- `/.env` y `/.htaccess` → **403** o **404** (nunca 200).
- `/build/manifest.json` y `/login` → **200**.

```
curl -sI http://DOMINIO/login | grep -i location
```
Debe redirigir a `https://DOMINIO/login`.

```
cd ~/boveda-app && grep -E "^(APP_ENV|APP_DEBUG|SESSION_SECURE_COOKIE)=" .env && ls -l .env
```
Debe decir `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, y el `.env` debe empezar con
`-rw-------`.

## 12. Crear los perfiles de las personas

### 12.1 Los perfiles que existen

| Perfil | Qué puede hacer | Cómo se asigna |
|---|---|---|
| **Usuario** | Usa los módulos que se le asignen: Mis claves, Calendario, Bases de datos, Mercado Público, Ventas | Al invitarlo |
| **Administrador** | Además: invitar, editar y suspender usuarios, asignar módulos, Auditoría, ChatBot | Casilla *Administrador* |
| **Vendedor** (en Ventas) | Sus propios prospectos, cotizaciones y seguimientos | *Asignar módulos* → Ventas → rol |
| **Supervisor** (en Ventas) | Todo el equipo: reasignar, aprobar descuentos, catálogo, bandeja de los sitios web, plantillas de correo | *Asignar módulos* → Ventas → rol |
| **Custodio de la llave** | Recuperar prospectos de quien se fue (Ventas → Llave de la organización) | El primer administrador |

Una persona puede tener varios: por ejemplo, administradora y supervisora de Ventas.

### 12.2 Invitar a una persona

1. Entra a la bóveda como administrador → menú **Usuarios** → **Invitar usuario**.
2. Nombre completo y correo. Marca **Administrador** solo si corresponde.
3. **Enviar invitación.** Le llega un correo y activa su cuenta igual que en el paso 10.
4. Si no le llega: en *Usuarios*, botón **Reenviar invitación** (y que revise spam).

### 12.3 Asignar módulos y roles

1. Menú **Asignar módulos**.
2. Marca, para cada persona, los módulos que usará. Si marcas **Ventas**, elige **Vendedor** o **Supervisor**.
3. **Guardar cambios.** Se aplica en la siguiente página que abra cada persona.

Recomendaciones:
- Invita al menos a **dos administradores** de confianza.
- Nombra a los **supervisores de Ventas antes** de que los vendedores entren por primera vez a Ventas (así sus bases
  quedan compartidas con los supervisores desde el inicio).
- Para que cada persona aprenda a usar la bóveda, que use el botón **Ayuda** (arriba a la derecha).

### 12.4 Cuando alguien deja la empresa

1. Pídele que **transfiera su bóveda** (Mi perfil → Transferir mi bóveda) antes de irse.
2. Si usa Ventas, un supervisor **reasigna sus prospectos**.
3. En *Usuarios*: **Suspender** (conserva los datos) o **Eliminar** (irreversible).

## 13. Ventas, cotizaciones y fichas técnicas

Opcional. Hazlo si la empresa usará el módulo **Ventas**.

### 13.1 Monedas, países e impuestos (en el servidor)

```
cd ~/boveda-app && php artisan ventas:configurar
```
Responde: monedas (por ejemplo `CLP,USD`), moneda por defecto, países (`CL:Chile,PE:Perú`), días para el próximo
seguimiento (`3`) y nombre de la base de cada vendedor (`Leads`). Al final puede asignar módulo y roles. Luego:
```
php artisan config:cache
```

### 13.2 Datos de la empresa en las cotizaciones

**Cambiar un ajuste del `.env`.** Todos los ajustes de la bóveda viven en el archivo `.env` del servidor. Para no
editarlo a mano, usa este comando: respeta las comillas, no duplica líneas y aplica el cambio de inmediato.
```
cd ~/boveda-app
```
```
php artisan boveda:env NOMBRE_DEL_AJUSTE "valor"
```
Para ver el valor actual: `php artisan boveda:env NOMBRE_DEL_AJUSTE --ver`.

Datos del emisor que salen en el PDF (una línea a la vez, con tus datos):
```
php artisan boveda:env VENTAS_COT_RAZON_SOCIAL "Empresa SpA"
php artisan boveda:env VENTAS_COT_RUT "76.123.456-7"
php artisan boveda:env VENTAS_COT_EMAIL "ventas@empresa.cl"
php artisan boveda:env VENTAS_COT_TELEFONO "+56 2 2345 6789"
php artisan boveda:env VENTAS_COT_DIRECCION "Av. Siempre Viva 123"
php artisan boveda:env VENTAS_COT_CIUDAD "Santiago, Chile"
php artisan boveda:env VENTAS_COT_WEB "www.empresa.cl"
php artisan boveda:env VENTAS_COT_OBSERVACIONES "Precios no incluyen despacho fuera de Santiago."
```

Otros ajustes de las cotizaciones:

| Ajuste | Qué hace | Por defecto |
|---|---|---|
| `VENTAS_IMPUESTOS` | Impuesto según el país del cliente: `PAÍS:NOMBRE:PORCENTAJE` separados por coma | `"CL:IVA:19,PE:IGV:18,PR:IVU:11.5"` |
| `VENTAS_COT_VALIDEZ_DIAS` | Días de validez de cada cotización | `30` |
| `VENTAS_COT_APROBACION_PCT` | Descuento sobre el precio de lista que necesita aprobación de un supervisor | `10` |
| `VENTAS_COT_COLOR` / `VENTAS_COT_ACENTO` | Colores del PDF | `"#1f3a5f"` / `"#f5b335"` |
| `VENTAS_COT_PREFIJO` | Inicio del folio (`COT-2026-0001`) | `COT` |

Ejemplo: `php artisan boveda:env VENTAS_COT_APROBACION_PCT 15`.

### 13.3 Catálogo de productos y fichas técnicas (en la bóveda)

Un supervisor entra a **Ventas → Catálogo**:
- **Nuevo producto:** código, nombre, descripción, unidad, precio por moneda (sin impuesto) y **Ficha técnica
  (URL)**: la dirección **pública https** de un PDF o página (por ejemplo, en Amazon S3 o Google Drive con enlace
  público). El botón **Abrir** sirve para probarla.
- **Pegar desde Excel** para cargar muchos de una vez. Columnas: `Código`, `Nombre`, `Descripción`, `Unidad`, una
  por moneda (`CLP`, `USD`…) y, opcional, `Ficha técnica`.

Cada cotización que incluya el producto lleva al final del PDF un enlace **"Ver ficha técnica"**.

## 14. Formularios de los sitios web (buzón y WordPress)

Opcional. Los contactos que llegan desde los sitios web de la empresa entran a **Ventas → Bandeja de entrada**,
donde un supervisor los asigna. Requiere Ventas con al menos un **supervisor**.

### 14.1 Registrar cada sitio web (servidor)

```
cd ~/boveda-app && php artisan buzon:sitios --agregar
```
Responde:
- **Clave:** una palabra corta en minúsculas, por ejemplo `web`.
- **Nombre visible:** `Sitio web Empresa`.
- **Dominios:** `https://empresa.cl https://www.empresa.cl` (con y sin `www`).

Y la política de privacidad del sitio (el formulario la enlaza en la casilla de consentimiento):
```
php artisan buzon:sitios --politica=https://empresa.cl/politica-de-privacidad
```

Luego elige **una** de estas formas de conectar el sitio.

### 14.2 Forma 1: formulario de la bóveda incrustado (cualquier sitio)

```
php artisan buzon:sitios
```
Copia el **Código para pegar** del sitio. En WordPress: edita la página de contacto → agrega un bloque
**HTML personalizado** (en Elementor, el widget **HTML**) → pega el código → **Actualizar**.

Los datos se cifran en el navegador del visitante; ni WordPress ni el servidor los ven en claro.

### 14.3 Forma 2: los formularios WPForms que ya tiene el sitio (WordPress)

1. **Llave de conexión (servidor):**
   ```
   php artisan buzon:sitios --token=web
   ```
   Muestra **una sola vez** la **Dirección** (`https://DOMINIO/api/buzon/web`) y la **Llave** (`bvd_…`). Cópialas en
   tu gestor de contraseñas.
2. **Instalar el plugin (WordPress):** *Plugins* → **Añadir nuevo** → **Subir plugin** → elige
   `wordpress/boveda-buzon-wordpress.zip` (de este paquete) → **Instalar ahora** → **Activar**.
3. **Ajustes → Bóveda (buzón):** pega la Dirección y la Llave. En *Formularios a enviar* deja vacío para enviar todos,
   o escribe los ID separados por coma (el ID está en el shortcode `[wpforms id="12"]`). **Guardar** y luego
   **Probar conexión**: debe decir *Conexión correcta con «Sitio web Empresa»*.
4. **Nombres de los campos** en WPForms (la bóveda los reconoce por su etiqueta): *Nombre*, *Institución*, *Cargo*,
   *País*, *Correo*, *WhatsApp*, *Interés*, *Mensaje*, *¿Cómo prefieres que te contactemos?* (opciones Correo /
   WhatsApp / Llamada) y una casilla **"Acepto la política de privacidad"** (campo *Acuerdo GDPR* o casilla). **Sin
   esa casilla no hay consentimiento** para los correos automáticos.
5. **Privacidad (recomendado):** *WPForms → Configuración → General* → desactiva **Lite Connect**; en cada
   formulario, *Configuración → Notificaciones* → quita `{all_fields}` del correo.
6. **Probar:** envía el formulario. Al supervisor le llega *"Ventas: nuevo prospecto desde …"* y el contacto aparece
   en *Ventas → Bandeja de entrada*.

Para otro sitio web, repite 14.1 y 14.3 con **otra clave** y **otra llave**.

## 15. Seguimientos automáticos y Ayuda

### 15.1 Seguimientos automáticos a clientes

Correos a clientes a nombre del vendedor (las respuestas le llegan a él): acuse de recibo, seguimiento de cotización,
aviso de vencimiento y reactivación. **Vienen desactivados.**

1. Comprueba que creaste la tarea **Seguimientos a clientes** (paso 8).
2. Un supervisor entra a **Ventas → Seguimientos → Plantillas**. En cada tipo de correo: revisa el texto, presiona
   **Enviarme una prueba**, ajusta y marca **Activo para todo el equipo**.
3. Cada día hábil a las 07:30 se arma la cola, que sale a las 11:00 (se cambia con
   `php artisan boveda:env VENTAS_SEGUIMIENTO_HORA 10`). El vendedor la puede revisar, editar o cancelar antes.

### 15.2 Ayuda (asistente) y ChatBot

Todas las personas tienen el botón **Ayuda**, con más de 100 preguntas y respuestas según su perfil. Los
administradores las editan en **ChatBot** (menú Administración):
- **Sin respuesta:** lo que las personas preguntaron y no se encontró. Revísalo cada semana y usa *Crear respuesta*.
- **Probar:** simula un perfil para ver qué le respondería.
- **Exportar / Importar:** lleva el banco de preguntas de una instalación a otra.

Revisa las respuestas que mencionan horarios o plazos si cambiaste la configuración (por ejemplo, la hora de los
seguimientos o el porcentaje de aprobación).

## 16. Logo y colores

1. Prepara dos imágenes PNG con **fondo blanco** (no transparente):
   - **Isotipo** cuadrado, 256 × 256 px, para el menú de la bóveda: `logo-isotipo.png`.
   - **Logo completo**, unos 800 px de ancho, para las cotizaciones: `logo-empresa.png`.
2. Súbelas **desde tu computador** (en la carpeta donde están; cambia la carpeta pública por la tuya):
   ```
   scp -P 65002 logo-isotipo.png logo-empresa.png USUARIO@IP:/home/USUARIO/domains/empresa.cl/public_html/boveda/branding/
   ```
3. En el servidor, apunta a ellas (una línea a la vez):
   ```
   cd ~/boveda-app && php artisan boveda:env EMPRESA_LOGO /branding/logo-isotipo.png
   ```
   ```
   php artisan boveda:env VENTAS_COT_LOGO /branding/logo-empresa.png
   ```
   ```
   chmod 644 /home/USUARIO/domains/empresa.cl/public_html/boveda/branding/*.png && php artisan view:cache
   ```
4. Colores: el principal de la bóveda es `EMPRESA_COLOR` y los de las cotizaciones `VENTAS_COT_COLOR` y
   `VENTAS_COT_ACENTO`. Por ejemplo: `php artisan boveda:env EMPRESA_COLOR "#0b6e4f"`.
5. Recarga la bóveda con **Ctrl + F5**. Si cambias un logo más adelante, usa un **nombre de archivo nuevo**: los
   navegadores guardan la imagen anterior.

## 17. Respaldos, mantenimiento y actualizaciones

### Respaldos

- hPanel → *Archivos* → **Copias de seguridad**: comprueba que haya respaldos automáticos de **archivos y bases de
  datos** y que la base de la bóveda aparezca. Haz un respaldo manual después de la puesta en marcha.
- Guarda fuera del servidor: la **APP_KEY** (paso 7.3), las contraseñas de la base y del correo, y las claves de
  recuperación de los administradores.

### Mantenimiento

| Cada… | Qué revisar |
|---|---|
| Semana | *ChatBot → Sin respuesta*; *Auditoría → Seguridad* (alertas) |
| Mes | *Auditoría → Estadísticas* (disco, cola de correos); que lleguen los resúmenes |
| Cambio de horario (abril y septiembre en Chile) | Las horas de las tareas programadas (paso 8.2) |

### Actualizar a una versión nueva

Las versiones nuevas traen sus instrucciones en `CHANGELOG.md` y en `DESPLIEGUE.md → Actualizar a una versión nueva`.
Siempre: respaldo de la base y de los archivos primero, modo mantenimiento, copiar los archivos nuevos **sin tocar el
`.env` ni `storage`**, `composer install`, copiar `public/build` a la carpeta pública, `php artisan migrate --force` y
volver a generar las cachés.

## 18. Problemas frecuentes

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| El instalador dice "Faltan extensiones PHP" | No están marcadas en hPanel | Paso 3.2 y volver a ejecutar el instalador |
| El instalador dice "Se necesita PHP 8.3" | La versión está en el subdominio y no en el sitio principal | Paso 3.1, en el **sitio principal** |
| Un ajuste del `.env` no cambia nada | Línea repetida o falta aplicar el cambio | Usar `php artisan boveda:env AJUSTE "valor"` (paso 13.2) |
| Composer se detiene con "memory" o "Killed" | Límite de memoria del plan | Volver a ejecutar; si persiste, usar el método manual de `DESPLIEGUE.md` (paso 2) |
| Error 500 al abrir la bóveda | Falta terminar la configuración, o `.env` con un error | `tail -n 30 ~/boveda-app/storage/logs/laravel.log` y revisar el último error |
| Página sin colores ni diseño | Permisos de `build` | `find RUTA_PUBLICA/build -type d -exec chmod 755 {} + ; find RUTA_PUBLICA/build -type f -exec chmod 644 {} +` |
| `https://` muestra advertencia de seguridad | El SSL aún no está instalado | Paso 2: *Seguridad → SSL* y esperar |
| No llegan los correos | Falta la tarea "Cola de correos" o datos SMTP incorrectos | Paso 8; `php artisan queue:failed`; para Gmail, contraseña de aplicación sin espacios y remitente igual al usuario |
| Los correos llegan a spam | Falta SPF/DKIM | Paso 5, opción A, punto 4 |
| "Ventas" no aparece en el menú | No está asignado | *Asignar módulos* |
| El plugin dice "La llave de conexión no es válida" | Llave o dirección de otro sitio | Paso 14.3 con la clave correcta |
| La página dice "Página expirada" (419) | Sesión vencida | Recargar e ingresar de nuevo |

Más casos en `boveda/DESPLIEGUE.md → Problemas frecuentes`.

## 19. Lista final

- [ ] `https://DOMINIO` abre con candado y muestra el ingreso.
- [ ] El administrador activó su cuenta y guardó su clave de recuperación.
- [ ] La **APP_KEY** está guardada fuera del servidor.
- [ ] Las tareas programadas están creadas y `php artisan queue:failed` no muestra errores.
- [ ] La verificación de seguridad (paso 11) da los resultados esperados.
- [ ] `/privacidad` muestra los datos reales y la revisó el asesor legal.
- [ ] Hay un **segundo administrador**.
- [ ] Prueba completa: invitar a un usuario, crear y compartir una clave, crear una tarea, y (si aplica) crear un
      prospecto, una cotización con PDF y recibir un formulario del sitio web.
- [ ] Respaldo manual en hPanel después de la puesta en marcha.
- [ ] Se borró el instalador del servidor: `rm -rf ~/boveda-instalador ~/boveda-instalador-*.zip`
