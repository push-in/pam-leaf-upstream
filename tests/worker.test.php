<?php

/**
 * Runs tests/fixtures/worker-runtime.php in its own PHP process: LEAF_WORKER is
 * a constant read once from the environment, so each case needs a fresh process.
 */
function runWorkerFixture(array $environment, string $fixture = 'worker-runtime.php'): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/fixtures/' . $fixture],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), $environment)
    );

    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, $errors);

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

test('LEAF_WORKER=1 in the environment starts worker mode without FrankenPHP', function () {
    $result = runWorkerFixture(['LEAF_WORKER' => '1']);

    expect($result['worker'])->toBe(true);
    // at boot there is no request: run() hands control back to the runtime
    expect($result['booted'])->toBe(true);
});

test('a worker runtime serves each request with its own request state', function () {
    $result = runWorkerFixture(['LEAF_WORKER' => '1']);

    expect(json_decode($result['first']['body'], true))->toBe(['name' => 'ada', 'query' => '1', 'seen' => 1]);
    // the app keeps its state between requests, the request does not
    expect(json_decode($result['second']['body'], true))->toBe(['name' => 'grace', 'query' => null, 'seen' => 2]);
    expect($result['first']['events'])->toBe(['reset', 'release']);
    expect($result['second']['events'])->toBe(['reset', 'release', 'reset', 'release']);
});

test('exit() ends a worker request without ending the worker', function () {
    $result = runWorkerFixture(['LEAF_WORKER' => '1']);

    expect($result['stopped']['body'])->toBe('stopped');
    expect($result['stopped']['events'])->toHaveCount(6);
});

test('FrankenPHP worker mode still runs its own request loop', function () {
    $result = runWorkerFixture(['FRANKENPHP_WORKER' => '1'], 'frankenphp-worker.php');

    expect($result['worker'])->toBe(true);
    expect($result['returned'])->toBe(true);
    expect($result['left'])->toBe([]);
    expect(json_decode($result['served'][0], true))->toBe(['name' => 'ada', 'query' => '1', 'seen' => 1]);
    expect(json_decode($result['served'][1], true))->toBe(['name' => 'grace', 'query' => null, 'seen' => 2]);
    expect($result['served'][2])->toBe('stopped');
    expect($result['events'])->toBe(['reset', 'release', 'reset', 'release', 'reset', 'release']);
});

test('MAX_REQUESTS still stops the FrankenPHP loop', function () {
    $result = runWorkerFixture(['FRANKENPHP_WORKER' => '1', 'MAX_REQUESTS' => '2'], 'frankenphp-worker.php');

    expect($result['served'])->toHaveCount(2);
    expect($result['left'])->toBe(['/stop']);
});

test('a worker works out the Secure session cookie for each request', function () {
    $result = runWorkerFixture(['LEAF_WORKER' => '1']);

    // the app was built with no request, over no HTTPS
    expect(json_decode($result['cookieOverHttps']['body'], true))->toBe(['secure' => true]);
    expect(json_decode($result['cookieOverHttp']['body'], true))->toBe(['secure' => false]);
    // a secure flag the app sets itself is left alone
    expect(json_decode($result['cookieConfigured']['body'], true))->toBe(['secure' => true]);
});

test('FrankenPHP worker mode works out the Secure session cookie for each request', function () {
    $result = runWorkerFixture(['FRANKENPHP_WORKER' => '1', 'TEST_QUEUE' => 'https:/cookie /cookie https:/cookie'], 'frankenphp-worker.php');

    expect(array_map(fn ($body) => json_decode($body, true), $result['served']))->toBe([
        ['secure' => true],
        ['secure' => false],
        ['secure' => true],
    ]);
});

test('LEAF_WORKER=0 or unset keeps the classic request cycle', function (?string $value) {
    $environment = getenv();
    unset($environment['LEAF_WORKER'], $environment['FRANKENPHP_WORKER']);
    if ($value !== null) {
        $environment['LEAF_WORKER'] = $value;
    }

    $process = proc_open(
        [PHP_BINARY, '-r', 'require $argv[1]; echo json_encode(LEAF_WORKER);', dirname(__DIR__) . '/vendor/autoload.php'],
        [1 => ['pipe', 'w']],
        $pipes,
        null,
        $environment
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    expect(proc_close($process))->toBe(0);
    expect($output)->toBe('false');
})->with(['0', 'off', '', null]);
