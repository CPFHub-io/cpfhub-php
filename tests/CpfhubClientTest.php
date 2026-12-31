<?php

declare(strict_types=1);

namespace Cpfhub\Tests;

use Cpfhub\AuthenticationException;
use Cpfhub\BadRequestException;
use Cpfhub\ConnectionException;
use Cpfhub\CpfhubClient;
use Cpfhub\CpfhubException;
use Cpfhub\ForbiddenException;
use Cpfhub\NotFoundException;
use Cpfhub\RateLimitException;
use Cpfhub\ServerException;
use Cpfhub\TimeoutException;
use Cpfhub\UnprocessableEntityException;
use PHPUnit\Framework\TestCase;

/** Unit tests with a fake transport (plus one against a local PHP server). No calls to CPFHub, no credits. */
final class CpfhubClientTest extends TestCase
{
    private const PERSON = ['cpf' => '12345678909', 'name' => 'Fulano de Tal', 'nameUpper' => 'FULANO DE TAL', 'gender' => 'M', 'birthDate' => '15/06/1990', 'day' => 15, 'month' => 6, 'year' => 1990];

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    /** @param list<array<string, mixed>|\Throwable> $responses */
    private function client(array $responses, array $options = []): CpfhubClient
    {
        $this->calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body, float $timeout) use (&$responses): array {
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true), 'timeout' => $timeout];
            $r = array_shift($responses);
            if ($r instanceof \Throwable) {
                throw $r;
            }
            return ['status' => $r['status'] ?? 200, 'headers' => $r['headers'] ?? [], 'body' => isset($r['body']) ? json_encode($r['body']) : ''];
        };
        return new CpfhubClient('test-key', $options + ['transport' => $transport]);
    }

    private static function ok(array $data, int $status = 200): array
    {
        return ['status' => $status, 'body' => ['success' => true, 'data' => $data]];
    }

    public function testRequiresApiKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CpfhubClient('');
    }

    public function testLookup(): void
    {
        $p = $this->client([self::ok(self::PERSON)])->lookup('123.456.789-09');
        $call = $this->calls[0];
        self::assertSame('GET', $call['method']);
        self::assertSame('https://api.cpfhub.io/cpf/12345678909', $call['url']);
        self::assertSame('test-key', $call['headers']['x-api-key']);
        self::assertArrayNotHasKey('Authorization', $call['headers']);
        self::assertSame('cpfhub-php/' . CpfhubClient::VERSION, $call['headers']['User-Agent']);
        self::assertSame('Fulano de Tal', $p['name']);
        self::assertSame('15/06/1990', $p['birthDate']);
    }

    public function testLookupInvalidCpfNoRequest(): void
    {
        $c = $this->client([]);
        try {
            $c->lookup('123');
            self::fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertCount(0, $this->calls);
        }
    }

    /** @return iterable<array{int, array<string, mixed>, class-string, string}> */
    public static function errorCases(): iterable
    {
        yield [400, ['success' => false, 'data' => null, 'error' => ['message' => 'CPF inválido. Deve conter 11 dígitos.']], BadRequestException::class, 'CPF inválido. Deve conter 11 dígitos.'];
        yield [401, ['success' => false, 'error' => 'API Key inválida'], AuthenticationException::class, 'API Key inválida'];
        yield [403, ['success' => false, 'error' => 'Limite de créditos excedido'], ForbiddenException::class, 'Limite de créditos excedido'];
        yield [404, ['success' => false, 'data' => null, 'error' => ['message' => 'CPF não encontrado na base de dados']], NotFoundException::class, 'CPF não encontrado na base de dados'];
        yield [422, ['success' => false, 'data' => null, 'error' => ['message' => 'Dígito verificador incorreto.']], UnprocessableEntityException::class, 'Dígito verificador incorreto.'];
        yield [503, ['success' => false, 'error' => 'usage_unavailable', 'message' => 'Tente novamente.'], ServerException::class, 'Tente novamente.'];
    }

    /** @dataProvider errorCases */
    public function testErrorMapping(int $status, array $body, string $class, string $message): void
    {
        try {
            $this->client([['status' => $status, 'body' => $body]])->lookup('12345678909');
            self::fail('expected exception');
        } catch (CpfhubException $e) {
            self::assertInstanceOf($class, $e);
            self::assertSame($status, $e->getStatus());
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testRateLimitRetryAfterNoRetry(): void
    {
        $c = $this->client([['status' => 429, 'headers' => ['retry-after' => '12'], 'body' => ['success' => false, 'error' => ['message' => 'Limite']]], self::ok(self::PERSON)]);
        try {
            $c->lookup('12345678909');
            self::fail('expected exception');
        } catch (RateLimitException $e) {
            self::assertSame(12, $e->getRetryAfter());
        }
        self::assertCount(1, $this->calls);
    }

    public function testLookupRealtime(): void
    {
        $data = ['cpf' => '12345678909', 'name' => 'FULANO DE TAL', 'birthDate' => '15/06/1990', 'situation' => 'REGULAR', 'controlCode' => 'A1B2.C3D4.E5F6.7890'];
        $r = $this->client([self::ok($data)])->lookupRealtime('123.456.789-09', '15061990');
        $call = $this->calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api.cpfhub.io/cpf/realtime', $call['url']);
        self::assertSame(['cpf' => '12345678909', 'birthDate' => '15/06/1990'], $call['body']);
        self::assertSame('application/json', $call['headers']['Content-Type']);
        self::assertGreaterThanOrEqual(60.0, $call['timeout']);
        self::assertSame('REGULAR', $r['situation']);
        self::assertArrayHasKey('deathYear', $r);
        self::assertNull($r['deathYear']);
        self::assertArrayNotHasKey('validationUrl', $r);
    }

    public function testLookupRealtimeDateObjectAndDeathYear(): void
    {
        $r = $this->client([self::ok(['situation' => 'TITULAR FALECIDO', 'deathYear' => 2020])])
            ->lookupRealtime('12345678909', new \DateTimeImmutable('1950-01-02'));
        self::assertSame('02/01/1950', $this->calls[0]['body']['birthDate']);
        self::assertSame(2020, $r['deathYear']);
    }

    public function testRealtimeDefaultTimeout(): void
    {
        self::assertGreaterThanOrEqual(60.0, (new CpfhubClient('k'))->getRealtimeTimeout());
    }

    public function testLookupRealtimeInvalidBirthDateNoRequest(): void
    {
        $c = $this->client([]);
        try {
            $c->lookupRealtime('12345678909', '1990/06/15');
            self::fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertCount(0, $this->calls);
        }
    }

    public function testRealtimeErrorsNotRetried(): void
    {
        foreach ([422 => UnprocessableEntityException::class, 502 => ServerException::class, 503 => ServerException::class] as $status => $class) {
            $c = $this->client([['status' => $status, 'body' => ['success' => false, 'data' => null, 'error' => ['message' => 'x']]], self::ok([])]);
            try {
                $c->lookupRealtime('12345678909', '15/06/1990');
                self::fail('expected exception');
            } catch (CpfhubException $e) {
                self::assertInstanceOf($class, $e);
            }
            self::assertCount(1, $this->calls);
        }
    }

    public function testRealtimeTimeoutNotRetried(): void
    {
        $c = $this->client([new TimeoutException('timed out'), self::ok([])]);
        try {
            $c->lookupRealtime('12345678909', '15/06/1990');
            self::fail('expected exception');
        } catch (TimeoutException $e) {
            self::assertStringContainsString('do not retry', $e->getMessage());
        }
        self::assertCount(1, $this->calls);
    }

    public function testQuota(): void
    {
        $q = $this->client([self::ok(['plan' => 'Básico', 'remainingCredits' => 750, 'usedCredits' => 250.5, 'billingStatus' => 'active'])])->quota();
        self::assertSame('https://api.cpfhub.io/quota', $this->calls[0]['url']);
        self::assertSame(750, $q['remainingCredits']);
    }

    public function testBulk(): void
    {
        $c = $this->client([
            self::ok(['jobId' => 'job-1', 'status' => 'processing', 'totalRecords' => 2, 'invalid' => 0], 202),
            self::ok(['id' => 'job-1', 'status' => 'processing', 'cpfs' => []]),
            self::ok(['id' => 'job-1', 'status' => 'done', 'found' => 1, 'cpfs' => [['cpf' => '11144477735', 'found' => true, 'name' => 'Ana']]]),
        ]);
        $job = $c->bulkSubmit(['111.444.777-35', '52998224725'], 'x.csv');
        self::assertSame('job-1', $job['jobId']);
        self::assertSame(['cpfs' => ['111.444.777-35', '52998224725'], 'fileName' => 'x.csv'], $this->calls[0]['body']);
        $s = $c->bulkWait('job-1', 0.001);
        self::assertSame('done', $s['status']);
        self::assertSame('Ana', $s['cpfs'][0]['name']);
        self::assertSame('https://api.cpfhub.io/cpf/bulk/job-1', $this->calls[2]['url']);
    }

    public function testBulkLimits(): void
    {
        $c = $this->client([]);
        foreach ([[], array_fill(0, 10001, '12345678909')] as $cpfs) {
            try {
                $c->bulkSubmit($cpfs);
                self::fail('expected exception');
            } catch (\InvalidArgumentException $e) {
                self::assertCount(0, $this->calls);
            }
        }
    }

    public function testIsValidCpf(): void
    {
        self::assertTrue(CpfhubClient::isValidCpf('529.982.247-25'));
        self::assertFalse(CpfhubClient::isValidCpf('11111111111'));
        self::assertFalse(CpfhubClient::isValidCpf('52998224724'));
    }

    /** Exercises the real curl transport against a local `php -S` server. */
    public function testCurlTransportAgainstLocalServer(): void
    {
        $router = tempnam(sys_get_temp_dir(), 'cpfhub-router') . '.php';
        file_put_contents($router, <<<'PHP'
<?php
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/cpf/12345678909' && ($_SERVER['HTTP_X_API_KEY'] ?? '') === 'local-key') {
    echo json_encode(['success' => true, 'data' => ['cpf' => '12345678909', 'name' => 'Fulano de Tal']]);
    return;
}
http_response_code(429);
header('Retry-After: 7');
echo json_encode(['success' => false, 'data' => null, 'error' => ['message' => 'Limite']]);
PHP);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            $client = new CpfhubClient('local-key', ['base_url' => "http://127.0.0.1:{$port}"]);
            $deadline = microtime(true) + 5;
            while (true) {
                try {
                    $p = $client->lookup('12345678909');
                    break;
                } catch (ConnectionException $e) {
                    if (microtime(true) > $deadline) {
                        throw $e;
                    }
                    usleep(50000);
                }
            }
            self::assertSame('Fulano de Tal', $p['name']);
            try {
                (new CpfhubClient('other-key', ['base_url' => "http://127.0.0.1:{$port}"]))->lookup('12345678909');
                self::fail('expected exception');
            } catch (RateLimitException $e) {
                self::assertSame(7, $e->getRetryAfter());
            }
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($router);
        }
    }

    public function testRedirectIsAnError(): void
    {
        $this->expectException(CpfhubException::class);
        $this->client([['status' => 302, 'headers' => ['Location' => 'https://example.com']]])->lookup('12345678909');
    }
}
