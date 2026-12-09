# Despliegue en Hostinger (Business Web Hosting)

Una instalación por empresa: cada una tiene su dominio o subdominio, su carpeta de código, su base de datos y su `.env`.
El código es el mismo; todo lo que cambia entre empresas vive en el `.env`.

> **¿Instalación desde cero?** Sigue `INSTALACION.md` (paso a paso, con el instalador automático). Este documento es
> la **referencia detallada**: método manual con un computador de desarrollo, módulos opcionales, actualización y
> problemas frecuentes. Se escribió a partir de una instalación real (octubre 2026) e incluye sus tropiezos.

## Reglas que no se rompen

- El **código va fuera de `public_html`**. En la carpeta pública solo van `index.php`, `.htaccess` y los archivos estáticos.
- **Nunca** se sube el `.env` del computador ni se comparten por chat o correo las contraseñas (BD, SMTP) ni la `APP_KEY`.
- **No** se tocan los registros DNS/MX ni otros sitios o bases de datos del plan.
- La llave SSH privada no sale del computador.
- Antes de empezar, **respaldo completo** en hPanel (Archivos → Copias de seguridad).

## Cómo leer los comandos

| La línea de la consola empieza con… | Estás en… | Ahí van los comandos marcados |
|---|---|---|
| `PS C:\...>` | Tu computador (PowerShell) | **PC** |
| `[u123456789@servidor ~]$` | El servidor, conectado por SSH | **SSH** |

En los ejemplos, reemplaza:

| Marcador | Ejemplo |
|---|---|
| `USUARIO` | `u123456789` |
| `DOMINIO_BOVEDA` | `boveda.empresa.cl` |
| `CARPETA_PUBLICA` | `/home/u123456789/domains/empresa.cl/public_html/boveda` |
| `PROYECTO` | `/home/u123456789/boveda-app` (para una segunda empresa en el mismo plan: `/home/USUARIO/boveda-empresa2`) |
| `IP` | IP del servidor (hPanel → Avanzado → Acceso SSH) |

---

## 1. Preparar Hostinger (hPanel)

1. **Dominio o subdominio** con **SSL** activo.
   - Un **subdominio** (`boveda.empresa.cl`) crea su carpeta *dentro* del `public_html` del dominio principal
     (`domains/empresa.cl/public_html/boveda`). Eso es normal; por eso se usa la `.htaccess` de esta guía.
   - Comprueba que el sitio principal y los demás subdominios siguen funcionando.
2. **PHP 8.3** (Avanzado → Configuración de PHP) y, en **Extensiones PHP**: `bcmath`, `ctype`, `curl`, `dom`,
   `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo` + `nd_pdo_mysql` (o `pdo_mysql`), `sodium`, `tokenizer`,
   `xml`, `zip`.
   - **Un subdominio usa la versión de PHP del sitio principal.** Si la cambias solo en el subdominio, hPanel la
     revierte. Hay que cambiarla en el **dominio principal**, lo que afecta también a su WordPress y a los otros
     subdominios: pruébalos después (portada, `/wp-admin`, funciones principales) y vuelve atrás si algo falla.
   - Espera 2 minutos y vuelve a abrir la página para confirmar que la versión quedó guardada.
   - En **Opciones de PHP**: `upload_max_filesize` ≥ 16M y `post_max_size` ≥ 20M (adjuntos de 10 MB).
3. **Base de datos MySQL** (Bases de datos → Administración): crea base y usuario. Host: `localhost`.
4. **Correo saliente**, una de dos:
   - Si los correos del dominio están en **Google Workspace** (MX apuntando a Google): usa una cuenta Gmail con
     **contraseña de aplicación** (`smtp.gmail.com`, puerto `587`). No crees buzones en Hostinger ni toques los MX.
   - Si el correo está en Hostinger: buzón `no-responder@dominio.cl` (`smtp.hostinger.com`, puerto `465`).
5. **SSH** (Avanzado → Acceso SSH): actívalo, agrega tu **llave pública** y anota IP, puerto (`65002`) y usuario.
6. Anota el **centro de datos** del plan (el nombre del servidor lo indica, p. ej. `us-bos-…` = Boston, EE.UU.):
   se declara en la política de privacidad.
7. Activa la **verificación en dos pasos** de la cuenta Hostinger y el **escáner de malware**.

## 2. Preparar el paquete (PC)

Se empaqueta el **proyecto instalado** (el que creó `scripts/instalar-local.ps1`, p. ej. `misaccesos`), **no** la
carpeta de la capa de la Bóveda (esa no tiene `artisan`, `composer.json` ni `storage`).

```powershell
cd C:\ruta\al\proyecto-instalado
Test-Path artisan                     # debe decir True
Test-Path composer.lock               # True
composer config platform.php          # debe decir 8.3.0 (si no: composer config platform.php 8.3.0 ; composer update)
php artisan test                      # todas las pruebas en verde
npm.cmd run build
Test-Path public\build\manifest.json  # True
Remove-Item ..\boveda-deploy.zip -ErrorAction SilentlyContinue
tar -a -c -f ..\boveda-deploy.zip --exclude=node_modules --exclude=vendor --exclude=.git --exclude=.env .
(Get-Item ..\boveda-deploy.zip).Length / 1MB   # ~0,8 MB o más; si da ~0,1 MB empaquetaste la carpeta equivocada
```

> **Por qué `platform.php 8.3.0`:** si el computador tiene PHP 8.4 o 8.5, Composer elige librerías que exigen esa
> versión y el servidor (8.3) las rechaza. Los instaladores `scripts/instalar-local.*` ya lo dejan fijado.

## 3. Subir el paquete (PC)

Con `scp`, a la carpeta personal del servidor (**no** con el Administrador de archivos dentro de `public_html`:
lo que queda ahí se puede descargar desde internet).

```powershell
scp -P 65002 ..\boveda-deploy.zip USUARIO@IP:~/
```

## 4. Descomprimir e instalar dependencias (SSH)

```bash
ssh -p 65002 USUARIO@IP
cd ~ && pwd                                   # anota la ruta: /home/USUARIO
mkdir -p PROYECTO
unzip -q ~/boveda-deploy.zip -d PROYECTO
cd PROYECTO
rm -f .env database/database.sqlite bootstrap/cache/*.php     # datos y cachés del computador
rm -rf storage
mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
         storage/framework/sessions storage/framework/views storage/logs
composer install --no-dev --optimize-autoloader --no-interaction
php artisan --version                         # Laravel Framework 13.x
ls public/build                               # assets  manifest.json
```

Se borra `storage` del computador porque puede traer la base SQLite de pruebas, registros, adjuntos de prueba y la
página de códigos 2FA de `usuarios:prueba`.

## 5. Carpeta pública (SSH)

```bash
P=CARPETA_PUBLICA
cp -r PROYECTO/public/. $P/
cp PROYECTO/deploy/public_html/index.php $P/index.php
cp PROYECTO/deploy/public_html/.htaccess $P/.htaccess
# En las dos líneas siguientes, escribe la ruta del proyecto y el dominio reales:
sed -i "s#RUTA_PROYECTO#/home/u123456789/boveda-empresa#" $P/index.php
sed -i "s/DOMINIO_BOVEDA/boveda.empresa.cl/g" $P/.htaccess
rm -f $P/default.php $P/hot
grep -n "base =" $P/index.php                 # $base = '/home/USUARIO/...';
grep -n "RewriteRule ^ https" $P/.htaccess    # deben aparecer con el dominio real
ls -a $P                                      # .htaccess branding build icons index.php manifest.json offline sw.js ...
```

