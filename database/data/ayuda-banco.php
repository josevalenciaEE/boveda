<?php

/*
 * Banco inicial del asistente de ayuda (1.9.0). Lo carga la migración y `php artisan ayuda:banco`.
 * Para cambiar una respuesta en producción, edítala en Administración → ChatBot (no aquí): las editadas allí
 * no se pisan al actualizar. Aquí se agregan preguntas nuevas para todas las instalaciones.
 *
 * perfiles: todos | admin | supervisor | vendedor | custodio · modulo: claves, calendario, listas, mercado_publico,
 * ventas, usuarios, auditoria (o null). Formato de respuesta: 1. pasos, - viñetas, **negrita**, [texto](/ruta).
 */

return [
    [
        'clave' => 'inicio-que-es',
        'categoria' => 'Primeros pasos',
        'titulo' => '¿Qué es la bóveda y para qué sirve?',
        'variantes' => ['qué puedo hacer en la plataforma', 'para qué sirve esta plataforma', 'qué es esto'],
        'respuesta' => 'La bóveda es la plataforma interna para guardar y compartir información de trabajo de forma **cifrada**: claves de aplicaciones, bases de datos de contactos, tu calendario de tareas y, si te lo habilitan, Mercado Público y Ventas.

Todo se cifra en tu navegador con tu **contraseña maestra** antes de llegar al servidor: ni el administrador puede leer tus datos.

En el menú lateral ves solo los módulos que el administrador te asignó.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'inicio-modulos-faltan',
        'categoria' => 'Primeros pasos',
        'titulo' => 'No veo un módulo en el menú (Ventas, Mercado Público, Calendario…)',
        'variantes' => ['no me aparece ventas', 'cómo tengo acceso a un módulo', 'falta una sección en el menú', 'no tengo mercado público'],
        'respuesta' => 'Cada persona ve solo los módulos que un administrador le asignó.

1. Pídele al administrador que te asigne el módulo en **Asignar módulos**.
2. Cuando lo haga, recarga la página: el módulo aparece en el menú lateral.

Tus datos no se pierden si te quitan un módulo: vuelven a estar disponibles si te lo asignan de nuevo.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'inicio-bloqueo',
        'categoria' => 'Primeros pasos',
        'titulo' => '¿Por qué me pide la contraseña maestra otra vez?',
        'variantes' => ['se bloqueó la pantalla', 'me pide desbloquear', 'por qué se bloquea solo', 'pantalla bloqueada'],
        'respuesta' => 'Por seguridad, la bóveda se **bloquea sola** después de un rato sin actividad (15 minutos por defecto) o cuando presionas **Bloquear**. Tu sesión sigue abierta, pero los datos descifrados se borran de la pantalla.

Escribe tu contraseña maestra y presiona **Desbloquear** para continuar donde estabas.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'inicio-accesibilidad',
        'categoria' => 'Primeros pasos',
        'titulo' => '¿Cómo cambio a modo oscuro o agrando la letra?',
        'variantes' => ['modo oscuro', 'tema oscuro', 'letra más grande', 'tamaño de letra', 'accesibilidad'],
        'respuesta' => 'Usa los controles de accesibilidad de la barra superior (en pantallas angostas, bajo el botón **Aa**):

1. Elige el tema **claro**, **oscuro** o el del sistema.
2. Usa la **A** pequeña o la grande para cambiar el tamaño de la letra (hasta 140 %).

La preferencia queda guardada en este navegador.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'inicio-menu',
        'categoria' => 'Primeros pasos',
        'titulo' => '¿Cómo oculto o muestro el menú lateral?',
        'variantes' => ['ocultar menú', 'menú lateral', 'más espacio en pantalla'],
        'respuesta' => 'Presiona el botón de **menú** (tres líneas) a la izquierda del título. En computador, el menú se reduce a íconos; en el teléfono se abre y se cierra como un cajón.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-ingresar',
        'categoria' => 'Acceso y seguridad',
        'titulo' => '¿Cómo ingreso a la bóveda?',
        'variantes' => ['cómo entro', 'iniciar sesión', 'login', 'ingresar'],
        'respuesta' => '1. Escribe tu **correo** y tu **contraseña maestra** y presiona **Continuar**.
2. Abre **Google Authenticator** (o Microsoft Authenticator, Authy) en tu teléfono.
3. Escribe el **código de 6 dígitos** de la bóveda y presiona **Ingresar**.

El código cambia cada 30 segundos: si no funciona, espera el siguiente.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-activar',
        'categoria' => 'Acceso y seguridad',
        'titulo' => 'Me llegó una invitación: ¿cómo activo mi cuenta?',
        'variantes' => ['activar cuenta', 'correo de invitación', 'crear mi contraseña', 'primer ingreso'],
        'respuesta' => '1. Abre el enlace del correo de invitación (vence en unos días).
2. Crea tu **contraseña maestra**: mínimo 12 caracteres; una frase larga es más segura y fácil de recordar.
3. Acepta la política de datos personales.
4. **Guarda tu clave de recuperación** (impresa o en un lugar seguro fuera del computador). Es la única forma de recuperar tus datos si olvidas la contraseña.
5. Escanea el código QR con Google Authenticator e ingresa el código de 6 dígitos.

Si el enlace venció, pídele al administrador que te **reenvíe la invitación**.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-olvide',
        'categoria' => 'Acceso y seguridad',
        'titulo' => 'Olvidé mi contraseña maestra',
        'variantes' => ['no recuerdo mi contraseña', 'recuperar contraseña', 'perdí la contraseña', 'no puedo entrar'],
        'respuesta' => '1. En la pantalla de ingreso presiona **Olvidé mi contraseña maestra**.
2. Escribe tu correo: te llega un enlace (vence en pocos minutos).
3. Confirma que eres tú con el código de **Google Authenticator**.
4. Escribe tu **clave de recuperación** y crea una contraseña nueva.
5. Guarda la **nueva clave de recuperación** que aparece: la anterior deja de funcionar.

Si tampoco tienes la clave de recuperación, presiona **No tengo mi clave de recuperación**: se avisa al administrador, que confirmará tu identidad antes de restaurar tu acceso.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-sin-telefono',
        'categoria' => 'Acceso y seguridad',
        'titulo' => 'Cambié o perdí el teléfono con Google Authenticator',
        'variantes' => ['perdí el celular', 'no tengo el autenticador', 'nuevo teléfono', 'código 2fa', 'doble factor'],
        'respuesta' => 'Sin el código de 6 dígitos no puedes ingresar ni recuperar tu cuenta por tu cuenta.

1. Escríbele al administrador por otro canal (en persona o por teléfono).
2. Él confirmará tu identidad y te ayudará a restaurar el acceso; quedará registrado en Auditoría.

Consejo: cuando cambies de teléfono, usa la opción de **transferir cuentas** de Google Authenticator antes de borrar el anterior.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-codigo-invalido',
        'categoria' => 'Acceso y seguridad',
        'titulo' => 'El código de Google Authenticator no funciona',
        'variantes' => ['código incorrecto', 'código de verificación no válido', 'el código no sirve'],
        'respuesta' => '- Usa el código de la cuenta de la bóveda (puedes tener varias en la app).
- Escríbelo antes de que cambie (cada 30 segundos).
- Revisa que la **hora del teléfono** sea automática: si está desfasada, los códigos fallan.

Después de varios intentos fallidos la cuenta se bloquea unos minutos por seguridad.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-seguridad-cifrado',
        'categoria' => 'Acceso y seguridad',
        'titulo' => '¿Quién puede ver mis datos? ¿El administrador ve mis claves?',
        'variantes' => ['es seguro', 'el administrador puede ver mis contraseñas', 'cifrado', 'quién lee mis datos'],
        'respuesta' => 'Nadie más que tú y las personas con quienes compartas algo. Tus productos, bases de datos y tareas se cifran en tu navegador con tu contraseña maestra antes de salir hacia el servidor.

- El administrador **no** ve tus claves ni tus registros.
- El servidor solo guarda sobres cifrados y algunos datos de control (fechas, quién tiene acceso).
- En Ventas, algunos datos del embudo (etapa, monto, país) son legibles para hacer reportes.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'acceso-correo-alerta',
        'categoria' => 'Acceso y seguridad',
        'titulo' => 'Me llegó un correo de "nuevo ingreso" o "contraseña cambiada" y no fui yo',
        'variantes' => ['alerta de seguridad', 'alguien entró a mi cuenta', 'correo de seguridad'],
        'respuesta' => '1. Cambia de inmediato tu contraseña maestra en **Mi perfil** (eso cierra tus otras sesiones).
2. Avísale al administrador: puede revisar los ingresos en **Auditoría** y registrar un incidente si corresponde.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-cambiar-contrasena',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Cómo cambio mi contraseña maestra?',
        'variantes' => ['cambiar contraseña', 'nueva contraseña', 'modificar mi contraseña maestra'],
        'respuesta' => '1. Ve a [Mi perfil](/perfil) → **Contraseña maestra**.
2. Escribe la contraseña actual y la nueva dos veces (mínimo 12 caracteres).
3. Presiona **Cambiar contraseña**.
4. Guarda la **nueva clave de recuperación** (Copiar o Descargar .txt), marca la casilla y presiona **Confirmar cambio de contraseña**.

Se cierran tus otras sesiones abiertas.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-nombre-correo',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Cómo cambio mi nombre o mi correo?',
        'variantes' => ['cambiar mi nombre', 'cambiar correo', 'modificar mis datos'],
        'respuesta' => '- **Nombre:** en [Mi perfil](/perfil) → Datos personales → **Guardar nombre**.
- **Correo:** solo lo puede cambiar un administrador (Usuarios → Editar), porque es tu usuario de ingreso.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-clave-recuperacion',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Qué es la clave de recuperación y dónde la veo?',
        'variantes' => ['clave de recuperación', 'perdí la clave de recuperación', 'código de recuperación'],
        'respuesta' => 'Es una clave larga que te permite recuperar tus datos si olvidas la contraseña maestra. Se muestra **una sola vez**: al activar la cuenta y cada vez que cambias la contraseña.

No se puede volver a ver. Si la perdiste, cambia tu contraseña en [Mi perfil](/perfil): obtendrás una clave de recuperación nueva.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-transferir',
        'categoria' => 'Mi cuenta',
        'titulo' => 'Dejo la empresa o cambio de funciones: ¿cómo entrego mis claves y bases?',
        'variantes' => ['transferir mi bóveda', 'entregar mis productos', 'me voy de la empresa', 'pasar mis datos a otra persona'],
        'respuesta' => '1. Ve a [Mi perfil](/perfil) → **Transferir mi bóveda**.
2. Elige a la persona que recibirá tus productos y bases de datos.
3. Escribe tu contraseña maestra y confirma.

La otra persona pasa a ser dueña, con permiso para ver, editar y compartir. Tú pierdes el acceso. No se puede deshacer.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-eliminar',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Cómo elimino mi cuenta?',
        'variantes' => ['borrar mi cuenta', 'eliminar mis datos', 'darme de baja de la plataforma'],
        'respuesta' => '1. Si otras personas necesitan tus productos o bases, **transfiérelos** antes (Mi perfil → Transferir mi bóveda).
2. En [Mi perfil](/perfil) → **Mis datos y privacidad**, escribe tu contraseña maestra y la palabra **ELIMINAR**.
3. Presiona **Eliminar mi cuenta permanentemente**.

Se borran tu cuenta, tus productos y tus bases de datos. Es irreversible.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'cuenta-dispositivos',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Cómo desvinculo un teléfono que usaba sin conexión?',
        'variantes' => ['dispositivos vinculados', 'perdí el teléfono vinculado', 'desvincular dispositivo'],
        'respuesta' => 'En [Mi perfil](/perfil) → **Dispositivos para trabajar sin conexión**, presiona **Desvincular** junto al dispositivo. Deja de sincronizar y sus datos locales se borran al intentar hacerlo.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cuenta-huella',
        'categoria' => 'Mi cuenta',
        'titulo' => '¿Qué es la "huella de mi llave pública"?',
        'variantes' => ['huella de la llave', 'verificar llave', 'verificación avanzada'],
        'respuesta' => 'Es una verificación opcional. Al compartir algo, puedes comparar la huella de la llave de la otra persona con la que ella ve en su perfil (en persona o por teléfono) para confirmar que nadie la sustituyó. En el uso diario no es necesaria.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'claves-crear',
        'categoria' => 'Mis claves',
        'titulo' => '¿Cómo guardo una clave nueva (producto)?',
        'variantes' => ['crear una clave', 'agregar contraseña de una aplicación', 'nuevo producto', 'guardar acceso de zoom', 'crear producto en mis claves'],
        'respuesta' => '1. Ve a [Mis claves de aplicación](/boveda) y presiona **Nuevo producto**.
2. Completa **Producto o servicio** (por ejemplo Zoom), **Usuario**, **Contraseña** y, si quieres, **Dirección web** y **Comentarios**.
3. Usa **Generar** para crear una contraseña segura.
4. Presiona **Guardar producto**.

Se cifra en tu navegador antes de guardarse.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'claves-copiar',
        'categoria' => 'Mis claves',
        'titulo' => '¿Cómo copio un usuario o una contraseña?',
        'variantes' => ['copiar contraseña', 'ver contraseña', 'mostrar clave'],
        'respuesta' => 'En la lista de [Mis claves](/boveda), usa **Copiar usuario** o **Copiar contraseña** en la fila del producto. Para verla, abre el producto y presiona **Mostrar contraseña**.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'claves-editar',
        'categoria' => 'Mis claves',
        'titulo' => '¿Cómo edito o elimino una clave?',
        'variantes' => ['modificar producto', 'borrar clave', 'eliminar producto', 'cambiar contraseña de un producto'],
        'respuesta' => 'En [Mis claves](/boveda), usa **Editar** o **Eliminar** en la fila del producto. Eliminar no se puede deshacer y quienes lo tenían compartido dejan de verlo.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'claves-compartir',
        'categoria' => 'Mis claves',
        'titulo' => '¿Cómo comparto una clave con alguien del equipo?',
        'variantes' => ['compartir producto', 'dar acceso a una clave', 'compartir contraseña', 'que otro vea mi clave'],
        'respuesta' => '1. En [Mis claves](/boveda), presiona **Compartir** en el producto.
2. En **Agregar persona**, elige a la persona y el permiso: **Solo ver** o **Ver y editar**.
3. Confirma.

La clave se cifra para esa persona: le aparece en **Compartidas conmigo**. Para quitarle el acceso usa **Quitar acceso**.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'claves-compartidas',
        'categoria' => 'Mis claves',
        'titulo' => '¿Dónde veo las claves que me compartieron?',
        'variantes' => ['compartidas conmigo', 'claves de otros', 'no veo una clave compartida'],
        'respuesta' => 'En el menú lateral, **Compartidas conmigo**. Si alguien te compartió algo y no lo ves, recarga la página después de desbloquear la bóveda.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'claves-buscar',
        'categoria' => 'Mis claves',
        'titulo' => '¿Cómo busco una clave?',
        'variantes' => ['buscar producto', 'encontrar una contraseña'],
        'respuesta' => 'Usa el buscador de [Mis claves](/boveda): busca por producto, usuario o comentario. La búsqueda se hace en tu navegador.',
        'perfiles' => ['todos'],
        'modulo' => 'claves',
    ],
    [
        'clave' => 'listas-crear',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo creo una base de datos?',
        'variantes' => ['crear base de datos', 'nueva lista de contactos', 'crear lista', 'nueva base'],
        'respuesta' => '1. Ve a [Bases de datos](/bases-de-datos) y presiona **Nueva base de datos**.
2. Escribe el **Nombre** y una **Descripción**.
3. Elige los **Campos estándar** que usarás y agrega **Campos personalizados** si necesitas otros.
4. Opcional: completa los **Datos para la Ley 21.719** (origen, finalidad, base de licitud y fecha de conservación).
5. Presiona **Guardar**.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-agregar',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo agrego registros a una base?',
        'variantes' => ['agregar contacto', 'nuevo registro', 'añadir un contacto a la base'],
        'respuesta' => 'Abre la base y presiona **Agregar registro**. Completa los campos y usa **Guardar** o **Guardar y agregar otro** para seguir cargando.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-importar',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo importo contactos desde Excel o CSV?',
        'variantes' => ['importar excel', 'subir archivo csv', 'pegar datos de excel', 'cargar planilla'],
        'respuesta' => '1. Abre la base y presiona **Importar**.
2. Elige **Pegar datos** (copia las celdas desde Excel o Google Sheets) o **Subir archivo** (.csv, .txt o .xlsx).
3. Presiona **Revisar datos** e indica a qué campo corresponde cada columna.
4. Elige qué hacer si el registro ya existe (mismo correo o RUT): omitir, actualizar o agregar igual.

El archivo se procesa en tu navegador; nunca se envía sin cifrar.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-exportar',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo exporto una base de datos?',
        'variantes' => ['descargar base', 'exportar a excel', 'exportar contactos', 'descargar csv'],
        'respuesta' => '1. Abre la base y presiona **Exportar**.
2. Elige el formato (**CSV**, **TXT** o **PDF**), qué registros (todos, los de la búsqueda o los seleccionados) y las columnas.
3. Presiona **Descargar**.

El archivo sale del cifrado: guárdalo en un lugar seguro y elimínalo cuando no lo necesites. Queda registrado en Auditoría.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-compartir',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo comparto una base de datos?',
        'variantes' => ['dar acceso a una base', 'compartir lista', 'que otro vea mi base'],
        'respuesta' => 'Abre la base y presiona **Compartir** → **Agregar persona**. Elige el permiso: **Solo ver y exportar** o **Ver, agregar, editar y eliminar registros**. Para retirar el acceso usa **Quitar acceso**.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-campos',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo agrego o cambio los campos de una base?',
        'variantes' => ['agregar columna', 'campos personalizados', 'cambiar campos'],
        'respuesta' => 'Abre la base y presiona **Campos y datos**. Puedes activar campos estándar, **Agregar campo** personalizado y completar los datos de la Ley 21.719. "Comentarios" siempre va al final.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-mover',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo muevo registros a otra base?',
        'variantes' => ['mover contactos', 'pasar registros a otra lista'],
        'respuesta' => 'Selecciona los registros, presiona **Mover a…**, elige la base de destino y confirma con **Mover**. Los campos que no existan en el destino se agregan como personalizados.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-buscar-personas',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Cómo busco a una persona en todas mis bases?',
        'variantes' => ['buscar personas', 'buscar por rut', 'buscar un correo en las bases'],
        'respuesta' => 'En [Bases de datos](/bases-de-datos) usa la pestaña **Buscar personas**: escribe correo, RUT, teléfono o nombre. Busca en todas las bases a las que tienes acceso, en tu navegador (el servidor no ve lo que buscas). Desde ahí puedes **Rectificar**, **Exportar copia** o **Eliminar**.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-solicitud-derechos',
        'categoria' => 'Bases de datos',
        'titulo' => 'Una persona pidió acceder, corregir o eliminar sus datos (Ley 21.719)',
        'variantes' => ['solicitud de derechos', 'derecho de supresión', 'me piden borrar sus datos', 'arco', 'registrar solicitud'],
        'respuesta' => '1. En [Bases de datos](/bases-de-datos) → **Solicitudes de datos**, presiona **Registrar solicitud**.
2. Indica al menos correo, RUT o teléfono del titular y el tipo de solicitud. El plazo legal se calcula solo.
3. Se avisa a cada persona con Bases de datos para que revise **sus** bases (van cifradas: nadie más puede hacerlo por ellas).
4. Cada una aplica lo pedido y presiona **Terminar mi revisión**.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'listas-revision-pendiente',
        'categoria' => 'Bases de datos',
        'titulo' => 'Me llegó un aviso de "revisión pendiente" de una solicitud de datos',
        'variantes' => ['revisión pendiente', 'mis revisiones', 'solicitud de datos pendiente'],
        'respuesta' => '1. Ve a [Bases de datos](/bases-de-datos) → **Solicitudes de datos** → **Mis revisiones pendientes**.
2. Abre la solicitud: se buscan los registros del titular en tus bases.
3. Aplica lo que pide (corregir, exportar copia o eliminar) y presiona **Terminar mi revisión**.',
        'perfiles' => ['todos'],
        'modulo' => 'listas',
    ],
    [
        'clave' => 'cal-tarea',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo creo una tarea?',
        'variantes' => ['nueva tarea', 'agendar', 'crear evento', 'agregar actividad'],
        'respuesta' => '1. En [Calendario](/calendario) presiona **Nueva tarea**.
2. Escribe el **Título**, la **Fecha** y la hora (o marca **Todo el día**).
3. Opcional: estado, prioridad, etiqueta, notas, **Responsables**, **Adjuntos** y **Subtareas**.
4. Presiona **Guardar**.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-responsables',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo asigno una tarea a otra persona?',
        'variantes' => ['responsables', 'asignar tarea', 'delegar tarea'],
        'respuesta' => 'En la tarea, agrega a la persona en **Responsables**. La verá en su calendario aunque no tenga acceso a tu agenda y recibirá un aviso por correo.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-compartir',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo comparto mi agenda?',
        'variantes' => ['compartir calendario', 'dar acceso a mi agenda', 'invitar a mi agenda'],
        'respuesta' => '1. En [Calendario](/calendario) presiona **Compartir**.
2. **Agregar persona de la plataforma** con permiso **Solo ver** o **Ver, agregar y editar tareas**.
3. Para alguien que no está en la plataforma, usa **Invitar a alguien que no está en la plataforma**: un administrador debe aprobarlo.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-adjuntos',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo adjunto un archivo a una tarea? ¿Cuánto duran?',
        'variantes' => ['adjuntar archivo', 'subir documento a una tarea', 'adjuntos'],
        'respuesta' => 'En la tarea, presiona **Adjuntar archivo**. Los adjuntos se cifran y **se eliminan del servidor a los 14 días** (por defecto); descarga lo que necesites conservar.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-etiquetas',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo creo etiquetas de color?',
        'variantes' => ['etiquetas', 'colores de tareas', 'categorías de tareas'],
        'respuesta' => 'En [Calendario](/calendario) → **Mi agenda** → **Etiquetas de color** → **Agregar etiqueta**. Quienes tienen acceso a tu agenda ven las mismas etiquetas.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-sin-conexion',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo uso el calendario sin conexión en el teléfono?',
        'variantes' => ['sin internet', 'modo offline', 'instalar app', 'usar sin señal'],
        'respuesta' => '1. En [Calendario](/calendario) → **Mi agenda** → **Usar sin conexión en este dispositivo**.
2. Ponle un nombre al dispositivo, escribe el código de Google Authenticator y presiona **Vincular y descargar mis tareas**.
3. En Android, usa **Instalar app** en el menú de Chrome.

Lleva tus tareas de los próximos 7 días (y las atrasadas), cifradas. La vinculación dura 30 días.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-resumen',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo recibo un resumen diario de mis tareas?',
        'variantes' => ['resumen por correo', 'aviso diario de tareas', 'correo de la mañana'],
        'respuesta' => 'En [Calendario](/calendario) → **Mi agenda**, marca **Recibir cada mañana un resumen por correo**. Llega a las 07:30 con tus tareas del día y las atrasadas (solo horas y cantidades, sin el contenido).',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'cal-exportar',
        'categoria' => 'Calendario',
        'titulo' => '¿Cómo exporto mis tareas?',
        'variantes' => ['exportar calendario', 'descargar tareas'],
        'respuesta' => 'Presiona **Exportar** en [Calendario](/calendario): se exportan las tareas del periodo en pantalla que cumplen los filtros, en CSV, TXT o PDF (puedes incluir las notas). Queda registrado en Auditoría.',
        'perfiles' => ['todos'],
        'modulo' => 'calendario',
    ],
    [
        'clave' => 'mp-buscar',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Cómo busco licitaciones?',
        'variantes' => ['buscar licitaciones', 'licitaciones abiertas', 'chilecompra'],
        'respuesta' => '1. En [Mercado Público](/mercado-publico) escribe un **producto o servicio** (por ejemplo "notebook").
2. Filtra por **Región** y **Categoría** si quieres y presiona **Buscar**.

Verás las licitaciones abiertas, el precio más bajo, promedio y más alto, y las regiones que más compran.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-pregunta',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Puedo preguntar en lenguaje natural?',
        'variantes' => ['pregunta en lenguaje natural', 'preguntar a mercado público'],
        'respuesta' => 'Sí. Escribe tu pregunta en **Pregunta en lenguaje natural** (por ejemplo "¿qué regiones compran más arroz este año?"). La bóveda identifica el producto y te lleva a la parte del análisis que responde.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-analisis',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Cómo hago un análisis de mercado?',
        'variantes' => ['análisis avanzado', 'competencia', 'proveedores dominantes', 'precio de mercado'],
        'respuesta' => '1. Ve a [Análisis de mercado](/mercado-publico/avanzada).
2. Combina filtros: producto, comprador, región, proveedor, estado, tipo de compra, precios y fechas.
3. Presiona **Analizar** y revisa las pestañas **Básicas**, **Territoriales**, **Compradores** y **Competitivas**.
4. Usa **Exportar el análisis completo** para descargarlo.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-alertas',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Cómo creo una alerta de licitaciones?',
        'variantes' => ['alerta', 'avisarme de licitaciones nuevas', 'guardar búsqueda'],
        'respuesta' => '1. Haz una búsqueda o un análisis.
2. Presiona **Guardar esta búsqueda como alerta** (o **Guardar este análisis como alerta**).
3. Ponle un nombre y elige la frecuencia: diaria, semanal o mensual.

Recibes hasta 3 licitaciones nuevas por alerta y un recordatorio el día antes del cierre. Las administras en [Mis alertas](/mercado-publico/alertas): pausar, editar o eliminar.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-compras',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Cómo veo a qué precio se compró un producto?',
        'variantes' => ['compras registradas', 'precios adjudicados', 'a cuánto compró el estado'],
        'respuesta' => 'Después de buscar, presiona **ver compras**: verás los ítems ya adjudicados que calzan, del precio más alto al más bajo, con el organismo, la región y el proveedor.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-historico',
        'categoria' => 'Mercado Público',
        'titulo' => 'Dice "Completando información histórica…": ¿qué significa?',
        'variantes' => ['completando información histórica', 'faltan datos antiguos', 'búsqueda histórica'],
        'respuesta' => 'Algunas fechas antiguas aún no están en la base. Se completan en segundo plano (según la cuota diaria de la API de ChileCompra) y te avisamos por correo cuando termina. Mientras tanto ves los resultados con la información disponible.',
        'perfiles' => ['todos'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'mp-sincronizacion',
        'categoria' => 'Mercado Público',
        'titulo' => '¿Cómo reviso la sincronización con ChileCompra?',
        'variantes' => ['sincronizar mercado público', 'cuota de la api', 'ticket chilecompra'],
        'respuesta' => 'En [Mercado Público → Sincronización](/admin/mercado-publico) ves los días sincronizados, la cuota de la API usada hoy y las búsquedas históricas en cola. La sincronización diaria corre sola por la noche.',
        'perfiles' => ['admin'],
        'modulo' => 'mercado_publico',
    ],
    [
        'clave' => 'ventas-que-es',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo funciona el módulo Ventas?',
        'variantes' => ['qué es ventas', 'embudo de ventas', 'crm', 'prospectos'],
        'respuesta' => 'Ventas es tu embudo de prospectos. Cada persona tiene su base **Leads**, cifrada como las demás bases de datos.

- **Tablero** y **Lista**: tus prospectos por etapa (Nuevo, Contactado, Cotizado, Negociación, Ganado, Perdido).
- **Cotizaciones**: arma, emite y descarga el PDF.
- **Seguimientos**: correos automáticos a tus clientes.
- **Reportes**: tu embudo y tus resultados.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-crear',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo creo un prospecto?',
        'variantes' => ['nuevo prospecto', 'agregar cliente', 'nuevo lead', 'crear lead'],
        'respuesta' => '1. En [Ventas](/ventas) presiona **Nuevo prospecto**.
2. Completa los datos (nombre, institución, correo, teléfono…) y el seguimiento comercial: etapa, temperatura, monto estimado, país y próximo seguimiento.
3. En **Cómo quiere ser contactado**, elige el canal y marca que el cliente aceptó ser contactado.
4. Presiona **Guardar**.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-etapa',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo cambio la etapa de un prospecto?',
        'variantes' => ['mover prospecto', 'cambiar etapa', 'marcar como ganado', 'marcar como perdido'],
        'respuesta' => 'Arrastra la tarjeta a otra columna del **Tablero**, o abre la ficha y cambia **Etapa**. Al marcarlo **Perdido** se pide el motivo.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-seguimiento-fecha',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo registro un contacto y el próximo seguimiento?',
        'variantes' => ['último contacto', 'próximo seguimiento', 'recordatorio de llamar', 'tarea de seguimiento'],
        'respuesta' => 'En la ficha, presiona **Hoy** junto a **Último contacto**: pasa a Contactado y propone el próximo seguimiento. Ajusta **Próximo seguimiento** y, si quieres, deja marcado **Crear el seguimiento como tarea en mi Calendario**.

Los seguimientos vencidos aparecen en el tablero y en tu resumen diario.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-importar',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo importo prospectos desde Excel?',
        'variantes' => ['importar prospectos', 'cargar leads desde excel'],
        'respuesta' => 'Tu base **Leads** es una base de datos más: ábrela en [Bases de datos](/bases-de-datos) y usa **Importar**. Los registros aparecen en Ventas en la etapa **Nuevo** y quedan en el embudo al guardarlos o moverlos.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-avisos',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo activo o desactivo los avisos por correo de Ventas?',
        'variantes' => ['resumen diario de ventas', 'avisos por correo', 'dejar de recibir correos de ventas'],
        'respuesta' => 'En [Ventas](/ventas), presiona **Avisos por correo** (arriba) y elige:

- **Resumen diario** (07:30): tus seguimientos de hoy y vencidos y los correos que salen ese día.
- **Avisos inmediatos**: cuando otra persona te agrega un prospecto, cambia uno tuyo o te lo reasigna.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-no-veo-otros',
        'categoria' => 'Ventas',
        'titulo' => '¿Por qué no veo los prospectos de mis compañeros?',
        'variantes' => ['ver prospectos de otros', 'no veo todo el equipo'],
        'respuesta' => 'Con el rol **Vendedor** ves y gestionas solo tus prospectos. Los supervisores ven los de todo el equipo. Si necesitas otro rol, pídeselo a un administrador.',
        'perfiles' => ['vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-reportes',
        'categoria' => 'Ventas',
        'titulo' => '¿Qué muestran los reportes de Ventas?',
        'variantes' => ['reportes', 'tasa de cierre', 'estadísticas de ventas', 'cuánto he vendido'],
        'respuesta' => 'En [Ventas → Reportes](/ventas#reportes) ves el embudo por etapa, montos ganados, tasa de cierre, motivos de pérdida, tiempo de primera respuesta y cotizaciones. El vendedor ve los suyos; el supervisor, los de todo el equipo y por persona.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-contacto-consentimiento',
        'categoria' => 'Ventas',
        'titulo' => '¿Por qué debo marcar que el cliente aceptó ser contactado?',
        'variantes' => ['consentimiento', 'canal elegido por el cliente', 'ley 21719 ventas', 'no contactar'],
        'respuesta' => 'Por la Ley 21.719, solo se contacta al cliente por el canal que eligió y con su consentimiento. Ese dato es el único que el servidor puede leer (cifrado con su llave) para enviar los seguimientos automáticos. Si pidió no ser contactado, elige **No contactar**.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-sup-asignar',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo creo un prospecto para otro vendedor o lo reasigno?',
        'variantes' => ['reasignar prospecto', 'cambiar vendedor', 'asignar a otro vendedor', 'pasar cliente a otro'],
        'respuesta' => 'Abre la ficha y cambia **Asignado a**. Al guardar, la ficha (y sus cotizaciones) se vuelve a cifrar para esa persona y le llega un aviso por correo.

Para crear un prospecto directamente para otro vendedor, usa **Nuevo prospecto** y elige la persona en **Asignado a**.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-sup-filtro',
        'categoria' => 'Ventas',
        'titulo' => '¿Cómo veo los prospectos de un vendedor en particular?',
        'variantes' => ['filtrar por vendedor', 'ver equipo'],
        'respuesta' => 'En [Ventas](/ventas) usa el filtro **Todo el equipo** y elige a la persona. Los reportes también se pueden ver por vendedor.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-roles',
        'categoria' => 'Ventas',
        'titulo' => '¿Qué diferencia hay entre Vendedor y Supervisor?',
        'variantes' => ['roles de ventas', 'supervisor', 'vendedor'],
        'respuesta' => '- **Vendedor:** ve y gestiona sus propios prospectos y cotizaciones.
- **Supervisor:** ve los de todo el equipo, crea prospectos para cualquiera, reasigna, aprueba descuentos, edita el catálogo y las plantillas de correo, y recibe la Bandeja de entrada de los sitios web.

El rol se asigna en **Asignar módulos**.',
        'perfiles' => ['supervisor', 'admin'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'ventas-custodio',
        'categoria' => 'Ventas',
        'titulo' => 'Un vendedor dejó la empresa: ¿cómo recupero sus prospectos?',
        'variantes' => ['vendedor se fue', 'llave de la organización', 'reasignar con la llave de la organización'],
        'respuesta' => 'Un supervisor puede reasignarlos desde la ficha o la Lista. Si no hay supervisor disponible, un administrador custodio usa [Ventas → Llave de la organización](/ventas#organizacion):

1. Presiona **Abrir con la llave de la organización**.
2. Elige la base Leads de esa persona y a quién pasar todos sus prospectos.

Queda registrado en Auditoría y se avisa al equipo.',
        'perfiles' => ['supervisor', 'custodio'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-crear',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Cómo creo una cotización?',
        'variantes' => ['nueva cotización', 'cotizar', 'hacer presupuesto', 'crear cotización'],
        'respuesta' => '1. Abre la ficha del prospecto y presiona **Nueva cotización** (o ve a [Cotizaciones](/ventas#cotizaciones)).
2. Agrega productos del catálogo o una línea libre; ajusta cantidad, precio y descuento.
3. Completa atención, facturación, despacho y observaciones (van cifrados).
4. Presiona **Guardar borrador** y, cuando esté lista, **Emitir**.

El impuesto se aplica según el país del prospecto. La validez por defecto es de 30 días.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-aprobacion',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => 'Mi cotización quedó "Por aprobar": ¿por qué?',
        'variantes' => ['por aprobar', 'aprobación de descuento', 'descuento mayor al 10'],
        'respuesta' => 'Si el descuento total sobre el precio de lista supera el umbral (10 % por defecto), al emitirla un supervisor debe aprobarla. Le llega un aviso; cuando la apruebe (o la devuelva con comentarios) te llega un correo.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-aprobar-sup',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Cómo apruebo o devuelvo una cotización?',
        'variantes' => ['aprobar cotización', 'devolver cotización', 'cotizaciones pendientes de aprobación'],
        'respuesta' => 'En [Cotizaciones](/ventas#cotizaciones) busca las que están **Por aprobar**, abre la cotización y presiona **Aprobar** o **Devolver** (con un comentario sin datos personales). Al vendedor le llega un correo.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-pdf-enviar',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Cómo le envío la cotización al cliente?',
        'variantes' => ['enviar cotización', 'descargar pdf', 'mandar cotización por correo', 'pdf de la cotización'],
        'respuesta' => '1. Con la cotización emitida, presiona **Descargar PDF**.
2. Envíala tú desde tu correo o WhatsApp: así la conversación es más cercana.
3. En la bóveda presiona **Marcar enviada**.

Marcarla es importante: el prospecto pasa a Cotizado y se activan los seguimientos automáticos y el aviso de vencimiento.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-aceptada',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => 'El cliente aceptó o rechazó: ¿qué hago?',
        'variantes' => ['cotización aceptada', 'cotización rechazada', 'cerrar venta', 'ganamos'],
        'respuesta' => 'Abre la cotización y presiona **Aceptada** o **Rechazada**. Al aceptarla, el prospecto pasa a **Ganado**. Los seguimientos automáticos de esa cotización se detienen solos.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-editar',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Puedo modificar una cotización ya emitida?',
        'variantes' => ['editar cotización emitida', 'corregir cotización', 'volver a borrador'],
        'respuesta' => 'Una cotización emitida no cambia (el PDF es el definitivo). Usa **Volver a editar** para pasarla a borrador: se corrige y se vuelve a emitir. Si ya la enviaste, conviene enviar la nueva versión al cliente.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cot-vencida',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Qué pasa cuando vence una cotización?',
        'variantes' => ['cotización vencida', 'validez', 'vigencia de la cotización'],
        'respuesta' => 'Al pasar la fecha de validez, una cotización lista o enviada se marca **Vencida** sola. Si el cliente sigue interesado, crea una nueva o vuelve la vencida a borrador y emítela con nueva fecha.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cat-fichas',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Cómo cargo la ficha técnica de un producto?',
        'variantes' => ['ficha técnica', 'url de la ficha', 'datasheet', 'cargar fichas técnicas', 'vincular ficha técnica'],
        'respuesta' => '1. Ve a [Ventas → Catálogo](/ventas#catalogo) y abre el producto.
2. Pega la dirección en **Ficha técnica (URL)** (debe empezar con https:// y ser pública, por ejemplo un PDF en S3).
3. Presiona **Abrir** para comprobarla y luego **Guardar**.

Para cargar muchas a la vez, agrega una columna **Ficha técnica** a tu planilla y usa **Pegar desde Excel**. Cada cotización con ese producto lleva al final del PDF un enlace "Ver ficha técnica".',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cat-fichas-vendedor',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Dónde veo la ficha técnica de un producto?',
        'variantes' => ['ver ficha técnica', 'ficha del producto', 'sin ficha técnica'],
        'respuesta' => 'En el editor de la cotización, bajo cada producto del catálogo aparece el enlace **Ficha técnica** (o el aviso "Sin ficha técnica en el catálogo"). En el PDF van al final, en **Fichas técnicas**. Si falta una, pídesela a un supervisor.',
        'perfiles' => ['vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'cat-producto',
        'categoria' => 'Cotizaciones y catálogo',
        'titulo' => '¿Cómo agrego o edito productos del catálogo?',
        'variantes' => ['nuevo producto del catálogo', 'cambiar precio', 'catálogo de productos', 'lista de precios'],
        'respuesta' => 'En [Ventas → Catálogo](/ventas#catalogo):

- **Nuevo producto**: código, nombre, descripción, unidad, ficha técnica y un precio por moneda (sin impuesto).
- **Pegar desde Excel**: columnas Código, Nombre, Descripción, Unidad, una por moneda (CLP, USD…) y, opcional, Ficha técnica. Si el código existe, se actualiza.
- Desmarca **Disponible para cotizar** para ocultarlo sin borrarlo.

Cambiar un precio no altera las cotizaciones ya creadas.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'buzon-bandeja',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo asigno los prospectos que llegan desde los sitios web?',
        'variantes' => ['bandeja de entrada', 'formulario del sitio web', 'prospectos de la web', 'asignar prospecto'],
        'respuesta' => '1. Ve a [Ventas → Bandeja de entrada](/ventas#bandeja). Te llega un correo con cada prospecto nuevo.
2. Revisa los datos y elige en **Asignar a** el vendedor.
3. Presiona **Asignar**: se vuelve a cifrar para su base Leads y le llega un aviso. Usa **Descartar** para el spam.

Lo que nadie asigna se borra a los 60 días.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'buzon-sitios',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo agrego el formulario a otro sitio web?',
        'variantes' => ['formulario en wordpress', 'iframe', 'conectar wpforms', 'agregar sitio web al buzón'],
        'respuesta' => 'Lo configura el equipo técnico por SSH (ver DESPLIEGUE.md, paso 12):

- **Formulario incrustado:** `php artisan buzon:sitios --agregar` y pegar el código del iframe en WordPress.
- **Formularios propios (WPForms):** `php artisan buzon:sitios --token=clave` e instalar el plugin "Bóveda – Buzón de prospectos" con la dirección y la llave de ese sitio.',
        'perfiles' => ['admin'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-que-son',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Qué son los seguimientos automáticos?',
        'variantes' => ['correos automáticos', 'seguimientos al cliente', 'qué correos se envían solos'],
        'respuesta' => 'Son correos a tus clientes que la bóveda envía a tu nombre (las respuestas te llegan a ti):

- **Acuse de recibo** al llegar un prospecto desde la web.
- **Seguimiento de cotización** a los 3 y 7 días de enviada, si no hay respuesta.
- **Aviso de vencimiento** 5 días antes.
- **Reactivación** de prospectos inactivos o perdidos, solo con consentimiento.

Solo salen si el cliente eligió el correo como canal. Cada tipo lo activa un supervisor.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-cola',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo reviso, edito o cancelo un correo antes de que salga?',
        'variantes' => ['cola de correos', 'cancelar seguimiento', 'editar correo automático', 'no enviar'],
        'respuesta' => '1. Ve a [Ventas → Seguimientos](/ventas#seguimientos). Cada día hábil a las 07:30 se arma la cola, que sale a las 11:00.
2. En **Por enviar**, usa **Ver o editar** para cambiar el texto, **Enviar ahora** o **No enviar**.

Si el cliente ya respondió y cambiaste la etapa o la cotización, el correo se omite solo.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-pausar',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo evito que un cliente reciba correos automáticos?',
        'variantes' => ['pausar seguimientos', 'no enviar correos a un cliente', 'detener correos'],
        'respuesta' => 'Abre la ficha del prospecto y marca **Pausar los correos automáticos a este prospecto**. Se cancela lo que estaba en cola. Si pidió no ser contactado, cambia el canal a **No contactar**.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-mi-version',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo personalizo el texto de mis correos de seguimiento?',
        'variantes' => ['mi versión', 'plantilla de correo', 'cambiar firma', 'editar plantilla'],
        'respuesta' => '1. Ve a [Ventas → Seguimientos](/ventas#seguimientos) → **Plantillas**.
2. Abre el tipo de correo y elige **Mi versión** en "Texto que editas".
3. Edita asunto y mensaje: usa variables como {nombre}, {institucion}, {folio}, {vence}. Lo que va entre [[ ]] se omite si falta el dato.
4. Presiona **Enviarme una prueba** y luego **Guardar**.

**Usar el texto base** vuelve al del equipo.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-activar-sup',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => '¿Cómo activo los seguimientos automáticos para el equipo?',
        'variantes' => ['activar seguimientos', 'texto base', 'activar acuse de recibo'],
        'respuesta' => '1. Ve a [Ventas → Seguimientos](/ventas#seguimientos) → **Plantillas**.
2. En cada tipo, revisa el **Texto base del equipo**, presiona **Enviarme una prueba** y **Guardar**.
3. Marca **Activo para todo el equipo**.

Desactivarlo cancela lo que estaba en la cola.',
        'perfiles' => ['supervisor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'seg-baja',
        'categoria' => 'Buzón y seguimientos',
        'titulo' => 'Un cliente se dio de baja de los correos: ¿qué pasa?',
        'variantes' => ['se dio de baja', 'cliente no quiere correos', 'volver a escribirle'],
        'respuesta' => 'Cada correo trae un enlace para darse de baja. Al usarlo, el prospecto pasa a **No contactar**, se cancelan sus correos y te llega un aviso.

Si después vuelve a aceptar que le escriban, cámbiale el canal a Correo con su consentimiento: la bóveda te pedirá confirmarlo y quedará en Auditoría.',
        'perfiles' => ['supervisor', 'vendedor'],
        'modulo' => 'ventas',
    ],
    [
        'clave' => 'adm-invitar',
        'categoria' => 'Usuarios y módulos',
        'titulo' => '¿Cómo invito a una persona nueva?',
        'variantes' => ['crear usuario', 'nuevo usuario', 'invitar usuario', 'agregar persona a la plataforma'],
        'respuesta' => '1. Ve a [Usuarios](/admin/usuarios) → **Invitar usuario**.
2. Escribe nombre completo y correo; marca **Administrador** solo si corresponde.
3. Presiona **Enviar invitación**.

Le llega un correo para crear su contraseña maestra y vincular Google Authenticator. Luego asígnale módulos en **Asignar módulos**.',
        'perfiles' => ['admin'],
        'modulo' => 'usuarios',
    ],
    [
        'clave' => 'adm-modulos',
        'categoria' => 'Usuarios y módulos',
        'titulo' => '¿Cómo asigno módulos y el rol de Ventas?',
        'variantes' => ['asignar módulos', 'dar acceso a ventas', 'rol vendedor', 'rol supervisor', 'quitar módulo'],
        'respuesta' => '1. Ve a [Asignar módulos](/admin/modulos).
2. Marca los módulos de cada persona y, si tiene Ventas, elige **Vendedor** o **Supervisor**.
3. Presiona **Guardar cambios**.

Se aplica en la siguiente página que abra cada persona. Quitar un módulo no borra sus datos.',
        'perfiles' => ['admin'],
        'modulo' => null,
    ],
    [
        'clave' => 'adm-reenviar',
        'categoria' => 'Usuarios y módulos',
        'titulo' => 'La invitación venció o no le llegó: ¿cómo la reenvío?',
        'variantes' => ['reenviar invitación', 'no le llegó el correo', 'invitación vencida'],
        'respuesta' => 'En [Usuarios](/admin/usuarios), en la fila de la persona (estado **Invitado**), presiona **Reenviar invitación**. Pídele que revise también la carpeta de spam.',
        'perfiles' => ['admin'],
        'modulo' => 'usuarios',
    ],
    [
        'clave' => 'adm-suspender',
        'categoria' => 'Usuarios y módulos',
        'titulo' => '¿Cómo suspendo o elimino una cuenta?',
        'variantes' => ['suspender usuario', 'eliminar usuario', 'bloquear acceso', 'dar de baja a un colaborador'],
        'respuesta' => 'En [Usuarios](/admin/usuarios):

- **Suspender**: no puede ingresar hasta que lo reactives. Sus datos se conservan.
- **Eliminar**: borra la cuenta y sus productos. No se puede deshacer.

Antes de eliminar, pide que **transfiera su bóveda** y reasigna sus prospectos de Ventas (una cuenta con prospectos no se puede eliminar).',
        'perfiles' => ['admin'],
        'modulo' => 'usuarios',
    ],
    [
        'clave' => 'adm-admin-rol',
        'categoria' => 'Usuarios y módulos',
        'titulo' => '¿Cómo hago administrador a alguien?',
        'variantes' => ['dar rol administrador', 'cambiar rol', 'quitar administrador'],
        'respuesta' => 'En [Usuarios](/admin/usuarios) → **Editar**, marca **Administrador** y guarda. Desde ese momento ve la sección Administración y las preguntas de ayuda de administrador.',
        'perfiles' => ['admin'],
        'modulo' => 'usuarios',
    ],
    [
        'clave' => 'adm-agenda-invitacion',
        'categoria' => 'Usuarios y módulos',
        'titulo' => '¿Cómo apruebo una invitación para compartir una agenda?',
        'variantes' => ['solicitudes para invitar a una agenda', 'aprobar invitación externa'],
        'respuesta' => 'En [Usuarios](/admin/usuarios), en **Solicitudes para invitar a una agenda**, presiona **Aprobar** (se crea la cuenta y se envía la activación) o **Rechazar**.',
        'perfiles' => ['admin'],
        'modulo' => 'usuarios',
    ],
    [
        'clave' => 'adm-recuperacion',
        'categoria' => 'Usuarios y módulos',
        'titulo' => 'Un usuario perdió su contraseña y su clave de recuperación',
        'variantes' => ['recuperación asistida', 'restaurar acceso', 'usuario sin clave de recuperación'],
        'respuesta' => 'Te llega un correo con la solicitud.

1. **Confirma su identidad por otro canal** (en persona o por teléfono), nunca solo por correo.
2. Realiza la recuperación asistida con la llave de la organización, según el procedimiento del equipo técnico.

La operación queda registrada en Auditoría y se le notifica a la persona.',
        'perfiles' => ['admin'],
        'modulo' => null,
    ],
    [
        'clave' => 'aud-bitacora',
        'categoria' => 'Auditoría y Ley 21.719',
        'titulo' => '¿Cómo reviso quién hizo qué en la plataforma?',
        'variantes' => ['bitácora', 'auditoría', 'registro de actividad', 'quién borró'],
        'respuesta' => 'En [Auditoría → Bitácora](/admin/auditoria) filtra por persona, categoría, evento o fecha. Cada evento muestra fecha, persona, descripción, IP y dispositivo. Se puede exportar.',
        'perfiles' => ['admin'],
        'modulo' => 'auditoria',
    ],
    [
        'clave' => 'aud-seguridad',
        'categoria' => 'Auditoría y Ley 21.719',
        'titulo' => '¿Dónde veo las alertas de seguridad?',
        'variantes' => ['alertas de seguridad', 'intentos fallidos', 'accesos sospechosos'],
        'respuesta' => 'En [Auditoría → Seguridad](/admin/auditoria/seguridad) ves accesos fallidos, bloqueos, accesos denegados y los orígenes con más señales de los últimos días.',
        'perfiles' => ['admin'],
        'modulo' => 'auditoria',
    ],
    [
        'clave' => 'aud-incidente',
        'categoria' => 'Auditoría y Ley 21.719',
        'titulo' => '¿Cómo registro un incidente de seguridad?',
        'variantes' => ['incidente', 'vulneración de datos', 'brecha de seguridad', 'informar a la agencia'],
        'respuesta' => '1. En [Auditoría → Seguridad](/admin/auditoria/seguridad), presiona **Registrar incidente** (o desde una alerta).
2. Describe qué pasó, los datos y titulares afectados y las medidas.
3. Evalúa si hay **riesgo razonable** para los titulares: en ese caso la Ley 21.719 obliga a informar a la Agencia y, si hay datos sensibles, también a los titulares.',
        'perfiles' => ['admin'],
        'modulo' => 'auditoria',
    ],
    [
        'clave' => 'aud-estadisticas',
        'categoria' => 'Auditoría y Ley 21.719',
        'titulo' => '¿Cómo veo el estado del servidor y la actividad?',
        'variantes' => ['estadísticas', 'estado del servidor', 'espacio en disco', 'cola de correos'],
        'respuesta' => 'En [Auditoría → Estadísticas](/admin/auditoria/estadisticas) ves usuarios activos, inicios de sesión, intentos fallidos, chequeos de seguridad, disco, PHP, cola de correos y la última limpieza.',
        'perfiles' => ['admin'],
        'modulo' => 'auditoria',
    ],
    [
        'clave' => 'ley-politica',
        'categoria' => 'Auditoría y Ley 21.719',
        'titulo' => '¿Dónde está la política de datos personales?',
        'variantes' => ['política de privacidad', 'privacidad y datos', 'ley 21.719', 'mis derechos'],
        'respuesta' => 'En el menú, **Privacidad y datos** ([ver política](/privacidad)): qué datos se tratan, para qué, cuánto tiempo se guardan y cómo ejercer tus derechos.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'bot-crear',
        'categoria' => 'ChatBot',
        'titulo' => '¿Cómo agrego una pregunta nueva al asistente?',
        'variantes' => ['nueva pregunta del chatbot', 'agregar respuesta', 'editar chatbot', 'crear pregunta'],
        'respuesta' => '1. Ve a [ChatBot](/admin/chatbot) → **Nueva pregunta**.
2. Escribe el **título** como lo preguntaría alguien y, en **Otras formas de preguntarlo**, variantes (una por línea).
3. Escribe la **respuesta**: pasos con "1.", viñetas con "-", **negrita** con dos asteriscos y enlaces como [Abrir Ventas](/ventas).
4. Elige la categoría, los **perfiles** que la verán y, si corresponde, el módulo requerido.
5. Revisa la vista previa y presiona **Guardar**.',
        'perfiles' => ['admin'],
        'modulo' => null,
    ],
    [
        'clave' => 'bot-sin-respuesta',
        'categoria' => 'ChatBot',
        'titulo' => '¿Cómo veo lo que los usuarios preguntaron y no tuvo respuesta?',
        'variantes' => ['preguntas sin respuesta', 'pendientes del chatbot'],
        'respuesta' => 'En [ChatBot](/admin/chatbot) → **Sin respuesta**: las preguntas que el asistente no supo responder, agrupadas y con cuántas veces se hicieron. Usa **Crear respuesta** para convertirla en una pregunta nueva o **Descartar**. Se guardan sin el nombre de quien preguntó y se borran a los 90 días.',
        'perfiles' => ['admin'],
        'modulo' => null,
    ],
    [
        'clave' => 'bot-ver-como',
        'categoria' => 'ChatBot',
        'titulo' => '¿Cómo pruebo qué ve un vendedor en el asistente?',
        'variantes' => ['ver como', 'probar chatbot', 'vista previa por perfil'],
        'respuesta' => 'En [ChatBot](/admin/chatbot) → **Probar**, marca los perfiles y módulos que quieres simular y escribe una pregunta: verás exactamente lo que respondería a esa persona.',
        'perfiles' => ['admin'],
        'modulo' => null,
    ],
    [
        'clave' => 'prob-no-carga',
        'categoria' => 'Problemas frecuentes',
        'titulo' => 'La página se ve sin estilos o no carga bien',
        'variantes' => ['página rota', 'se ve mal', 'no carga', 'pantalla en blanco'],
        'respuesta' => 'Recarga sin caché con **Ctrl + F5** (en Mac, Cmd + Shift + R). Si sigue igual, prueba en una ventana privada y avísale al administrador indicando la página y la hora.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'prob-correos',
        'categoria' => 'Problemas frecuentes',
        'titulo' => 'No me llegan los correos de la bóveda',
        'variantes' => ['no llegan correos', 'correo en spam', 'no recibo avisos'],
        'respuesta' => '- Revisa la carpeta de **spam** o promociones y marca el remitente como seguro.
- Revisa tus preferencias: en Ventas → **Avisos por correo** y en Calendario → **Mi agenda**.
- Si sigue sin llegar, avísale al administrador.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'prob-descifrar',
        'categoria' => 'Problemas frecuentes',
        'titulo' => 'Dice que no se pudo descifrar o que aún no está compartido conmigo',
        'variantes' => ['no se pudo descifrar', 'aún no está compartida', 'error al descifrar'],
        'respuesta' => 'Cuando te dan acceso a algo nuevo, la llave se sella para ti la próxima vez que el dueño (o un supervisor) abre la bóveda. Espera a que lo haga o pídele que entre un momento. Si el problema sigue, avísale al administrador.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'prob-sesion',
        'categoria' => 'Problemas frecuentes',
        'titulo' => 'Me sacó de la sesión o dice "página expirada"',
        'variantes' => ['sesión expirada', 'me sacó', 'error 419'],
        'respuesta' => 'La sesión vence tras un tiempo sin uso o al cambiar la contraseña. Vuelve a ingresar. Si pasa seguido, revisa que no tengas la bóveda abierta en muchas pestañas.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'prob-ayuda',
        'categoria' => 'Problemas frecuentes',
        'titulo' => 'El asistente no tiene la respuesta que busco',
        'variantes' => ['no encuentro la respuesta', 'hablar con una persona', 'soporte'],
        'respuesta' => 'Tu pregunta quedó registrada (sin tu nombre) para que el administrador agregue la respuesta. Si es urgente, escríbele directamente al administrador de la plataforma.',
        'perfiles' => ['todos'],
        'modulo' => null,
    ],
    [
        'clave' => 'listas-academia',
        'categoria' => 'Bases de datos',
        'titulo' => '¿Qué son las bases «Academia · …» y cómo se actualizan?',
        'variantes' => ['bases de la academia', 'datos de la academia', 'docentes de la academia', 'incorporando datos de la academia', 'certificados de la academia'],
        'respuesta' => 'Son las fichas de la **Academia Efecto Educativo**: Docentes, Cursos, Logros y certificados, y Colegios. La Academia envía los cambios cada hora; llegan cifrados y se incorporan cuando la persona responsable abre [Bases de datos](/bases-de-datos) (verás "Incorporando datos de la Academia…").

- No se duplican filas: cada cuenta, curso o certificado se actualiza en su lugar.
- Puedes agregar comentarios y etiquetas: se conservan en las actualizaciones.
- Si una cuenta se elimina en la Academia, sus filas se eliminan aquí.

La responsable se define con `php artisan academia:conexion --responsable=correo` (lo hace el administrador del servidor).',
        'perfiles' => ['admin'],
        'modulo' => 'listas',
    ],
];
