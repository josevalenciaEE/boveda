# Prueba en terreno: Calendario sin conexión

Requisitos: sitio con HTTPS, un teléfono Android con Chrome y una cuenta con el módulo Calendario.

| # | Caso | Resultado esperado |
|---|---|---|
| 1 | Calendario → Mi agenda → "Usar sin conexión en este dispositivo", nombre + código de Google Authenticator | "Listo: N tarea(s) guardadas en este dispositivo"; aparece el indicador "Sincronizado HH:MM" |
| 2 | Chrome → menú ⋮ → "Instalar app" | Ícono "Calendario" en el teléfono; abre a pantalla completa |
| 3 | Modo avión → abrir la app → contraseña maestra | Se ven las tareas de ayer a 7 días más y las atrasadas; indicador "Sin conexión" |
| 4 | Sin señal: cambiar un estado, editar notas, crear una tarea y una subtarea, adjuntar una foto o PDF | Aviso "Guardado en el dispositivo"; el indicador muestra "N por subir" |
| 5 | Descargar un adjunto sin señal | Se abre el archivo (estaba guardado cifrado en el teléfono) |
| 6 | Cerrar la app, quitar el modo avión y esperar | Notificación "Sincronizar calendario y tareas: Realizado (N cambios)" aunque la app esté cerrada |
| 7 | En el computador, revisar la tarea | Cambios presentes; correo de cambio de estado dice "registrado sin conexión a las HH:MM" |
| 8 | Conflicto: con el teléfono sin señal edita las notas de una tarea; en el computador, otra persona edita las mismas notas; vuelve la señal | Se conservan ambas notas; la del teléfono queda firmada "Notas sin conexión (Nombre, fecha hora)" |
| 9 | Estado en conflicto: sin señal marcar "Finalizada" a las 10:00; en el computador marcar "En espera" a las 11:00; sincronizar | Queda "En espera" (gana el cambio hecho más tarde) |
| 10 | Mi perfil → Dispositivos → Desvincular el teléfono; abrir la app con señal | Aviso "Dispositivo desvinculado"; la copia local se borra |
| 11 | Teléfono con poco espacio / Chrome borra datos | Al abrir con señal, volver a vincular (paso 1) |

Si algo falla, anota hora, paso y el texto del aviso: la Auditoría registra cada sincronización ("Sincronización desde dispositivo sin conexión").