`sw.js` debe quedar en la **raíz** de la carpeta pública para que la app sin conexión controle `/calendario`.
No se usan enlaces simbólicos (están deshabilitados en el plan).

Hasta el paso 6 el sitio muestra **error 500**: es lo esperado.

## 6. Configurar la empresa (SSH)

Ten a mano la contraseña de la BD y la del correo: se escriben **directamente en el servidor** (no se ven al teclear).

```bash
cd PROYECTO
php artisan empresa:configurar --mostrar-enlace
```

| Pregunta | Respuesta |
|---|---|
| Nombre, RUT, representante, encargado/a de datos, domicilio | Datos reales de la empresa |
| Correo para ejercer derechos | Un correo que la empresa revise |
| Ubicación de los servidores | Centro de datos del paso 1.6 (p. ej. `Estados Unidos (Boston, Hostinger)`) |
| Color / logo | Color de marca `#RRGGBB` / ruta a un SVG o PNG ya subido al servidor, o vacío |
| Entorno | **Producción (Hostinger)** |
| URL completa | `https://DOMINIO_BOVEDA` |
| Ruta absoluta de public_html | `CARPETA_PUBLICA` completa (**la sugerida suele ser incorrecta** con subdominios) |
| Motor / Host / Puerto | MySQL / `localhost` / `3306` |
| Base de datos / Usuario / Contraseña | Los del paso 1.3 |
| Envío de correos / Puerto / Servidor | SMTP / `587` + `smtp.gmail.com` (o `465` + `smtp.hostinger.com`) |
| Usuario SMTP / Contraseña | Cuenta completa / contraseña de aplicación de 16 caracteres **sin espacios** |
| Remitente | **El mismo** usuario SMTP (Gmail rechaza otros remitentes) |
| ¿Crear o actualizar las tablas? | Sí |
| Administrador | Nombre y correo de quien activará la cuenta ahora |

Después:

```bash
chmod 600 .env
php artisan queue:work --stop-when-empty      # envía ya la invitación del administrador
php artisan config:cache && php artisan route:cache && php artisan view:cache
grep APP_KEY .env                             # cópiala a un lugar seguro FUERA del servidor
```

- **Mercado Público** (opcional): agrega el ticket de la API de ChileCompra, propio de esta instalación, sin
  mostrarlo en pantalla ni enviarlo por chat:
  ```bash
  sed -i '/^CHILECOMPRA_TICKET=/d' .env
  read -s -p "Ticket ChileCompra: " T && echo "CHILECOMPRA_TICKET=$T" >> .env && unset T && echo
  grep -c "^CHILECOMPRA_TICKET=." .env                 # debe decir 1 (sin mostrar el ticket)
  php artisan config:cache
  ```
  Pega la línea `read` **sola** y espera a que aparezca `Ticket ChileCompra:` antes de pegar el ticket: si se pegan
  varias líneas juntas, `read` toma la siguiente como ticket y el `.env` queda inválido (error 500).
  Después, el administrador habilita el módulo a cada persona en *Asignar módulos*.
- El enlace de activación que muestra la consola es de un solo uso: no lo compartas. Si el correo llega, usa el del correo.
- **Respalda la `APP_KEY`** (gestor de contraseñas de la gerencia o papel en caja fuerte). Sin ella no se pueden leer
  los correos ni los secretos de 2FA guardados.

## 7. Tareas programadas (hPanel → Avanzado → Cron Jobs, tipo "Personalizado")

El reloj del servidor está en **UTC** (compruébalo con `date`). Horas para Chile en horario de verano (UTC−3):

| Tarea | Min | Hora | Comando |
|---|---|---|---|
| Cola de correos | `*` | `*` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan queue:work --stop-when-empty --max-time=50` |
| Limpieza (03:15 Chile) | `15` | `6` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan boveda:podar` |
| Resumen de tareas (07:30 Chile) | `30` | `10` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan boveda:resumen-calendario` |
| Mercado Público: sincronizar el día (23:30 Chile) | `30` | `2` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan mercado:sincronizar` |
| Mercado Público: alertas (08:30 Chile) | `30` | `11` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan mercado:alertas` |
| Mercado Público: recordatorios de cierre (09:00 Chile) | `0` | `12` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan mercado:recordatorios` |
| Mercado Público: históricos y "Sincronizar hoy" | `*/30` | `*` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan mercado:historicos` |
| Ventas: seguimientos al cliente (1.7.0) | `*/30` | `*` | `/opt/alt/php83/usr/bin/php PROYECTO/artisan ventas:seguimientos` |

- Día, mes y día de la semana: `*`.
- Usa la ruta `/opt/alt/php83/usr/bin/php` (la de `/usr/bin/php` puede ser otra versión).
- Sin `>> /dev/null`: hPanel captura la salida.
- En horario de invierno (UTC−4, desde abril) suma 1 a cada hora fija: `6`→`7`, `10`→`11`, `2`→`3`, `11`→`12`, `12`→`13`.
- **hPanel reescribe los minutos a su manera:** al escribir `30` puede guardar `0,30` (dos pasadas en esa hora) y `15`
  como `*/15`. Revisa la lista después de guardar: **nunca** debe quedar `* * * * *` salvo en la cola de correos.
  Igual, desde la versión 1.1 los comandos se protegen solos: el resumen del calendario sale una vez al día,
  `mercado:sincronizar` no repite el mismo día antes de 6 horas (salvo `--forzar`) y las alertas se revisan una vez al día.
- Si hPanel muestra la ruta `/usr/bin/php`, comprueba con `/usr/bin/php -v` que sea 8.3.
- Las cuatro de Mercado Público solo hacen falta si se usa ese módulo, y necesitan `CHILECOMPRA_TICKET` en el `.env`
  (ver paso 6). Cada una evita correr dos veces a la vez, aunque una pasada de históricos dure más de 30 minutos.
- La limpieza aplica los plazos de conservación y **borra los adjuntos vencidos (14 días)**.

Comprobación, 2 minutos después:

```bash
cd PROYECTO && php artisan tinker --execute="echo DB::table('jobs')->count();"   # 0
php artisan queue:failed                                                           # No failed jobs found
```

## 8. Protección y verificación (SSH)

```bash
cd PROYECTO
find PROYECTO -type d -exec chmod 755 {} +
find PROYECTO -type f -exec chmod 644 {} +
chmod 600 .env
rm -f ~/boveda-deploy.zip

