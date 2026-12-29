# Pagos y recaudos · Fundamentos y validación

## Qué se puede probar

- En **TREBBIA Admin → Planes**, el superadmin puede incluir recaudos en un plan. En **Businesses → negocio → Pagos y recaudos** puede asignar plan, adicional mensual, prueba con fecha, cortesía temporal o permanente, o deshabilitar. Se registra actor, motivo, fecha y cambio. El precio del adicional es un dato comercial; esta etapa no genera un cobro recurrente por ese adicional.
- El Owner ve **Pagos y recaudos** y configura modalidad general, vencimiento en minutos y excepciones por servicio de precio fijo en COP. El Admin del negocio consulta órdenes y registra recaudos presenciales. Los roles de Recepción y Profesional quedan fuera de la operación financiera en esta etapa.
- Para negocios de prueba, el portal público, la agenda y el flujo de WhatsApp usan el mismo servicio al comprometer el horario. La aprobación manual y la aceptación de contrapropuestas conservan sus pasos. La solicitud pasa a «Esperando pago» si exige anticipo. Solo se crea la cita al simular la aprobación válida. El cobro opcional mantiene la cita y expira por separado.
- La retención incluye duración y preparación, bloquea al profesional y al recurso y vence en UTC. La disponibilidad ignora retenciones vencidas incluso sin cron. Los bloqueos puntuales y cambios de zona/moneda verifican retenciones activas. Los demás cambios de horario, descansos o duración se revalidan al convertir la retención. Una aprobación tardía o una incompatibilidad deja un movimiento sin aplicar, para revisión.
- Los movimientos se mantienen separados de las licencias. Las nuevas citas de precio fijo conservan precio y moneda. Las anteriores y las de precio variable mantienen la estimación existente cuando no hay precio histórico. Recaudos registrados y saldo se consultan por separado. Los registros online del simulador son datos ficticios.

## Prueba local

Utiliza una copia local con base y correo de pruebas. Ejecuta la migración solo ahí. El simulador requiere entorno `local` o `testing` además de habilitación explícita. Define `BOOKING_PAYMENTS_SIMULATOR=true` únicamente en el entorno de pruebas, y usa `MAIL_MAILER=array`. Limpia la caché de configuración local y procede con una empresa ficticia. Desde el listado de órdenes se puede abrir el enlace firmado, simular rechazo, procesamiento o aprobación y registrar el saldo presencial. El formulario público está sujeto a firma, CSRF y limitación de solicitudes. Los enlaces vigentes son de portador, compártelos únicamente con la persona correspondiente.

```cmd
php artisan config:clear
php artisan migrate
php artisan test --compact
php artisan schedule:list
```

Para concurrencia, crea una base **nueva** en MariaDB local con nombre `trebbia_recaudos_test_<id>`, configura `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, credenciales locales de prueba, `DB_DATABASE` con dicho nombre y `DB_URL` vacío. Aísla correo, cola, sesión y caché antes de correr `php artisan test --compact --filter=BookingPaymentConcurrencyTest`. La prueba migra esa base dedicada y sincroniza dos procesos PHP contra el mismo intervalo. La suite normal usa SQLite y omite esta prueba.

## Validación externa pendiente

**Mercado Pago Colombia.** Desde el panel de [Tus integraciones](https://www.mercadopago.com.co/developers/panel/app), crea una aplicación para TREBBIA orientada a Checkout Pro y revisa las cuentas de prueba de comprador y vendedor en **Tu aplicación → Cuentas de prueba**. Para comprobar autorización de dos comerciantes independientes, pregunta a soporte cómo habilitar un segundo vendedor de prueba autorizado para la misma app. Confirma el modelo OAuth con acreditación al vendedor y comisión de plataforma cero. No envíes tokens, contraseñas ni el client secret por chat. Cuando exista staging, registrar allí la URL de retorno OAuth y el endpoint HTTPS de webhook, y guardar los secretos en ese entorno. El adaptador externo se implementa después de verificar los requisitos. [Cuentas de prueba](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-preferences/test-accounts) · [Checkout de marketplace](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-preferences/how-tos/integrate-marketplace).

Verificar en sandbox creación y expiración de enlace, estados pendientes, firma y consulta de pago, idempotencia, devoluciones totales/parciales, revocación OAuth, límites por medio y cuenta receptora. La acreditación bancaria requiere validación comercial del proveedor y un futuro piloto real autorizado. Si no se acepta el modelo de TREBBIA, validar Wompi con cuentas propias, credenciales por comercio y operación de devoluciones antes de cambiar de proveedor.

**Hostinger.** La documentación confirma cron para web/cloud y recomienda VPS si se requieren workers persistentes. El historial de TREBBIA demuestra que Artisan y el scheduler respondieron en el servidor. Falta comprobar frecuencia real del cron, acceso a servicios externos, ejecución concurrente y duración máxima de procesos en el plan concreto. En hPanel, revisar **Websites → Manage → Cron Jobs** y el último resultado del cron de TREBBIA. Para staging, reutilizar un solo cron cada minuto con un PHP y ruta de staging verificados. Comprobar expire y medir retraso tras detener/reanudar el cron. Una cola de base de datos con ejecución acotada desde cron es una opción a ensayar en staging; validar reintentos, alertas, solapamiento, límites y recuperación. Si no cumple el tiempo requerido, usar workers persistentes en infraestructura apta. [Cron de Hostinger](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/) · [Laravel en Hostinger](https://www.hostinger.com/support/6152127-how-to-deploy-laravel-at-hostinger/).

Comandos diagnósticos de solo lectura para el terminal SSH iniciado desde CMD. Ejecutar cada línea por separado. La lista de producción actual solo mostrará comandos ya desplegados.

```cmd
ssh -p 65002 u777768985@194.164.64.41
```

```sh
cd /home/u777768985/domains/trebbia.app/public_html
/opt/alt/php83/usr/bin/php artisan schedule:list
/opt/alt/php83/usr/bin/php artisan queue:work --help
```

## Condiciones para el piloto y reversión

Antes de habilitar el módulo comercial hacen falta el adaptador real, conexión del comercio, verificación autenticada de eventos, conciliación, expiración remota cuando aplique, devoluciones, alertas y notificaciones de solicitud de pago. El piloto actual expone enlaces en TREBBIA y en la conversación simulada cuando aplica; el correo de confirmación se ejecuta después del commit mediante el mecanismo existente. Para salida comercial se necesita envío durable de enlaces y confirmaciones, con reintentos. También hacen falta controles de cancelación y devoluciones del proveedor, más pruebas de medios asíncronos y de las condiciones pactadas entre partes.

Para revertir en pruebas, deshabilita el simulador y la activación del negocio, identifica órdenes abiertas y deja vencer o resuelve las que esperan pago. Para retirar el código con datos de prueba, toma respaldo, revierte código y esquema como una unidad y revierte exclusivamente la migración de recaudos si está en el último lote apto para revertir. El método `down()` elimina tablas, movimientos y precios históricos capturados. En un futuro entorno con cobros, se debe desactivar la creación de órdenes y conservar tablas, movimientos y una vía para procesar eventos y devoluciones. No usar el rollback destructivo como estrategia de incidentes.
