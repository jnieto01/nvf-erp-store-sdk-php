<?php

declare(strict_types=1);

use NvfErp\StoreSdk\EventId;
use NvfErp\StoreSdk\Signature;

// El caso de la guía para desarrolladores: erp-ms (TestSignGuideExample) y la landing
// comprueban el mismo. Si cambia, ninguna tienda instalada vuelve a entenderse con el ERP.
function test_signature_matches_the_guide_example(): void
{
    $sig = Signature::sign('whsec_ejemplo', '1800000000', '{"type":"order","data":{"id":"1001"}}');
    same('sha256=a74fac343ab64eac50d6627c81407a8befdd5816defb2031b04a3778bce161cb', $sig, 'firma del ejemplo');
    check(Signature::matches('whsec_ejemplo', '1800000000', '{"type":"order","data":{"id":"1001"}}', $sig), 'matches');
    check(!Signature::matches('otro', '1800000000', '{"type":"order","data":{"id":"1001"}}', $sig), 'otro secreto');
    check(!Signature::matches('whsec_ejemplo', '1800000001', '{"type":"order","data":{"id":"1001"}}', $sig), 'otra hora');
}

function test_event_ids(): void
{
    $a = EventId::of('order', '{"a":1}');
    same($a, EventId::of('order', '{"a":1}'), 'el mismo aviso da el mismo id');
    check($a !== EventId::of('order', '{"a":2}'), 'otro contenido, otro id');
    check($a !== EventId::of('payment', '{"a":1}'), 'otro tipo, otro id');
    check(strlen($a) <= 160 && str_starts_with($a, 'ev_'), 'formato');
    check(EventId::random() !== EventId::random(), 'al azar');
    throws(InvalidArgumentException::class, fn () => EventId::check("ev\r\nX-Evil: 1"), 'sin saltos de línea en el encabezado');
    throws(InvalidArgumentException::class, fn () => EventId::check(str_repeat('a', 161)), 'hasta 160');
    throws(InvalidArgumentException::class, fn () => EventId::check(''), 'no vacío');
}