D=https://DOMINIO_BOVEDA
for u in /.env /.htaccess /index.php/../.env /build/manifest.json /login; do printf "%-24s " $u; curl -s -o /dev/null -w "%{http_code}\n" $D$u; done
curl -sI http://DOMINIO_BOVEDA/login | grep -i -E "^HTTP|^location"
curl -sI $D/login | grep -i -E "strict-transport|content-security|x-frame|x-content-type|referrer"
grep -E "^(APP_ENV|APP_DEBUG|SESSION_SECURE_COOKIE|LOG_LEVEL|MAIL_MAILER)=" .env
composer audit --no-dev
```

Resultado esperado:

- [ ] `/.env`, `/.htaccess`, `/index.php/../.env` → `403` o `404` (nunca `200`); `/build/manifest.json` y `/login` → `200`.
- [ ] `http://` → `301` a `https://DOMINIO_BOVEDA/...`.
- [ ] Aparecen los cinco encabezados de seguridad (HSTS, CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy).
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`.
- [ ] `composer audit`: "No security vulnerability advisories found".
- [ ] `ls -la .env` empieza con `-rw-------`.

Ya que estás ahí, revisa también la carpeta pública del **dominio principal**: carpetas viejas (`OLD`, `backup`,
`copia`…) o scripts sueltos que envíen correos o expongan datos. No los borres: muévelos a `~/respaldos_publicos/`
para poder devolverlos si algo depende de ellos.

## 9. Puesta en marcha

- [ ] El administrador activa su cuenta (contraseña maestra + Google Authenticator) y guarda su clave de recuperación.
- [ ] `/privacidad` muestra los datos reales de la empresa (revisada por asesor legal).
- [ ] Invitar a un **segundo administrador** de confianza.
- [ ] Prueba: invitar un usuario, crear y compartir una clave, crear y compartir una tarea, quitar un módulo a un
      usuario, subir y descargar un adjunto, confirmar que llegan los correos.
- [ ] Prueba sin conexión en Android: `PRUEBAS-SIN-CONEXION.md`.
- [ ] Eliminar las cuentas de prueba (`php artisan usuarios:prueba --eliminar` si se usó ese comando).
- [ ] hPanel → Copias de seguridad: hay respaldos automáticos de **archivos y bases de datos** y la base de la Bóveda
      aparece en la lista.
- [ ] Respaldo completo manual después de la puesta en marcha.

---

## 10. Mercado Público: primeros datos (opcional)

La base del módulo parte vacía. Hay dos formas de llenarla:

**A. Sincronizar desde la API.** Un día completo son ~1.000 llamadas con pausa de 150 ms (varios minutos). Hostinger
corta la sesión SSH si pasan minutos sin salida y el proceso muere con ella, así que se lanza en segundo plano:

```bash
cd PROYECTO
nohup php artisan mercado:sincronizar > ~/mercado-sync.log 2>&1 &
cat ~/mercado-sync.log        # termina con "Sincronización completada para dd/mm/aaaa"
```

Para meses anteriores, las personas piden búsquedas **Históricas** en la pregunta en lenguaje natural: se completan
con la cuota sobrante (≈ 8.500 consultas/día; 3 meses ≈ 11 días).

Si una sincronización se cortó a medias, libera su candado antes de repetirla:
```bash
php artisan tinker --execute="Illuminate\Support\Facades\Cache::lock('mercado:sincronizar')->forceRelease();"
```

**B. Importar desde otra instalación** (DidaxiaHub u otra bóveda): inmediato y sin gastar cuota. Solo se copian las
tablas de licitaciones; nunca usuarios ni alertas.

1. En el servidor de **origen**, dentro de la carpeta del proyecto (la que tiene `artisan` y `.env`; búscala con
   `find ~ -maxdepth 5 -name artisan -not -path "*/vendor/*"`), una línea a la vez:
   ```bash
   U=$(grep '^DB_USERNAME=' .env | cut -d= -f2- | sed 's/^"//; s/"$//'); D=$(grep '^DB_DATABASE=' .env | cut -d= -f2- | sed 's/^"//; s/"$//'); P=$(grep '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//'); printf '[client]\nuser="%s"\npassword="%s"\n' "$U" "$P" > ~/.dx.cnf; chmod 600 ~/.dx.cnf; unset P; echo "Base: $D / Usuario: $U"
   mysqldump --defaults-extra-file=$HOME/.dx.cnf --single-transaction --no-tablespaces "$D" chilecompra_licitaciones chilecompra_licitacion_items chilecompra_cobertura_diaria | sed 's/`chilecompra_/`imp_chilecompra_/g' | gzip > ~/licitaciones.sql.gz
   rm -f ~/.dx.cnf; ls -lh ~/licitaciones.sql.gz
   ```
   (Las tablas quedan renombradas `imp_…`: entran como temporales y no chocan con las reales.)
2. PC: `scp` del archivo desde el origen al PC y del PC a `~/` del servidor de destino. Borra la copia del origen.
3. En el **destino**, cuando no haya una sincronización en curso:
   ```bash
   cd PROYECTO && P=$(grep '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//'); U=$(grep '^DB_USERNAME=' .env | cut -d= -f2-); printf '[client]\nuser="%s"\npassword="%s"\n' "$U" "$P" > ~/.boveda.cnf; chmod 600 ~/.boveda.cnf; unset P
   D=$(grep '^DB_DATABASE=' .env | cut -d= -f2-); nohup sh -c "gunzip -c ~/licitaciones.sql.gz | mysql --defaults-extra-file=$HOME/.boveda.cnf $D" > ~/carga.log 2>&1 &
   # esperar a que `jobs` no muestre nada y ~/carga.log esté vacío; luego:
   nohup php artisan mercado:importar --borrar-temporales > ~/mercado-importar.log 2>&1 &
   tail -c 400 ~/mercado-importar.log   # "Listo. Licitaciones nuevas: … · ítems: … · días de cobertura: …"
   rm -f ~/.boveda.cnf ~/licitaciones.sql.gz ~/carga.log ~/mercado-importar.log
   ```
   `mercado:importar` salta las licitaciones que ya existen, reasocia los ítems, convierte las fechas de hora de Chile
   a UTC y recalcula tipo de comprador y RUT normalizado. Se puede repetir sin duplicar.

Para probar una alerta sin esperar a la mañana: `php artisan mercado:alertas` (avisa solo licitaciones **abiertas**
y nuevas para esa alerta; cada licitación se avisa una vez).

## 11. Ventas: puesta en marcha (opcional)

El módulo viene apagado. No necesita tareas programadas nuevas (los avisos de reasignación salen por la cola de
correos del paso 7) ni secretos nuevos. Orden recomendado:

**11.1 Ajustar a la empresa (SSH).** Monedas, países, días para el próximo seguimiento y nombre de la base:
```bash
cd PROYECTO
php artisan ventas:configurar
php artisan config:cache
```

| Pregunta | Ejemplo |
|---|---|
| Monedas | `CLP,USD,PEN` (códigos ISO de 3 letras) |
| Moneda por defecto | `CLP` |
| Países | `CL:Chile,PE:Perú,PR:Puerto Rico` (el primero se propone por defecto) |
| Días para el próximo seguimiento | `3` |
| Nombre de la base de cada vendedor | `Leads` |
| ¿Asignar ahora el módulo y los roles? | Sí: marca quién usa Ventas y, de ellos, quién es **supervisor** (p. ej. gerencia) |

También se puede asignar en la web: *Asignar módulos* → casilla **Ventas** + rol **Vendedor** o **Supervisor**.

**11.2 Campos propios de la ficha (opcional, PC).** Los campos que no son estándar (tipo de institución, productos de
interés, cantidad, plazo de compra…) están en `config/ventas.php → campos`. Para otra empresa cambia nombres y
opciones, o agrega campos con una clave nueva que empiece con `c_`; **no reutilices una clave** con otro significado.
Se suben como una actualización normal; cada base se completa sola con los campos nuevos al abrir Ventas.

**11.3 Primera entrada de cada persona (web).** Cada una abre **Ventas** y escribe su contraseña maestra: su navegador
crea su base *Leads* y la sella para los supervisores **ya nombrados** y la llave de la organización. Por eso conviene
asignar los roles (11.1) antes de que el equipo entre. Si un supervisor se nombra después, su acceso se completa solo
la próxima vez que el vendedor u otro supervisor abran Ventas.

**11.4 Traer la lista actual (opcional, web; requiere también el módulo Bases de datos).** En *Bases de datos*, abre tu base *Leads · Nombre* → **Importar** (CSV,
Excel o pegar). Los registros aparecen en Ventas en la etapa **Nuevo**; al moverlos o guardarlos entran al embudo.
Importa a la base de quien atenderá esos prospectos (o impórtalos a la tuya y reasígnalos desde la ficha).

**11.5 Verificar (SSH):**
```bash
cd PROYECTO && php artisan ventas:configurar --estado
```
Debe mostrar a cada persona con su rol, **Base Leads: Sí** y **Sellos: Completo**. "Aún no abre Ventas" o "Faltan N
supervisor(es)" se resuelven abriendo Ventas con esa persona o con un supervisor.

- [ ] Un vendedor crea un prospecto, elige *Cómo quiere ser contactado* y marca el consentimiento.
- [ ] El supervisor lo ve, lo arrastra a otra etapa y lo asigna a otra persona (le llega un correo).
- [ ] Con *Calendario* asignado, el próximo seguimiento aparece como tarea "Seguimiento: …".
- [ ] Un administrador custodio abre *Ventas → Llave de la organización* y ve la lista de bases (no mover nada en la prueba).
- [ ] En *Auditoría*, categoría **Ventas**, aparecen los eventos de la prueba.

**Avisos por correo (1.3.1).** El resumen diario de Ventas sale a las 07:30 con la tarea programada
`boveda:resumen-calendario` del paso 7 (no hay que crear otra) y los avisos inmediatos, por la cola de correos. Cada
persona los apaga o enciende en *Ventas → Avisos por correo*. Para probar el resumen sin esperar a la mañana:
`php artisan ventas:resumen --forzar` (solo llega a quien tenga seguimientos de hoy o vencidos, o sea supervisor
con novedades del equipo).

**Cuando alguien deja la empresa:** antes de suspender o eliminar la cuenta, un supervisor reasigna sus prospectos
(o un administrador custodio usa *Llave de la organización → Pasar todos*). La bóveda no deja eliminar una cuenta
que todavía tiene prospectos.

## 12. Buzón: recibir prospectos desde los sitios web (opcional)

Un formulario de contacto de la bóveda que se pega en WordPress (u otro sitio) con un `<iframe>`. Lo que escribe el
visitante se cifra en su navegador para los supervisores de Ventas; llega a *Ventas → Bandeja de entrada*, donde un
supervisor lo asigna. Requiere al menos un supervisor de Ventas (paso 11).

**12.1 Registrar los sitios (SSH).** Uno por sitio; repite el comando para cada uno:
```bash
cd PROYECTO
php artisan buzon:sitios --agregar
```

| Pregunta | Ejemplo |
|---|---|
| Clave | `web` (minúsculas; queda en la dirección `/formulario/web`) |
| Nombre visible | `Sitio web Empresa` (se ve en la bandeja y en los avisos) |
| Dominios | `https://empresa.cl https://www.empresa.cl` (con y sin `www` si el sitio usa ambos) |

