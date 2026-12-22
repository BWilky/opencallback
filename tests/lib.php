<?php
/**
 * A very small test harness, so the suite runs with nothing but PHP itself:
 *   php tests/run.php [filter]
 */
$GLOBALS['__tests'] = [];

function test($name, callable $fn)
{
    $GLOBALS['__tests'][] = [$name, $fn, $GLOBALS['__test_file'] ?? ''];
}

class TestFailure extends Exception
{
}

function fail($message)
{
    throw new TestFailure($message);
}

function show($v)
{
    return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

function eq($expected, $actual, $message = '')
{
    if ($expected !== $actual) {
        fail(($message !== '' ? $message . ': ' : '') . 'expected ' . show($expected) . ', got ' . show($actual));
    }
}

function ok($condition, $message = 'expected a true value')
{
    if (!$condition) {
        fail($message);
    }
}

function contains($needle, $haystack, $message = '')
{
    if (strpos((string) $haystack, (string) $needle) === false) {
        fail(($message !== '' ? $message . ': ' : '') . show($haystack) . ' does not contain ' . show($needle));
    }
}

function throws(callable $fn, $message = 'expected an exception')
{
    try {
        $fn();
    } catch (TestFailure $e) {
        throw $e;
    } catch (Throwable $e) {
        return $e;
    }
    fail($message);
}
