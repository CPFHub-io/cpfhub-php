<?php

declare(strict_types=1);

namespace Cpfhub;

/**
 * Official PHP client for the CPFHub.io API (https://api.cpfhub.io, header x-api-key).
 *
 * Results are the API "data" objects as associative arrays, with the API field names
 * (e.g. $person['birthDate']). Docs: https://www.cpfhub.io/documentacao
 */
final class CpfhubClient
{
    public const VERSION = '2.0.0';
    public const BASE_URL = 'https://api.cpfhub.io';
    /** Seconds. Simple lookup, bulk and quota. */
    public const DEFAULT_TIMEOUT = 30.0;
    /** Seconds. Real-time lookup (Receita Federal answers in about 1 s, but it can take longer). */
    public const DEFAULT_REALTIME_TIMEOUT = 60.0;
    public const MAX_BULK_CPFS = 10000;

    private string $apiKey;
    private string $baseUrl;
    private float $timeout;
    private float $realtimeTimeout;
    /** @var callable */
    private $transport;

    /**
     * @param array{base_url?: string, timeout?: float, realtime_timeout?: float, transport?: callable} $options
     *   transport (tests): fn(string $method, string $url, array $headers, ?string $body, float $timeout): array{status:int, headers:array, body:string}
     */
    public function __construct(string $apiKey, array $options = [])
    {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('API key is required. Get a free key at https://app.cpfhub.io');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($options['base_url'] ?? self::BASE_URL, '/');
        $this->timeout = (float) ($options['timeout'] ?? self::DEFAULT_TIMEOUT);
        $this->realtimeTimeout = (float) ($options['realtime_timeout'] ?? self::DEFAULT_REALTIME_TIMEOUT);
        $this->transport = $options['transport'] ?? [self::class, 'curlTransport'];
    }

    public function getRealtimeTimeout(): float
    {
        return $this->realtimeTimeout;
    }

    /**
     * Consulta Simples (GET /cpf/{cpf}): name, gender and birth date.
     * About 150 ms typical (not an SLA). 1 credit when found; NotFoundException (404) is free.
     *
     * @return array<string, mixed> cpf, name, nameUpper, gender, birthDate, day, month, year
     */
    public function lookup(string $cpf): array
    {
        return $this->request('GET', '/cpf/' . self::normalizeCpf($cpf), null, $this->timeout);
    }

    /**
     * Consulta em Tempo Real at Receita Federal (POST /cpf/realtime).
     * About 1 s typical (not an SLA); default timeout 60 s. 1.5 credits, only on HTTP 200.
     * Never retried automatically: the POST is not idempotent.
     *
     * 'deathYear' is always present: int or null. null is NOT proof of life.
     *
     * @param string|\DateTimeInterface $birthDate DD/MM/AAAA, DDMMAAAA, AAAA-MM-DD or a date object
     * @return array<string, mixed> cpf, name, birthDate, deathYear, situation and optional
     *   emissionDate, emissionTime, controlCode, validationUrl, validationHtmlUrl
     */
    public function lookupRealtime(string $cpf, $birthDate): array
    {
        $body = ['cpf' => self::normalizeCpf($cpf), 'birthDate' => self::normalizeBirthDate($birthDate)];
        $data = $this->request('POST', '/cpf/realtime', $body, $this->realtimeTimeout, true);
        if (!array_key_exists('deathYear', $data)) {
            $data['deathYear'] = null;
        }
        return $data;
    }

    /**
     * GET /quota: plan and credits. Free.
     *
     * @return array<string, mixed> plan, remainingCredits, usedCredits, billingStatus, userId, email
     */
    public function quota(): array
    {
        return $this->request('GET', '/quota', null, $this->timeout);
    }

    /**
     * POST /cpf/bulk: up to 10,000 CPFs (simple lookup; 1 credit per CPF found). Not idempotent.
     *
     * @param list<string> $cpfs
     * @return array<string, mixed> jobId, status, totalRecords, invalid
     */
    public function bulkSubmit(array $cpfs, ?string $fileName = null, ?string $format = null): array
    {
        if (count($cpfs) === 0) {
            throw new \InvalidArgumentException('cpfs must not be empty');
        }
        if (count($cpfs) > self::MAX_BULK_CPFS) {
            throw new \InvalidArgumentException('At most ' . self::MAX_BULK_CPFS . ' CPFs per bulk request');
        }
        $body = ['cpfs' => array_values(array_map('strval', $cpfs))];
        if ($fileName !== null) {
            $body['fileName'] = $fileName;
        }
        if ($format !== null) {
            $body['format'] = $format;
        }
        return $this->request('POST', '/cpf/bulk', $body, $this->timeout);
    }

