# Seguridad y cumplimiento

## 1. Principio: el servidor nunca ve datos en claro

Todo el cifrado ocurre en el navegador (`resources/js/crypto/vault-crypto.js`, Web Crypto API, sin
dependencias externas). El servidor guarda solo sobres cifrados y no tiene ninguna llave capaz de abrirlos.

```
contraseña maestra ──PBKDF2-SHA256 (600.000 it.)──▶ llave raíz ──HKDF──┬─▶ authKey  → se envía; el servidor guarda su hash bcrypt
                                                                       └─▶ wrapKey  → nunca sale del navegador
llave de bóveda (AES-256 aleatoria, una por usuario)
   ├─ envuelta con wrapKey ..................... users.protected_vault_key
   ├─ envuelta con la clave de recuperación .... users.recovery_vault_key
   ├─ sellada con la llave de la organización .. users.escrow_vault_key   (recuperación asistida)
   ├─ cifra la llave privada RSA del usuario ... users.protected_private_key
   └─ envuelve la llave de cada registro propio  vault_items.owner_key
llave de registro (AES-256 aleatoria, una por registro)
   └─ cifra {producto, usuario, contraseña, url, comentario} → vault_items.ciphertext
compartir: llave de registro sellada con la llave pública RSA del destinatario → item_access.sealed_key
revocar:   se rota la llave del registro y se vuelve a cifrar para quienes mantienen acceso
```

Cada sobre AES-GCM lleva un contexto autenticado (AAD): un sobre copiado a otro registro o a otro campo
no se descifra.

## 2. Qué ve cada actor

| Actor | Ve | No puede |
|---|---|---|
| Usuario | Sus registros y los compartidos con él | — |
| Administrador en la app | Nombres, correos, estado de cuentas, auditoría | Leer registros de otros |
| Administrador con acceso a la BD | Correos cifrados con APP_KEY, sobres cifrados, hashes | Leer registros (no tiene las llaves) |
| Hostinger / quien robe la BD + el `.env` | Correos y secretos 2FA (cifrados con APP_KEY) | Leer registros: siguen protegidos por contraseñas maestras |
| Quien robe la BD | Sobres cifrados | Ataque offline viable solo contra contraseñas maestras débiles; por eso hay política mínima y 600.000 iteraciones |

### Bases de datos internas

Cada base de datos tiene su propia llave AES-256-GCM, guardada envuelta con la bóveda del dueño
(o sellada con RSA para cada persona con quien se comparte). Se cifran en el navegador **la ficha**
(nombre, descripción, origen, finalidad, base de licitud, plazo y definición de campos) y **cada registro**.
El servidor solo conoce: cuántos registros hay, quién es el dueño, con quién se comparte y cuándo cambió.
Los sobres llevan AAD (`list:<uuid>`, `record:<lista>:<registro>`), así que un registro no puede
cambiarse de lista ni reutilizarse en otra sin que falle el descifrado. Importar (CSV, TXT, Excel) y
exportar (CSV, TXT, PDF) ocurre por completo en el navegador; solo queda en la auditoría *que* se exportó,
en qué formato y cuántos registros, nunca el contenido. El administrador no las ve, salvo que se las compartan.

### Calendario

Cada agenda tiene su llave (envuelta con la bóveda del dueño o sellada para quien la comparte) y cada
tarea tiene su propia llave, envuelta con la de la agenda **y sellada (RSA) para cada responsable**: así un
responsable sin acceso a la agenda abre solo la tarea que le asignaron.

| Va cifrado en el navegador | Queda en claro en el servidor (decisión para poder avisar por correo) |
|---|---|
| Nombre de la agenda y sus etiquetas de color, título, notas, prioridad y etiqueta de cada tarea, adjuntos y sus nombres | Fecha y hora, estado, quién creó la tarea, responsables, con quién se comparte cada agenda |

- Los correos de cambio de estado, asignación y resumen diario **no incluyen el título ni las notas**:
  solo quién, cuándo, el estado y un enlace.
- Adjuntos: se valida tipo (lista blanca por extensión **y** firma real del archivo) y tamaño en el navegador;
  el servidor vuelve a limitar tamaño y cantidad. Se guardan cifrados, fuera de la carpeta pública, con
  nombre `<uuid>.bin`, y se entregan como `application/octet-stream` + `nosniff` + descarga: aunque alguien
  forzara la subida de un script, el servidor nunca lo ejecuta ni lo sirve como página. Se borran a los
  14 días (`boveda:podar`), junto con los archivos huérfanos.
