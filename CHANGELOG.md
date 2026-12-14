# Historial de versiones

## 1.10.2 — 2026-12-14

- Academia: la responsable se busca por la huella del correo (`User::findByEmail`). El correo de las cuentas se guarda
  cifrado, así que la búsqueda por la columna `email` nunca la encontraba: la Academia recibía 503 y
  `academia:conexion --responsable` decía que la cuenta no existía.

## 1.10.1 — 2026-12-14 (revisión de la integración con la Academia)

- `public/build` recompilado: la interfaz compilada del repositorio (la que usa el instalador) no incluía aún la
  incorporación de la Academia en *Bases de datos*.
- Auditoría: los totales de `academia.incorporado` (creados, actualizados, eliminados) ya no se suman de más cuando
  una vuelta se envía en varios lotes.

## 1.10.0 — 2026-12-09 (Academia Efecto Educativo → Bases de datos)

- **Conexión con la Academia**: `POST /api/academia` (llave Bearer, sin sesión) recibe cada hora las fichas de la
  Academia y las cifra al llegar para la responsable y la llave de la organización (`academia_inbox`); `GET` prueba la
  conexión. El servidor no guarda nada legible.
- Al abrir **Bases de datos**, el navegador de la responsable incorpora lo recibido en cuatro bases: **Academia ·
  Docentes** (datos de la cuenta, fecha de registro, último acceso, nivel, cursos, horas, certificados, insignias),
  **Academia · Cursos** (estado, avance, inicio, término, certificado y verificación), **Academia · Logros y
  certificados** y **Academia · Colegios**. Se crean solas, no duplican filas (uuid por clave), conservan comentarios y
  etiquetas propios y borran lo eliminado en la Academia.
- Comando `php artisan academia:conexion --responsable=correo --token`; poda de lo no incorporado a los 90 días;
  eventos de auditoría `academia.recibido` y `academia.incorporado`.

## 1.9.1 — 2026-11-10 (instalador para cualquier empresa)

- **Paquete de instalación completo** `boveda-instalador-v1.9.1.zip`: la aplicación con la interfaz ya compilada (no
  hace falta Node ni un computador de desarrollo), el plugin de WordPress y la guía **`INSTALACION.md`** (también en
  `.html`), paso a paso desde cero: dominio y SSL, PHP, base de datos, correo, SSH, instalador, cron, perfiles,
  módulos opcionales, logo, respaldos y problemas frecuentes.
- **Instalador por SSH** `scripts/instalar-servidor.sh`: revisa PHP y extensiones, crea el proyecto Laravel, aplica la
  Bóveda, instala dependencias, prepara la carpeta pública (`index.php` y `.htaccess`), abre `empresa:configurar` y
  muestra las tareas programadas con las rutas reales.
- Nuevo comando **`php artisan boveda:env CLAVE "valor"`** para cambiar ajustes del `.env` sin editarlo a mano (no
  duplica líneas, respeta comillas, `--secreto` para contraseñas, `--ver` para consultar) y aplicar el cambio.
- `DESPLIEGUE.md` queda como referencia detallada con ejemplos genéricos; los datos de la instalación de EE pasan a
  `INSTALACION-EE.md` (no se incluye en el paquete).

## 1.9.0 — 2026-11-10 (Ayuda: asistente por perfil)

- **Botón Ayuda** en la barra superior de todas las páginas: abre un panel de chat donde cada persona escribe su duda
  con sus palabras. El asistente busca en el banco de preguntas (sin IA ni servicios externos; entiende sinónimos,
  formas del verbo y errores de tipeo) y responde con pasos, negritas y enlaces directos a la pantalla. Sugiere
  preguntas de la sección donde está, muestra todos los temas, ofrece preguntas relacionadas y "¿Te sirvió? 👍 👎".
- **Por perfil**: cada pregunta tiene perfiles (Todos, Administrador, Supervisor de Ventas, Vendedor, Custodio de la
  llave de la organización) y, opcional, un módulo requerido. El servidor entrega solo las del perfil actual, que se
  calcula en cada consulta: al dar o quitar el rol Administrador (o un rol de Ventas) cambia de inmediato.
