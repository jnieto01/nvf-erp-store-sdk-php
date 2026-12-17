# NVF ERP · Store SDK para PHP

Conecta una tienda web propia con NVF ERP, por el canal «Tienda web propia»:

- **Tienda → ERP:** envía pedidos, pagos y mensajes, firmados con el secreto del canal y con reintentos.
- **ERP → tienda:** verifica y aplica lo que manda el ERP: ficha, stock y precio de lo publicado, cambios del pedido y respuestas del vendedor.

Requisitos: PHP 8.1 o superior y ninguna dependencia. Usa la extensión curl si está instalada y, si no, los streams de PHP.

El protocolo, con cada campo y su JSON de ejemplo, está en la guía para desarrolladores de la landing de NVF ERP: Integraciones › Tienda web propia (`/<país>/integrations/web-store`). Ahí también está el sandbox de integraciones, para probar sin tocar datos reales.

> Todo corre en el **servidor** de la tienda. El secreto del canal nunca va al navegador: se guarda en una variable de entorno o en la configuración privada del sitio.

## Instalación

La librería se entrega como `.zip` desde Descargas. Hay dos formas de instalarla.

**Con Composer**, declarando el .zip como repositorio `artifact`:

```json
{
    "repositories": [{ "type": "artifact", "url": "ruta/a/la/carpeta/del/zip" }],
    "require": { "nvf-erp/store-sdk": "^0.2" }
}
```

**Sin Composer**, descomprimiendo y cargando las clases con un autoload PSR-4 del namespace `NvfErp\StoreSdk\` → `src/`.

## Enviar al ERP

```php
use NvfErp\StoreSdk\Client;
use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\UnavailableException;

$nvf = new Client(getenv('NVF_WEBHOOK_URL'), getenv('NVF_WEBHOOK_SECRET'));

try {
    $nvf->sendOrder([
        'id' => '1001',                 // el id del pedido en la tienda: sus cambios repiten el mismo
        'status' => 'received',         // received, accepted, invoiced, shipped, delivered, cancelled, returned
        'payment' => 'pending',         // pending, paid, refunded
        'currency' => 'ARS',            // si falta, la moneda de la empresa
        'total' => '21.00',             // montos y cantidades como texto decimal con punto
        'updatedAt' => gmdate('c'),
        'customer' => ['name' => 'Ana Pérez', 'email' => 'ana@example.com'],
        'lines' => [
            // id: el «Id en el canal» de la publicación; si no está publicada, se une por sku
            ['id' => '123', 'sku' => 'YERBA-1KG', 'title' => 'Yerba mate 1 kg', 'qty' => '2', 'unitPrice' => '10.50'],
        ],
    ]);
    $nvf->sendPayment(['id' => 'pay_9f2c', 'orderId' => '1001', 'status' => 'approved', 'amount' => '21.00']);
    $nvf->sendMessage(['conversationId' => 'conv-77', 'id' => 'msg-501', 'body' => '¿Llega hoy?', 'orderId' => '1001']);
} catch (RejectedException $e) {
    // 4xx: el ERP no lo acepta (401 secreto o reloj, 404 canal). Reintentar no sirve.
} catch (UnavailableException $e) {
    // El ERP no respondió en ningún intento: guardar $e->eventId y Client::body(...) y
    // reenviarlo más tarde con $nvf->resend($eventId, $body). No frena la compra.
}
```

Cómo se comporta el envío:

- Cada envío reintenta hasta 3 veces ante 408, 429, 5xx o falta de respuesta, con 2 y 4 segundos de espera. En cada intento firma de nuevo con la hora actual y **repite el mismo id de evento**.
- Si no se pasa un id de evento, se calcula a partir del contenido. El mismo aviso enviado dos veces lleva el mismo id y el ERP lo aplica una sola vez. Un cambio del pedido (otro estado, otro `updatedAt`) es otro aviso.
- Antes de enviar se revisa lo que el ERP exige:
  - el `id`;
  - los estados;
  - la moneda;
  - que los montos sean números con punto (un `float` se rechaza: puede perder centavos);
  - un máximo de 500 líneas;
  - un tamaño máximo de 1 MB.
- `$nvf->ping()` prueba la conexión sin cambiar nada en el ERP: un 200 confirma la dirección, el secreto y el reloj del servidor. Devuelve `'sandbox'` si respondió el sandbox de integraciones o `'erp'` si respondió NVF ERP (`Protocol::MODE_SANDBOX` y `Protocol::MODE_ERP`). Un transporte propio informa el modo si además implementa `ReadsResponse`.
- Para encolar por fuera (una cola o un cron), usar `new Client(..., maxAttempts: 1)` y reintentar desde la cola con `resend()`.

## Pago Móvil (Venezuela)

Si el cliente paga con Pago Móvil desde la app de su banco, la tienda informa el teléfono desde el que pagó y la referencia. El ERP busca ese pago en el banco de la empresa (Mercantil conectado en Medios de pago) y recién entonces da el pedido por pagado. La tienda nunca pide ni envía la clave del cliente.

```php
$nvf->sendPayment([
    'id' => 'pm-1001',
    'orderId' => '1001',
    'status' => 'approved',
    'currency' => 'VES',
    'amount' => '580.00',
    'mobile' => ['phone' => '0414-123.45.67', 'reference' => '123456'], // entera o sus últimos dígitos
]);
```

- El pedido queda «pendiente» hasta que el banco confirma el pago. Si el banco no lo muestra en 30 minutos, en Ventas › Pagos aparece «Sin confirmar».
- Una referencia confirma un solo pago, en la tienda o en una caja. Si la misma referencia se repite para otro pedido, ese pedido no se da por pagado.
- Cuando el banco lo confirma, el ERP avisa a la tienda con un `order` que trae `'payment' => 'paid'`.

## Recibir del ERP

En el canal, «Dirección de la tienda para recibir cambios» = `https://<tu tienda>/nvf/push`.

