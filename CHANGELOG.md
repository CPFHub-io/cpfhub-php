# Changelog

## 2.0.0 (2026-10-07)

Rewrite. 1.x did not work: `src/Cpfhub.php` returned fake data and never called the API, and the README showed a `CPFHub\Client` class that did not exist.

- New `Cpfhub\CpfhubClient` calling `https://api.cpfhub.io` with the `x-api-key` header.
- `lookup()` (`GET /cpf/{cpf}`), `lookupRealtime()` (`POST /cpf/realtime`, 60 s default timeout), `quota()`, `bulkSubmit()` / `bulkStatus()` / `bulkWait()` (up to 10,000 CPFs).
- Typed exceptions for 400, 401, 403, 404, 422, 429 (with `getRetryAfter()`), 5xx, timeout and network errors.
- No automatic retries (the real-time POST is not idempotent).
- Local helpers: `isValidCpf()`, `normalizeCpf()`, `normalizeBirthDate()`.
- PHP 8.1+, `ext-curl`, no runtime Composer dependencies. PHPUnit tests and GitHub Actions CI.
