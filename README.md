# CPFHub.io PHP SDK: Brazilian CPF lookup API

🇺🇸 English · [🇧🇷 Português](#-português)

[![Packagist Version](https://img.shields.io/packagist/v/cpfhub/cpfhub-php)](https://packagist.org/packages/cpfhub/cpfhub-php)
[![CI](https://github.com/CPFHub-io/cpfhub-php/actions/workflows/ci.yml/badge.svg)](https://github.com/CPFHub-io/cpfhub-php/actions)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

Official PHP client for [CPFHub.io](https://www.cpfhub.io), the Brazilian CPF lookup API:

- **Simple lookup** (`GET /cpf/{cpf}`): name, gender and birth date for a CPF. 1 credit per CPF found; not found is free.
- **Real-time Receita Federal check** (`POST /cpf/realtime`): situação cadastral (registration status), death year and official proof, straight from Receita Federal. 1.5 credits, only on success.
- **Bulk** (`POST /cpf/bulk`): up to 10,000 CPFs per job (simple lookup). **Quota** (`GET /quota`): credits and plan, free.

**10,000+ companies · 50M+ validations · Free plan: 50 credits/month, no credit card**

## Install

```bash
composer require cpfhub/cpfhub-php
```

> **Version 2.0.0, documented here, is not on Packagist yet.** The package is not available there yet. Until the release, [call the API over HTTP](https://www.cpfhub.io/en/documentation/getting-started).

PHP 8.1+ with `ext-curl`. No other runtime dependencies.

## Quick start

```php
<?php
require 'vendor/autoload.php';

use Cpfhub\CpfhubClient;

$client = new CpfhubClient(getenv('CPFHUB_API_KEY')); // free key: https://app.cpfhub.io

$person = $client->lookup('123.456.789-09'); // punctuation is fine
echo $person['name'];      // "Fulano de Tal"
echo $person['gender'];    // "M"
echo $person['birthDate']; // "15/06/1990"
```

Results are associative arrays with the API field names (`cpf`, `name`, `nameUpper`, `gender`, `birthDate`, `day`, `month`, `year`). `CpfhubClient::isValidCpf('123.456.789-09')` checks the digits locally, without a request or a credit.

## Real-time check at Receita Federal

```php
$result = $client->lookupRealtime('12345678909', '15/06/1990'); // also '15061990', '1990-06-15' or a DateTimeInterface

echo $result['situation']; // "REGULAR"
var_dump($result['deathYear']); // NULL or an int, e.g. 2020
echo $result['controlCode'] ?? ''; // proof control code, when Receita returns it
```

| `situation` | Meaning |
|---|---|
| `REGULAR` | In good standing (the only status with no pending issues) |
| `PENDENTE DE REGULARIZAÇÃO` | Missing tax return or registration update |
| `SUSPENSA` | Incorrect or incomplete registration |
| `CANCELADA` | Registration closed |
| `NULA` | Annulled |
| `TITULAR FALECIDO` | Death recorded |

- The death year is always present: an integer or null. Null is **not** proof of life.
- Proof fields (emission date and time, control code, `validationUrl`, `validationHtmlUrl`) are optional. `validationHtmlUrl` is a public link to personal data: keep it server-side.
- The SDK uses a 60 s timeout for this call and **never retries automatically**. `422` (e.g. birth date mismatch), `429`, `502` and `503` are not billed. Never retry a `422` with the same data. For `429`, `502` and `503`, wait the `Retry-After` seconds, or 2, 4 and 8 seconds, and stop after 3 attempts. After a timeout, don't retry blindly: the POST is not idempotent and may already have been billed. Check the quota first.

## Bulk

```php
$job = $client->bulkSubmit(['12345678909', '11144477735'], 'customers.csv');
$status = $client->bulkWait($job['jobId']); // polls GET /cpf/bulk/{jobId}

foreach ($status['cpfs'] as $row) {
    echo $row['cpf'], ' ', $row['found'] ? $row['name'] : 'not found', PHP_EOL;
}
```

`bulkStatus($jobId)` returns the job once, without waiting.

This SDK has no method for the real-time batch yet: call `POST /cpf/bulk/realtime` over HTTP.

## Errors

```php
use Cpfhub\CpfhubException;
use Cpfhub\NotFoundException;
use Cpfhub\RateLimitException;

try {
    $client->lookup('12345678909');
} catch (NotFoundException $e) {
    echo 'Not found (not billed)';
} catch (RateLimitException $e) {
    echo 'Retry in ' . $e->getRetryAfter() . 's';
} catch (CpfhubException $e) {
    echo $e->getStatus() . ': ' . $e->getMessage();
}
```

Every API error exposes the HTTP status, the API message (Portuguese) and, on `429`, the `Retry-After` seconds. Branch on the status, not the text.

| Status | Error | Meaning | Billed? |
|---|---|---|---|
| 400 | `BadRequestException` | Invalid CPF or birth date | No |
| 401 | `AuthenticationException` | Missing or invalid API key | No |
| 403 | `ForbiddenException` | Out of credits (plan without overage, e.g. Free) or account inactive | No |
| 404 | `NotFoundException` | CPF not found | No |
| 422 | `UnprocessableEntityException` | Wrong check digit; on real time, Receita refused (e.g. birth date mismatch) | No |
| 429 | `RateLimitException` | Rate limit: by default 30/min for simple CPF and CNPJ lookups combined, and 5/min for real time. Also too many pending batches, or the same CPF looked up over and over. Wait `getRetryAfter()` seconds; if it is over 60 seconds, stop and look for a loop | No |
| 5xx | `ServerException` | Temporary failure | 502 and 503: no. 500 on a POST: maybe, check the quota |
| — | `TimeoutException` / `ConnectionException` | Timeout / network error (`getStatus()` 0) | Maybe: check the quota, or whether the batch exists, before trying again |

All exceptions live in the `Cpfhub` namespace and extend `Cpfhub\CpfhubException` (`getStatus()`, `getMessage()`, `getRetryAfter()`, `getResponseBody()`).

Invalid input (a CPF without 11 digits, an unknown date format, an empty or oversized batch) throws `InvalidArgumentException` before any request.

Options: `new CpfhubClient($apiKey, ['timeout' => 30, 'realtime_timeout' => 60, 'base_url' => 'https://api.cpfhub.io'])`.

## Upgrading from 1.x

1.x never called the API: `src/Cpfhub.php` returned fake data, and the `CPFHub\Client` class shown in the old README did not exist. 2.0.0 is a new client (`Cpfhub\CpfhubClient`) with real calls, typed exceptions, real time, bulk and quota.

## Development

```bash
composer install
vendor/bin/phpunit
```

The tests use a fake transport and a local `php -S` server. They never call CPFHub and spend no credits.

## Pricing

Free: 50 credits/month, no card (SLA 95%). Pro: monthly credit tiers, e.g. R$ 149/month for 1,000 credits (SLA 99%). Enterprise: custom (SLA 99.9%). Simple lookup = 1 credit, real time = 1.5 credits. [cpfhub.io/precos](https://www.cpfhub.io/precos)

## Links

[Free API key](https://app.cpfhub.io) · [Docs](https://www.cpfhub.io/documentacao) · [Real-time docs](https://www.cpfhub.io/documentacao/referencia/cpf-tempo-real) · [OpenAPI](https://www.cpfhub.io/openapi.yaml) · [MCP server for AI agents](https://github.com/CPFHub-io/cpfhub-mcp) · [Status](https://app.cpfhub.io/status) · [Changelog](CHANGELOG.md) · suporte@cpfhub.io

This package covers CPF only. For CNPJ lookup and identity verification, use the [REST API](https://www.cpfhub.io/en/documentation/getting-started) with the same key.

## License

MIT

---

## 🇧🇷 Português

SDK oficial em PHP da [CPFHub.io](https://www.cpfhub.io), a API de consulta de CPF:

- **Consulta Simples:** nome, gênero e data de nascimento. 1 crédito por CPF encontrado.
- **Consulta em Tempo Real na Receita Federal:** situação cadastral, ano do óbito e comprovante. 1,5 crédito, só quando dá certo. Exige a data de nascimento.
- Também tem lote (até 10.000 CPFs) e saldo.

```php
$client = new Cpfhub\CpfhubClient(getenv('CPFHUB_API_KEY'));

$pessoa = $client->lookup('123.456.789-09');
echo $pessoa['name'];

$receita = $client->lookupRealtime('12345678909', '15/06/1990');
echo $receita['situation']; // "REGULAR"
```

O SDK não repete chamadas sozinho. Data de nascimento divergente (422), 429, 502 e 503 não são cobrados. Depois de um timeout, confira o saldo antes de tentar de novo: a consulta pode ter sido cobrada. Plano grátis com 50 créditos por mês, sem cartão: [app.cpfhub.io](https://app.cpfhub.io).

