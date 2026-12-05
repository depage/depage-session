<?php

namespace Depage\Session;

class SessionHandler implements \SessionHandlerInterface
{
    /**
     * @brief tableName
     **/
    protected string $tableName = "auth_sessions";

    /**
     * @brief sessionLock
     **/
    protected ?string $sessionLock = null;

    /**
     * @brief sessionData
     **/
    protected string $sessionData = "";

    /**
     * @brief pdo
     **/
    protected \PDO|\Depage\Db\Pdo $pdo;

    /**
     * @brief lockWaitTime
     **/
    protected int $lockWaitTime = 10;

    /**
     * @brief seqno
     **/
    protected int $seqno = 0;

    /**
     * @brief logger, resolved on first use by getLogger()
     **/
    private ?object $logger = null;

    /**
     * @brief whether the logger has already been resolved
     **/
    private bool $loggerResolved = false;

    /**
     * @brief test hook: set by the test suite to inject a logger, so that
     *        logging can be verified without the depage bootstrap
     * @var object|null
     **/
    public static $injectedLogger = null;

    // {{{ register()
    public static function register(\PDO|\Depage\Db\Pdo $pdo, int $localWaitTime = 10): void
    {
        $class = static::class;

        $handler = new $class($pdo, $localWaitTime);

        session_set_save_handler($handler, true);
    }
    // }}}
    // {{{ __construct()
    /**
     * @brief __construct
     * @return void
     **/
    protected function __construct(\PDO|\Depage\Db\Pdo $pdo, int $localWaitTime = 10)
    {
        $this->pdo = $pdo;
        $this->lockWaitTime = $localWaitTime;

        if (isset($pdo->prefix)) {
            $this->tableName = $pdo->prefix . "_" . $this->tableName;
        }

        $this->tableName = $this->quoteIdentifier($this->tableName);
    }
    // }}}

    // {{{ open()
    /**
     * @brief open
     *
     * @param string $save_path
     * @param string $name
     * @return bool
     **/
    public function open(string $save_path, string $name): bool
    {
        return true;
    }
    // }}}
    // {{{ close()
    /**
     * @brief close
     *
     * @return bool
     **/
    public function close(): bool
    {
        if ($this->lockWaitTime > 0 && $this->sessionLock !== null) {
            $result = $this->pdo->query("SELECT RELEASE_LOCK(" . $this->pdo->quote($this->sessionLock) . ")");
        }

        return true;
    }
    // }}}
    // {{{ read()
    /**
     * @brief read
     *
     * @param string $sessionId
     * @return string
     **/
    public function read(string $sessionId): string|false
    {
        if ($this->lockWaitTime > 0) {
            $this->sessionLock = "session_$sessionId";
            $result = $this->pdo->query("SELECT GET_LOCK(" . $this->pdo->quote($this->sessionLock) . ", $this->lockWaitTime)");

            if (!$result || $result->fetchColumn() != 1) {
                error_log("Could not obtain session lock for $sessionId");
                return false;
            }
        }

        // get session data
        $query = $this->pdo->prepare(
            "SELECT
                sid, seqno, sessionData
            FROM
                {$this->tableName}
            WHERE
                sid = :sid
            LIMIT 1"
        );
        $query->execute([
            ':sid' => $sessionId,
        ]);
        $result = $query->fetchObject();

        if ($result) {
            $this->sessionData = $result->sessionData ?? "";
            $this->seqno = $result->seqno;

            return $this->sessionData;
        } else {
            return "";
        }
    }
    // }}}
    // {{{ write()
    /**
     * @brief write
     *
     * @param string $sessionId
     * @param string $sessionData
     * @return bool
     **/
    public function write(string $sessionId, string $sessionData): bool
    {
        // only update timestamp when session data has not changed
        if ($this->sessionData === $sessionData) {
            $query = $this->pdo->prepare(
                "UPDATE
                    {$this->tableName}
                SET
                    dateLastUpdate = NOW()
                WHERE
                    sid = :sid
                    "
            )->execute([
                ':sid' => $sessionId,
            ]);

            return true;
        }

        // only update session data if seqno has not changed
        $query = $this->pdo->prepare(
            "INSERT INTO
                {$this->tableName}
            SET
                sid = :sid,
                ip = :ip,
                seqno = :seqno1 + 1,
                sessionData = :data1,
                dateLastUpdate = NOW(),
                useragent = :useragent
            ON DUPLICATE KEY UPDATE
                sessionData = IF(seqno = :seqno2, :data2, VALUES(sessionData)),
                dateLastUpdate = NOW(),
                seqno = IF(seqno = :seqno3, seqno + 1, VALUES(seqno))
                "
        );
        $query->execute([
            ':sid' => $sessionId,
            ':ip' => \Depage\Http\Request::getRequestIp(),
            ':useragent' => $_SERVER['HTTP_USER_AGENT'] ?? "",
            ':data1' => $sessionData,
            ':data2' => $sessionData,
            ':seqno1' => $this->seqno,
            ':seqno2' => $this->seqno,
            ':seqno3' => $this->seqno,
        ]);

        return true;
    }
    // }}}
    // {{{ destroy()
    /**
     * @brief destroy
     *
     * @param string $sessionId
     * @return bool
     **/
    public function destroy(string $sessionId): bool
    {
        // logout user -> load user first
        if (class_exists("\\Depage\\Auth\\User")) {
            $user = \Depage\Auth\User::loadBySid($this->pdo, $sessionId);
            if ($user) {
                $this->log("logging out $user->name ($user->fullname)");

                $user->onLogout($sessionId);
            }

        }

        $query = $this->pdo->prepare(
            "DELETE FROM
                {$this->tableName}
            WHERE
                sid = :sid"
        );
        $query->execute([
            ':sid' => $sessionId,
        ]);

        return true;
    }
    // }}}
    // {{{ gc()
    /**
     * @brief garbage collector
     *
     * @param mixed $maxlifetime
     * @return true
     **/
    public function gc(int $maxlifetime): int
    {
        $count = 0;

        if ($maxlifetime < 1) {
            return 0;
        }

        // destroy every session of loggedin users
        // lpad users first, so we can call onLogout() for every user
        $query = $this->pdo->prepare(
            "SELECT
                sid
            FROM
                {$this->tableName}
            WHERE
                userid IS NOT NULL AND
                dateLastUpdate < DATE_SUB(NOW(), INTERVAL :gcMaxlifetime SECOND)"
        );
        $query->execute([
            ':gcMaxlifetime' => $maxlifetime,
        ]);

        while ($result = $query->fetchObject()) {
            $this->destroy($result->sid);
            $count++;
        }

        // delete remaining sessions
        $deleteQuery = $this->pdo->prepare(
            "DELETE FROM
                {$this->tableName}
             WHERE
                userid IS NULL AND
                dateLastUpdate < DATE_SUB(NOW(), INTERVAL :gcMaxlifetime SECOND)"
        );
        $deleteQuery->execute([':gcMaxlifetime' => $maxlifetime]);
        $count += $deleteQuery->rowCount();

        return $count;
    }
    // }}}

