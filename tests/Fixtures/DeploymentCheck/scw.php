<?php

declare(strict_types=1);

// Stands in for the scw CLI: answers from the scenario file and records each call.

$state = (string) getenv('CHECK_STATE_DIR');
$arguments = array_slice($argv ?? [], 1);
file_put_contents($state.'/scw-calls', implode(' ', $arguments)."\n", \FILE_APPEND);
/** @var array{fails?: string, namespaces?: list<array<string, string>>, functions?: list<array<string, string>>, statuses?: list<string>} $scenario */
$scenario = json_decode((string) file_get_contents($state.'/scenario.json'), true);

if (isset($scenario['fails'])) {
    fwrite(\STDERR, $scenario['fails']);
    exit(1);
}
$command = implode(' ', array_slice($arguments, 0, 3));
if ('function namespace list' === $command) {
    echo json_encode($scenario['namespaces'] ?? []);
} elseif ('function function list' === $command) {
    echo json_encode($scenario['functions'] ?? []);
} elseif ('function function get' === $command) {
    $polls = (int) @file_get_contents($state.'/polls');
    file_put_contents($state.'/polls', (string) ($polls + 1));
    $statuses = $scenario['statuses'] ?? ['ready'];
    $function = array_values(array_filter($scenario['functions'] ?? [], static fn (array $f): bool => $f['id'] === $arguments[3]))[0];
    echo json_encode(['status' => $statuses[min($polls, count($statuses) - 1)]] + $function);
} else {
    fwrite(\STDERR, 'unexpected command: '.$command);
    exit(2);
}