Luego, una sola vez, la página de privacidad que enlaza el consentimiento, y aplicar los cambios:
```bash
php artisan buzon:sitios --politica=https://empresa.cl/politica-de-privacidad
php artisan config:cache
php artisan buzon:sitios
```
El último comando muestra, por sitio, la dirección del formulario y **el código para pegar**.

Opcional en `.env`: `BUZON_INTERESES="Licencias,Capacitación,Equipamiento"` convierte "Interés" en una lista; sin
valor es texto libre. Después de cambiar el `.env`: `php artisan config:cache`.

**12.2 Pegar el formulario (WordPress).** Copia el código del sitio (empieza con `<iframe` y termina con `</script>`):
- **Elementor:** arrastra el widget **HTML** a la página de contacto y pega el código.
- **Editor de bloques (Gutenberg):** bloque **HTML personalizado** y pega el código.
- **Otro sitio (HTML):** pégalo donde debe ir el formulario.

El formulario se adapta al ancho y ajusta su altura solo. Si un plugin de seguridad o caché del sitio bloquea
`<script>` en el contenido, pega solo la parte del `<iframe>` (queda con altura fija de 760 px).

**12.3 Probar.** Abre la página publicada, envía un formulario de prueba y revisa:
- [ ] Llega el correo *"Ventas: nuevo prospecto desde …"* a los supervisores.
- [ ] En *Ventas → Bandeja de entrada* aparece con sus datos; asígnalo a alguien y verifica que llega a su tablero.
- [ ] Desde un dominio **no** registrado el formulario no se muestra (el navegador lo bloquea): es lo esperado.

**12.4 Ver el código de cada sitio (cuando lo necesites).** Muestra, para cada sitio registrado, sus dominios
permitidos, la dirección del formulario y el código listo para pegar:
```bash
cd PROYECTO && php artisan buzon:sitios
```
El código de un sitio sirve para **todas sus páginas**: si quieres el formulario en otra página del mismo sitio (p. ej.
`empresa.cl/cotiza` además de `/contacto`), pega el mismo código ahí; no hay que registrar nada.

**12.5 Permitir el formulario en un sitio nuevo (otro dominio).** Ejemplo: `https://nuevositio.cl`.
1. SSH, una línea a la vez:
   ```bash
   cd PROYECTO
   php artisan buzon:sitios --agregar
   ```
   - *Clave:* corta, minúsculas, sin espacios (p. ej. `nuevositio`). Queda en la dirección `/formulario/nuevositio` y
     no debe repetirse.
   - *Nombre visible:* cómo lo verán los supervisores en la bandeja y en los correos (p. ej. `Nuevo Sitio`).
   - *Dominios:* con `https://`, sin barra final ni rutas, separados por espacio; incluye la versión con `www` si el
     sitio la usa: `https://nuevositio.cl https://www.nuevositio.cl`. Un subdominio es otro dominio
     (`https://tienda.nuevositio.cl` se agrega aparte, en la misma lista o como otro sitio).
2. Aplicar el cambio y ver el código del sitio nuevo:
   ```bash
   php artisan config:cache
   php artisan buzon:sitios
   ```
3. Pegar el código del sitio nuevo en su página (paso 12.2) y probar con un envío (paso 12.3).

**12.6 Cambiar o quitar un sitio.**
- **Agregar o cambiar dominios** de un sitio existente: `php artisan buzon:sitios --agregar` con **la misma clave**;
  los valores actuales aparecen como sugerencia. Luego `php artisan config:cache`.
- **Quitar un sitio:** `php artisan buzon:sitios --quitar=clave` y `php artisan config:cache`. Su formulario deja de
  mostrarse de inmediato; los prospectos que ya llegaron siguen en la bandeja.
- **Cambiar la política de privacidad** enlazada: `php artisan buzon:sitios --politica=https://…` y `config:cache`.
- Los sitios se guardan en la variable `BUZON_SITIOS` del `.env` (no en el código): una actualización de la bóveda no
  los borra. Para revisarla sin abrir el archivo: `grep ^BUZON_ .env`.

