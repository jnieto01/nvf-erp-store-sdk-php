<?php

declare(strict_types=1);

use NvfErp\StoreSdk\Client;
use NvfErp\StoreSdk\Exception\RejectedException;
use NvfErp\StoreSdk\Exception\UnavailableException;
use NvfErp\StoreSdk\Transport\CurlTransport;
use NvfErp\StoreSdk\Transport\StreamTransport;

/** Levanta el ERP falso con el servidor de PHP y corre $fn con su dirección. */
function withFakeErp(callable $fn): void
{
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $log = tempnam(sys_get_temp_dir(), 'fake-erp');
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fixtures/fake-erp.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['FAKE_ERP_LOG' => $log],
    );
    try {
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(50_000);
        }
        $fn("http://127.0.0.1:$port/api/erp/public/v1/hooks/webstore/6fe36779-62fa-4976-9fcc-447f5c28ce23", function () use ($log): array {
            return array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($log)))));
        });
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        @unlink($log);
    }
}

function test_both_transports_reach_a_real_http_server(): void
{
    withFakeErp(function (string $url, callable $log): void {
        foreach ([new CurlTransport(), new StreamTransport()] as $i => $transport) {
            $name = $transport::class;
            $c = new Client($url, 'whsec_test', $transport, 3, 5, fn () => null);
            $id = $c->sendOrder(order());
            $hits = $log();
            $hit = $hits[count($hits) - 1];
            check($hit['verified'], "$name: el ERP falso verificó la firma");
            same('order', $hit['type'], "$name: tipo");
            same($id, $hit['eventId'], "$name: id de evento");
            check(str_starts_with($hit['userAgent'], 'nvf-erp-store-sdk-php/'), "$name: user agent");
            $e = throws(RejectedException::class, fn () => (new Client($url . '?answer=404', 'whsec_test', $transport, 3, 5, fn () => null))->sendOrder(order()), "$name: 404");
            same(404, $e->status, "$name: código");
            $before = count($log());
            $u = throws(UnavailableException::class, fn () => (new Client($url . '?answer=503', 'whsec_test', $transport, 2, 5, fn () => null))->sendOrder(order()), "$name: 503");
            same(503, $u->lastStatus, "$name: último código");
            same($before + 2, count($log()), "$name: dos intentos");
            $bad = throws(RejectedException::class, fn () => (new Client($url, 'otro', $transport, 3, 5, fn () => null))->sendOrder(order()), "$name: secreto equivocado");
            same(401, $bad->status, "$name: 401");
            same('erp', (new Client($url, 'whsec_test', $transport, 1, 5, fn () => null))->ping(), "$name: ping al ERP");
            same('sandbox', (new Client($url . '?mode=sandbox', 'whsec_test', $transport, 1, 5, fn () => null))->ping(), "$name: ping al sandbox");
        }
    });
}

function test_no_server_is_unavailable(): void
{
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $addr = (string) stream_socket_get_name($sock, false);
    fclose($sock); // nadie escucha ahí
    foreach ([new CurlTransport(), new StreamTransport()] as $transport) {
        $c = new Client("http://$addr/hook", 'whsec_test', $transport, 2, 2, fn () => null);
        $e = throws(UnavailableException::class, fn () => $c->sendOrder(order()), $transport::class);
        same(0, $e->lastStatus, 'sin respuesta');
    }
}
