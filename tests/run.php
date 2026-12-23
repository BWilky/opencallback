<?php
/**
 * Runs every tests/unit/*Test.php. Optional argument: only tests whose file or name contains it.
 * Tests that need a database use the one named by OCB_TEST_DSN (see tests/Harness.php).
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});
if (!function_exists('_')) {
    // Plain PHP has no gettext. FreePBX always provides _(), so the module may count on it.
    function _($text)
    {
        return $text;
    }
}
require __DIR__ . '/../lib/autoload.php';
require __DIR__ . '/lib.php';
if (is_file(__DIR__ . '/Harness.php')) {
    require __DIR__ . '/Harness.php';
}

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/unit/*Test.php') as $file) {
    $GLOBALS['__test_file'] = basename($file);
    require $file;
}

$passed = 0;
$failed = [];
foreach ($GLOBALS['__tests'] as $t) {
    list($name, $fn, $file) = $t;
    if ($filter !== '' && stripos($file . ' ' . $name, $filter) === false) {
        continue;
    }
    try {
        $fn();
        $passed++;
    } catch (Throwable $e) {
        $where = $e instanceof TestFailure ? '' : ' [' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
        $failed[] = "$file: $name\n      " . $e->getMessage() . $where;
    }
}
foreach ($failed as $f) {
    echo "FAIL  $f\n";
}
echo "\n" . $passed . ' passed, ' . count($failed) . " failed\n";
exit($failed ? 1 : 0);
