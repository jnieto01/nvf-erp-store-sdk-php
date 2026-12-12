<?php

declare(strict_types=1);

// Un ERP falso para los tests de transporte: php -S 127.0.0.1:<puerto> tests/fixtures/fake-erp.php
// Verifica cada aviso como el ERP, lo anota en FAKE_ERP_LOG y responde lo que pide ?answer=.
require __DIR__ . '/../bootstrap.php';

use NvfErp\StoreSdk\Receiver;

$body = (string) file_get_contents('php://input');
$receiver = new Receiver('whsec_test');
try {
    $notice = $receiver->verify(Receiver::headersFromServer($_SERVER), $body);
    $verified = true;
} catch (Throwable) {
    $notice = null;
    $verified = false;
}
file_put_contents((string) getenv('FAKE_ERP_LOG'), json_encode([
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'verified' => $verified,
    'type' => $notice?->type,
    'eventId' => $notice?->eventId,
    'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
]) . "\n", FILE_APPEND);
http_response_code($verified ? (int) ($_GET['answer'] ?? 200) : 401);
// ?mode=sandbox: responde como el sandbox de integraciones
if ($verified && ($_GET['mode'] ?? '') === 'sandbox') {
    header('Content-Type: application/json');
    echo '{"mode":"sandbox"}';
}
