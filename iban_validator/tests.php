<?php

declare(strict_types=1);

// Plain PHP tests, no dependencies. Run with: php tests.php
define('IBAN_LIB_ONLY', true);
define('IBAN_DB_PATH', ':memory:'); // throwaway database
require __DIR__ . '/public/index.php';

$failed = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failed;
    $pass = $actual === $expected;
    $failed += $pass ? 0 : 1;
    echo ($pass ? 'PASS ' : 'FAIL ') . $name . ($pass ? '' : ' (got ' . var_export($actual, true) . ')') . "\n";
}

// Official example IBANs: must be valid.
foreach ([
    'NL91ABNA0417164300', 'GB82WEST12345698765432', 'DE89370400440532013000',
    'FR1420041010050500013M02606', 'BE68539007547034', 'ES9121000418450200051332',
    'IT60X0542811101000000123456', 'CH9300762011623852957', 'NO9386011117947',
    'MT84MALT011000012345MTLCAST001S',
] as $iban) {
    check("valid $iban", iban_error($iban), null);
}

// Invalid input => expected reason code.
foreach ([
    ''                        => 'EMPTY',
    str_repeat('1', 35)       => 'TOO_LONG',
    'NL91 ABNA 0417 1643 00'  => 'INVALID_FORMAT',
    'nl91abna0417164300'      => 'INVALID_FORMAT',
    'NLAAABNA0417164300'      => 'INVALID_FORMAT',
    'XX91ABNA0417164300'      => 'UNKNOWN_COUNTRY',
    'NL91ABNA041716430'       => 'INVALID_LENGTH',
    'NL92ABNA0417164300'      => 'BAD_CHECKSUM',
    'NL91ABNA0417164301'      => 'BAD_CHECKSUM',
    'NL91ABNA0417164030'      => 'BAD_CHECKSUM',
] as $iban => $reason) {
    check("invalid '$iban' => $reason", iban_error((string) $iban), $reason);
}

// Registration rules.
$payload = ['contractReference' => 'CNT-1', 'contractor' => 'Example BV', 'iban' => 'NL91ABNA0417164300'];
[$status, $body] = register_payment($payload);
check('register valid => 201', $status, 201);
check('response masks the IBAN', $body['data']['ibanMasked'], 'NL************4300');
check('full IBAN never in response', str_contains(json_encode($body), 'NL91ABNA0417164300'), false);
check('same contract + IBAN => 409', register_payment($payload)[0], 409);
check('same IBAN, other contract => 201', register_payment(['contractReference' => 'CNT-2'] + $payload)[0], 201);
check('bad checksum => 400', register_payment(['iban' => 'NL92ABNA0417164300'] + $payload)[0], 400);
check('missing field => 400', register_payment(['contractReference' => 'CNT-3', 'iban' => 'NL91ABNA0417164300'])[0], 400);
check('list returns both records', count(list_payments()), 2);
check('list by contract', count(list_payments('CNT-1')), 1);

echo $failed === 0 ? "\nAll tests passed\n" : "\n$failed test(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