**12.7 Formularios propios de WordPress (WPForms, también gratuito).** Si prefieres mantener tus formularios en vez
del formulario incrustado, el plugin **Bóveda – Buzón de prospectos** los entrega al mismo buzón. El sitio ya debe estar
registrado (12.1).

1. **Llave de conexión (SSH)**, una por sitio:
   ```bash
   cd PROYECTO && php artisan buzon:sitios --token=web
   php artisan config:cache
   ```
   Muestra **una sola vez** la *Dirección* (`https://DOMINIO_BOVEDA/api/buzon/web`) y la *Llave* (`bvd_…`). Cópialas.
   Desde 1.7.0 el comando aplica el cambio solo; `config:cache` ya no es necesario, pero no hace daño.
   Si se pierde o se filtra, repite el comando: la anterior deja de funcionar.
2. **Instalar el plugin (WordPress)**: *Plugins → Añadir nuevo → Subir plugin* → elige `boveda-buzon-wordpress.zip`
   (está en `integraciones/wordpress/`; para armar el zip, comprime la carpeta `boveda-buzon`) → *Instalar* → *Activar*.
3. **Ajustes → Bóveda (buzón)**: pega la *Dirección* y la *Llave*; en *Formularios a enviar* deja vacío (todos) o los
   ID separados por coma (el ID está en el shortcode `[wpforms id="12"]`). **Guardar** y luego **Probar conexión**:
   debe decir *"Conexión correcta con «Sitio web Empresa»"*.
4. **Etiquetas de los campos** (WPForms → editar formulario): la bóveda los reconoce por su etiqueta. Recomendadas:
   *Nombre*, *Institución*, *Cargo*, *País*, *Correo*, *WhatsApp*, *Interés*, *Mensaje*, *¿Cómo prefieres que te
   contactemos?* (opciones Correo / WhatsApp / Llamada) y el campo **Acuerdo GDPR** o una casilla *"Acepto la política
   de privacidad…"* con enlace a la política. **Sin esa casilla no queda consentimiento** para seguimientos automáticos.
   Lo que no se reconoce llega dentro del mensaje.
5. **Privacidad en WPForms** (recomendado): *WPForms → Configuración → General*: desactiva **Lite Connect**; en cada
   formulario, *Configuración → Notificaciones*: quita `{all_fields}` del correo o desactiva la notificación (la
   bóveda ya avisa a los supervisores).
6. **Probar**: envía el formulario publicado. Debe llegar el correo *"Ventas: nuevo prospecto desde …"* y aparecer en
   *Ventas → Bandeja de entrada*. En *Ajustes → Bóveda (buzón) → Último envío* se ve si se entregó; si un envío falla,
   el administrador de WordPress recibe un correo.

Para otro sitio (otra clave) repite los pasos con su propia llave. Un mismo sitio puede usar a la vez el formulario
incrustado y WPForms.

## 13. Cotizaciones: datos del emisor, diseño y catálogo (opcional)

Todo lo que cambia de una empresa a otra en las cotizaciones está en el `.env` (sin tocar código) y en el catálogo
(web). El PDF se arma en el navegador con el diseño de la cotización modelo: encabezado con logo y datos del emisor,
datos de contacto, productos, observaciones, totales, vigencia, facturación, despacho y aceptación.

**13.1 Datos del emisor y diseño (SSH).** Cada línea agrega un valor al final del `.env`. Si la variable ya existe,
primero bórrala con `sed -i '/^NOMBRE=/d' .env` (cambiando NOMBRE) para no dejarla repetida.
```bash
cd PROYECTO
echo 'VENTAS_COT_RAZON_SOCIAL="Servicios y Productos Educativos Crisol Ltda."' >> .env
echo 'VENTAS_COT_RUT="76.479.750-7"' >> .env
```
…y así con cada variable de la tabla. Al terminar: `grep '^VENTAS_' .env` para revisar y `php artisan config:cache`.

| Variable | Qué es | Ejemplo |
|---|---|---|
| `VENTAS_COT_RAZON_SOCIAL` | Nombre legal en el encabezado | `"Servicios y Productos Educativos Crisol Ltda."` |
| `VENTAS_COT_RUT` | RUT (o RUC, EIN…) | `"76.479.750-7"` |
| `VENTAS_COT_EMAIL` / `VENTAS_COT_TELEFONO` | Contacto del emisor | `"ventas@empresa.cl"` / `"+56 2 2345 6789"` |
| `VENTAS_COT_DIRECCION` / `VENTAS_COT_CIUDAD` | Dirección (en negrita) y ciudad | `"Miguel Claro 623, Providencia"` / `"Santiago de Chile."` |
| `VENTAS_COT_WEB` | Sitio web | `"www.empresa.cl"` |
| `VENTAS_COT_LOGO` | Logo del encabezado (ver paso 14) | `/branding/logo-empresa.png` |
| `VENTAS_COT_COLOR` | Franja izquierda, títulos y fila TOTAL | `"#1f3a5f"` |
| `VENTAS_COT_ACENTO` | Franja derecha | `"#f5b335"` |
| `VENTAS_COT_OBSERVACIONES` | Texto propuesto (forma de pago, banco…); `\n` = salto de línea | `"Forma de pago: 30 días.\nBanco: …"` |
| `VENTAS_COT_VALIDEZ_DIAS` | Días de validez propuestos | `30` |
| `VENTAS_COT_APROBACION_PCT` | Descuento total desde el cual aprueba un supervisor | `10` |
| `VENTAS_COT_PREFIJO` | Inicio del folio (`COT-2026-0001`) | `COT` |
| `VENTAS_IMPUESTOS` | Impuesto por país del prospecto: `PAÍS:NOMBRE:%` | `"CL:IVA:19,PE:IGV:18,PR:IVU:11.5"` |
| `VENTAS_MONEDAS` / `VENTAS_MONEDA_DEFECTO` | Monedas para precios y cotizaciones (paso 11) | `CLP,USD,PEN` / `CLP` |

Los colores van **entre comillas** (`#` sin comillas se lee como comentario). Las observaciones y el valor de cada
cotización se pueden cambiar al cotizar: el `.env` solo da el texto inicial.

**13.2 Catálogo (web, supervisor).** *Ventas → Catálogo*: **Nuevo producto** o **Pegar desde Excel** con la primera
fila de títulos `Código | Nombre | Descripción | Unidad | CLP | USD | PEN` (las monedas que uses). Si un código ya
existe se actualiza; precios sin impuesto. Para dejar de ofrecer un producto, desmarca *Disponible para cotizar*.

**13.3 Probar.** En un prospecto: *Nueva cotización* → agrega productos → **Descargar PDF** (sale "BORRADOR") →
revisa el diseño → **Emitir**. Con más del descuento permitido queda *Por aprobar* y llega un correo a gerencia. Ya
*Lista*: descarga el PDF definitivo, envíalo al cliente y marca **Enviada**; cuando acepte, **Aceptada** (el
prospecto pasa a Ganado). *Ventas → Reportes* muestra el resultado.

**13.4 Cotizaciones para otra empresa.** Con el paso 13.1 (datos, colores, logo, textos, impuestos, monedas, folio,
validez y umbral) y su propio catálogo (13.2) cada empresa tiene su cotización sin cambiar código. Si además necesita
**otro diseño** (mover secciones, cambiar títulos como "DATOS DE DESPACHO", quitar la sección de aceptación), eso está
en `resources/js/data/cotizacion.js`, función `buildQuotePdf` (cada sección está comentada). Hazlo en la copia del
PC, prueba con `node --test "tests/js/*.test.mjs"` y `npm run build`, y súbelo como una actualización normal. Si varias
empresas comparten el mismo código, un cambio de diseño afecta a todas: en ese caso pide que el diseño se vuelva
configurable antes de editarlo.