- **Administración → ChatBot**: crear, editar, ocultar y eliminar preguntas (con vista previa), filtros por categoría
  y perfil, consultas y % de utilidad, **Sin respuesta** (lo que nadie encontró, agrupado, con "Crear respuesta"),
  **Probar** como un perfil y módulos, **Exportar** e **Importar** el banco en JSON (para otra empresa).
- **Banco inicial de 101 preguntas** (`database/data/ayuda-banco.php`) sobre todas las funciones actuales, cargado por
  la migración. `php artisan ayuda:banco` agrega las nuevas de versiones futuras sin tocar las editadas en ChatBot.
- Preguntas sin respuesta: sin el nombre de quien pregunta, con correos, RUT y números enmascarados; se borran a los
  90 días (`AYUDA_CONSERVAR_DIAS`).

## 1.8.0 — 2026-11-10 (Ventas: fichas técnicas)

- **Ficha técnica por producto** en *Ventas → Catálogo*: campo *Ficha técnica (URL)* (https, p. ej. un PDF público
  en S3) con botón para abrirla. Al pegar desde Excel, columna opcional *Ficha técnica*; si no viene, se conservan
  las fichas ya cargadas.
- **En la cotización**: cada línea del catálogo muestra el enlace a su ficha (o avisa si el producto no tiene). El
  servidor copia la URL del catálogo en la línea (no la acepta del navegador) y queda fija al emitir: si después
  cambia en el catálogo, la cotización conserva la que se ofreció.
- **PDF**: nueva sección *Fichas técnicas* con un enlace clicable "Ver ficha técnica" por producto (sin repetir).

## 1.7.0 — 2026-11-10 (Ventas: seguimientos automáticos al cliente)

- **Ventas → Seguimientos**: correos automáticos a los clientes, a nombre de cada vendedor (salen desde
  `MAIL_FROM_ADDRESS`; las respuestas llegan al correo del vendedor). Cuatro tipos, cada uno se activa por separado:
  - **Acuse de recibo**: de inmediato, cuando llega un prospecto al buzón (formulario o WPForms) que eligió el correo.
  - **Seguimiento de cotización**: a los 3 y 7 días de marcarla como enviada, si sigue sin respuesta.
  - **Aviso de vencimiento**: 5 días antes de que venza una cotización enviada.
  - **Reactivación**: prospectos abiertos sin movimiento en 30 días o perdidos hace 90; solo con consentimiento,
    una vez cada 180 días.
- **Cola diaria**: cada día hábil a las 07:30 (junto con el resumen) se arma la cola, que sale a las 11:00. El vendedor
  la ve en la pestaña y en su resumen diario, y puede ver, editar, enviar ahora o cancelar cada correo. Al enviar se
  vuelve a comprobar todo (etapa, estado de la cotización, pausa, baja, consentimiento) y sale como máximo un correo
  por prospecto al día.
- **Plantillas**: texto base del equipo (lo editan y activan los supervisores) y versión propia de cada vendedor.
  Variables `{nombre}`, `{institucion}`, `{vendedor}`, `{folio}`, `{total}`, `{vence}`…; lo que va entre `[[ ]]` se
  omite si falta un dato. Vista previa y "Enviarme una prueba".
- **Baja de un clic** en cada correo (también el botón "Cancelar suscripción" de Gmail/Outlook): el prospecto pasa a
  "No contactar", se cancelan sus correos y se guarda solo la huella del correo para no volver a escribirle.
  Volver a ponerle el correo exige confirmar que aceptó de nuevo (queda en Auditoría). Al vendedor le llega un aviso.
- En la ficha: **pausar los correos automáticos** de ese prospecto y ver los enviados.
- Para saludar por nombre, el servidor guarda el **nombre e institución** de los prospectos con canal correo, cifrados
  con APP_KEY como el dato de contacto (el resto de la ficha sigue cifrado en el navegador).
