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
- **Row locking.** `read()` takes a named lock with `GET_LOCK()`, so two
  requests of the same session cannot overwrite each other. The wait time is
  configurable.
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