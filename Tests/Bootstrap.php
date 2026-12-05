<?php

require_once(__DIR__ . '/../vendor/autoload.php');

const DEPAGE_CACHE_PATH = 'cache';
const DEPAGE_BASE = 'base';

/**
 * Returns the given test configuration entry.
 *
 * An environment variable of the same name wins over the entry in
 * Tests/PhpUnit.xml, so the suite can be pointed at a different database
 * server without editing any file, e.g. in CI:
 *
 *     DB_DSN="mysql:host=127.0.0.1;dbname=test_db" \
 *     DB_USER="test_db_user" \
 *     DB_PASSWD="test_db_password" \
 *     vendor/bin/phpunit --configuration Tests/PhpUnit.xml
 */
function depage_test_setting(string $name): string
{
    $value = getenv($name);

    if ($value !== false) {
        return $value;
    }

    return $GLOBALS[$name] ?? '';
}

/**
 * Connects to the test database and returns the Depage\Db\Pdo wrapper.
 *
 * Returns null when the connection fails, so that tests requiring a database
 * can skip themselves instead of failing on machines without one. In CI the
 * skip is turned into a failure by depage_test_require_database(), because a
 * service that did not start must not look like a green build.
 */
function depage_test_pdo(string $prefix = 'dp'): ?\Depage\Db\Pdo
{
    static $pdo = null;
    static $failed = false;

    if ($pdo !== null) {
        return $pdo;
    }

    if ($failed) {
        return null;
    }

    try {
        $pdo = new \Depage\Db\Pdo(
            depage_test_setting('DB_DSN'),
            depage_test_setting('DB_USER'),
            depage_test_setting('DB_PASSWD'),
            ['prefix' => $prefix],
        );

        // Depage\Db\Pdo connects lazily, so force a connection here to detect
        // an unavailable database instead of failing on the first query
        $pdo->query("SELECT 1");
    } catch (\Throwable $e) {
        // remember why the connection failed, so that the message can be
        // reported when the run is expected to have a database
        $GLOBALS['depageTestDatabaseError'] = $e->getMessage();
        $failed = true;
        $pdo = null;
        return null;
    }

    return $pdo;
}

/**
 * Whether a test database connection is available.
 */
function depage_test_has_database(): bool
{
    return depage_test_pdo() !== null;
}

/**
 * Whether the current run is expected to have a database.
 *
 * Set DEPAGE_REQUIRE_DATABASE=1 in the CI workflow: there the database is
 * provided as a service container, so a missing one is a setup error and not
 * a reason to skip. Locally the variable is unset and the suites skip
 * themselves as before.
 */
function depage_test_database_required(): bool
{
    return depage_test_setting('DEPAGE_REQUIRE_DATABASE') === '1';
}

/**
 * Reports a missing database as a failure when one was expected.
 *
 * Call this instead of markTestSkipped('no test database available') so that
 * a database that did not start cannot turn into a passing build.
 */
function depage_test_require_database(): void
{
    if (depage_test_database_required()) {
        $error = $GLOBALS['depageTestDatabaseError'] ?? 'no error recorded';
        throw new \RuntimeException(
            "the test database is not reachable, but this run requires one.\n"
            . "DB_DSN=" . depage_test_setting('DB_DSN') . "\n"
            . "DEPAGE_REQUIRE_DATABASE=1\n"
            . "PDO said: " . $error
        );
    }
}