- Nueva tarea programada `ventas:seguimientos` (cada 30 minutos). `buzon:sitios` aplica sus cambios solo
  (regenera la caché de configuración).

## 1.6.0 — 2026-11-10 (buzón: formularios propios de WordPress)

- **Formularios propios por webhook** (opción B): el plugin de WordPress **"Bóveda – Buzón de prospectos"**
  (`integraciones/wordpress/boveda-buzon`) envía cada formulario de **WPForms, también la versión gratuita**, al buzón
  de Ventas. Ajustes en *Ajustes → Bóveda (buzón)*: dirección, llave de conexión, formularios a enviar, **Probar
  conexión** y estado del último envío; si un envío falla, avisa por correo al administrador del sitio (sin datos).
- La bóveda **cifra cada envío al recibirlo** (llave AES nueva sellada con RSA-OAEP SHA-256 para los supervisores y la
  organización, igual que el formulario incrustado) y no guarda la versión legible. Llega a la misma *Bandeja de
  entrada*, con el nombre del formulario y la página de origen.
- Reconoce los campos por su etiqueta (Nombre, Institución/Colegio, Cargo, País, Correo, WhatsApp/Teléfono, Interés,
  Mensaje, "¿Cómo prefieres que te contactemos?", casilla de aceptación); lo que no reconoce se agrega al mensaje. Sin
  casilla de aceptación no queda consentimiento para seguimientos automáticos.
- Llave de conexión por sitio: `php artisan buzon:sitios --token=clave` (se muestra una vez; se guarda solo su huella).
  Endpoint `POST /api/buzon/{sitio}`; reintentos con el mismo `uuid` no duplican.

## 1.5.0 — 2026-11-09 (Ventas: cotizaciones y reportes)

- **Catálogo de productos** (supervisores, pestaña *Catálogo*): código, nombre, descripción, unidad y precio por moneda;
  uno a uno o pegando una tabla desde Excel (actualiza por código). Productos ocultos no se ofrecen al cotizar.
- **Cotizaciones desde la ficha del prospecto:** ítems del catálogo o líneas libres, cantidad, precio, descuento por
  línea y general, impuesto según el país (IVA 19 %, IGV 18 %, IVU 11,5 %; configurable, con opción "exento"),
  validez (30 días), atención, agendamiento, observaciones, datos de facturación y de despacho. Folio `COT-AAAA-NNNN`.
- **El servidor recalcula los totales** y el descuento total respecto del precio de lista del catálogo (un precio
  rebajado a mano también cuenta). Sobre 10 % (`VENTAS_COT_APROBACION_PCT`) la cotización queda **por aprobar**: los
  supervisores reciben un correo, la aprueban o la devuelven con un comentario; el vendedor recibe el resultado.
- Estados: borrador → por aprobar → lista → enviada → aceptada / rechazada / vencida (vence sola al pasar la validez).
  "Enviada" pasa el prospecto a Cotizado; "Aceptada" lo pasa a Ganado con el monto de la cotización.
- **PDF con el diseño de la cotización modelo de la empresa** (encabezado con logo y datos del emisor, datos de contacto,
  productos, observaciones, totales, vigencia, facturación, despacho y aceptación), generado en el navegador. Mientras
  no está emitida sale marcada "BORRADOR". Emisor, colores, logo y texto de observaciones por `.env` (`VENTAS_COT_*`).
- **Privacidad:** ítems y totales legibles (no son datos personales); atención, facturación, despacho y observaciones
  van cifrados con la llave de la base Leads. Al reasignar un prospecto también se re-cifran sus cotizaciones.
- **Reportes** (pestaña *Reportes*; cada vendedor los suyos, gerencia todos con filtro): resumen del período, embudo,
  por vendedor (nuevos, abiertos, ganados, perdidos, tasa de cierre, monto, tiempo de respuesta), por origen y país,
  motivos de pérdida, ganados por mes, cotizaciones (emitidas, aceptadas, montos, días hasta aceptación) y productos
  vendidos. Descarga en CSV.