```php
use NvfErp\StoreSdk\Notice;
use NvfErp\StoreSdk\Receiver;

// nvf/push.php
$receiver = new Receiver(getenv('NVF_WEBHOOK_SECRET'));
http_response_code($receiver->handle(function (Notice $n): void {
    match ($n->type) {
        'product' => guardarFicha($n->data),          // por sku; 'active' false: pasarlo a borrador
        'stock' => guardarStock($n->data['sku'], $n->data['qty']),
        'price' => guardarPrecio($n->data['sku'], $n->data['price'], $n->data['currency']),
        'order' => cambiarEstado($n->data['externalId'], $n->data['status']),
        'message' => agregarRespuesta($n->data['conversationExternalId'], $n->data['body']),
        default => null,                                // un tipo nuevo: se responde 200 sin aplicarlo
    };
}, $avisosAplicados));
```

`handle()` devuelve el código HTTP que hay que responder:

| Código | Cuándo | Qué hace el ERP |
|---|---|---|
| 200 | Aplicado, o ya se había aplicado (mismo id de evento) | Lo da por entregado |
| 401 | La firma, la hora (más de 5 minutos) o la versión no coinciden | No lo reintenta y lo marca fallido |
| 405 | No es un POST | — |
| 500 | `$apply` lanzó una excepción | Lo reintenta más tarde, con espera creciente |

`$avisosAplicados` implementa `IdempotencyStore`, con los métodos `has()` y `remember()`. En producción conviene una tabla con el id de evento como clave; alcanza con guardar los últimos 30 días. `InMemoryStore` sirve para pruebas.

Para verificar sin aplicar, en un framework con su propio request: `$receiver->verify($headers, $rawBody)` devuelve un `Notice` o lanza `InvalidNoticeException`. El cuerpo tiene que ser el original, tal como llegó.

## Probar en local

1. `make webstore-sim` en el workspace de NVF ERP levanta una tienda de prueba en `127.0.0.1:4818`.
2. La guía para desarrolladores trae el caso de firma que tiene que dar exactamente igual.
3. Para los tests de esta librería, que no necesitan PHP instalado:

```sh
make test   # corre tests/run.php con la imagen php:8.3-cli
make dist   # arma dist/nvf-erp-store-sdk-php-<versión>.zip y su SHA-256
```

## Licencia

MIT.
