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
}

/* vim:set ft=php sw=4 sts=4 fdm=marker et : */