**13.5 Fichas técnicas (1.8.0).** En *Ventas → Catálogo*, cada producto tiene *Ficha técnica (URL)*: la dirección
https **pública** del PDF (p. ej. `https://BUCKET.s3.amazonaws.com/fichas/producto.pdf`). Para cargarlas todas de una
vez, agrega la columna **Ficha técnica** a la planilla y usa *Pegar desde Excel* (sin esa columna, las fichas ya
cargadas no se tocan). En S3, el objeto debe poder abrirse sin iniciar sesión (prueba el enlace en una ventana
privada). Cada cotización lleva al final del PDF un enlace por ficha; la URL queda fija al emitir la cotización.

## 14. Logo y color de la marca

La bóveda usa dos imágenes, ambas en la carpeta pública `CARPETA_PUBLICA/branding/`:

| Dónde se ve | Variable | Formato recomendado |
|---|---|---|
| Barra lateral y páginas de inicio de sesión de la bóveda | `EMPRESA_LOGO` | **Cuadrado** (isotipo), PNG o SVG, fondo blanco o transparente, 256×256 px |
| Encabezado del PDF de cotización | `VENTAS_COT_LOGO` (vacío = el mismo de arriba) | **Logo completo**, PNG o JPG, fondo blanco, unos 900 px de ancho |

**14.1 Subir las imágenes (PC, PowerShell).** Desde la carpeta donde están:
```powershell
scp -P 65002 logo-isotipo.png logo-empresa.png USUARIO@IP:CARPETA_PUBLICA/branding/
```

**14.2 Apuntar a ellas (SSH)**, una línea a la vez:
```bash
cd PROYECTO
sed -i '/^EMPRESA_LOGO=/d; /^VENTAS_COT_LOGO=/d' .env
echo 'EMPRESA_LOGO=/branding/logo-isotipo.png' >> .env
echo 'VENTAS_COT_LOGO=/branding/logo-empresa.png' >> .env
chmod 644 CARPETA_PUBLICA/branding/*
php artisan config:cache && php artisan view:cache
```

**14.3 Revisar.** Abre `https://DOMINIO_BOVEDA/branding/logo-empresa.png` (debe verse la imagen) y recarga la bóveda con
Ctrl + F5. En una cotización, **Descargar PDF** debe mostrar el logo nuevo.

- **Color de la marca** (botones, enlaces, pestañas): `php artisan empresa:configurar --solo-marca` (pregunta también
  por el logo y lo copia a `branding/`) o la variable `EMPRESA_COLOR`, y `php artisan config:cache`.
- Los colores del PDF son aparte (`VENTAS_COT_COLOR` y `VENTAS_COT_ACENTO`, paso 13.1).
- Usa nombres de archivo nuevos al cambiar un logo (p. ej. `logo-empresa-2027.png`): los navegadores guardan la imagen
  anterior en caché por un tiempo.
- Las imágenes viven en la carpeta pública del servidor, no en el código: una actualización no las borra.

## 15. Seguimientos automáticos al cliente (opcional, 1.7.0)

Correos a los clientes a nombre de cada vendedor: acuse de recibo, seguimiento de cotización (3 y 7 días), aviso de
vencimiento (5 días antes) y reactivación (30 días sin movimiento o 90 desde que se perdió, solo con consentimiento).
**Vienen todos desactivados.**

1. **Tarea programada (hPanel)**: agrega la fila *Ventas: seguimientos al cliente* del paso 7 (`*/30`, cada 30
   minutos). Sin ella no sale nada de la cola (el acuse de recibo sí, porque usa la cola de correos).
2. **Remitente**: salen desde `MAIL_FROM_ADDRESS` (la casilla del paso 6) con el nombre del vendedor, p. ej.
   *"Ana Pérez | Mi Empresa"*; las respuestas llegan al correo del vendedor. Gmail permite unos 500 correos al día.
3. **Opcional (`.env`)**, luego `php artisan config:cache`:

   | Variable | Para qué | Por defecto |
   |---|---|---|
   | `VENTAS_SEGUIMIENTO_HORA` | Hora de Chile a la que sale la cola de cada día hábil | `11` |
   | `VENTAS_SEGUIMIENTO_POR_PASADA` | Máximo de correos cada 30 minutos | `40` |
   | `VENTAS_SEGUIMIENTO_RESPONDER_A` | A quién responden los acuses (aún sin vendedor) | el primer supervisor |

4. **Activar (supervisor, en la bóveda)**: *Ventas → Seguimientos → Plantillas*. En cada tipo, revisa el texto base,
   usa **Enviarme una prueba** y marca **Activo para todo el equipo**. Cada vendedor puede crear *Mi versión* del
   texto (su firma, su tono); si no, usa el base.
5. **Cómo funciona cada día**: a las 07:30 se arma la cola (aparece en el resumen diario de cada vendedor y en la
   pestaña); a la hora fijada salen. Antes, el vendedor puede **Ver o editar**, **Enviar ahora** o **No enviar**.
   Al enviar se vuelve a comprobar todo; si el cliente ya respondió y la cotización cambió de estado, no sale.
6. **Requisitos para que un prospecto reciba correos**: canal elegido *Correo* con su consentimiento (en la ficha o
   desde el buzón), sin pausa (*Pausar los correos automáticos* en la ficha) y sin baja. Los prospectos que ya
   existían toman su nombre para el saludo la próxima vez que alguien con su llave abra Ventas.
7. **Baja**: cada correo trae *date de baja aquí*. Quien la usa queda en *No contactar* y al vendedor le llega un aviso.
   Para volver a escribirle por correo hay que confirmar que aceptó de nuevo (queda en Auditoría).

Como se agregó a la política de privacidad lo de los correos automáticos, conviene subir la versión de la política
(`EMPRESA_POLITICA_VERSION` y `EMPRESA_POLITICA_FECHA`, luego `config:cache`).

## 16. Ayuda: asistente y ChatBot (1.9.0)

Todas las personas ven el botón **Ayuda** en la barra superior; los administradores, *Administración → ChatBot*.
No requiere configuración: la migración carga el banco inicial (101 preguntas sobre todas las funciones).

1. **Probar**: abre *Ayuda* con una cuenta de usuario y escribe, por ejemplo, "cómo comparto una clave". En
   *ChatBot → Probar* puedes simular cualquier perfil y módulos.
2. **Mantenerlo al día**: revisa cada semana *ChatBot → Sin respuesta* (lo que nadie encontró y las respuestas con 👎)
   y usa **Crear respuesta**. Las preguntas más consultadas y las de bajo % de utilidad están en la tabla.
3. **Perfiles**: *Todos*, *Administrador*, *Supervisor de Ventas*, *Vendedor* y *Custodio de la llave de la
   organización*. Una pregunta la ve quien tenga **alguno** de sus perfiles y, si se indica, el módulo.
4. **Formato de las respuestas**: `1.` pasos, `-` viñetas, `**negrita**`, enlaces `[Abrir Ventas](/ventas)`.
5. **Otra empresa**: *ChatBot → Exportar* genera un JSON; en la otra instalación, *Importar*. Las preguntas del banco
   que dependen de la configuración (horas, plazos, umbral de descuento) conviene revisarlas.
