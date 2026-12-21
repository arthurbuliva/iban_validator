# IBAN Validator & Payment Details Manager

A small PHP application for capturing, validating and storing contractor bank details linked to business contracts.

Plain PHP 8 and SQLite. No framework, no Composer, no dependencies.

## 1. Use case

When a company contracts a supplier, payment details must be registered before payments can be processed. A malformed IBAN causes failed transactions, administrative work and payment delays.

This application checks an IBAN when it is entered, stores valid details against a contract reference, and offers both a web page and a REST API.

> **Scope:** the application verifies the *structure* of an IBAN. It does not verify that the account exists or that it belongs to the named contractor.

## 2. Project structure

```text
public/
  index.php   Validation, storage and the web page that posts the form
  api.php     REST API endpoints (reuses the functions in index.php)
tests.php     Plain PHP tests, run with: php tests.php
data/         SQLite database, created on first use (outside the web root)
```

`index.php` holds the logic (`iban_error`, `register_payment`, `list_payments`). `api.php` includes it, so the web page and the API follow exactly the same code path.

## 3. Running locally

Requirements: PHP 8.1 or later with the PDO SQLite extension.

```bash
php -S localhost:8000 -t public
```

- Web page: <http://localhost:8000>
- API: <http://localhost:8000/api.php/ibans>

Run the tests:

```bash
php tests.php
```

## 4. Web page

The page has a form with contract reference, contractor name and IBAN. After submitting, it shows:

| Outcome | Feedback |
|---|---|
| Valid IBAN | Confirmation that the details were registered |
| Invalid IBAN | The reason the IBAN was rejected |
| Duplicate | This contract reference and IBAN combination already exists |

Registered records are listed below the form. IBANs are masked (country code and last four characters):

```text
NL************4300
```

## 5. API

JSON requests and responses.

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api.php/ibans` | Validate and register an IBAN |
| `GET` | `/api.php/ibans` | List registered records |
| `GET` | `/api.php/ibans/{contractReference}` | List the records of one contract reference |

### Register payment details

```bash
curl -X POST http://localhost:8000/api.php/ibans \
  -H "Content-Type: application/json" \
  -d '{"contractReference":"CNT-2026-001","contractor":"Example Offshore Services BV","iban":"NL91ABNA0417164300"}'
```

Response (`201 Created`):

```json
{
  "success": true,
  "valid": true,
  "message": "IBAN successfully validated and stored",
  "data": {
    "contractReference": "CNT-2026-001",
    "contractor": "Example Offshore Services BV",
    "ibanMasked": "NL************4300",
    "createdAt": "2026-12-20T20:20:54+00:00"
  }
}
```

Invalid IBAN (`400 Bad Request`):

```json
{
  "success": false,
  "valid": false,
  "reason": "BAD_CHECKSUM",
  "message": "The IBAN checksum is invalid"
}
```

Responses only ever contain the masked IBAN.

### Status codes

| Status | Meaning |
|---|---|
| `200` | Request successful |
| `201` | Payment details registered |
| `400` | Malformed JSON, missing field, or invalid IBAN |
| `404` | Unknown endpoint, or no records for the contract reference |
| `405` | HTTP method not allowed on this endpoint |
| `409` | Contract reference and IBAN combination already registered |
| `500` | Internal server error |

## 6. How validation works

The IBAN is validated exactly as submitted:

1. **Format:** uppercase letters and digits only, starting with a two-letter country code and two check digits. Maximum 34 characters.
2. **Country and length:** the country code must be known and the length must match that country's IBAN length.
3. **MOD-97 checksum:** move the first four characters to the end, turn letters into numbers (A=10 to Z=35) and check that the remainder after dividing by 97 is 1.

Reason codes: `EMPTY`, `TOO_LONG`, `INVALID_FORMAT`, `UNKNOWN_COUNTRY`, `INVALID_LENGTH`, `BAD_CHECKSUM`.

## 7. Storage

```sql
CREATE TABLE payment_details (
    contract_reference TEXT NOT NULL,
    iban               TEXT NOT NULL,
    contractor         TEXT NOT NULL,
    created_at         TEXT NOT NULL,
    PRIMARY KEY (contract_reference, iban)
);
```

The composite primary key `(contract_reference, iban)` makes the database itself enforce duplicates.

> IBANs are sensitive. In this showcase they are stored as plain text and masked only when displayed or returned. A production system would add encryption at rest and in transit, access control and secure backups, and would keep IBANs out of logs.

## 8. Design decisions

- **Minimal stack.** Two PHP files and SQLite: nothing to install, easy to read and explain.
- **One code path.** The web page and the API call the same functions, so the rules cannot drift apart.
- **No normalisation (KISS).** The IBAN is validated and stored exactly as submitted. Spaces or lowercase letters are rejected with a clear message, which keeps behaviour predictable and the primary key unambiguous.
- **Duplicates.** Two companies can share a bank account, so an IBAN alone is not a duplicate. Only the same contract reference and IBAN combination is.
- **Structure only.** No external calls, so the application works offline.
- **Safe handling.** Prepared SQL statements, escaped HTML output, input length limits, masked IBANs, and database outside the web root.

## 9. Scalability and extensibility

This is a starting point. IBAN validation is the first case of a general problem: validating bank account details for any country and scheme.

- **More countries:** the supported IBAN lengths are one array in `index.php`. Adding a country is one line.
- **Other account schemes** (US routing numbers, UK sort codes): add one validation function per scheme next to `iban_error` and choose it by scheme in `register_payment`. The web page and the API need no structural change.
- **Larger deployments:** the validation is stateless and SQLite can be swapped for PostgreSQL through PDO.

## 10. Use of AI

AI tools were used for: *[describe, for example reviewing edge cases and drafting this README]*.

Deliberately done without AI: *[describe, for example the validation logic and the database design]*.

All code in this repository can be explained by its author.

## 11. Future improvements

- Further countries and non-IBAN schemes.
- Account ownership and existence verification through an external service, for example a micro-transaction.
- Authentication, authorisation and rate limiting for API consumers.
- Encryption of stored IBANs (the primary key would then need a hash of the IBAN).
- Audit logging for changes to payment details.
- An OpenAPI specification for the API.
- Updating and deleting records.
