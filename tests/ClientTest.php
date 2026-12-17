<?php

declare(strict_types=1);

use NvfErp\StoreSdk\Client;
use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\TransportException;
use NvfErp\StoreSdk\Exception\UnavailableException;
use NvfErp\StoreSdk\Protocol;
use NvfErp\StoreSdk\Signature;
use NvfErp\StoreSdk\Transport\ReadsResponse;
use NvfErp\StoreSdk\Transport\Transport;

const HOOK = 'https://erp.example.com/api/erp/public/v1/hooks/webstore/6fe36779-62fa-4976-9fcc-447f5c28ce23';
const SECRET = 'whsec_test';

/** Responde lo que se le pide, en orden; null es "sin respuesta". */
final class FakeTransport implements Transport
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    public array $calls = [];

    /** @param list<int|null> $answers */
    public function __construct(private array $answers = [])
    {
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds): int
    {
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        $answer = $this->answers === [] ? 200 : array_shift($this->answers);
        if ($answer === null) {
            throw new TransportException('sin red');
        }
        return $answer;
    }
}

function order(): array
{
    return [
        'id' => '1001', 'status' => 'received', 'payment' => 'pending', 'currency' => 'ARS', 'total' => '21.00',
        'updatedAt' => '2026-12-12T14:30:00Z', 'customer' => ['name' => 'Ana Pérez'],
        'lines' => [['id' => '123', 'sku' => 'YERBA-1KG', 'title' => 'Yerba mate 1 kg', 'qty' => '2', 'unitPrice' => '10.50']],
    ];
}

/** @return array{Client, FakeTransport, ArrayObject<int, int>} */
function client(array $answers = [], int $attempts = 3): array
{
    $t = new FakeTransport($answers);
    $slept = new ArrayObject();
    $now = 1_800_000_000;
    $c = new Client(HOOK, SECRET, $t, $attempts, 15, function (int $s) use ($slept, &$now): void {
        $slept[] = $s;
        $now += $s;
    }, function () use (&$now): int {
        return $now;
    });
    return [$c, $t, $slept];
}

function test_sends_a_signed_order(): void
{
    [$c, $t] = client();
    $id = $c->sendOrder(order());
    same(1, count($t->calls), 'un envío');
    $call = $t->calls[0];
    same(HOOK, $call['url'], 'a la dirección del canal');
    $h = $call['headers'];
    same($id, $h[Protocol::HEADER_EVENT], 'id de evento');
    same('1800000000', $h[Protocol::HEADER_TIMESTAMP], 'hora');
    same('1', $h[Protocol::HEADER_VERSION], 'versión');
    same('application/json', $h['Content-Type'], 'content-type');
    check(Signature::matches(SECRET, $h[Protocol::HEADER_TIMESTAMP], $call['body'], $h[Protocol::HEADER_SIGNATURE]), 'firma válida');
    $env = json_decode($call['body'], true);
    same('order', $env['type'], 'tipo');
    same('Ana Pérez', $env['data']['customer']['name'], 'UTF-8 sin escapar');
    same('10.50', $env['data']['lines'][0]['unitPrice'], 'montos como texto');
    // el mismo pedido otra vez: el mismo id (el ERP lo aplica una vez)
    [$c2] = client();
    same($id, $c2->sendOrder(order()), 'id estable');
    $changed = order();
    $changed['status'] = 'cancelled';
    check($id !== $c2->sendOrder($changed), 'un cambio es otro aviso');
}

function test_retries_with_the_same_event_id_and_a_fresh_signature(): void
{
    [$c, $t, $slept] = client([503, null, 200]);
    $c->sendPayment(['id' => 'pay_1', 'orderId' => '1001', 'status' => 'approved', 'amount' => '21.00']);
    same(3, count($t->calls), 'tres intentos');
    same([2, 4], $slept->getArrayCopy(), 'espera creciente');
    $ids = array_unique(array_map(fn ($x) => $x['headers'][Protocol::HEADER_EVENT], $t->calls));
    same(1, count($ids), 'mismo id en cada intento');
    $last = $t->calls[2];
    same('1800000006', $last['headers'][Protocol::HEADER_TIMESTAMP], 'hora del último intento');
    check(Signature::matches(SECRET, '1800000006', $last['body'], $last['headers'][Protocol::HEADER_SIGNATURE]), 'firmado de nuevo');
}

function test_408_and_429_are_retried(): void
{
    [$c, $t] = client([408, 429, 204]);
    $c->sendMessage(['conversationId' => 'conv-1', 'id' => 'm1', 'body' => 'Hola']);
    same(3, count($t->calls), 'reintenta 408 y 429; 204 es entregado');
}

function test_a_4xx_stops_at_once(): void
{
    [$c, $t] = client([401]);
    $e = throws(RejectedException::class, fn () => $c->sendOrder(order()), '401');
    same(401, $e->status, 'código');
    same(1, count($t->calls), 'sin reintentos');
}