- Invitar a alguien sin cuenta crea una **solicitud** que un administrador aprueba; recién al activar su
  cuenta (con sus propias llaves) el navegador del dueño le sella la llave de la agenda.

### Trabajo sin conexión (Calendario)

- **Vincular un dispositivo** exige sesión + código de Google Authenticator. El servidor entrega un token
  aleatorio (64 caracteres) una sola vez y guarda solo su SHA-256. Vale 30 días, se revoca desde Mi perfil y
  el propio teléfono puede desvincularse. Con el token solo se sincroniza el Calendario (API `/api/sync`, sin
  sesión ni cookies).
- **En el teléfono solo hay datos cifrados** (IndexedDB): las mismas llaves protegidas y sobres que tiene el
  servidor. Abrir la app sin señal exige la contraseña maestra (se verifica localmente). Si se pierde el
  teléfono: desvincular desde Mi perfil; al intentar sincronizar, la app borra su copia.
- Se descargan las tareas de ayer a 7 días más, las atrasadas y sus adjuntos (cifrados). Los adjuntos
  creados sin señal quedan en el teléfono hasta subirse.
- **Bandeja de salida idempotente**: cada cambio tiene un identificador; el servidor guarda el resultado,
  así un reintento no duplica nada. Conflictos: el estado lo decide la hora real del cambio; si otra persona
  editó la misma tarea, el teléfono fusiona (título y prioridad: gana el servidor salvo que solo cambiaran
  localmente; notas: se conservan ambas, firmadas). Correos y auditoría indican "registrado sin conexión".
- El service worker guarda solo la página del calendario y sus archivos estáticos, nunca respuestas de `/api`.
- Riesgo residual: quien robe el teléfono **y** el token (sin la contraseña maestra) no puede leer nada, pero
  podría enviar cambios hasta que se revoque el dispositivo. Por eso la vinculación vence a los 30 días.

### Derechos del titular en las bases de datos (Ley 21.719)

- **La búsqueda ocurre en el navegador.** Como las bases van cifradas, ni el servidor ni el administrador pueden
  buscar a una persona en ellas. "Buscar personas" descifra en el navegador las bases a las que esa persona tiene
  acceso y compara correo, RUT, teléfono y nombre. El servidor no ve lo que se busca ni lo que se encuentra.
- **Solicitudes repartidas.** Un administrador registra la solicitud (folio, tipo, plazo legal). Cada persona con el
  módulo Bases de datos recibe un correo **sin** el dato del titular, revisa sus bases y deja un resumen con
  conteos. Quien no tiene bases queda resuelto de inmediato. Así se cubren también las bases privadas sin romper el
  cifrado.
- **Dato del titular en el servidor:** nombre, correo, RUT o teléfono de la solicitud se guardan cifrados con
  `APP_KEY` (el servidor los necesita para mostrarlos al equipo y para la lista de exclusión). Se conservan como
  constancia `BOVEDA_SOLICITUD_CONSERVAR_DIAS` (730) días desde el cierre y luego `boveda:podar` los elimina.
- **Anexo para el titular:** la copia de sus datos (antes de corregirlos o eliminarlos) se cifra en el navegador
  de quien revisa con una llave nueva, sellada con RSA solo para los administradores. El servidor no puede leerla
  y la **borra al cerrar** la solicitud. El certificado PDF se arma en el navegador del administrador.
- **Lista de exclusión:** quien pidió supresión u oposición se detecta (por correo, RUT o teléfono) al importar o
  al agregar un registro, para no volver a cargarlo.
- Cada acción queda en Auditoría con el folio: registro, revisión (conteos), eliminaciones, rectificaciones,
  exportaciones, prórroga, certificado y cierre.
- Límite conocido: si una base es de solo lectura para quien revisa, debe pedirle al dueño que aplique el cambio;
  el resumen lo deja indicado ("solo lectura").

### Ventas (prospectos)

- **Ficha cifrada de extremo a extremo.** Nombre, institución, cargo, contactos, notas y campos propios viven en la
  base "Leads" del vendedor (llave AES-256 propia). Esa llave se sella con RSA-OAEP para **cada supervisor** y para
  la **llave pública de la organización**. Nadie más, ni el administrador del servidor, puede leerla.
