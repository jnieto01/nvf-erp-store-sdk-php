# Cambios

## 0.1.0 — 2026-12-12

- `Client`: envía pedidos, pagos y mensajes firmados (protocolo versión 1), con reintentos ante 408, 429, 5xx o falta de respuesta, el mismo id de evento en cada intento y revisión de los datos antes de enviar.
- `Receiver`: verifica firma, hora y versión de lo que manda el ERP, descarta los repetidos y devuelve el código HTTP a responder.
- `Client::ping()`: prueba la conexión sin cambiar nada en el ERP.
- Transportes con curl o con los streams de PHP; se puede usar uno propio.
