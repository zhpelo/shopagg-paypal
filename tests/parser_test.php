<?php
declare(strict_types=1);

use Shopagg\PayPal\PayPalGateway;

// 1. Extract order number from custom_id, invoice_id, and purchase_units
assert(PayPalGateway::extractOrderNumber(['custom_id' => 'SO1001']) === 'SO1001');
assert(PayPalGateway::extractOrderNumber(['invoice_id' => 'SO1002']) === 'SO1002');
assert(PayPalGateway::extractOrderNumber([
    'purchase_units' => [['reference_id' => 'SO1003']],
]) === 'SO1003');

// 2. Extract capture ID from nested purchase_units.payments.captures
assert(PayPalGateway::extractCaptureId([
    'purchase_units' => [
        ['payments' => ['captures' => [['id' => 'CAP-998877']]]],
    ],
]) === 'CAP-998877');
assert(PayPalGateway::extractCaptureId([]) === null);

echo "PASS shopagg-paypal parser tests\n";