6. **Versiones futuras**: si una actualización trae preguntas nuevas, `php artisan ayuda:banco` las agrega; con
   `--actualizar` también pone al día el texto de las del banco que nadie editó. Las editadas en ChatBot no se tocan.

## 17. Academia Efecto Educativo → Bases de datos (1.10.0, opcional)

La Academia (`efectoeducativoacademia.com`) envía cada hora sus fichas a la bóveda: cuentas, cursos con avance y
certificado, logros y colegios. Llegan por `POST /api/academia` con una llave de conexión, la bóveda las **cifra al
recibirlas** para la responsable y para la llave de la organización (como el webhook del Buzón) y el navegador de la
responsable las incorpora a cuatro bases **Academia · Docentes | Cursos | Logros y certificados | Colegios** al abrir
*Bases de datos*. Las crea solas la primera vez, no duplica filas y conserva lo que se agregue en la bóveda
(comentarios, etiquetas).

1. Aplica la migración de la versión (`php artisan migrate --force`, ver *Actualizar a una versión nueva*) y agrega
   la pregunta nueva del asistente con `php artisan ayuda:banco`.
2. **Responsable** (cuenta activa, con su llave de cifrado creada y el módulo *Bases de datos*):
   ```bash
   php artisan academia:conexion --responsable=correo@empresa.cl
   ```
3. **Llave de conexión** (se muestra una sola vez; en el `.env` queda solo su huella `ACADEMIA_TOKEN_HASH`):
   ```bash
   php artisan academia:conexion --token
   ```
   Copia el bloque que imprime en `academia-app/config.php` de la Academia (antes de `'depuracion'`).
4. En la Academia: *Gestor → Servidor → Bóveda* → **Probar conexión** y **Sincronizar ahora**.
5. Con la cuenta responsable abre *Bases de datos*: aparece "Incorporando datos de la Academia…" y luego las bases.
6. `php artisan academia:conexion` (sin opciones) muestra el estado. Si cambias de responsable, usa en la Academia
   **Reenviar todo**. Lo no incorporado se borra a los `ACADEMIA_CONSERVAR_DIAS` (90) con la poda diaria.

## Problemas frecuentes

| Síntoma | Causa | Solución |
|---|---|---|
| `unzip`, `head` o `ls` "no se reconoce" | Se ejecutaron en PowerShell (`PS C:\>`) | Ejecutarlos en la ventana SSH |
| El zip pesa ~100 KB y falta `artisan` | Se empaquetó la capa, no el proyecto instalado | Paso 2 desde la carpeta del proyecto instalado |
| El zip quedó en `public_html/...` | Se subió con el Administrador de archivos | Moverlo a `~/` de inmediato (`mv`) y usar `scp` |
| `composer install`: *requires php >=8.4.1* | El lock se generó con PHP 8.4/8.5 | PC: `composer config platform.php 8.3.0`, `composer update`, `php artisan test`; subir `composer.json` y `composer.lock` |
| En el navegador: *Composer detected issues… PHP version ">= 8.3.0"* | El sitio web corre otra versión que la consola SSH | Subir PHP en el **dominio principal** (paso 1.2). Verificar con un `v.php` temporal (`<?php echo PHP_VERSION;`) y borrarlo |
| hPanel vuelve sola a la versión anterior de PHP | Es un subdominio: hereda la del dominio principal | Cambiarla en el dominio principal |
| Error 500 justo después del paso 5 | Falta el `.env` | Normal hasta terminar el paso 6 |
| `dominio.cl/boveda/` termina en 404 | `.htaccess` antigua | Usar la de `deploy/public_html/` (redirige a la portada) |
| No llegan los avisos del calendario | La cola no se procesa | Revisar el cron de cada minuto (paso 7) |
| `composer require …:^4.0`: *constraint appears too strict* | En Windows, `cmd` borra el `^` | Escribir `"maatwebsite/excel:4.*" "barryvdh/laravel-dompdf:3.*"` |
| Composer: *requires ext-gd … missing* (en el PC) | Extensión desactivada en `C:\php\php.ini` | Quitar el `;` de `extension=gd` y `extension=zip`; comprobar con `php -m` |
| `mysqldump`: *Access denied for user …* | Sesión SSH en **otra cuenta** de Hostinger, o contraseña mal escrita | Mirar el usuario en la línea `[uXXXX@servidor]`; usar el archivo `.cnf` tomado del `.env` (paso 10) |
| *The environment file is invalid* / error 500 tras cargar el ticket | Se pegaron varias líneas y `read` tomó otra como ticket | `sed -i '/^CHILECOMPRA_TICKET=/d' .env`, repetir `read` **solo**, `config:cache` |
| `client_loop: send disconnect` durante una sincronización | Hostinger corta sesiones sin salida | Liberar el candado y relanzar con `nohup` (paso 10) |
| Al guardar un formulario aparece `:root{--brand:…}` | Versión anterior a 1.1 (`marca.css` pasaba por la sesión) | Actualizar `routes/web.php` y `php artisan route:cache` |
| Ventas: "Aún no tienes la llave de N bases" (supervisor) | Fue nombrado después de que esas personas abrieran Ventas | Que el vendedor o un supervisor abra Ventas una vez; revisar con `ventas:configurar --estado` |
| Ventas: "Cambió la lista de supervisores…" al abrir por primera vez | Se cambió un rol mientras la página cargaba | Recargar la página |
| Ventas: no aparece la pestaña *Llave de la organización* | La cuenta no es administradora custodia de la llave | Solo la ve el administrador que creó la llave de la organización (al activar la primera cuenta) |
| Buzón: el formulario sale en blanco o "rechazó la conexión" en el sitio | El dominio de esa página no está en el sitio registrado (p. ej. falta la versión `www`) | `php artisan buzon:sitios --agregar` con la misma clave y ambos dominios; `config:cache` |
| Buzón: "El formulario no está disponible" | No hay supervisores de Ventas activos | Asignar el rol Supervisor (paso 11) |
| WPForms: "La llave de conexión no es válida" al probar | Llave mal copiada, renovada o de otro sitio | `php artisan buzon:sitios --token=clave`, `config:cache` y pegar la nueva |
| WPForms: el último envío dice "HTTP 503" | La bóveda no tiene supervisores de Ventas | Asignar el rol Supervisor (paso 11) |
| WPForms: el prospecto llega sin nombre o con todo en el mensaje | Etiquetas de los campos no reconocidas | Renombrar los campos como en el paso 12.7 (4) |
| Ayuda: el asistente dice "No pude cargar la ayuda" | Sesión vencida o caché de rutas antigua | Recargar; en el servidor `php artisan route:cache` |
| Ayuda: una pregunta no aparece a quien debería | Perfil o módulo de la pregunta | *ChatBot → Probar* con sus perfiles y módulos |
| Ficha técnica: el cliente ve "Access Denied" | El objeto de S3 no es público | Hacerlo público (o la carpeta) y probar el enlace en una ventana privada |
| Seguimientos: la cola se arma pero nada sale | Falta la tarea `ventas:seguimientos` (paso 7) o es fin de semana / fuera de 9 a 18 h | Agregar la tarea; revisar la salida en hPanel |
| Seguimientos: un correo quedó "Omitido" | Al enviar ya no correspondía (cotización aceptada, prospecto cerrado o con movimiento, baja) | Es lo esperado; el motivo se ve en *Últimos 60 días* |
| Seguimientos: "No se pudo enviar" | El servidor de correo rechazó el envío (límite diario de Gmail, clave de aplicación) | Revisar `storage/logs`; reintentar con *Ver o editar → Enviar ahora* |
| Buzón: llegan muchos envíos basura | Robots que pasan el campo trampa | Descartarlos en la bandeja; bajar `BUZON_LIMITE_DIA` en el `.env` |
| Cotización: el PDF sale sin logo | La imagen no carga (ruta mala, permisos o formato) | Abrir `https://DOMINIO_BOVEDA` + la ruta de `VENTAS_COT_LOGO`; corregir, `chmod 644` y `config:cache` (paso 14) |
| El logo de la barra lateral se ve cortado o muy chico | La imagen no es cuadrada | Usar un isotipo cuadrado en `EMPRESA_LOGO` (paso 14) |
| Cotización: no aparece el impuesto | El país del prospecto no está en `VENTAS_IMPUESTOS` o la cotización está marcada exenta | Elegir el país en la ficha o agregarlo a `VENTAS_IMPUESTOS` |
| Ventas: no llega el resumen de la mañana | Nada pendiente para hoy, resumen apagado, o falta la tarea `boveda:resumen-calendario` | Revisar *Avisos por correo*, el paso 7 y probar con `php artisan ventas:resumen --forzar` |
| Ventas: el seguimiento no se crea en el Calendario | La persona no tiene *Calendario* o nunca lo abrió | Asignar el módulo y abrir *Calendario* una vez |
| No se puede eliminar una cuenta: "tiene N prospecto(s) en Ventas" | Protección para no perder prospectos | Reasignarlos (paso 11, "Cuando alguien deja la empresa") |
| Tareas con `* * * * *` o `0,30` donde no corresponde | hPanel reescribe los minutos | Borrar y recrear la tarea (paso 7); revisar la lista al guardar |

