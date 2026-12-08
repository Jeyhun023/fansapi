<?php

/*
 * Mock upstream for the local workload. It serves the same fixtures as the tests.
 *
 * busy-N     rate limited at first: HTTP 429 without Retry-After, or an empty
 *            HTTP 500 for every fifth profile. New format once the limit clears.
 * healthy-N  always valid: new format for even numbers, old format for odd ones.
 */

const CALLS = '/tmp/upstream-calls';
const LIMITED_UNTIL = '/tmp/upstream-limited-until';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/reset') {
    file_put_contents(LIMITED_UNTIL, (string) (microtime(true) + (float) $_GET['rate_limit_seconds']));
    file_put_contents(CALLS, '');

    return;
}

if ($path === '/calls') {
    echo json_encode(array_count_values(file(CALLS, FILE_IGNORE_NEW_LINES)), JSON_FORCE_OBJECT);

    return;
}

[$account, $number] = explode('-', basename($path));
$limited = $account === 'busy' && microtime(true) < (float) file_get_contents(LIMITED_UNTIL);

usleep($limited ? 500_000 : 100_000);

$status = match (true) {
    ! $limited => 200,
    $number % 5 === 0 => 500,
    default => 429,
};

file_put_contents(CALLS, "{$account} {$status}\n", FILE_APPEND | LOCK_EX);
http_response_code($status);

if ($status === 200) {
    header('Content-Type: application/json');
    readfile(__DIR__.'/Fixtures/'.($account === 'healthy' && $number % 2 ? 'old' : 'new').'-format.json');
}
