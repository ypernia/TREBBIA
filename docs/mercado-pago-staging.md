# Mercado Pago en TREBBIA · Pruebas

Esta fase conecta el módulo de recaudos con Checkout Pro mediante Preferences, modalidad que Mercado Pago documenta para su integración de marketplace con OAuth por vendedor y comisión de plataforma. TREBBIA envía comisión cero y exige que el vendedor indicado por el checkout y por el pago sea el negocio autorizado. La respuesta real del proveedor para esta modalidad y país debe verificarse antes del piloto. [Marketplace](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-preferences/how-tos/integrate-marketplace) · [Preferencias](https://www.mercadopago.com.co/developers/es/reference/online-payments/checkout-pro-preferences/create-preference/post).

## Preparación

1. En [Tus integraciones](https://www.mercadopago.com.co/developers/panel/app), crea la aplicación Checkout Pro de TREBBIA y ubica Client ID y Client Secret. En **Cuentas de prueba**, prepara un comprador y dos vendedores de Colombia. Si la app no permite autorizar dos vendedores de prueba vía OAuth, confirma el procedimiento con Mercado Pago antes de continuar. [Cuentas de prueba](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-preferences/test-accounts).
2. Prepara una instancia de TREBBIA de pruebas accesible por HTTPS, con base independiente, datos ficticios y correo en memoria. La demo de `127.0.0.1:8770` sigue sirviendo para el simulador interno. El webhook de Mercado Pago necesita un destino accesible desde Internet.
3. En Mercado Pago registra `https://TU-SITIO-DE-PRUEBAS/pagos/mercado-pago/retorno` como URI de redirección OAuth. Habilita PKCE y configura **Webhooks**, ambiente de prueba y evento de pagos. Las preferencias envían la URL de notificación específica de la cuenta `/webhooks/mercado-pago/pruebas/{id}`. El ID interno es el de la conexión de prueba creada tras autorizar el vendedor. Confirma en la primera compra que la notificación llegue con firma válida al destino de la preferencia. [OAuth](https://www.mercadopago.com.co/developers/es/docs/security/oauth/creation) · [Configuración de notificaciones](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-preferences/additional-settings/optional-notifications).
4. Completa estas variables en el entorno de pruebas y guarda los secretos allí. No envíes credenciales por chat ni las subas al repositorio.

```dotenv
APP_ENV=staging
APP_URL=https://TU-SITIO-DE-PRUEBAS
MAIL_MAILER=array
MERCADO_PAGO_SANDBOX=true
MERCADO_PAGO_STAGING_ORIGIN=https://TU-SITIO-DE-PRUEBAS
MERCADO_PAGO_CLIENT_ID=
MERCADO_PAGO_CLIENT_SECRET=
MERCADO_PAGO_WEBHOOK_SECRET=
```

Con la rama de recaudos en esa instancia y tras comprobar el destino de la base, ejecuta `php artisan migrate`, `php artisan config:cache` y `php artisan schedule:list`. En Hostinger ajusta el binario PHP y ejecuta desde la raíz de **staging** por SSH. El módulo solo permite esta integración en entornos local, testing o staging y rechaza respuestas OAuth y pagos con `live_mode` distinto de `false`.

## Prueba de punta a punta

1. Autoriza **Pagos y recaudos** para un negocio de prueba desde TREBBIA Admin. Entra como Owner, abre el módulo y pulsa **Conectar cuenta de prueba**. En Mercado Pago elige el vendedor de prueba de ese negocio. Repite con el segundo negocio y su vendedor.
2. Selecciona Mercado Pago como proveedor de pruebas, activa el módulo y configura un anticipo para un servicio de precio fijo en COP. Solicita una reserva pública automática o acuerda un horario en una solicitud manual. Abre el enlace de prueba en **Pagos y recaudos** si la orden se generó desde agenda. WhatsApp puede mostrar el enlace en una conversación de prueba.
3. Continúa al checkout con el comprador y medio de prueba. Al volver a TREBBIA verifica el estado. El regreso del navegador no cambia el estado de la orden. Contrasta la orden, el vendedor de cada negocio, el importe, la comisión cero, el registro del movimiento y la cita confirmada. Comprueba también un rechazo, un vencimiento y dos eventos repetidos.
4. Si el webhook no llegó, revisa la entrega en el panel. En SSH de pruebas puedes reconciliar por UUID de la orden con `php artisan booking-payments:reconcile-test UUID`. La consulta también exige coincidencia de vendedor, importe, referencia, moneda y modo de prueba. Si el horario venció, una aprobación queda sin aplicar. El comando de expiración del módulo sigue programado por minuto.

## Límites de esta entrega

Las pruebas automatizadas simulan respuestas HTTP. La compra externa con dos vendedores y la recepción de webhooks desde Mercado Pago siguen pendientes de la configuración del entorno y las credenciales. La renovación de tokens se hace mediante nueva autorización del Owner. La reconciliación adicional es bajo demanda por orden. Devoluciones, revocación automática, recuperación de credenciales, conciliación programada y avisos durables forman parte del paso de operación. Mantén la bandera apagada fuera de pruebas y conserva registros si suspendes el piloto.