- **Lo que el servidor sí lee (D8, mínimo para el embudo):** etapa, temperatura, puntaje, país, monto y moneda,
  motivo de pérdida, origen, fechas de último contacto y próximo seguimiento, y el **canal** de contacto elegido.
  El **dato** de ese canal (un correo o un número) se guarda cifrado con APP_KEY —legible para el servidor, que lo
  necesita para seguimientos automáticos— junto con la fecha y versión del consentimiento; nunca vuelve al navegador.
  Si el cliente pide "no contactar", ese dato se borra.
- **Quién ve qué:** el vendedor, sus prospectos; los supervisores, los de todos; un administrador que **no** es
  supervisor no ve prospectos salvo que use la llave de la organización (custodios), y ese uso queda en Auditoría
  con nivel alto y avisa por correo al equipo.
- **Reasignar** no envía nada en claro: el navegador del supervisor (o del custodio) descifra cada ficha con la llave
  de la base de origen y la vuelve a cifrar con la de destino (el AAD incluye la base, así que un sobre no sirve en
  otra base). La tarea de seguimiento de la persona anterior no se transfiere.
- **Altas y bajas de supervisores:** al nombrar uno, su llave se sella desde el navegador del dueño o de otro
  supervisor la próxima vez que abran Ventas. Al quitar el rol, el servidor deja de entregarle las bases de
  inmediato; como en Bases de datos, la llave no se rota (re-cifrar todo sería lento): ver riesgos residuales.
- **Correos de Ventas** (resumen diario y avisos): solo llevan lo que el servidor ya conoce (etapa, temperatura,
  monto, país, fechas y el nombre de quien hizo el cambio) y un enlace a la ficha; nunca el nombre, la institución
  ni el contacto del prospecto. Igual pasan por el proveedor de correo, por eso cada persona puede apagarlos.
- Las bases Leads no se comparten fuera de los supervisores, no se borran con prospectos dentro y una cuenta con
  prospectos no se elimina sin reasignarlos. La supresión de un titular también elimina su fila del embudo.

### Cotizaciones y reportes de Ventas

- **Legible para el servidor:** catálogo (productos y precios) y, en cada cotización, ítems, cantidades, precios,
  descuentos, impuesto, totales, moneda, validez, estado y fechas. No son datos personales y el servidor los necesita
  para recalcular totales (no confía en el navegador), decidir si requiere aprobación, vencerla y reportar.
- **Cifrado con la llave de la base Leads:** atención (nombre de la persona), agendamiento, observaciones, datos de
  facturación y de despacho (AAD `quote:<base>:<cotización>`). Lo leen el vendedor dueño, los supervisores y, para
  reasignar, la llave de la organización. Al reasignar, el servidor exige recibir todas las cotizaciones re-cifradas.
- El PDF se arma en el navegador; el servidor solo registra en Auditoría quién lo descargó. El envío al cliente lo
  hace el vendedor desde su correo o WhatsApp (decisión de diseño: la bóveda nunca ve el PDF).
- La aprobación es un control de proceso: el descuento lo calcula el servidor con el precio de lista del catálogo.
  Una línea libre (sin producto del catálogo) no tiene precio de lista: su descuento es solo el que se escriba.
- Los comentarios al devolver o rechazar van en claro y por correo: la interfaz pide no escribir datos personales.
- Reportes: solo usan los datos legibles del embudo; nunca nombres ni contactos.
- **Fichas técnicas (1.8.0):** URL https legible en el catálogo y copiada en cada línea (no son datos personales). El
  servidor la toma del catálogo, nunca del navegador, así que un vendedor no puede poner un enlace propio en una
  cotización. La bóveda no descarga ni revisa el archivo: quien edita el catálogo responde de que la URL sea la correcta.

### Seguimientos automáticos al cliente (1.7.0)

- Para enviar correos que saluden por nombre, el servidor guarda **nombre e institución** de los prospectos cuyo canal
  elegido es el correo, cifrados con APP_KEY (como el dato de contacto). Los envía el navegador al guardar la ficha;
  si el canal deja de ser correo, se borran. El resto de la ficha (apellido, cargo, teléfonos, notas) sigue cifrado
  en el navegador.
- Los correos salen desde `MAIL_FROM_ADDRESS` con el nombre del vendedor y `Reply-To` del vendedor. El acuse de
  recibo se encola cifrado (`ShouldBeEncrypted`) en la tabla `jobs`. El texto que el vendedor edita en la cola se
  guarda cifrado con APP_KEY y se borra 30 días después del envío; el registro del envío (tipo, fechas, estado), al año.
