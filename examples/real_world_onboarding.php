<?php

// Onboarding check: real-time Receita Federal lookup (1.5 credits, only on success).
// Run: CPFHUB_API_KEY=your_key php examples/real_world_onboarding.php 12345678909 15/06/1990

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Cpfhub\CpfhubClient;
use Cpfhub\CpfhubException;
use Cpfhub\RateLimitException;
use Cpfhub\TimeoutException;
use Cpfhub\UnprocessableEntityException;

$client = new CpfhubClient((string) getenv('CPFHUB_API_KEY'));
$cpf = $argv[1] ?? '12345678909';
$birthDate = $argv[2] ?? '15/06/1990';

try {
    $result = $client->lookupRealtime($cpf, $birthDate);
} catch (UnprocessableEntityException $e) {
    exit("Rejected by Receita Federal (not billed): {$e->getMessage()}\n");
} catch (RateLimitException $e) {
    exit("Rate limited (not billed). Retry in {$e->getRetryAfter()}s\n");
} catch (TimeoutException $e) {
    // The POST may have gone through and been billed: check quota() before trying again.
    exit("Timed out: {$e->getMessage()}\n");
} catch (CpfhubException $e) {
    exit("Error {$e->getStatus()}: {$e->getMessage()}\n");
}

echo "{$result['name']}: {$result['situation']}\n";

if ($result['situation'] !== 'REGULAR') {
    echo "Send to manual review\n";
} elseif ($result['deathYear'] !== null) {
    echo "Death recorded in {$result['deathYear']}: block\n";
} else {
    // deathYear === null is not proof of life, only "no death recorded".
    echo "Approved\n";
}

if (isset($result['controlCode'])) {
    echo "Proof control code: {$result['controlCode']}\n";
}