- Nuevo dato `primer_contacto_at` para medir el tiempo de respuesta. El resumen diario muestra al supervisor las
  cotizaciones por aprobar.
- El logo de la barra lateral mantiene sus proporciones (sobre fondo blanco) aunque no sea cuadrado.
- Corrección (todas las secciones): en el celular, los paneles largos (ficha, editor) dejaban parte del contenido fuera
  de la hoja.

## 1.4.0 — 2026-11-08 (Ventas: buzón de prospectos desde los sitios web)

- **Formulario de contacto para incrustar** (`/formulario/<sitio>`) en WordPress o cualquier sitio con un `<iframe>`
  (con ajuste automático de altura). Campos: nombre, institución, cargo, país, correo, WhatsApp, interés, mensaje,
  canal preferido y consentimiento con enlace a la política de privacidad.
- **Cifrado en el navegador del visitante:** llave AES nueva por envío, sellada para cada supervisor de Ventas y
  para la llave de la organización. Ni el sitio web ni el servidor leen el nombre, la institución ni el mensaje;
  solo el país, el canal elegido (su dato, cifrado con APP_KEY) y la constancia del consentimiento.
- Solo los dominios configurados pueden mostrarlo (CSP `frame-ancestors`); el resto de la bóveda sigue sin poder
  incrustarse. Sin sesión ni cookies. Contra spam: campo trampa, tiempo mínimo de llenado, límite por IP.
- **Bandeja de entrada** en Ventas (solo supervisores): se ve lo que escribió la persona, se asigna a alguien (la
  ficha se vuelve a cifrar para su base Leads con origen "Chat del sitio web" y el detalle del sitio y la página)
  o se descarta. Aviso por correo a los supervisores al llegar cada prospecto, aviso al vendedor al recibirlo, y la
  bandeja aparece en el resumen diario. Revisa la lista de exclusión antes de asignar.
- Entradas sin asignar se eliminan a los 60 días (`BUZON_CONSERVAR_DIAS`). Supervisores nombrados después reciben
  la llave de las entradas pendientes desde el navegador de otro supervisor.
- `php artisan buzon:sitios`: lista los sitios con su dirección y el código para pegar; `--agregar`, `--quitar=` y
  `--politica=` para administrarlos (variables `BUZON_*`).
- Corrección: el ajuste automático de altura informaba el alto de la página dentro del iframe (que crece con el
  iframe) y el formulario crecía sin fin; ahora mide solo el contenido.

## 1.3.1 — 2026-11-07 (Ventas: avisos por correo)

- **Resumen diario de Ventas** (07:30 de Chile): seguimientos de hoy y vencidos de cada persona, con etapa,
  temperatura, monto y país, y un enlace que abre la ficha. Los supervisores reciben además el estado del equipo
  (vencidos y de hoy por vendedor) y lo de ayer (nuevos, ganados, perdidos). Sale con la tarea programada del resumen
  del calendario (`boveda:resumen-calendario` lanza `ventas:resumen`): no hay que crear otra en hPanel.
- **Avisos inmediatos** cuando otra persona agrega un prospecto a tu base o cambia la etapa de uno tuyo, y a los
  supervisores cuando alguien gana o pierde uno. Los cambios propios no generan correos.
- **Avisos por correo** (botón en Ventas): cada persona enciende o apaga el resumen y los avisos (ambos vienen
  encendidos). Los correos no llevan nombres ni instituciones: van cifrados.
- Corrección: en la ficha del prospecto las casillas "Crear el seguimiento como tarea" y "El cliente aceptó…" se
  estiraban y empujaban su texto fuera del panel.

## 1.3.0 — 2026-11-06 (módulo Ventas, fase A)

- Nuevo módulo **Ventas** (apagado por defecto). En *Asignar módulos* se marca y se elige el rol: **Vendedor** (sus
  prospectos) o **Supervisor** (los de todos, crea prospectos para cualquiera y reasigna).
