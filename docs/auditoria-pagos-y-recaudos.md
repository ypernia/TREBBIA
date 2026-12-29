# TREBBIA · Pagos y recaudos

**Auditoría y propuesta de implementación**

29 de diciembre de 2026 · Repositorio revisado en `51b0c58` · Colombia

## 1. Decisión recomendada

Empezar con **un proveedor, una cuenta vendedora por negocio, checkout alojado, COP y un piloto asistido**. TREBBIA factura el SaaS y, si se decide, un adicional fijo por el módulo. El negocio vende el servicio, asume las comisiones de la pasarela y recibe el dinero en su propia cuenta de comercio. La pasarela liquida según el contrato del negocio. Los pacientes ven quién cobra, cuánto pagan, qué saldo queda y cuándo vence la reserva.

**Mercado Pago es la primera opción para validar** por su OAuth documentado para vendedores, checkout alojado y ruta de evolución hacia split. Condición de salida a producción: confirmar con Mercado Pago Colombia y demostrar con dos vendedores que la integración elegida permite acreditar al vendedor **sin comisión de plataforma**, con expiración, eventos verificables, consulta y devoluciones. La documentación de OAuth, Split 1:1 y Checkout Pro está publicada, pero la compatibilidad exacta entre requisitos del producto, cuenta y modalidad de cobro debe probarse en conjunto. **Wompi es el reemplazo preferido para un piloto asistido** si autoriza el uso de credenciales por comercio en TREBBIA y permite operar las devoluciones del piloto. PayU/Rapyd queda como alternativa comercial para una segunda integración.

El riesgo principal es que una aprobación de pago llegue cuando el cupo ya se liberó. El control se implementa en el motor de agenda y en la máquina de estados de TREBBIA. La duración del enlace del proveedor ayuda, pero por sí sola no resuelve este riesgo.

## 2. Diagnóstico del repositorio

| Área | Actualmente en el código | Reutilizar y modificar |
|---|---|---|
| Empresas y usuarios | [EnsureBusinessSelected](../app/Http/Middleware/EnsureBusinessSelected.php) resuelve el negocio desde membresías activas. [BusinessUser](../app/Models/BusinessUser.php) distingue Owner, Admin, Receptionist y Professional. [Rutas](../routes/web.php) separan el panel global. | Reutilizar contexto de empresa y administración global. Agregar policies financieras explícitas para lectura, registro, exportación, reembolsos y gestión de credenciales. Aplicar filtros de empresa en consultas, rutas, tareas y exportaciones. |
| Licencias | [PlanEntitlements](../app/Services/PlanEntitlements.php) decide acceso del trial o plan activo. [SubscriptionManager](../app/Services/SubscriptionManager.php) gestiona la suscripción. [AdminManualPaymentController](../app/Http/Controllers/Admin/AdminManualPaymentController.php) registra un pago de licencia, activa plan y audita. | Agregar capacidad del plan, autorización de piloto por negocio y activación del Owner. Mantener separado `manual_payments`. Un cobro de cita no activa una membresía y un pago de licencia no aparece en recaudos del negocio. |
| Servicios, profesionales, clientes | [Service](../app/Models/Service.php) admite fijo, rango y por definir. [ServiceController](../app/Http/Controllers/ServiceController.php) guarda importes enteros. [BookingEngine](../app/Services/BookingEngine.php) obtiene profesionales asociados y busca/crea clientes del negocio. | Usar los mismos identificadores. Guardar copia del precio, moneda y política al comprometerlo. Un rango es informativo y requiere cotización aceptada para cobro completo o porcentual. Para un valor fijo de reserva sobre un servicio de rango, definir expresamente si se deduce del precio final, cómo se informa y cuándo se devuelve. Diferir ese caso en el MVP. |
| Portal, solicitudes y aceptación | [PublicBookingController](../app/Http/Controllers/PublicBookingController.php) crea solicitud en modo manual o cita en modo automático. [BookingRequestController](../app/Http/Controllers/BookingRequestController.php) acepta, rechaza y propone. El portal usa enlaces firmados para responder a la contrapropuesta. Hoy aprobar puede crear la cita inmediatamente. | Incorporar una decisión común: confirmar directamente, confirmar y ofrecer pago opcional, o aceptar el horario y esperar pago. Rechazar o proponer por sí solo nunca dispara un cobro. Posponer notificación de confirmación e integración de calendario hasta que exista la cita definitiva. |
| Motor y agenda interna | [BookingEngine](../app/Services/BookingEngine.php) usa transacciones, bloqueo de la empresa, bloqueos por ámbito de agenda e idempotencia de ciertas entradas. [AppointmentAvailabilityService](../app/Services/AppointmentAvailabilityService.php) valida horarios, profesional, recurso, preparación, descansos y bloqueos. Sus cruces se basan en citas. [BlockedTimeController](../app/Http/Controllers/BlockedTimeController.php) y [WorkBreakController](../app/Http/Controllers/WorkBreakController.php) toman el bloqueo de negocio en escrituras relevantes y sus vistas de impacto consultan citas. | Extender el lector de ocupación compartido a retenciones activas. Incluir modificaciones de horarios, bloqueos, descansos y reprogramaciones. Los bloqueos SQL actuales protegen una operación corta; un checkout necesita una retención persistente que sobrevive entre solicitudes. |
| WhatsApp | [WhatsAppBookingConversationService](../app/Services/WhatsAppBookingConversationService.php) usa el motor, pero decide según su propia configuración si crea solicitud o cita. Hay simulador y ruta Meta, sujetos a configuración y activación. | Aplicar la misma regla financiera que al portal, conservar el canal y distinguir «solicitud recibida», «pago pendiente» y «cita confirmada». Durante el piloto, un servicio con anticipo obligatorio debe usar el portal compartido o bloqueo explícito del cierre directo por WhatsApp. Los canales sin política financiera siguen igual. |
| Avisos y recordatorios | [AppointmentNotificationService](../app/Services/AppointmentNotificationService.php) emite correos de reservas y respeta preferencias. Existe historial de avisos, y [AutomationController](../app/Http/Controllers/AutomationController.php) permite programar y marcar recordatorios. [La programación de consola](../routes/console.php) define expiración de propuestas y Google Calendar. No se comprobó un despacho programado de recordatorios de pago. | Reutilizar canal, contexto y experiencia de notificaciones. Añadir despacho con cola durable, reintentos y deduplicación. La entrega de correo y WhatsApp de producción necesita verificación específica. |
| Reportes | [ReportController](../app/Http/Controllers/ReportController.php) estima ingresos con citas completadas y precio actual del servicio. | Mantener la métrica como estimación operativa. Crear reportes financieros a partir de movimientos confirmados y conciliación. Proteger acceso al historial clínico mediante su control propio y excluirlo de los datos de pagos. |

