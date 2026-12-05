# depage-session

**PHP sessions in a database table.**

depage-session is a `SessionHandler` that stores the session in MySQL/MariaDB
instead of in files. That makes a session available to every machine of a
load balanced application, and makes it possible to look a session up, revoke
it or count them.

## Features

- **A drop in handler.** `SessionHandler::register()` installs the handler with
  `session_set_save_handler()`, so the rest of the application does not change.
- **Works with a plain `PDO` or with `Depage\Db\Pdo`.** The table name takes the
  prefix of the wrapper when there is one.
- **Concurrent requests cannot lose each other's writes.** Every write carries a
  sequence number, so a request that read an older session cannot overwrite a
  newer one. See [Concurrent writes](#concurrent-writes).
- **Row locking.** `read()` takes a named lock with `GET_LOCK()` when a wait
  time is given. Passing `0`, which is what depage-cms does, skips the lock and
  relies on the sequence number instead.
- **Garbage collection.** `gc()` removes the sessions that expired, which PHP
  calls on its own schedule.
- **The table is `auth_sessions`.** [depage/auth](https://github.com/depage/depage-auth)
  creates it with `Auth::updateSchema()`.
- **Logging is optional.** The handler logs through
  [depage/log](https://github.com/depage/depage-log) when it is installed and
  stays silent when it is not.

## Requirements

- **PHP >= 8.3**
- [depage/db](https://github.com/depage/depage-db)
- a MySQL/MariaDB server

## Installation

```sh
composer require depage/session
```

## Usage

Register the handler before the session starts:

```php
use Depage\Db\Pdo;
use Depage\Session\SessionHandler;

$pdo = new Pdo('mysql:host=localhost;dbname=depage', 'user', 'password', ['prefix' => 'dp_']);

SessionHandler::register($pdo);

session_start();

$_SESSION['user'] = 'frank';
```

The second argument is the number of seconds `read()` waits for the row lock:

```php
SessionHandler::register($pdo, 30);
```

A plain `PDO` works as well, which is what an application that does not use
depage/db does:

```php
SessionHandler::register(new PDO($dsn, $user, $password));
```

## Concurrent writes

`read()` loads the session and remembers its `seqno`, a counter that goes up by
one on every write that stores new data. `write()` compares that counter
against the one in the table:

- **They match.** No one has written since this request read the session, so
  the write goes through and the counter goes up.
- **They differ.** Another request has written the session in the meantime.
  This write is dropped: the stored data and the stored counter are kept, and
  `write()` still returns `true`, because dropping a stale write is not an
  error.

The effect is that only the later write wins and an earlier one disappears.
That is what makes concurrent requests safe:

```php
// request A and request B both start with the same session
$a = $handler->read($sid);      // seqno 0
$b = $handler->read($sid);      // seqno 0

$b->write($sid, $bData);        // stored, seqno becomes 1
$a->write($sid, $aData);        // dropped, the row still holds $bData
```

### What this means for application code

A request that modifies `$_SESSION` after it has read the session may lose that
modification, silently, if another request wrote the session in between. The
session data of a request is the state at the time of `read()`, not at the time
of the write.

Keep the window small. Read the session, change what is needed, and write it
back without doing slow work in between:

```php
session_start();

$_SESSION['cart'][] = $item;    // fine, this is the only change

session_write_close();          // PHP does this at the end of the request
```

Do not hold a session open across a slow operation:

```php
session_start();

$_SESSION['step'] = 'started';

file_get_contents('https://slow.example/wait');   // another request may write here

$_SESSION['step'] = 'done';     // this write may be dropped
```

Calling `session_write_close()` as soon as the session is no longer needed both
releases the row and shrinks the window.

### The lock

Passing a wait time to `register()` makes `read()` take a named lock with
`GET_LOCK()`, which serialises whole requests instead of individual writes.
depage-cms passes `0` and relies on the sequence number alone, which is cheaper
and works across machines. With a wait time, `read()` returns `false` when the
lock times out, and the request continues without one.

An unchanged write never reaches the comparison. `write()` compares the data
with what the handler read, and when they are equal it only refreshes
`dateLastUpdate`, leaving `seqno` and the session data alone. Most requests
only read the session, so that is the path they take.

## Development

```sh
make test       # run the PHPUnit test suite (needs a MySQL/MariaDB server)
make cs         # check the code style
make compat     # check the PHP version compatibility
make doc        # generate the API documentation
```

## License (dual)

- GPL-2.0: <https://www.gnu.org/licenses/gpl-2.0.html>
- MIT: <https://opensource.org/licenses/MIT>