- Cada persona tiene una base **"Leads"** que se crea sola la primera vez que abre Ventas: cifrada en su navegador y
  sellada para todos los supervisores y para la **llave de la organización**. Es una base más en Bases de datos
  (búsqueda, exportación, derechos del titular, lista de exclusión). Los sellos de supervisores nombrados después se
  completan solos cuando el dueño o un supervisor abre Ventas; quien deja de ser supervisor pierde el acceso.
- **Tablero por etapa** (arrastrar para mover), **lista**, filtros (vendedor, temperatura, origen, seguimiento) y
  resumen del embudo: abiertos, monto en curso por moneda, seguimientos vencidos, ganados y tasa de cierre.
- **Ficha del prospecto** cifrada (campos estándar + campos propios de `config/ventas.php`) y datos comerciales
  legibles por el servidor (D8): etapa, temperatura, puntaje (con sugerencia), país, monto y moneda, motivo de
  pérdida, último contacto y próximo seguimiento.
- **Cómo quiere ser contactado** (D4): correo, WhatsApp, teléfono o no contactar, con consentimiento obligatorio.
  Solo el dato de ese canal queda legible para el servidor, cifrado con APP_KEY, con fecha y versión del texto.
- **Seguimiento en el Calendario:** al fijar el próximo contacto se crea una tarea cifrada "Seguimiento: …" en la
  agenda propia (y se cierra la anterior).
- **Reasignación:** el supervisor elige otra persona en la ficha; un administrador custodio usa la pestaña
  *Llave de la organización* para pasar todos los prospectos de una persona a otra (D3). La ficha se vuelve a cifrar
  en el navegador para la base de destino; aviso por correo a quien entrega, recibe y (por la vía de la organización)
  a los supervisores. Abrir una base con la llave de la organización queda en Auditoría con nivel alto.
- Registros importados a la base Leads desde Bases de datos aparecen en la etapa Nuevo y se incorporan al embudo al
  guardarlos o moverlos (forma de traer el CRM actual).
- Protecciones: no se puede borrar una base Leads con prospectos, ni compartirla fuera de los supervisores, ni quitar
  a un supervisor desde Bases de datos, ni eliminar una cuenta que todavía tiene prospectos; suprimir un registro
  (derechos del titular) también lo saca del embudo.
- `php artisan ventas:configurar`: asistente para otra empresa (monedas, países, plazo de seguimiento, nombre de la
  base, quién vende y quién supervisa) y `--estado` para revisar bases y sellos pendientes. Variables `VENTAS_*`.
- Auditoría: categoría Ventas (base creada o sellada, prospecto creado o eliminado, cambio de etapa, reasignación,
  uso de la llave de la organización) y cambio de rol en Ventas. Política de privacidad actualizada.

## 1.2.0 — 2026-11-05 (derechos del titular en Bases de datos)

- **Buscar personas:** pestaña nueva y botón desde el buscador de Bases de datos. Busca un correo, RUT, teléfono o
  nombre dentro de todas las bases a las que se tiene acceso (en el navegador; el servidor no ve la búsqueda).
  Coincidencias por correo/RUT/teléfono se marcan solas; por nombre, se revisan a mano.
- Acciones en varias bases a la vez: **rectificar** un campo, **eliminar** y **exportar copia** (CSV).
- **Solicitudes de datos (Ley 21.719):** los administradores registran solicitudes con folio (SOL-AAAA-NNNN), tipo,
  plazo legal (30 días corridos, prórroga única de 30; bloqueo: 2 días hábiles) y avisan por correo al equipo sin
  incluir el dato del titular. Cada persona revisa sus bases y marca su resultado; al completarse se avisa a los
  administradores.
- **Certificado PDF** de atención con el resumen por persona y **anexo con los datos del titular**, cifrado solo
  para administradores y eliminado del servidor al cerrar la solicitud.
- **Lista de exclusión:** al importar o agregar registros se detecta a quien pidió supresión u oposición.
- Política de privacidad: plazo de conservación de las solicitudes.

## 1.1.0 — 2026-11-04 (módulo Mercado Público)