**Cobertura de la auditoría.** Revisión estática de aplicación, rutas y pruebas existentes, más lectura de documentación oficial. Hay pruebas de idempotencia de alta, revalidación, preparación, cruces y hora local en [TrebbiaFlowTest](../tests/Feature/TrebbiaFlowTest.php). La evidencia no demuestra que existan retenciones de pago ni que corran workers financieros en Hostinger. En esta etapa no se ejecutaron pruebas, migraciones ni cobros.

## 3. Pasarelas para Colombia

Tarifas públicas de referencia consultadas en diciembre de 2026. Los tiempos de disponibilidad en una billetera y de depósito en el banco deben compararse por separado.

| Criterio | Mercado Pago | Wompi | PayU / Rapyd |
|---|---|---|---|
| Tarifa estándar publicada | Checkout: 3,29 % + COP 800 inmediato, 2,99 % + COP 800 a 7 días, 2,79 % + COP 800 a 14 días, más IVA. Link comercial publica los mismos porcentajes sin el fijo. No usar la tarifa de Link para presupuestar Checkout. | Plan Avanzado: 2,65 % + COP 700 + IVA por éxito. La FAQ de Agregador indica siguiente día hábil. Confirmar plan exacto, cuenta de destino y cortes para el piloto. | 3,29 % + COP 300 antes de IVA, sujeto a mínimos por medio, segmento y restricciones. Giro nacional publicado de tres días hábiles desde el retiro, tres retiros gratis al mes y COP 6.500 + IVA a partir del cuarto. Confirmar contrato y el mínimo aplicable por medio. |
| Medios | Tarjetas, PSE, Efecty y saldo de Mercado Pago según producto y cuenta. | Tarjetas, PSE, Nequi, botón Bancolombia, billeteras y efectivo según plan y canal. Algunos medios, como el QR anunciado, tienen condiciones propias. | Tarjetas, PSE, Nequi, botón Bancolombia, efectivo y QR Bre-B según modalidad y cuenta. |
| Cuenta por negocio | OAuth documenta autorización delegada. Checkout y Split 1:1 documentan token del vendedor. Objetivo viable técnicamente, sujeto a confirmar acreditación y configuración sin fee para TREBBIA en Colombia. | Llaves propias por comercio y entorno. Vendedor vinculado directamente. Viabilidad técnica por credenciales; autorización de la operación SaaS y aprovisionamiento a escala pendientes. No se encontró OAuth público para el producto colombiano de recaudo consultado. | Cuenta de comercio y credenciales por cuenta. Viable como conexión asistida si lo aprueba el proveedor. Falta confirmar onboarding delegado para PayU Colombia y si existe un producto de plataforma adecuado en el portafolio Rapyd. |
| Enlaces, eventos y pruebas | Link comercial y checkout alojado generado por API son productos distintos. Webhooks firmados, consulta autenticada y cuentas/tarjetas de prueba. Cerrar la elección entre Preferences y Orders en la prueba de concepto. | API de enlaces con vencimiento y uso único cuando corresponde. Checkout Web documenta vencimiento para iniciar el pago. Webhook con checksum, consulta de transacción y Sandbox separado. | Solicitud de pago y WebCheckout. URL de confirmación con firma, consulta autenticada y credenciales de Sandbox. Validar expiración y cancelación por producto y medio. |
| Devoluciones | API documenta devolución total y parcial. Aplicar la API y reglas específicas de la integración elegida, incluidos saldos y límites. | Reembolso total/parcial documentado en Sandbox V2. Confirmar acceso en producción, medios, plazos y si hay diferencias con las operaciones del portal o de la API anterior. | API y portal documentan anulación y devoluciones. Elegibilidad de parciales, ventanas y aprobación dependen del medio y momento de la solicitud. |
| Split futuro | Split 1:1 documentado con comisión de marketplace. Requiere validación comercial, jurídica, fiscal y de reembolsos proporcionales. | Dispersión a terceros es un producto distinto. La equivalencia con un split de venta y acreditación directa no está demostrada. | Payouts permiten transferencias. Pedir una oferta específica de split nativo con cada comercio como vendedor antes de diseñar comisiones. |

