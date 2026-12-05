<?php

use PHPUnit\Framework\TestCase;

/**
 * General tests for the session handler.
 *
 * The handler stores sessions in a mysql/mariadb table, so most tests are
 * skipped when no test database is reachable. See Tests/Bootstrap.php for
 * how to point the suite at a database.
 **/
class SessionHandlerTest extends TestCase
{
    protected ?\Depage\Db\Pdo $pdo = null;

    // {{{ setUp()
    public function setUp(): void
    {
        // most tests need a database, but not all of them, so the connection
        // is only requested by the ones that do
        $this->pdo = null;
    }
    // }}}
    // {{{ requireDatabase()
    /**
     * @brief requireDatabase
     *
     * connects to the test database and creates the session table, skipping
     * the test when no database is reachable
     *
     * @return void
     **/
    protected function requireDatabase()
    {
        $this->pdo = depage_test_pdo('dp');

        if ($this->pdo === null) {
            depage_test_require_database();
            $this->markTestSkipped('no test database available');
        }

        $this->createSessionTable();
    }
    // }}}
    // {{{ tearDown()
    public function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->query("DROP TABLE IF EXISTS `dp_auth_sessions`");
        }
    }
    // }}}

    // {{{ createSessionTable()
    /**
     * @brief createSessionTable
     *
     * creates the session table the handler expects
     *
     * @return void
     **/
    protected function createSessionTable()
    {
        $this->pdo->query("DROP TABLE IF EXISTS `dp_auth_sessions`");

        $this->pdo->query(
            "CREATE TABLE `dp_auth_sessions` (
                `sid` varchar(32) NOT NULL DEFAULT '',
                `userId` int(11) unsigned DEFAULT NULL,
                `project` varchar(50) DEFAULT NULL,
                `ip` varchar(45) DEFAULT NULL,
                `seqno` int(11) unsigned NOT NULL DEFAULT 0,
                `dateLastUpdate` datetime NOT NULL,
                `dateLogin` datetime DEFAULT NULL,
                `useragent` varchar(255) NOT NULL DEFAULT '',
                `sessionData` longblob,
                PRIMARY KEY (`sid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
    // }}}
    // {{{ handler()
    /**
     * @brief handler
     *
     * @param int $localWaitTime seconds to wait for the session lock
     *
     * @return \Depage\Session\SessionHandler
     **/
    protected function handler(int $localWaitTime = 0)
    {
        // the constructor is protected, so the instance is built inside a
        // closure that is bound to the class. The pdo is passed in because
        // the bound closure has no access to the test case's properties.
        $pdo = $this->pdo;

        return \Closure::bind(
            function () use ($pdo, $localWaitTime) {
                return new \Depage\Session\SessionHandler($pdo, $localWaitTime);
            },
            null,
            \Depage\Session\SessionHandler::class,
        )();
    }
    // }}}

    // {{{ testImplementsSessionHandlerInterface()
    public function testImplementsSessionHandlerInterface()
    {
        $this->assertTrue(
            is_subclass_of(\Depage\Session\SessionHandler::class, \SessionHandlerInterface::class)
        );
    }
    // }}}
    // {{{ testTableNameUsesPrefix()
    public function testTableNameUsesPrefix()
    {
        $this->requireDatabase();

        $handler = $this->handler();

        $property = new ReflectionProperty(\Depage\Session\SessionHandler::class, 'tableName');

        $this->assertSame("`dp_auth_sessions`", $property->getValue($handler));
    }
    // }}}
    // {{{ testReadUnknownSession()
    public function testReadUnknownSession()
    {
        $this->requireDatabase();

        // reading a session that does not exist yields an empty string
        $this->assertSame("", $this->handler()->read("deadbeef"));
    }
    // }}}
    // {{{ testWriteAndRead()
    public function testWriteAndRead()
    {
        $this->requireDatabase();

        $handler = $this->handler();

        $this->assertTrue($handler->write("abc123", "user|s:1:\"a\";"));
        $this->assertSame("user|s:1:\"a\";", $handler->read("abc123"));
    }
    // }}}
    // {{{ testWriteIncrementsSeqno()
    public function testWriteIncrementsSeqno()
    {
        $this->requireDatabase();

        $handler = $this->handler();

        $handler->write("abc123", "first");
        $handler->read("abc123");
        $handler->write("abc123", "second");

        $query = $this->pdo->prepare("SELECT seqno FROM `dp_auth_sessions` WHERE sid = :sid");
        $query->execute([':sid' => 'abc123']);
        $seqno = $query->fetchColumn();

        $this->assertSame(2, (int) $seqno);
    }
    // }}}
    // {{{ testDestroy()
    public function testDestroy()
    {
        $this->requireDatabase();

        $handler = $this->handler();

        $handler->write("abc123", "data");
        $this->assertTrue($handler->destroy("abc123"));

        $this->assertSame("", $handler->read("abc123"));
    }
    // }}}

    // {{{ testStaleWriteDoesNotOverwriteNewerData()
    /**
     * @brief testStaleWriteDoesNotOverwriteNewerData
     *
     * two handlers read the same session and one of them writes. the other one
     * still holds the older seqno, so its write must be dropped instead of
     * overwriting the newer data.
     *
     * this is the case depage-cms relies on: it registers the handler with a
     * lockWaitTime of 0, so no lock is taken and this comparison is the only
     * thing keeping a slower request from clobbering a faster one.
     *
     * @return void
     **/
    public function testStaleWriteDoesNotOverwriteNewerData()
    {
        $this->requireDatabase();

        $slow = $this->handler();
        $fast = $this->handler();

        // both read before either writes, so both hold seqno 0
        $slow->read("abc123");
        $fast->read("abc123");

        $fast->write("abc123", "fast");
        $slow->write("abc123", "slow");

        $this->assertSame("fast", $this->storedData("abc123"));
    }
    // }}}
    // {{{ testStaleWriteDoesNotLowerSeqno()
    /**
     * @brief testStaleWriteDoesNotLowerSeqno
     *
     * a dropped write must leave the stored seqno alone. when the seqno were
     * moved back, the next writer whose stale value happened to match would
     * get through, and the guard would defeat itself.
     *
     * the stored seqno is advanced several times before the stale write, so
     * that a reset is visible rather than landing on the same value.
     *
     * @return void
     **/
    public function testStaleWriteDoesNotLowerSeqno()
    {
        $this->requireDatabase();

        $stale = $this->handler();
        $stale->read("abc123");          // no row yet, so this holds seqno 0

        // another handler writes several times, moving the row on
        $live = $this->handler();
        $live->read("abc123");
        for ($i = 1; $i <= 3; $i++) {
            $live->write("abc123", "value $i");
            $live->read("abc123");
        }

        $before = $this->storedSeqno("abc123");
        $this->assertGreaterThan(0, $before);

        $stale->write("abc123", "stale");

        $this->assertSame($before, $this->storedSeqno("abc123"));
    }
    // }}}
    // {{{ testSeqnoIncreasesOnEveryWrite()
    /**
     * @brief testSeqnoIncreasesOnEveryWrite
     *
     * every write that stores new data advances the seqno by one, so the value
     * only ever grows.
     *
     * @return void
     **/
    public function testSeqnoIncreasesOnEveryWrite()
    {
        $this->requireDatabase();

        $handler = $this->handler();
        $handler->read("abc123");

        $previous = 0;
        for ($i = 1; $i <= 4; $i++) {
            $handler->write("abc123", "value $i");
            $handler->read("abc123");

            $seqno = $this->storedSeqno("abc123");
            $this->assertGreaterThan($previous, $seqno);
            $previous = $seqno;
        }
    }
    // }}}
    // {{{ testUnchangedWriteKeepsSeqno()
    /**
     * @brief testUnchangedWriteKeepsSeqno
     *
     * write() short circuits when the data has not changed and only touches
     * dateLastUpdate. most requests only read the session, so this is the path
     * they take, and it must not advance the seqno.
     *
     * @return void
     **/
    public function testUnchangedWriteKeepsSeqno()
    {
        $this->requireDatabase();

        $handler = $this->handler();
        $handler->write("abc123", "user|s:1:\"a\";");
        $handler->read("abc123");

        $before = $this->storedSeqno("abc123");

        // the same data again: no change, so no new seqno
        $handler->write("abc123", "user|s:1:\"a\";");

        $this->assertSame($before, $this->storedSeqno("abc123"));
    }
    // }}}
    // {{{ testWriteUpdatesTheInMemoryCopy()
    /**
     * @brief testWriteUpdatesTheInMemoryCopy
     *
     * after a write the handler holds what it stored, not what it read. the
     * change check in write() compares against this copy, so a stale copy
     * would make the next write look like a change.
     *
     * @return void
     **/
    public function testWriteUpdatesTheInMemoryCopy()
    {
        $this->requireDatabase();

        $handler = $this->handler();
        $handler->read("abc123");

        $handler->write("abc123", "written");

        $this->assertSame("written", $this->inMemoryData($handler));
        $this->assertSame(1, $this->inMemorySeqno($handler));
    }
    // }}}
    // {{{ testConcurrentStaleWritersCannotMoveTheRow()
    /**
     * @brief testConcurrentStaleWritersCannotMoveTheRow
     *
     * several handlers read the same session and then write, while one of them
     * has moved on in the meantime. none of the stale writers may change the
     * stored row.
     *
     * @return void
     **/
    public function testConcurrentStaleWritersCannotMoveTheRow()
    {
        $this->requireDatabase();

        $reader = $this->handler();
        $reader->read("abc123");

        $stale = [];
        for ($i = 0; $i < 3; $i++) {
            $handler = $this->handler();
            $handler->read("abc123");
            $stale[] = $handler;
        }

        // the reader moves on first, which makes every stale handler stale
        $reader->write("abc123", "reader");

        $expected = $this->storedData("abc123");

        foreach ($stale as $handler) {
            $this->assertTrue($handler->write("abc123", "stale"));
        }

        $this->assertSame($expected, $this->storedData("abc123"));
    }
    // }}}
    // {{{ storedSeqno()
    /**
     * @brief storedSeqno
     *
     * @param string $sid
     *
     * @return int the seqno of the stored row
     **/
    protected function storedSeqno(string $sid): int
    {
        $query = $this->pdo->prepare("SELECT seqno FROM `dp_auth_sessions` WHERE sid = :sid");
        $query->execute([':sid' => $sid]);

        return (int) $query->fetchColumn();
    }
    // }}}
    // {{{ storedData()
    /**
     * @brief storedData
     *
     * @param string $sid
     *
     * @return string the session data of the stored row
     **/
    protected function storedData(string $sid): string
    {
        $query = $this->pdo->prepare("SELECT sessionData FROM `dp_auth_sessions` WHERE sid = :sid");
        $query->execute([':sid' => $sid]);

        return (string) $query->fetchColumn();
    }
    // }}}
    // {{{ inMemorySeqno()
    /**
     * @brief inMemorySeqno
     *
     * @param \Depage\Session\SessionHandler $handler
     *
     * @return int the seqno the handler holds
     **/
    protected function inMemorySeqno(object $handler): int
    {
        $property = new ReflectionProperty(\Depage\Session\SessionHandler::class, 'seqno');

        return $property->getValue($handler);
    }
    // }}}
    // {{{ inMemoryData()
    /**
     * @brief inMemoryData
     *
     * @param \Depage\Session\SessionHandler $handler
     *
     * @return string the session data the handler holds
     **/
    protected function inMemoryData(object $handler): string
    {
        $property = new ReflectionProperty(\Depage\Session\SessionHandler::class, 'sessionData');

        return $property->getValue($handler);
    }
    // }}}
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