- Nuevo módulo **Mercado Público** (licitaciones de ChileCompra), traído desde DidaxiaHub con la misma lógica de negocio:
  sincronización en dos etapas, cuota diaria propia (10.000, margen 1.500), pausa de 150 ms y reintento ante HTTP 429,
  búsqueda simple, análisis de mercado con 21 filtros y 4 secciones, compras registradas, alertas por correo
  (máx. 3 + "y N más"), recordatorio de cierre, lenguaje natural con búsquedas históricas en segundo plano,
  exportación a Excel y PDF, historial de ventas por RUT (el de la empresa) con oportunidades del mismo rubro.
- Se habilita por persona en *Asignar módulos* (apagado por defecto). Página de sincronización para administradores.
- Adaptaciones: ticket en `config/mercado_publico.php` (compatible con `config:cache`), fechas de la API convertidas a UTC
  y "hoy" en hora de Chile, vistas sin JavaScript ni estilos en línea (CSP), correos con la plantilla de la bóveda,
  comandos `mercado:*` con bloqueo contra ejecuciones simultáneas, auditoría de alertas, exportaciones y sincronización.
- Correcciones respecto del original: `tipo_comprador` y `proveedor_rut_normalizado` faltaban en `$fillable` (se
  descartaban al guardar); las alertas diarias se saltaban un día por los decimales de `diffInDays` en Carbon 3; el
  avance de una búsqueda histórica ajena se podía ver cambiando el número; la clasificación de compradores no
  reconocía nombres con tildes; los filtros de la búsqueda avanzada ahora se validan.
- `php artisan mercado:importar`: copia licitaciones exportadas de otra instalación (tablas `imp_chilecompra_*`)
  sin gastar cuota; salta las existentes, convierte fechas a UTC y recalcula tipo de comprador y RUT.
- Protecciones ante tareas programadas mal configuradas: `boveda:resumen-calendario` sale una vez al día y
  `mercado:sincronizar` no repite el mismo día antes de 6 horas (`--forzar` para repetir).
- Corrección general: `/marca.css` ya no pasa por la sesión (después de guardar un formulario la página podía
  terminar mostrando ese CSS). Mercado Público redirige a páginas explícitas en vez de "volver atrás".
- Dependencias nuevas: `maatwebsite/excel` ^4.0 y `barryvdh/laravel-dompdf` ^3.1. Política de privacidad: se informa
  el tratamiento del módulo.

## 1.0.1 — 2026-10-26 (documentación de despliegue)

- `DESPLIEGUE.md` reescrito a partir de la instalación real en Hostinger: paso a paso para otra empresa, protección, verificación, problemas frecuentes y actualización.
- `deploy/public_html/`: `index.php` con ruta absoluta (`RUTA_PROYECTO`) y nueva `.htaccess` (HTTPS obligatorio, redirección al dominio de la Bóveda, archivos ocultos bloqueados, encabezado Authorization para la app sin conexión).
- Instaladores locales: fijan `composer config platform.php 8.3.0` para que las dependencias funcionen en Hostinger aunque el computador tenga PHP 8.4 o superior.

## 1.0.0 — 2026-10-21 (primera versión para producción)

- Bóveda con cifrado de conocimiento cero, Google Authenticator, invitaciones por correo y recuperación (clave personal + custodia de la organización).
- Mis claves de aplicación: productos con contraseña y comentarios, compartir (ver / editar), transferir la bóveda.
- Bases de datos internas: listas cifradas, campos estándar y personalizados, pegar desde Excel, importar CSV/TXT/XLSX, exportar CSV/TXT/PDF.
- Calendario: agenda compartible, tareas y subtareas, estados, etiquetas de color, filtros, adjuntos cifrados (14 días), avisos por correo, invitación externa con aprobación, exportar.
- Calendario sin conexión: app instalable (PWA), dispositivos de confianza (30 días), sincronización automática con aviso.
- Administración: usuarios, asignar módulos, auditoría (bitácora, estadísticas, seguridad e incidentes Ley 21.719).
- Herramientas: `empresa:configurar`, `usuarios:invitar`, `usuarios:prueba`, `boveda:podar`, `boveda:resumen-calendario`.