## Otra empresa en el mismo plan

Repite los pasos 1 a 9 con **otro** dominio o subdominio, **otra** carpeta de proyecto (`/home/USUARIO/boveda-empresa`),
**otra** base de datos y su propio correo y administrador. Nunca compartas `.env`, base de datos ni `APP_KEY` entre
empresas. Si el dominio de la nueva empresa es un sitio aparte en hPanel, revisa su versión de PHP por separado.
El buzón (paso 12) se configura por empresa con sus propios sitios: nunca reutilices la clave de otra instalación.
Ventas también es opcional por empresa: se configura con el paso 11 (monedas, países y roles propios) y, si la
ficha necesita otros campos, con `config/ventas.php`. Sus cotizaciones (datos, diseño, impuestos) y su logo se ajustan
con los pasos 13 y 14. Mercado Público es opcional por empresa: cada instalación necesita **su propio** `CHILECOMPRA_TICKET` (la cuota de
10.000 consultas diarias es por ticket) y sus 4 tareas programadas. Sus datos iniciales pueden importarse desde otra
instalación con el paso 10 B.

## Actualizar a una versión nueva

PC: paso 2 (pruebas en verde) y paso 3. Luego, por SSH.

**Respaldo antes de tocar nada** (código + `.env` + `storage/` y base de datos, sin escribir la contraseña):
```bash
cp -a PROYECTO ~/respaldo-app-$(date +%Y%m%d)
cd PROYECTO && P=$(grep '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//'); U=$(grep '^DB_USERNAME=' .env | cut -d= -f2-); D=$(grep '^DB_DATABASE=' .env | cut -d= -f2-); printf '[client]\nuser="%s"\npassword="%s"\n' "$U" "$P" > ~/.boveda.cnf; chmod 600 ~/.boveda.cnf; unset P
mysqldump --defaults-extra-file=$HOME/.boveda.cnf "$D" > ~/respaldo-bd-$(date +%Y%m%d).sql; rm -f ~/.boveda.cnf; chmod 600 ~/respaldo-bd-*.sql; ls -lh ~/respaldo-bd-*.sql
```

**Actualización:**
```bash
cd PROYECTO
php artisan down
rm -rf ~/boveda-nueva && mkdir ~/boveda-nueva
unzip -q ~/boveda-deploy.zip -d ~/boveda-nueva
rm -rf ~/boveda-nueva/.env ~/boveda-nueva/storage ~/boveda-nueva/database/database.sqlite ~/boveda-nueva/bootstrap/cache/*.php
cp -r ~/boveda-nueva/. PROYECTO/
rm -rf ~/boveda-nueva
composer install --no-dev --optimize-autoloader --no-interaction
php artisan optimize:clear
P=CARPETA_PUBLICA
cp -r public/build public/offline public/icons public/sw.js public/manifest.json $P/
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
find PROYECTO -type d -exec chmod 755 {} + && find PROYECTO -type f -exec chmod 644 {} + && chmod 600 .env
php artisan up
rm -f ~/boveda-deploy.zip
```

- Así se conservan el `.env`, `storage/` (adjuntos, registros) y la configuración del servidor.
- No copies `public/index.php` ni `public/.htaccess` sobre la carpeta pública: esa carpeta usa las de `deploy/public_html/`.
- `php artisan migrate --force` solo agrega lo nuevo; los usuarios, productos, listas y tareas no se tocan.
- Después, repite la verificación del paso 8. Si algo falla, se vuelve atrás con
  `php artisan down; rm -rf PROYECTO; cp -a ~/respaldo-app-AAAAMMDD PROYECTO; cd PROYECTO; php artisan up`
  (y, solo si la base de datos se dañó, `mysql … < ~/respaldo-bd-AAAAMMDD.sql`).
- Si la nueva versión trae librerías nuevas (`composer.json`), instálalas primero en el PC y corre las pruebas.
- Borra los respaldos cuando la versión nueva lleve una semana funcionando.
- **Al pasar a 1.9.0:** la migración crea `help_articles` y `help_questions` y carga el banco del asistente. Paso 16.
- **Al pasar a 1.8.0:** una migración agrega `sales_products.ficha_url`; no cambia datos. Ver 13.5.
- **Al pasar a 1.7.0:** una migración agrega tres tablas (`sales_templates`, `sales_followups`, `sales_suppressions`)
  y columnas en `sales_leads` y `sales_inbox`; no cambia datos. Agrega la tarea programada del paso 7 y sigue el paso 15.
- **Al pasar a 1.6.0:** sin migraciones. Para formularios de WordPress, paso 12.7.
- **Al pasar a 1.5.0:** la migración crea `sales_products` y `sales_quotes` y agrega `primer_contacto_at`. Completa
  los datos del emisor (paso 13) antes de emitir la primera cotización.
- **Al pasar a 1.4.0:** la migración agrega la tabla `sales_inbox`. El buzón queda inactivo hasta registrar sitios
  (paso 12).
- **Al pasar a 1.3.1:** una migración agrega dos columnas a `users` (preferencias de avisos, encendidas). Sin
  tareas programadas nuevas.
- **Al pasar a 1.3.0 (Ventas):** la migración agrega `sales_leads` y dos columnas (`users.sales_role`,
  `data_lists.kind`/`org_key`); no modifica datos existentes. Agrega las variables `VENTAS_*` con
  `php artisan ventas:configurar` (o deja los valores por defecto) y sigue el paso 11.