- Requisitos que el servidor comprueba al enviar: canal correo, sin baja, sin pausa, prospecto abierto y cotización en
  estado Enviada (o, en reactivación, consentimiento y sin movimiento). Máximo un correo por prospecto al día y solo
  en horario hábil.
- **Baja:** enlace firmado (HMAC de Laravel con APP_KEY) que no se puede fabricar para otro correo; la confirmación es
  un POST (los antivirus de correo abren enlaces) y admite `List-Unsubscribe-Post` de un clic. Se guarda solo una
  huella HMAC-SHA256 del correo (no el correo). Levantar una baja exige confirmar que la persona volvió a aceptar y
  queda en Auditoría.
- Riesgo residual: quien controle el servidor (o APP_KEY) puede leer nombre, institución y correo de los prospectos con
  canal correo, y enviar correos en nombre de la empresa. Es el costo de los envíos automáticos.

### Asistente de ayuda (1.9.0)

- El banco de preguntas no contiene datos personales. El servidor entrega a cada persona solo las preguntas de sus
  perfiles y módulos (filtro en el servidor, no en el navegador); la búsqueda corre en el navegador y no sale a
  ningún servicio externo.
- Lo que alguien escribe y no tiene respuesta se guarda **sin su nombre ni su cuenta**, con correos, RUT y números
  largos enmascarados, junto a sus perfiles y la página; se borra a los 90 días. El panel pide no escribir
  contraseñas ni datos personales. Las preguntas respondidas solo suman un contador.
- Las respuestas solo enlazan rutas internas o https (nada de `javascript:`) y se insertan con `textContent`.
- Editar el banco es solo para administradores y queda en Auditoría.

### Buzón de prospectos (formulario de los sitios web)

- El formulario se sirve desde la bóveda dentro de un `<iframe>`, así que el código que cifra es el de la bóveda, no
  el del sitio que lo muestra: un WordPress vulnerado no puede leer ni alterar lo que escribe el visitante.
- Cada envío se cifra en el navegador del visitante (AES-256-GCM, AAD `inbox:<uuid>`) y la llave se sella con RSA-OAEP
  para cada supervisor de Ventas y para la llave de la organización. El servidor guarda solo el sobre, el sitio, el
  país, el canal elegido con su dato (cifrado con APP_KEY, como en Ventas) y la fecha y versión del consentimiento.
- Solo los dominios de `BUZON_SITIOS` pueden incrustarlo (CSP `frame-ancestors`); esa página no usa sesión ni
  cookies. Ninguna otra página de la bóveda se puede incrustar (`X-Frame-Options: DENY`).
- Spam: campo trampa y tiempo mínimo de llenado (los robots reciben "ok" y no se guarda nada), límite por IP por minuto
  y por día, y validación de forma y tamaño. Un atacante puede enviar sobres basura cifrados con las llaves públicas
  (son públicas por diseño): el supervisor los descarta y la poda borra los no asignados.
- Al asignar, la entrada se borra del buzón; el resultado es una ficha normal de la base Leads del vendedor.
- **Formularios propios por webhook (WPForms):** a diferencia del formulario incrustado, los datos viajan legibles
  (TLS) desde el servidor de WordPress a la bóveda, que los cifra al recibirlos para supervisores y organización y no
  guarda la versión legible. WordPress sí los procesa: WPForms Lite no guarda las entradas en su base, pero puede
  enviar un correo de notificación con todos los campos y, si se activa "Lite Connect", respaldarlos en los servidores
  de WPForms. Para minimizar: desactivar Lite Connect y dejar la notificación sin `{all_fields}`. Cada sitio tiene su
  llave de conexión (en la bóveda solo se guarda su huella SHA-256); si se filtra, solo permite dejar envíos en el
  buzón y se renueva con `buzon:sitios --token`.
- Riesgo residual: quien controle el servidor podría servir un formulario alterado que no cifre (mismo límite que el
  resto de la bóveda web, ver §5).

### Academia Efecto Educativo (bases de datos, 1.10.0)

- Igual que el webhook del Buzón: los datos viajan legibles (TLS) desde el servidor de la Academia a
  `POST /api/academia`, que los cifra al recibirlos (AES-256-GCM, AAD `academia:<uuid>`, llave sellada con RSA-OAEP
  para la responsable y la organización) y no guarda la versión legible (`academia_inbox`). La Academia sí tiene esos
  datos: es su origen.