function test_unavailable_after_the_last_attempt(): void
{
    [$c, $t] = client([500, null, 502]);
    $e = throws(UnavailableException::class, fn () => $c->sendOrder(order()), 'agotado');
    same(3, $e->attempts, 'intentos');
    same(502, $e->lastStatus, 'último código');
    // guardado y reenviado después, con el mismo id y el mismo cuerpo
    $body = Client::body('order', order());
    [$c2, $t2] = client();
    $c2->resend($e->eventId, $body);
    same($e->eventId, $t2->calls[0]['headers'][Protocol::HEADER_EVENT], 'reenvío con el mismo id');
    same($t->calls[0]['body'], $t2->calls[0]['body'], 'mismo cuerpo');
    // sin reintentos propios, para encolar afuera
    [$once, $t3] = client([503], 1);
    throws(UnavailableException::class, fn () => $once->sendOrder(order()), 'un intento');
    same(1, count($t3->calls), 'un solo envío');
}

function test_checks_the_data_before_sending(): void
{
    [$c, $t] = client();
    $bad = [
        'sin id' => array_diff_key(order(), ['id' => 1]),
        'id largo' => ['id' => str_repeat('x', 81)] + order(),
        'estado' => ['status' => 'canceled'] + order(),
        'cobro' => ['payment' => 'ok'] + order(),
        'moneda' => ['currency' => 'PESOS'] + order(),
        'total float' => ['total' => 21.0] + order(),
        'total texto' => ['total' => '21,00'] + order(),
        'líneas' => ['lines' => ['a' => []]] + order(),
    ];
    foreach ($bad as $what => $o) {
        throws(InvalidArgumentException::class, fn () => $c->sendOrder($o), $what);
    }
    throws(InvalidArgumentException::class, fn () => $c->sendPayment(['id' => 'p']), 'pago sin estado');
    // Pago Móvil: VES, el teléfono del pagador y la referencia del banco
    $pm = ['id' => 'pm', 'status' => 'approved', 'currency' => 'VES', 'amount' => '58.00'];
    throws(InvalidArgumentException::class, fn () => $c->sendPayment($pm + ['mobile' => '123456']), 'pago móvil no objeto');
    throws(InvalidArgumentException::class, fn () => $c->sendPayment(['currency' => 'USD'] + $pm + ['mobile' => ['phone' => '04141234567', 'reference' => '123456']]), 'pago móvil en USD');
    throws(InvalidArgumentException::class, fn () => $c->sendPayment($pm + ['mobile' => ['phone' => '0414', 'reference' => '123456']]), 'pago móvil sin teléfono');
    throws(InvalidArgumentException::class, fn () => $c->sendPayment($pm + ['mobile' => ['phone' => '04141234567', 'reference' => '12']]), 'pago móvil sin referencia');
    throws(InvalidArgumentException::class, fn () => $c->sendMessage(['conversationId' => 'c', 'id' => 'm', 'body' => ' ']), 'mensaje vacío');
    throws(InvalidArgumentException::class, fn () => $c->send('order', ['big' => str_repeat('x', 1_100_000)]), 'más de 1 MB');
    same(0, count($t->calls), 'nada salió');
    $ok = ['total' => 21] + order();
    $c->sendOrder($ok);
    same(1, count($t->calls), 'un entero está bien');
    $c->send('message', []);
    same('{"type":"message","data":{}}', $t->calls[1]['body'], 'data vacío como objeto');
    $c->sendPayment($pm + ['mobile' => ['phone' => '0414-123.45.67', 'reference' => '123456']]);
    same(3, count($t->calls), 'pago móvil válido enviado');
    same(['phone' => '0414-123.45.67', 'reference' => '123456'], json_decode($t->calls[2]['body'], true)['data']['mobile'], 'con su teléfono y referencia');
}

function test_ping(): void
{
    [$c, $t] = client([200, 503, 401]);
    same('erp', $c->ping(), 'sin cuerpo: el ERP');
    same('{"type":"ping","data":{}}', $t->calls[0]['body'], 'ping');
    throws(UnavailableException::class, fn () => $c->ping(), 'un solo intento');
    same(2, count($t->calls), 'sin reintentos');
    $e = throws(RejectedException::class, fn () => $c->ping(), '401');
    same(401, $e->status, 'secreto o reloj');
    check($t->calls[0]['headers']['X-NVF-Event-Id'] !== $t->calls[1]['headers']['X-NVF-Event-Id'], 'id nuevo cada vez');
}

function test_ping_mode(): void
{
    $t = new class () implements Transport, ReadsResponse {
        /** @var list<string> */
        public array $answers = ['{"mode":"sandbox"}', '', 'no es json'];
        private string $last = '';

        public function post(string $url, array $headers, string $body, int $timeoutSeconds): int
        {
            $this->last = array_shift($this->answers) ?? '';
            return 200;
        }

        public function lastResponseBody(): string
        {
            return $this->last;
        }
    };
    $c = new Client('https://erp.example/hook', SECRET, $t);
    same('sandbox', $c->ping(), 'el sandbox lo dice');
    same('erp', $c->ping(), 'el ERP responde vacío');
    same('erp', $c->ping(), 'cualquier otra cosa');
    [$old] = client([200]);
    same('erp', $old->ping(), 'transporte sin ReadsResponse');
}

function test_constructor_guards(): void
{
    throws(InvalidArgumentException::class, fn () => new Client('ftp://x', SECRET), 'esquema');
    throws(InvalidArgumentException::class, fn () => new Client('https:///sin-host', SECRET), 'host');
    throws(InvalidArgumentException::class, fn () => new Client(HOOK, ''), 'secreto');
    throws(InvalidArgumentException::class, fn () => new Client(HOOK, SECRET, null, 0), 'intentos');
}