**Fuentes del comparativo.** Mercado Pago: [Checkout y tarifas](https://www.mercadopago.com.co/herramientas-para-vender/check-out), [Link](https://www.mercadopago.com.co/herramientas-para-vender/link-de-pago), [OAuth](https://www.mercadopago.com.co/developers/es/docs/security/oauth/introduction), [Split 1:1](https://www.mercadopago.com.co/developers/es/docs/split-payments/split-1-1/integration-configuration/integrate-marketplace), [webhooks](https://www.mercadopago.com.co/developers/es/docs/checkout-pro-orders/resources/notifications/webhooks), [reembolso de orden](https://www.mercadopago.com.co/developers/en/reference/online-payments/checkout-pro/refund-order/post).

Wompi: [planes](https://wompi.com/es/co/planes-tarifas/), [ambientes](https://docs.wompi.co/docs/colombia/ambientes-y-llaves/), [enlaces](https://docs.wompi.co/docs/colombia/links-de-pago/), [checkout](https://docs.wompi.co/docs/colombia/widget-checkout-web/), [eventos](https://docs.wompi.co/docs/colombia/eventos/), [devoluciones Sandbox](https://docs.wompi.co/docs/colombia/reembolsos-sandbox/), [pagos a terceros](https://docs.wompi.co/docs/colombia/pagos-a-terceros/).

PayU/Rapyd: [tarifas y giros](https://www.rapyd.net/products/pricing-latam/), [medios y Sandbox Colombia](https://developers.payulatam.com/latam/es/docs/integrations/api-integration/payments-api-colombia.html), [solicitud de pago](https://developers.payulatam.com/latam/es/docs/tools/payment-request.html), [URL de confirmación](https://developers.payulatam.com/latam/es/docs/integrations/confirmation-url.html), [anulaciones y reembolsos](https://developers.payulatam.com/latam/es/docs/integrations/api-integration/refunds-api.html).

### Ejemplo de costo

En un anticipo de **COP 20.000**, aplicando las fórmulas publicadas y 19 % de IVA sobre la comisión: Wompi Avanzado ≈ COP 1.464; Mercado Pago Checkout ≈ COP 1.735 inmediato, COP 1.664 a 7 días y COP 1.616 a 14 días; PayU ≈ COP 1.140 si aplica la tarifa estándar sin un mínimo superior. Valores redondeados, sin retenciones, cuotas especiales, cargos por transferencia bancaria ni ajustes contractuales. Un segundo pago online puede cobrar un segundo fijo. Recomiendo habilitar saldo presencial desde el primer piloto y medir el costo real por cita con la liquidación del proveedor.

## 4. Políticas y flujo de reserva

La política efectiva combina configuración del negocio y excepción por servicio. Modos: **presencial**, **online opcional**, **100 % anticipado**, **anticipo porcentual** y **anticipo fijo**. Cada versión incluye monto o porcentaje, moneda, plazo, canales, cancelación, reprogramación, devoluciones y avisos. Capturar copia de condiciones y total aceptado con fecha y origen. Los cambios del Owner aplican hacia adelante. El modo opcional confirma según el flujo normal y emite un cobro posterior que puede vencer sin soltar la cita.

```mermaid
flowchart TD
    A["Cliente elige horario"] --> B{"¿Revisión manual?"}
    B -->|Sí| C["Solicitud pendiente sin retención financiera"]
    C --> D{"Negocio decide"}
    D -->|Rechaza| E["Cierra y notifica"]
    D -->|Propone alternativa| F{"¿Cliente acepta?"}
    F -->|Sí| G["Revalidar y aplicar política"]
    F -->|No o vence| K["Cierra o regresa a gestión según el flujo"]
    D -->|Acepta| G
    B -->|Automática| G
    G --> H{"¿Exige anticipo?"}
    H -->|No| I["Confirmar; ofrecer pago si es opcional"]
    H -->|Sí| J["Retener intervalo completo y crear orden"]
    J --> L["Enviar enlace o mostrar el botón de pago"]
```

```mermaid
flowchart TD
    A["Retención activa y checkout emitido"] --> B{"Proveedor verificado"}
    B -->|Pendiente| C["Consultar y reintentar hasta límite"]
    B -->|Rechazado| D["Permitir otro intento si sigue vigente"]
    B -->|Aprobado| E{"¿Retención válida y cupo consistente?"}
    E -->|Sí| F["Aplicar movimiento, consumir retención, confirmar cita"]
    E -->|No| G["Registrar dinero recibido sin asignarlo y abrir incidencia"]
    C -->|Límite alcanzado| H["Vencer enlace interno y liberar cupo"]
    H -->|Aprobación posterior| G
    G --> I["Reembolso por comercio o alternativa con aceptación expresa"]
```

- **Retención completa.** Usar el intervalo semiabierto `[inicio − preparación previa, fin + preparación posterior)`. Incluye profesional, recurso asignado, negocio y restricciones de sede según el motor actual. Persiste hasta un instante de UTC y se muestra en zona IANA local. Convertir los horarios mediante `BookingTime` al comparar citas históricas, que siguen con su convención actual. Vencer también por consulta de disponibilidad, incluso si el cron todavía no corrió. Las pantallas de bloqueo deben mostrar el impacto y avisar antes de invalidar una retención. Prohibir cambios de zona horaria del establecimiento durante retenciones activas o procesarlos mediante una operación explícita y auditada.
- **Plazos distintos.** Propuesta de piloto: 15 minutos con contacto inmediato más un margen técnico máximo de 2 minutos solo si existe un intento verificable en procesamiento. Para aprobación manual, evaluar 30 minutos comunicados al momento de notificar. Limitar ambos por el inicio del intervalo ocupado y el aviso mínimo. Configurar expiración del proveedor cuando exista. Excluir medios de liquidación lenta de la garantía corta, o crear otro flujo con política específica. Acreditación bancaria y aprobación del pago son hitos distintos.
- **Carrera entre vencimiento y aprobación.** Cobro verificado con hora del proveedor anterior al límite y retención aún válida puede confirmar dentro del margen previsto. Si la retención ya fue liberada o consumida, registrar el movimiento y abrir revisión, incluso si el proveedor informa una aprobación anterior al vencimiento. Nunca reactivar automáticamente ni reasignar el dinero a otra cita. Si la cuenta, moneda, referencia o importe difieren, no confirmar. El operador revisa y el comercio devuelve o acuerda otro horario con el cliente.
- **Abandono o reintento.** Reabrir la misma orden mientras esté vigente. Un reenvío reutiliza el enlace interno vigente. Generar un nuevo intento bajo una clave distinta solo después de conciliar el intento anterior o aplicando la política de sobrepagos. Si se aprueban dos transacciones reales, registrar ambas y marcar la suma sobrante como pago no aplicado. Liberar cupo al vencer incluso si el proveedor no permite cancelar la transacción.
- **Reprogramación y cancelación.** Una cita pagada al mismo precio conserva sus aplicaciones; reprogramar hace validación y cambio atómico de ocupación, sin crear una orden nueva. Un cambio de precio exige cotizar y aceptar una diferencia o devolución; queda para una fase posterior. Si la cita aún espera pago, emitir una nueva versión del horario y revocar el cobro anterior, controlando cualquier aprobación tardía. Cancelar libera cupo y evalúa devolución según condiciones congeladas, reglas legales y capacidades del medio. Permitir devolución total o parcial hasta el monto liquidado elegible, incluida la suma de solicitudes simultáneas.

## 5. Arquitectura técnica y de datos

Un dominio de **recaudo de citas** separado de suscripciones. Un orquestador aplica la política, reserva, genera órdenes y convierte una retención en cita. Un adaptador por proveedor expone capacidades de checkout, consulta, verificación de eventos, revocación de enlace, devoluciones y conciliación. Las escrituras locales comprometen primero el estado y los mensajes de salida; las llamadas al proveedor ocurren fuera de la transacción. Un timeout al crear un cobro implica buscar por referencia antes de intentar crear otro.

| Tabla propuesta | Relaciones y campos relevantes |
|---|---|
| `business_payment_access` | Una por negocio. Aprobación de piloto, estado, actor, motivo y fechas. El plan sigue en entitlements. |
| `business_payment_accounts` | Empresa, proveedor, entorno, identificador comprobado del vendedor, estado, capacidades y referencia a secretos cifrados. Identificadores únicos por proveedor/entorno según contrato. Una cuenta predeterminada por negocio para el MVP. Mantener vínculo histórico aunque se desconecte. |
| `payment_policy_versions` | Empresa, servicio opcional y versión; importes de anticipo, puntos básicos, plazo, reglas y vigencia. Restricción por alcance para una versión activa. |
| `booking_holds` | Empresa, cliente, servicio, profesional, recurso, sede, solicitud opcional, zona, límites ocupado y de cita, estado, expiración UTC, versión de origen y cita resultante opcional. Índices por ámbito, estado y tramo. |
| `payment_orders` | Empresa, solicitud/retención o cita mediante FKs explícitas, cuenta, moneda, total cotizado, importe exigible, vencimiento, referencia pública opaca, política y consentimiento registrados. Relación de una reserva a varias órdenes para anticipo y saldo. |
| `payment_attempts` | Orden y cuenta, referencia externa, clave idempotente, importe, estado normalizado y estado original. Unicidad por cuenta/entorno e ID externo, y por intento de creación. |
| `payment_movements` y `payment_allocations` | Movimientos append-only para recaudo online/presencial, reverso, devolución, contracargo y ajustes justificados. Aplicaciones al saldo separadas de dinero recibido. Referencias al movimiento original, actor, cuenta, timestamps, canal y origen conciliado. Comisión, retención y liquidación son campos separados y anulables hasta disponer de evidencia. |
| `payment_refunds`, `payment_webhook_events`, `payment_outbox` | Solicitudes de devolución idempotentes, eventos entrantes deduplicados por proveedor/cuenta/evento o huella estable, y eventos para programas, notificaciones y reconciliación. Guardar estado, reintentos, causa, procesamiento y correlación; conservar datos mínimos. |
| `payment_settlements` y `payment_review_cases` | Lotes y líneas del proveedor conciliables contra movimientos; incidencias de pagos tardíos, sobrepagos, diferencias, devoluciones y disputas. |

Las nuevas entidades tienen `business_id` y relaciones que impiden mezclar IDs de empresas. Reservas pendientes en aprobación financiera se representan con la retención y orden vinculadas a la solicitud, más una proyección visible «Aceptada, esperando pago». El estado existente `accepted` se escribe cuando se vincula la cita definitiva. Validar todas las consultas actuales que identifican solicitudes pendientes para que una solicitud ya acordada salga de «Requiere decisión» y aparezca en «Esperando pago».

**Estados independientes.** Agenda: solicitud pendiente, alternativa enviada, esperando pago, confirmada, rechazada, vencida o cancelada; conservar los estados actuales de cita programada, confirmada, completada y cancelada. Retención: activa, consumida, vencida, liberada. Orden: pendiente, satisfecha, vencida, cancelada o en revisión. Intento: creado, pendiente, en procesamiento, aprobado, rechazado, vencido, anulado o discrepante. La devolución tiene su propio estado solicitado, en proceso, aprobado o fallido. Proyección de pago de la cita: sin cobro, pendiente, anticipo recibido, pagada, devolución parcial, devuelta, sobrepago o revisión. Ejemplo: cita confirmada por COP 100.000, anticipo aplicado COP 30.000, saldo COP 70.000. Una devolución autorizada por cancelación no debe revivir ese saldo como deuda cobrable.

**Dinero.** Enteros en unidades menores y moneda explícita por orden; porcentaje en puntos básicos y redondeo server-side documentado. Validar importes mínimo/máximo del proveedor, que el anticipo no exceda el total y que no se mezclen monedas. La cita vincula versiones de precio y política. Un registro manual deja constancia de lo recibido fuera de la plataforma y se revierte con otro movimiento auditado. Los cobros aprobados, las devoluciones efectivas, el neto conciliado y el saldo por cobrar se calculan de forma independiente.

## 6. Seguridad, procesamiento y notificaciones

1. **Aislamiento y secretos.** Resolver el evento por cuenta y entorno, nunca por un `business_id` enviado por el navegador. Tokens OAuth por vendedor con `state` de un solo uso ligado a sesión/empresa, PKCE si aplica, rotación y renovación con exclusión por cuenta. Cifrado autenticado con clave custodiada fuera de la base o servicio de secretos; gestionar versiones, rotación y revocación. Permitir que el Owner vea estado de conexión y últimos caracteres del identificador, no el secreto. Evitar credenciales en correo, WhatsApp, logs y soporte. Checkout alojado; TREBBIA no recibe PAN completo ni CVV.
2. **Confirmación oficial.** Webhook HTTPS, verificación de firma según proveedor, comparación segura y tratamiento de eventos repetidos conforme a su protocolo. Inbox durable, respuesta rápida, cola de procesamiento y consulta autenticada al proveedor para verificar cuenta receptora, importe, moneda, referencia y estado. El retorno del navegador solo muestra «Estamos verificando tu pago» y consulta el estado de TREBBIA. Un error temporal de la API queda pendiente y se reintenta con backoff y alertas. Nunca confiar en parámetros del enlace como comprobante.
3. **Concurrencia.** Reutilizar inicialmente el orden de bloqueo `empresa → ámbito de agenda → solicitud/retención → orden`, revisando todas las rutas que mutan disponibilidad, con filas únicas para consumo y aplicación. Abrir incidentes ante eventos contradictorios y reconciliar con la API. Registrar actor, transición, timestamps de recepción y aprobación del proveedor, y motivo de cambios. Conciliar diario por comercio; medir eventos sin procesar, retenciones vencidas, expiraciones sin cierre, sobrepagos y discrepancias. Verificar en Hostinger que cron y cola disponen de un mecanismo durable, recuperable y monitorizado antes de cobrar.
4. **Eventos de notificación.** Al crear una orden: cliente recibe enlace y hora de vencimiento local. Antes del límite: recordatorio único si sigue vigente. Rechazo: cliente recibe instrucción de reintento si aplica. Aprobación: cliente recibe comprobante/saldo y, si es obligatorio, confirmación de cita; negocio recibe aviso interno. Vencimiento: cliente recibe liberación del horario, negocio ve el historial. Devolución aprobada: monto y canal para cliente y negocio. Pago tardío, discrepancia, contracargo o reembolso fallido: alerta interna y comunicación específica al cliente según estado. Clave única evento-destinatario-canal, entrega después del commit. Correo primero; WhatsApp solo con canal habilitado, permisos, plantillas/consentimientos cuando apliquen, preferencia y política vigente. Usar título neutro y minimizar datos de salud incluso si el nombre del servicio podría revelarlos.

## 7. Propuesta visual

Mantener menú, tarjetas y botones de TREBBIA. En móvil, mostrar monto y siguiente acción antes que las columnas de conciliación.

```text
Pagos y recaudos                                  Registrar pago presencial
Periodo  [Este mes ▾]    Sede [Todas ▾]           Exportar a Excel

Recaudado          Anticipos            Saldo pendiente       Devuelto
$1.240.000         $420.000             $280.000              $60.000

[Movimientos] [Por cobrar] [Incidencias] [Configuración]
Buscar cliente o referencia     Estado ▾   Canal ▾   Fecha ▾
Cliente        Reserva    Movimiento         Importe    Estado
Camila T.      #A-104     Anticipo online    $30.000    Aprobado
Detalle: historial · referencia · reenviar enlace · descargar comprobante
```

```text
Agenda · Cita #A-104
Confirmada                          Anticipo recibido
Total $100.000  ·  Recibido $30.000  ·  Saldo $70.000
[Ver movimientos] [Registrar saldo presencial] [Enviar enlace de saldo]

Portal del cliente · Horario aceptado
10:00–11:00 a. m. (hora del negocio) · Pagar antes de las 4:15 p. m.
Total $100.000  ·  Paga ahora $30.000  ·  Saldo $70.000
[Ver condiciones] [Continuar al proveedor de pago]
```

**Configuración.** Asistente de tres pasos: vincular y verificar cuenta → definir política predeterminada → probar y habilitar. En Servicios, selector «Usar política del negocio» o «Personalizar». Mostrar el modo, el monto y las condiciones antes de habilitar. En agenda, mostrar «Esperando pago» con vencimiento y sin el distintivo de cita confirmada. En incidencias, poner arriba las aprobaciones tardías, duplicados y devoluciones con error. Excel con filtros aplicados, control de permisos y escapes contra fórmulas en celdas. Comprobante con identidad del comercio, monto, fecha, canal y referencia; acceso firmado y separado de la factura fiscal correspondiente.

### Permisos propuestos

| Acción | Owner | Admin de negocio | Recepción | Profesional | Superadmin TREBBIA |
|---|---|---|---|---|---|
| Habilitar disponibilidad por plan/piloto | — | — | — | — | Sí, con motivo y auditoría |
| Vincular, rotar o revocar cuenta del negocio | Sí | — | — | — | Estado técnico; sin operar secretos |
| Editar reglas generales y excepciones | Sí | Delegable | — | — | — |
| Consultar movimientos y saldos | Sí | Sí | Solo citas bajo su operación | Indicador de sus citas si se autoriza | Indicadores agregados y casos anonimizados |
| Crear/reutilizar enlace o registrar presencial | Sí | Sí | Delegable, con auditoría | — | — |
| Exportar, revertir manual o pedir devolución | Sí | Delegable por permiso separado | — | — | — |

**Regla de licencia.** Nuevos cobros requieren plan/trial operativo con capacidad, habilitación de plataforma cuando aplique, activación del comercio y cuenta verificada. El trial se habilita solo para pilotos autorizados. Si se revoca acceso o vence el trial: cerrar la entrada a nuevos cobros, conservar historial con lectura autorizada y seguir procesando eventos, devoluciones y conciliación de operaciones previas. Si una cuenta pierde capacidad de confirmación, bloquear cobros nuevos y comunicar el estado. No desbloquear un cobro obligatorio ni cobrar presencial por defecto sin decisión explícita y auditada.

## 8. Responsabilidades y validaciones antes del piloto

**TREBBIA / GEINAPPS.** Registrar aplicación de integración y gestionar contacto comercial con pasarelas; pedir contrato y autorización escrita para operar cuentas de terceros; definir precio del adicional y soporte, privacidad, retención y respuesta a incidentes. Preparar TLS, secretos, cron/cola, alertas y sandbox. Acordar quién atiende devoluciones, contracargos, reclamos y cuentas desconectadas. El personal de soporte diagnostica por referencia y con acceso excepcional auditado cuando sea indispensable.

**Cada negocio.** Abrir o vincular su cuenta de comercio, completar el proceso de verificación que exija la pasarela (titular o representante, identificación/NIT, actividad comercial y cuenta propia según corresponda), autorizar a TREBBIA, confirmar destino del dinero y presentar sus políticas al cliente. Debe atender devoluciones y disputas, emitir sus documentos fiscales cuando corresponda y confirmar un cobro y su desembolso durante el piloto.

**Preguntas que deben contestar las pasarelas.** ¿Qué contrato permite integrar 100 o más comercios independientes? ¿Cómo se vinculan, identifican y revocan? ¿A nombre de quién se acredita cada cobro y qué pasa con fee cero? ¿Cuáles son mínimos, tarifas por medio, retenciones, costo de reembolso y contracargo, plazos reales de acreditación/retiro y planes por volumen? ¿La expiración impide iniciar el pago o también completarlo? ¿Qué timestamp oficial confirma la aprobación? ¿Se puede cancelar el pendiente? ¿Qué medios y plazos permiten devoluciones totales/parciales? ¿Cómo se obtienen importes netos, lotes y eventos cuando se desconecta un comercio? ¿Qué cambia con split y cómo se revierten comisiones?

**Revisión jurídica y contable colombiana.** Valorar quién figura como prestador y responsable de facturar, documentos por anticipo/saldo, retenciones, IVA del SaaS y de los cargos del proveedor, reglas al consumidor y diferencias entre devolución contractual, reversión legal y contracargo. Contratos de tratamiento de datos, minimización, conservación, transferencias internacionales y derechos del titular. El dato de salud es sensible. Confirmar con asesoría qué documentos y obligaciones corresponden antes de habilitar recaudo. Futuro split requiere revisión contractual y regulatoria propia. [SIC, Ley 1581](https://sedeelectronica.sic.gov.co/sites/default/files/normatividad/Ley_1581_2012.pdf) · [Estatuto del Consumidor](https://www1.funcionpublica.gov.co/eva/gestornormativo/norma.php?i=44306) · [Decreto 587](https://www.funcionpublica.gov.co/eva/gestornormativo/norma.php?i=69037) · [Facturación electrónica DIAN](https://www.dian.gov.co/impuestos/factura-electronica/como-hacerlo/Paginas/ser-facturador-electronico.aspx).

## 9. Fases y criterios de aceptación

Estimaciones de ingeniería para una persona desarrolladora con revisión y pruebas. Excluyen trámites, espera de pasarela, asesoría y tiempos de estabilización comercial.

| Fase | Trabajo | Estimación y salida |
|---|---|---|
| 0. Validación | Sandbox con dos comercios. Vinculación, checkout, vencimiento, webhook, reembolso y acreditación independiente verificados con documentación y, posteriormente, piloto autorizado. Aprobar términos y plan. | 3–5 días, media. Sin fuente confiable de estado, control de destino o devolución operable, cambiar proveedor o detener salida. |
| 1. Fundamentos | Policies, aislamiento, estados, órdenes y movimientos, retenciones, pruebas en MySQL/MariaDB equivalente a producción, flags apagados y disponibilidad multicanal. | 7–10 días, alta. Sin diferencia de comportamiento en negocios sin pagos y un ganador por intervalo. |
| 2. Piloto comercial | Una pasarela, COP, servicios de precio fijo, pago presencial, total o anticipo fijo, web manual y automática, vencimiento central, correo, badges, historial básico y conciliación diaria. Devolución inicial desde panel del comercio con confirmación conciliada en TREBBIA. Reenvío del mismo enlace activo. | 10–15 días, alta. Prueba de extremo a extremo con dos cuentas y evidencia de desembolso directo, sin duplicidades ni pagos huérfanos sin alerta. |
| 3. Operación ampliada | Pago opcional y porcentual, excepciones avanzadas, cotizaciones, cobro online del saldo, Excel/recibos, reportes de neto, devoluciones por API, WhatsApp con reglas y plantillas, automatización y conciliación avanzada. | 10–18 días, alta. Conciliación consistente, auditoría de permisos y recuperación comprobada. |
| 4. Escala | Segunda pasarela o split, dependiendo de volumen, margen y contrato; despacho y soporte ajustados según métricas. | Estimar tras piloto, alta. Riesgo financiero y soporte aceptados. |

**Pruebas obligatorias.**

- Funcionales: manual aceptada/rechazada, contrapropuesta aceptada/rechazada/vencida, automática, opcional, presencial, total y anticipo; cambio de tarifa durante checkout; servicio de rango sin cotizar; saldo, reprogramación, cancelación, reembolso total y múltiple parcial; doble alta de movimiento, sesión desconectada, acceso por trial expirado e historial existente.
- Calendario real: cruces por profesional, recurso y pausas, preparación antes/después, slots consecutivos, día/local UTC, medianoche, DST, filtros, agenda interna, portal, WhatsApp y agenda con empresa deshabilitada. Revisar límites de citas del plan y conversiones de retenciones de forma coherente, sin consumir de más.
- Concurrencia real: dos conexiones SQL en paralelo y barrera deliberada para portal contra agenda, dos portales en el último cupo, cambio de horario o bloqueo contra pago aprobado, expiración contra webhook, doble evento, eventos fuera de orden, renovación OAuth simultánea, dos devoluciones que compiten por saldo y pagos múltiples. Verificar monto y ausencia de solapamiento después de que terminan las transacciones.
- Seguridad y operación: cuenta A con ID/orden/token de B, firma inválida, duplicación y redirección manipulada, monto/moneda/vendedor discrepantes, revocación, secreto ausente y redacción de logs, validación de visibilidad y exportación, inyección de fórmulas, timeout y reintento, cola detenida y reconciliación de recuperación. Probar liquidaciones, netos y reversos contra comprobantes de la pasarela en piloto autorizado.
- Despliegue: migraciones aditivas en staging, flags apagados, verificación de scheduler/cola, primer comercio controlado y luego segundo. Pausar solo nuevos cobros con la bandera si hay una incidencia y conservar procesamiento de eventos, historial y conciliación para operaciones abiertas.

**MVP recomendado para decisión.** Dos negocios piloto, un proveedor, servicios de precio fijo, cobro presencial o anticipado, portal web y correo. Mantener los procesos de confirmación actuales para todos los demás. Medir tiempo de vinculación, pagos aprobados, expiraciones, cobros tardíos, incidencias, discrepancias de liquidación y costo efectivo por anticipo. Con esos datos decidir si el módulo entra en un plan, se cobra como adicional fijo o merece negociar split.
