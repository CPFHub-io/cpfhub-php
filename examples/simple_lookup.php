<?php

// Simple lookup (1 credit if the CPF is found) and quota (free).
// Run: CPFHUB_API_KEY=your_key php examples/simple_lookup.php 12345678909

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Cpfhub\CpfhubClient;
use Cpfhub\CpfhubException;
use Cpfhub\NotFoundException;

$client = new CpfhubClient((string) getenv('CPFHUB_API_KEY'));
$cpf = $argv[1] ?? '12345678909';

if (!CpfhubClient::isValidCpf($cpf)) {
    exit("Invalid CPF check digits (checked locally, no credit used)\n");
}

try {
    $person = $client->lookup($cpf);
    echo "{$person['name']} | {$person['gender']} | {$person['birthDate']}\n";

    $quota = $client->quota();
    echo "Plan {$quota['plan']}: {$quota['remainingCredits']} credits left\n";
} catch (NotFoundException $e) {
    echo "CPF not found (not billed)\n";
} catch (CpfhubException $e) {
    echo "Error {$e->getStatus()}: {$e->getMessage()}\n";
}