    // {{{ quoteIdentifier()
    /**
     * @return string
     */
    private function quoteIdentifier(string $name): string
    {
        return '`' . $name . '`';
    }
    // }}}
    // {{{ log()
    /**
     * writes a message to the depage log
     *
     * the depage log is used automatically when Depage\Log\Log is available,
     * which is the case inside depage-cms. when the class is not available, or
     * when it cannot be constructed because the depage bootstrap did not run,
     * the message goes to the php error log instead: logging must never break
     * the session handling.
     *
     * @param mixed $message  message, or an object to log
     * @param string $type    log level, e.g. "debug", "info", "warning"
     * @return void
     **/
    protected function log($message, string $type = "debug"): void
    {
        $log = $this->getLogger();

        if ($log !== null) {
            $log->log($message, $type);
        } else {
            error_log((string) $message);
        }
    }
    // }}}
    // {{{ getLogger()
    /**
     * resolves the logger once and caches the result
     *
     * Depage\Log\Log is constructed lazily, because it reads constants from
     * the depage bootstrap that are not necessarily defined when this library
     * is used standalone. a failed construction is cached as well, so a broken
     * logger is not retried on every call.
     *
     * @return \Depage\Log\Log|null
     **/
    private function getLogger(): ?object
    {
        if (self::$injectedLogger !== null) {
            return self::$injectedLogger;
        }

        if ($this->logger !== null || $this->loggerResolved) {
            return $this->logger;
        }

        $this->loggerResolved = true;

        if (!class_exists('\Depage\Log\Log')) {
            return null;
        }

        try {
            $this->logger = new \Depage\Log\Log();
        } catch (\Throwable $e) {
            // the logger needs the depage bootstrap, which is not running
            $this->logger = null;
        }

        return $this->logger;
    }
    // }}}
}
/* vim:set ft=php sw=4 sts=4 fdm=marker : */