- La llave de conexión vive en el `config.php` de la Academia; en la bóveda solo su huella SHA-256
  (`ACADEMIA_TOKEN_HASH`). Si se filtra, solo permite dejar sobres para la responsable; se renueva con
  `academia:conexion --token`. Ruta sin sesión ni cookies, con límite de 30 por minuto y validación de forma y tamaño.
- No viajan contraseñas, respuestas de evaluaciones, relatos ni fotos. Solo la responsable puede leer y vaciar la
  bandeja (`/api/academia/pendientes|procesados`); al incorporarlos, el navegador cifra cada fila con la llave de la
  base y la entrada se borra. Lo no incorporado se poda a los 90 días.

### Mercado Público (licitaciones de ChileCompra)

- **No es de conocimiento cero, a propósito.** Las licitaciones son datos públicos y el servidor tiene que
  leer las alertas (nombre, palabras clave, filtros) para revisarlas cada día y avisar por correo. Esas
  alertas y las búsquedas históricas quedan **sin cifrar** en la base de datos: el administrador del servidor
  podría ver qué rubros sigue cada persona. Ninguna clave, lista ni tarea pasa por este módulo.
- Solo lo usan quienes el administrador habilita en *Asignar módulos* (viene apagado). Al quitarlo, la persona
  deja de ver la sección y de recibir correos; sus alertas se conservan y se borran con su cuenta.
- El ticket de la API vive solo en el `.env` del servidor y nunca se escribe en los registros (se enmascara en
  los errores de conexión). Cada instalación usa su propio ticket.
- Cada alerta es de su dueño (403 a cualquier otra cuenta, queda en Auditoría); el avance de una búsqueda
  histórica solo lo ve quien la pidió. Exportar resultados queda registrado en la bitácora.
- La sincronización corre en tareas programadas con bloqueo (nunca dos a la vez) y respeta la cuota diaria
  y el límite de ráfaga de la API (150 ms entre llamadas, un reintento ante HTTP 429).

## 3. Recuperación (opción B elegida)

1. **Clave de recuperación personal** (160 bits, 8 grupos de 4): se muestra una sola vez al activar o al
   recuperar. Con ella + correo + Google Authenticator el usuario recupera su bóveda solo.
2. **Recuperación asistida**: la llave de bóveda de cada usuario también queda sellada con la llave pública de
   la organización. La llave privada de la organización la crea el primer administrador en su navegador y queda
   cifrada con *su* bóveda. Solo un administrador desbloqueado puede usarla.
   - Consecuencia: un administrador **puede** técnicamente restaurar el acceso de un usuario y, con ello,
     leer su bóveda. Por eso: se informa al activar (casilla obligatoria con registro), se declara en la
     política, se notifica por correo y queda en auditoría. La operación en pantalla llega en la Fase 3.
   - Si el administrador pierde su propio acceso y no hay otro administrador custodio, la llave de la
     organización se pierde. **Recomendación: tener al menos dos administradores** (la entrega de custodia
     al segundo administrador llega en la Fase 3).

## 4. Controles implementados

- **Módulos por persona** (`config/modulos.php`, middleware `modulo:`): el servidor rechaza (403, registrado en
  Seguridad) las rutas de un módulo no asignado; tampoco se puede compartir ni asignar tareas a quien no tiene
  ese módulo. Las lecturas de sobres propios que usa Mi perfil para transferir siguen disponibles.
- **Cuentas de prueba** (`usuarios:prueba`): comparten contraseña y 2FA; bloqueadas en producción salvo `--force`.
  Eliminarlas con `--eliminar` antes de usar el sistema con datos reales.

- Inicio de sesión en dos pasos: authKey y luego TOTP. Las llaves cifradas se entregan solo tras ambos.
- Códigos TOTP de un solo uso (no se acepta el mismo paso de tiempo dos veces).
- Bloqueo tras 5 intentos (contraseña o código) por 15 minutos, con correo al titular.
- Respuestas que no revelan si un correo existe (sal falsa estable, misma respuesta en recuperación,
  hash ejecutado aunque el usuario no exista).
- Tokens de invitación y recuperación de un solo uso, guardados como hash SHA-256. Los correos con
  token se envían sin cola para que el token no quede en la tabla `jobs`.
