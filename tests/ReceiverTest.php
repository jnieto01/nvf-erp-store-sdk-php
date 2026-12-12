<?php

declare(strict_types=1);

use NvfErp\StoreSdk\Exception\InvalidNoticeException;
use NvfErp\StoreSdk\Idempotency\InMemoryStore;
use NvfErp\StoreSdk\Notice;
use NvfErp\StoreSdk\Receiver;
use NvfErp\StoreSdk\Signature;

const NOW = 1_800_000_000;

/** @return array{array<string, string>, string} */
function push(string $type = 'stock', array $data = ['externalId' => '123', 'sku' => 'YERBA-1KG', 'qty' => '5'], array $opts = []): array
{
    $body = json_encode(['type' => $type, 'data' => $data]);
    $ts = (string) ($opts['at'] ?? NOW);
    $headers = [
        'x-nvf-event-id' => $opts['id'] ?? 'ev-1',
        'X-NVF-Timestamp' => $ts,
        'X-Nvf-Signature' => Signature::sign($opts['secret'] ?? 'whsec_test', $ts, $body),
    ];
    if (isset($opts['version'])) {
        $headers['X-NVF-Version'] = $opts['version'];
    }
    return [$headers, $body];
}

function receiver(): Receiver
{
    return new Receiver('whsec_test', fn (): int => NOW + 30);
}

function test_verifies_what_the_erp_signed(): void
{
    [$h, $body] = push(opts: ['version' => '1']);
    $n = receiver()->verify($h, $body);
    same('stock', $n->type, 'tipo');
    same('5', $n->data['qty'], 'datos');
    same('ev-1', $n->eventId, 'id de evento');
    same(NOW, $n->timestamp, 'hora');
    [$h2, $body2] = push();
    same('stock', receiver()->verify($h2, $body2)->type, 'sin versión también vale');
}

function test_refuses_what_the_erp_did_not_sign(): void
{
    $cases = [
        InvalidNoticeException::SIGNATURE => push(opts: ['secret' => 'otro']),
        InvalidNoticeException::TIMESTAMP => push(opts: ['at' => NOW - 600]),
        InvalidNoticeException::VERSION => push(opts: ['version' => '2']),
    ];
    foreach ($cases as $reason => [$h, $body]) {
        $e = throws(InvalidNoticeException::class, fn () => receiver()->verify($h, $body), $reason);
        same($reason, $e->reason, 'motivo');
    }
    [$h, $body] = push();
    $e = throws(InvalidNoticeException::class, fn () => receiver()->verify($h, $body . ' '), 'cuerpo tocado');
    same(InvalidNoticeException::SIGNATURE, $e->reason, 'un byte más rompe la firma');
    // firmado pero sin sobre válido
    $ts = (string) NOW;
    foreach (['no json', '{"type":"stock"}', '{"type":"","data":{}}'] as $raw) {
        $hh = ['X-NVF-Event-Id' => 'e', 'X-NVF-Timestamp' => $ts, 'X-NVF-Signature' => Signature::sign('whsec_test', $ts, $raw)];
        $e = throws(InvalidNoticeException::class, fn () => receiver()->verify($hh, $raw), $raw);
        same(InvalidNoticeException::BODY, $e->reason, 'cuerpo');
    }
}

function test_handle_applies_once_and_answers_the_right_code(): void
{
    $store = new InMemoryStore();
    $applied = [];
    $apply = function (Notice $n) use (&$applied): void {
        $applied[] = $n->eventId;
    };
    [$h, $body] = push();
    same(200, receiver()->handle($apply, $store, $h, $body), 'aplicado');
    same(200, receiver()->handle($apply, $store, $h, $body), 'repetido: 200');
    same(['ev-1'], $applied, 'aplicado una sola vez');
    [$bad, $badBody] = push(opts: ['secret' => 'otro', 'id' => 'ev-2']);
    same(401, receiver()->handle($apply, $store, $bad, $badBody), 'falso');
    [$h3, $body3] = push(opts: ['id' => 'ev-3']);
    $boom = function (): void {
        throw new RuntimeException('la base no responde');
    };
    same(500, @receiver()->handle($boom, $store, $h3, $body3), 'falla al aplicar: 500');
    check(!$store->has('ev-3'), 'no queda como aplicado: el reintento del ERP lo aplica');
}

function test_headers_from_server(): void
{
    $server = ['HTTP_X_NVF_EVENT_ID' => 'e', 'HTTP_X_NVF_TIMESTAMP' => '1', 'HTTP_X_NVF_SIGNATURE' => 's', 'HTTP_X_NVF_VERSION' => '1', 'HTTP_HOST' => 'x'];
    same(['X-NVF-Event-Id' => 'e', 'X-NVF-Timestamp' => '1', 'X-NVF-Signature' => 's', 'X-NVF-Version' => '1'], Receiver::headersFromServer($server), 'encabezados');
}
