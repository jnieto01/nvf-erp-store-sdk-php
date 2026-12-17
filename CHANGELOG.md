# Cambios

## 0.3.0

- Pago Móvil (Venezuela): `sendPayment` acepta `mobile: { phone, reference }` y lo revisa antes de enviar (moneda VES, teléfono, referencia de 4 a 20 dígitos). El ERP verifica el pago en el banco antes de dar el pedido por pagado.
- Los avisos `order` del ERP pueden traer `payment: 'paid'` cuando el banco confirmó el pago.

## 0.2.0 — 2026-12-12

- `Client::ping()` devuelve `'sandbox'` o `'erp'`, según quién respondió.
- Interfaz opcional `Transport\ReadsResponse` (la implementan los transportes de curl y de streams): guarda el cuerpo de la última respuesta. Un transporte que solo implementa `Transport` sigue funcionando.
- La guía del protocolo está en Integraciones › Tienda web propia.

## 0.1.0 — 2026-12-12

- `Client`: envía pedidos, pagos y mensajes firmados (protocolo versión 1), con reintentos ante 408, 429, 5xx o falta de respuesta, el mismo id de evento en cada intento y revisión de los datos antes de enviar.
- `Receiver`: verifica firma, hora y versión de lo que manda el ERP, descarta los repetidos y devuelve el código HTTP a responder.
- `Client::ping()`: prueba la conexión sin cambiar nada en el ERP.
- Transportes con curl o con los streams de PHP; se puede usar uno propio.