- Correo cifrado en BD + índice ciego HMAC para buscarlo.
- Sesión cifrada, 30 minutos, cookie `SameSite=Strict`, `Secure` en producción; regeneración al iniciar sesión.
- La llave de bóveda descifrada vive en `sessionStorage` de la pestaña y se borra por inactividad
  (15 minutos), al bloquear o al salir.
- CSP estricta en producción (`script-src 'self'`, sin estilos ni scripts en línea), HSTS,
  `X-Frame-Options: DENY`, `no-store` en páginas autenticadas.
- Alerta por correo de inicio de sesión desde un navegador nuevo.
- Cuenta suspendida → su sesión abierta se cierra en la siguiente petición.

## 5. Riesgos residuales (conocidos)

- **XSS**: si alguien lograra ejecutar un script en la página, podría leer la llave en `sessionStorage`.
  Mitigación: CSP estricta, sin HTML de usuario en Fase 1 (en Fase 2 todo dato descifrado se inserta con
  `textContent`, nunca `innerHTML`).
- **Servidor comprometido**: quien controle el servidor podría servir JavaScript alterado que capture la
  contraseña maestra. Es el límite de toda bóveda web; se mitiga protegiendo el acceso a hPanel/SSH con 2FA.
- **Quitar acceso a una base de datos no rota su llave** (a diferencia de los productos): re-cifrar miles
  de registros en el navegador sería lento. El servidor deja de entregarle los sobres de inmediato, pero
  si esa persona guardó antes la llave de la lista (por ejemplo, manipulando su navegador) y luego
  obtuviera una copia de la base de datos, podría leer la versión de ese momento. Para datos muy sensibles,
  tras quitar un acceso se puede crear una base nueva y mover los registros (se re-cifran con otra llave).
  Las exportaciones ya descargadas quedan fuera del control de la app.
- **Quitar acceso a una agenda o a un responsable no rota llaves** (igual que en Bases de datos): el
  servidor deja de entregarle los sobres de inmediato. Para tareas muy sensibles, crea una tarea nueva.
- **Metadatos del calendario**: quien administre la base de datos ve fechas, estados y quién trabaja con
  quién (no el contenido). Fue una decisión explícita para habilitar avisos y recordatorios.
- **Ventas:** quien administre la base de datos ve el embudo (etapas, montos, países, fechas, canal elegido) y, con
  APP_KEY, el dato del canal de contacto y, si ese canal es el correo, el nombre y la institución para el saludo de
  los correos automáticos (1.7.0); no ve apellidos, cargos, teléfonos ni notas. Un supervisor que pierde el rol
  pudo haber guardado antes la llave de una base Leads (mismo caso que Bases de datos); si eso preocupa, reasignar
  sus prospectos a una base nueva los re-cifra con otra llave.
- **APP_KEY**: si se pierde, no se pueden leer correos ni secretos 2FA. Respaldarla fuera del servidor.
- La recuperación con clave personal no puede verificar en el servidor que la llave nueva sea la misma;
  si alguien con correo + teléfono enviara material inválido, el administrador puede restaurar con la
  llave de la organización.

## 6. Ley 21.719 — qué cubre la app

| Exigencia | Dónde |
|---|---|
| Deber de información (art. 14 ter): responsable, contacto, datos tratados, finalidad, base de licitud, destinatarios, transferencias, seguridad, conservación, derechos, Agencia | `/privacidad`, alimentada por `empresa:configurar` |
| Registro de aceptación con versión | tabla `consents` |
| Seguridad desde el diseño / minimización | conocimiento cero; correo cifrado; auditoría sin contenido |
| Plazos de conservación | `boveda:podar` (auditoría `BOVEDA_AUDITORIA_DIAS`, tokens vencidos) |
| Supresión | `cascadeOnDelete` en todas las tablas del usuario; pantalla en Fase 4 |
| Acceso y portabilidad | exportación descifrada en el navegador, Fase 4 |
| Registro de bases de datos de contactos: origen, finalidad, base de licitud y plazo (opcionales, por lista) | Bases de datos → "Campos y datos"; aviso en pantalla al vencer el plazo |
| Trazabilidad de extracciones de datos | evento `lista.exportada` en Auditoría |
| Notificación de incidentes | alertas por correo de seguridad; protocolo organizacional fuera del software |

**Fuera del software** (corresponde a cada empresa): designar responsable, revisar la plantilla de política
con su asesor legal, contrato de encargo con el proveedor de hosting, protocolo de brechas, y responder
solicitudes de titulares en plazo.
