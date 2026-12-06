<?php

declare(strict_types=1);

// Stands in for the scw CLI: answers from the scenario file and records each call.

$state = (string) getenv('CHECK_STATE_DIR');
$arguments = array_slice($argv ?? [], 1);
file_put_contents($state.'/scw-calls', implode(' ', $arguments)."\n", \FILE_APPEND);
/** @var array{fails?: string, failingCommand?: string, namespaces?: list<array<string, string>>, functions?: list<array<string, string>>, deployed?: array<string, string>, statuses?: list<string>} $scenario */
$scenario = json_decode((string) file_get_contents($state.'/scenario.json'), true);

$command = implode(' ', array_slice($arguments, 0, 3));
if (isset($scenario['fails']) && str_starts_with($command, $scenario['failingCommand'] ?? '')) {
    fwrite(\STDERR, $scenario['fails']);
    exit(1);
}
$known = [...isset($scenario['deployed']) ? [$scenario['deployed']] : [], ...$scenario['functions'] ?? []];
if ('function namespace list' === $command) {
    echo json_encode($scenario['namespaces'] ?? []);
} elseif ('function function list' === $command) {
    echo json_encode($scenario['functions'] ?? []);
} elseif ('function function get' === $command) {
    $polls = (int) @file_get_contents($state.'/polls');
    file_put_contents($state.'/polls', (string) ($polls + 1));
    $statuses = $scenario['statuses'] ?? ['ready'];
    $function = array_values(array_filter($known, static fn (array $f): bool => $f['id'] === $arguments[3]))[0];
    echo json_encode(['status' => $statuses[min($polls, count($statuses) - 1)]] + $function);
} elseif (str_starts_with($command, 'function deploy ')) {
    // Keeps the zip, which the caller deletes once deployed.
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, 'zip-file=')) {
            copy(substr($argument, 9), $state.'/deployed.zip');
        }
    }
    // As the real one, which writes its workflow on stdout before the JSON, even with "-o json".
    echo "#0 Running workflow\n\n#1 Creating or fetching namespace\n#1 DONE 19.7s\n\n#4 Deploying function\n#4 DONE 136.0s\n";
    echo json_encode($known[0]), "\n";
} elseif ('function function update' === $command) {
    $function = array_values(array_filter($known, static fn (array $f): bool => $f['id'] === $arguments[3]))[0];
    echo json_encode(['handler' => 'handler.handle', 'status' => 'pending'] + $function);
} else {
    fwrite(\STDERR, 'unexpected command: '.$command);
    exit(2);
}
