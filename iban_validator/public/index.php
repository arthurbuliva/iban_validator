<?php

    declare(strict_types=1);

    // ---------------------------------------------------------------------------
    // Validation + storage (shared with api.php) and the web page that posts.
    // ---------------------------------------------------------------------------

    // Country code => expected IBAN length. 
    // List obtained from https://www.iban.com/structure
    const IBAN_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AT' => 20, 'BE' => 16, 'BG' => 22, 'BH' => 22, 'CH' => 21,
        'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18,
        'FR' => 27, 'GB' => 22, 'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26,
        'IT' => 27, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'MT' => 31,
        'NL' => 18, 'NO' => 15, 'PL' => 28, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'SA' => 24,
        'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'TR' => 26,
    ];

    const IBAN_MESSAGES = [
        'EMPTY'           => 'The IBAN is required',
        'TOO_LONG'        => 'An IBAN has at most 34 characters',
        'INVALID_FORMAT'  => 'Use uppercase letters and digits only, no spaces, starting with a country code and two check digits',
        'UNKNOWN_COUNTRY' => 'This country code is not supported',
        'INVALID_LENGTH'  => 'The length is wrong for this country',
        'BAD_CHECKSUM'    => 'The IBAN checksum is invalid',
    ];

    /** Returns null when the IBAN is valid, otherwise a reason code. The input is used exactly as given. */
    function iban_error(string $iban): ?string
    {
        if ($iban === '') {
            return 'EMPTY';
        }
        if (strlen($iban) > 34) {
            return 'TOO_LONG';
        }
        // Two letters (country), two digits (check digits), then letters and digits.
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/', $iban)) {
            return 'INVALID_FORMAT';
        }
        $country = substr($iban, 0, 2);
        if (!isset(IBAN_LENGTHS[$country])) {
            return 'UNKNOWN_COUNTRY';
        }
        if (strlen($iban) !== IBAN_LENGTHS[$country]) {
            return 'INVALID_LENGTH';
        }

        // MOD-97: move the first four characters to the end, turn letters into numbers
        // (A=10 ... Z=35) and check that the remainder after dividing by 97 is 1.
        $moved = substr($iban, 4) . substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($moved) as $char) {
            $numeric .= ctype_digit($char) ? $char : (string) (ord($char) - 55);
        }
        $remainder = 0;
        foreach (str_split($numeric) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97; // digit by digit: no big numbers needed
        }

        return $remainder === 1 ? null : 'BAD_CHECKSUM';
    }

    function db(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $path = defined('IBAN_DB_PATH') ? IBAN_DB_PATH : __DIR__ . '/../data/payments.sqlite';
            $pdo = new PDO('sqlite:' . $path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            // The composite primary key lets the database itself reject duplicates.
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS payment_details (
                    contract_reference TEXT NOT NULL,
                    iban               TEXT NOT NULL,
                    contractor         TEXT NOT NULL,
                    created_at         TEXT NOT NULL,
                    PRIMARY KEY (contract_reference, iban)
                )'
            );
        }
        return $pdo;
    }

    /** Country code, asterisks, last four characters. The full IBAN is never shown. */
    function mask_iban(string $iban): string
    {
        return substr($iban, 0, 2) . str_repeat('*', strlen($iban) - 6) . substr($iban, -4);
    }

    /** Validates and stores one record. Returns [HTTP status, response body]. Used by the page and the API. */
    function register_payment(array $input): array
    {
        foreach (['contractReference', 'contractor', 'iban'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field]) || $input[$field] === '') {
                return [400, ['success' => false, 'reason' => 'MISSING_FIELD', 'message' => "The field '$field' is required"]];
            }
        }
        ['contractReference' => $ref, 'contractor' => $contractor, 'iban' => $iban] = $input;

        if (strlen($ref) > 100 || strlen($contractor) > 200) {
            return [400, ['success' => false, 'reason' => 'TOO_LONG', 'message' => 'Contract reference or contractor name is too long']];
        }

        $reason = iban_error($iban);
        if ($reason !== null) {
            return [400, ['success' => false, 'valid' => false, 'reason' => $reason, 'message' => IBAN_MESSAGES[$reason]]];
        }

        $createdAt = gmdate('c');
        
        try {
            db()->prepare(
                'INSERT INTO payment_details (contract_reference, iban, contractor, created_at)
                VALUES (?, ?, ?, ?)'
            )->execute([$ref, $iban, $contractor, $createdAt]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                return [409, ['success' => false, 'reason' => 'DUPLICATE', 'message' => 'Contract reference and IBAN already registered']];
            }
            throw $e;
        }

        return [201, [
            'success' => true,
            'valid'   => true,
            'message' => 'IBAN successfully validated and stored',
            'data'    => ['contractReference' => $ref, 'contractor' => $contractor, 'ibanMasked' => mask_iban($iban), 'createdAt' => $createdAt],
        ]];
    }

    /** All records, or only those of one contract reference. IBANs are masked. */
    function list_payments(?string $contractReference = null): array
    {
        if ($contractReference === null) {
            $rows = db()->query('SELECT * FROM payment_details ORDER BY created_at DESC')->fetchAll();
        } else {
            $stmt = db()->prepare('SELECT * FROM payment_details WHERE contract_reference = ? ORDER BY created_at DESC');
            $stmt->execute([$contractReference]);
            $rows = $stmt->fetchAll();
        }

        return array_map(static fn (array $r): array => [
            'contractReference' => $r['contract_reference'],
            'contractor'        => $r['contractor'],
            'ibanMasked'        => mask_iban($r['iban']),
            'createdAt'         => $r['created_at'],
        ], $rows);
    }

    // api.php and tests.php include this file for the functions only.
    if (defined('IBAN_LIB_ONLY')) {
        return;
    }

    // ---------------------------------------------------------------------------
    // Web page
    // ---------------------------------------------------------------------------

    function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); // escape everything we print
    }

    $message = null;
    $ok = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        [$status, $body] = register_payment($_POST);
        $ok = $status === 201;
        $message = match ($status) {
            201     => 'Valid IBAN: payment details registered.',
            409     => 'Duplicate: this contract reference and IBAN combination already exists.',
            default => 'Invalid: ' . $body['message'],
        };
    }
    $records = list_payments();
    $old = $ok ? [] : $_POST; // keep what the user typed when something went wrong
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>IBAN Validator &amp; Payment Details</title>
  <style>
    body { font-family: system-ui, sans-serif; margin: 0; background: #f6f7f9; color: #1d2733; }
    main { max-width: 760px; margin: 2rem auto; padding: 0 1rem; }
    form { display: grid; gap: .75rem; background: #fff; padding: 1rem; border: 1px solid #dde2e8; border-radius: 8px; }
    label { display: grid; gap: .25rem; font-weight: 600; }
    input { padding: .5rem; border: 1px solid #b9c2cc; border-radius: 4px; font: inherit; }
    button { padding: .6rem; border: 0; border-radius: 4px; background: #1f5fbf; color: #fff; font: inherit; cursor: pointer; }
    .ok { color: #1a7f37; } .error { color: #b42318; }
    table { width: 100%; border-collapse: collapse; background: #fff; }
    th, td { text-align: left; padding: .5rem; border-bottom: 1px solid #e5e9ee; }
  </style>
</head>
<body>
<main>
  <h1>IBAN Validator &amp; Payment Details</h1>

  <form method="post">
    <label>Contract reference
      <input name="contractReference" required maxlength="100" placeholder="CNT-2026-001" value="<?= h($old['contractReference'] ?? '') ?>">
    </label>
    <label>Contractor name
      <input name="contractor" required maxlength="200" placeholder="Example Offshore Services BV" value="<?= h($old['contractor'] ?? '') ?>">
    </label>
    <label>IBAN
      <input name="iban" required maxlength="34" placeholder="NL91ABNA0417164300" autocomplete="off" value="<?= h($old['iban'] ?? '') ?>">
    </label>
    <button type="submit">Validate and register</button>
    <?php if ($message !== null): ?>
      <p class="<?= $ok ? 'ok' : 'error' ?>" role="status"><?= h($message) ?></p>
    <?php endif; ?>
  </form>

  <h2>Registered payment details</h2>
  <table>
    <thead><tr><th>Contract reference</th><th>Contractor</th><th>IBAN</th><th>Registered</th></tr></thead>
    <tbody>
    <?php foreach ($records as $r): ?>
      <tr>
        <td><?= h($r['contractReference']) ?></td>
        <td><?= h($r['contractor']) ?></td>
        <td><?= h($r['ibanMasked']) ?></td>
        <td><?= h($r['createdAt']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</main>
</body>
</html>