    /**
     * GET /cpf/bulk/{jobId}: progress and results. Free.
     *
     * @return array<string, mixed>
     */
    public function bulkStatus(string $jobId): array
    {
        if ($jobId === '') {
            throw new \InvalidArgumentException('jobId is required');
        }
        return $this->request('GET', '/cpf/bulk/' . rawurlencode($jobId), null, $this->timeout);
    }

    /**
     * Polls bulkStatus until the job is done or failed.
     *
     * @return array<string, mixed>
     */
    public function bulkWait(string $jobId, float $interval = 2.0, float $maxWait = 600.0): array
    {
        $deadline = microtime(true) + $maxWait;
        while (true) {
            $status = $this->bulkStatus($jobId);
            if (in_array($status['status'] ?? null, ['done', 'failed'], true)) {
                return $status;
            }
            if (microtime(true) + $interval > $deadline) {
                throw new TimeoutException("Bulk job {$jobId} still processing after {$maxWait}s");
            }
            usleep((int) ($interval * 1000000));
        }
    }

    public static function normalizeCpf(string $cpf): string
    {
        $digits = preg_replace('/\D/', '', $cpf) ?? '';
        if (strlen($digits) !== 11) {
            throw new \InvalidArgumentException('Invalid CPF: it must have 11 digits');
        }
        return $digits;
    }

    /** @param string|\DateTimeInterface $value */
    public static function normalizeBirthDate($value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }
        $s = trim((string) $value);
        if (preg_match('#^(\d{2})/?(\d{2})/?(\d{4})$#', $s, $m)) {
            return "{$m[1]}/{$m[2]}/{$m[3]}";
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            return "{$m[3]}/{$m[2]}/{$m[1]}";
        }
        throw new \InvalidArgumentException('Invalid birth date: use DD/MM/AAAA');
    }

    /** Local check-digit validation (no API call, no credit). */
    public static function isValidCpf(string $cpf): bool
    {
        $d = preg_replace('/\D/', '', $cpf) ?? '';
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) {
            return false;
        }
        foreach ([9, 10] as $n) {
            $sum = 0;
            for ($i = 0; $i < $n; $i++) {
                $sum += (int) $d[$i] * ($n + 1 - $i);
            }
            $r = ($sum * 10) % 11;
            if (($r === 10 ? 0 : $r) !== (int) $d[$n]) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body, float $timeout, bool $realtime = false): array
    {
        $headers = [
            'x-api-key' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'cpfhub-php/' . self::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        try {
            $res = ($this->transport)($method, $this->baseUrl . $path, $headers, $payload, $timeout);
        } catch (TimeoutException $e) {
            if ($realtime) {
                throw new TimeoutException(
                    "Real-time lookup timed out after {$timeout}s. It may have completed and been billed: do not retry blindly (check quota() first).",
                    0,
                    null,
                    null,
                    $e
                );
            }
            throw $e;
        }

        $status = (int) $res['status'];
        $raw = (string) ($res['body'] ?? '');
        $json = null;
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $json = $raw;
            }
        }

        if ($status >= 400) {
            $retryAfter = null;
            $ra = self::header($res['headers'] ?? [], 'retry-after');
            if ($ra !== null && ctype_digit(trim($ra))) {
                $retryAfter = (int) trim($ra);
            }
            throw CpfhubException::fromStatus($status, self::errorMessage($json, $status), $retryAfter, $json);
        }

        if (is_array($json) && array_key_exists('data', $json) && is_array($json['data'])) {
            return $json['data'];
        }
        return is_array($json) ? $json : [];
    }

    /**
     * Reads both API error formats: {"error":{"message":"..."}} and {"error":"..."}.
     *
     * @param mixed $body
     */
    private static function errorMessage($body, int $status): string
    {
        if (is_array($body)) {
            $err = $body['error'] ?? null;
            if (is_array($err) && isset($err['message']) && is_string($err['message'])) {
                return $err['message'];
            }
            if (isset($body['message']) && is_string($body['message'])) {
                return $body['message'];
            }
            if (is_string($err)) {
                return $err;
            }
        }
        return "CPFHub API returned HTTP {$status}";
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === $name) {
                return is_array($v) ? (string) reset($v) : (string) $v;
            }
        }
        return null;
    }

    /**
     * Default transport (ext-curl). No automatic retries.
     *
     * @param array<string, string> $headers
     * @return array{status:int, headers:array<string, string>, body:string}
     */
    public static function curlTransport(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min($timeout, 10) * 1000),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($ch);
        if ($result === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new TimeoutException("Request timed out after {$timeout}s");
            }
            throw new ConnectionException("Could not reach CPFHub API: {$error}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result];
    }
}
