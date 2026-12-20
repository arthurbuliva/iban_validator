# IBAN Validator

A lightweight PHP application for capturing, validating and storing contractor bank details associated with business contracts.

Built with PHP, SQLite, HTML and vanilla JavaScript.

## Table of contents

1. [Use case](#1-use-case)
2. [Application interface](#2-application-interface)
3. [API](#3-api)
4. [Technical implementation](#4-technical-implementation)
5. [Running locally](#5-running-locally)
6. [Testing](#6-testing)
7. [Design decisions](#7-design-decisions)
8. [Scalability and extensibility](#8-scalability-and-extensibility)
9. [Use of AI](#9-use-of-ai)
10. [Future improvements](#10-future-improvements)

## 1. Use case

When a company enters into a contract with a supplier or contractor, payment details must be registered before payments can be processed. Incorrect or malformed IBANs lead to failed transactions, administrative overhead and payment delays.

This application provides a simple web interface and a REST API to capture, validate and store IBANs associated with contract payment details.

### Workflow

1. Enter the contractor information and contract reference.
2. Enter the contractor's IBAN.
3. The IBAN is validated for permitted characters, country-specific length and the MOD-97 checksum.
4. Valid payment details are stored in an SQLite database.
5. Registered payment details can be retrieved through the application or the API.

> **Scope:** the application verifies the *structural* validity of an IBAN. It does not verify that the bank account exists or that it belongs to the named contractor.

## 2. Application interface

A simple HTML interface for registering and viewing contract payment details.

### Payment details form

| Field | Description |
|---|---|
| Contract reference | Contract identifier |
| Contractor name | Name of the supplier or contractor |
| IBAN | Bank account number to validate |

### Validation feedback

| Outcome | Feedback |
|---|---|
| Valid IBAN | Confirmation that format, length and checksum are correct |
| Invalid IBAN | Explanation of the validation failure |
| Duplicate record | Notification that this contract reference and IBAN combination already exists |

> **Duplicates are open for discussion.** Two different companies may legitimately share a bank account, so an IBAN alone is *not* treated as a duplicate. A record is a duplicate only when the same **contract reference and IBAN combination** is already registered.

### Payment details overview

Registered records are listed in an overview. IBANs are masked, showing only the country code and the final four characters:

```text
NL************4300
```

## 3. API

The API uses JSON for requests and responses.

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api.php/ibans` | Validate and register an IBAN |
| `GET` | `/api.php/ibans` | List registered payment records |
| `GET` | `/api.php/ibans/{contractReference}` | List the records for one contract reference |

### Register payment details

`POST /api.php/ibans`

```json
{
  "contractReference": "CNT-2026-001",
  "contractor": "Example Offshore Services BV",
  "iban": "NL91ABNA0417164300"
}
```

Successful response (`201 Created`):

```json
{
  "success": true,
  "valid": true,
  "message": "IBAN successfully validated and stored",
  "data": {
    "contractReference": "CNT-2026-001",
    "contractor": "Example Offshore Services BV",
    "ibanMasked": "NL************4300"
  }
}
```

Invalid IBAN response (`400 Bad Request`):

```json
{
  "success": false,
  "valid": false,
  "reason": "BAD_CHECKSUM",
  "message": "The IBAN checksum is invalid"
}
```

Example call:

```bash
curl -X POST http://localhost:8000/api.php/ibans \
  -H "Content-Type: application/json" \
  -d '{"contractReference":"CNT-2026-001","contractor":"Example Offshore Services BV","iban":"NL91ABNA0417164300"}'
```

### Retrieve records

- `GET /api.php/ibans` returns all registered records.
- `GET /api.php/ibans/CNT-2026-001` returns the records for that contract reference.

Responses always contain the masked IBAN. The full IBAN is never returned.

### HTTP status codes

| Status | Meaning |
|---|---|
| `200` | Request successful |
| `201` | Payment details registered |
| `400` | Malformed JSON, missing field, or invalid IBAN |
| `404` | No records found for the contract reference |
| `409` | Contract reference and IBAN combination already registered |
| `500` | Internal server error |

## 4. Technical implementation

### Technology stack

| Component | Purpose |
|---|---|
| PHP 8+ | Application logic and API |
| SQLite | Local, self-contained storage |
| PDO | Database access with prepared statements |
| HTML/CSS | User interface |
| Vanilla JavaScript | Asynchronous calls to the API |
| PHPUnit | Automated tests |

### IBAN validation

The IBAN is validated exactly as submitted:

1. Permitted characters (letters and digits only).
2. Country code is known and the length matches the country's expected IBAN length.
3. MOD-97 checksum: the IBAN is valid when the resulting remainder equals `1`.

Validation is implemented in a reusable `IbanValidator` class that has no knowledge of HTTP or the database. It returns a result with a reason code (for example `INVALID_CHARACTERS`, `UNKNOWN_COUNTRY`, `INVALID_LENGTH`, `BAD_CHECKSUM`). Input length is capped to protect against oversized requests.

### Database

```sql
CREATE TABLE payment_details (
    contract_reference TEXT NOT NULL,
    iban               TEXT NOT NULL,
    contractor         TEXT NOT NULL,
    created_at         TEXT NOT NULL,
    PRIMARY KEY (contract_reference, iban)
);
```

The composite primary key `(contract_reference, iban)` enforces duplicate protection in the database itself, not only in application code.

> IBANs are sensitive financial information. They are stored as plain text in this showcase, and masking applies only to what is displayed or returned. A production implementation would add encryption at rest and in transit, access controls and secure handling of backups. IBANs should also not be written to logs.

## 5. Running locally

Requirements:

- PHP 8 or later
- PDO SQLite extension enabled
- [Composer](https://getcomposer.org/) (only needed to run the tests)

Start the application with PHP's built-in development server:

```bash
php -S localhost:8000 -t public
```

Then open:

- Web interface: <http://localhost:8000>
- API: <http://localhost:8000/api.php/ibans>

## 6. Testing

Unit tests cover the validator, the core of the application, using PHPUnit with a data provider table.

```bash
composer install
vendor/bin/phpunit
```

Cases covered:

- Valid IBANs for several countries
- Wrong checksum
- Wrong length for a known country
- Unknown country code
- Invalid characters, spaces and lowercase input
- Empty and oversized input

Why this scope: the validator is pure business logic with many edge cases, so it gives the most value per test. API and integration tests are listed under [future improvements](#10-future-improvements).

## 7. Design decisions

- **Minimal stack.** PHP without a framework keeps the application small and easy to understand.
- **SQLite.** No separate database server is needed, so the project runs with one command.
- **Reusable validator.** The `IbanValidator` class separates business logic from the interface and the API, so both use the same code path.
- **No normalisation (KISS).** The IBAN is validated and stored exactly as submitted. The client is responsible for sending a clean value. This keeps the behaviour predictable and the key unambiguous.
- **Composite primary key.** Two companies can share a bank account, so uniqueness is defined as contract reference plus IBAN.
- **Structure only.** The application does not call external services, so it works offline and has no third-party dependencies.
- **Prepared statements.** All queries use PDO prepared statements to prevent SQL injection. All output is escaped.

## 8. Scalability and extensibility

This project is a starting point. IBAN validation is the first instance of a general problem: validating bank account details for any scheme in any country.

- **Country registry as data.** Country codes and IBAN lengths are kept in a data file rather than in code, so adding an IBAN country does not require changing the validator logic.
- **Pluggable validators.** Validation sits behind a small interface (for example `AccountValidator` with `supports()` and `validate()`). The IBAN validator is the first implementation. Other schemes, such as US routing and account numbers or UK sort codes, can be added without touching the core or the API.
- **Stateless application.** The validator holds no state, so it scales horizontally.
- **Storage.** SQLite can be swapped for PostgreSQL through PDO with minimal changes.

## 9. Use of AI

AI tools were used for marking up the README structure for auto display on GitHub.

Deliberately done without AI is the validation logic, the database design and the code.

## 10. Future improvements

- Additional countries and non-IBAN account schemes through the pluggable validator interface.
- Account ownership and existence verification through an external service, for example a micro-transaction.
- Authentication, authorisation and rate limiting for API consumers.
- Encryption of stored IBANs. The primary key would then need a hash of the IBAN instead of the plain value.
- Audit logging for changes to payment details.
- API and integration tests.
- An OpenAPI specification for the API contract.
- Updating and deleting payment records.