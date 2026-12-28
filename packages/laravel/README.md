# Connect for Laravel

`cosmira/connect-laravel` runs the [`cosmira/connect`](https://github.com/cosmira/connect) SMTP receiver as a long-lived Artisan command in a Laravel application. Accepted messages are handed to your application synchronously before the SMTP server replies.

## Installation

```shell
composer require cosmira/connect-laravel
```

The service provider is discovered automatically. Publish the configuration:

```shell
php artisan vendor:publish --tag=connect-config
```

When working inside the monorepo, run `composer update` in `packages/laravel`. The package resolves `cosmira/connect` from `../..` through a path repository.

## Configuration

`config/connect.php` controls the listener and is ready for environment-driven deployment. The service provider binds `Cosmira\Connect\Laravel\Server\ConnectManager`, which builds the core `Cosmira\Connect\Protocol\Configuration` and `Cosmira\Connect\Listener` from this file; resolve the manager when you need a listener with programmatic overrides. Every key has a matching `CONNECT_*` environment variable:

```dotenv
CONNECT_HOSTNAME=smtp.example.com
CONNECT_ADDRESS=127.0.0.1
CONNECT_PORT=2525
CONNECT_TLS_CERTIFICATE=/etc/connect/certificate.pem
CONNECT_TLS_PRIVATE_KEY=/etc/connect/private-key.pem
CONNECT_LOG_CHANNEL=mail
CONNECT_LOG_LEVEL=info
```

Leave both TLS paths empty to disable STARTTLS. Connection limits, message size, timeouts, and AUTH rate limits are all configured in the same file.

## Handling mail

By default, accepted messages are logged without their body. Implement `Cosmira\Connect\Laravel\Contracts\MessageHandler` to store them:

```php
namespace App\Mail;

use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Laravel\Contracts\MessageHandler;

class StoreIncomingMessage implements MessageHandler
{
    public function handle(IncomingMessage $message): void
    {
        // Persist the message and its envelope before returning.
    }
}
```

Point the configuration at the handler:

```php
'handlers' => [
    'message' => App\Mail\StoreIncomingMessage::class,
    'recipient' => App\Mail\RecipientPolicy::class,
    'authenticate' => App\Auth\SmtpAuthentication::class,
],
```

Handlers are resolved from the container, so they may inject dependencies. Closures are also accepted. The recipient and authentication handlers are optional:

- `RecipientHandler::accept(string $recipient, Session $session): bool` receives a `Cosmira\Connect\Protocol\Session` and decides whether to accept an `RCPT TO` address. Return `true` or `false`; throwing an exception defers the reply with `451`.
- `AuthenticationHandler::authenticate(string $username, string $password): bool` validates `AUTH PLAIN` and `AUTH LOGIN` credentials.

Keep handlers fast and synchronous. The SMTP reply waits for the handler; durable storage must succeed before returning. Queue parsing and indexing after the message has been stored.

## Running the server

```shell
php artisan connect:serve
```

Command options override the configuration for that process:

```shell
php artisan connect:serve --host=0.0.0.0 --port=25 --hostname=smtp.example.com \
    --tls-cert=/etc/connect/certificate.pem --tls-key=/etc/connect/private-key.pem
```

`--max-connections`, `--max-per-ip`, `--max-recipients`, `--max-message-bytes`, `--idle-timeout`, `--tls-timeout`, `--close-timeout`, `--session-timeout`, `--max-auth-attempts`, and `--auth-window` are available as well.

The listener is a single process serving concurrent connections through the ReactPHP event loop. Run it under Supervisor or systemd rather than starting multiple workers on the same port:

```ini
[program:connect]
command=php /var/www/app/artisan connect:serve
autostart=true
autorestart=true
redirect_stderr=true
```

When the `pcntl` extension is available, `SIGINT` and `SIGTERM` gracefully stop accepting connections, notify active sessions with `421 4.3.2 Server shutting down`, flush final replies within the close timeout, and stop the event loop.

## TLS and authentication

Configure `tls.certificate`, `tls.private_key`, and optionally `tls.passphrase` to advertise STARTTLS. `AUTH` is available only over TLS; configuring an authentication handler without TLS is rejected. The bundled `LogMessageHandler` logs the envelope sender, recipients, size, client hostname, authenticated identity, and peer address at `connect.logging.level` and never logs the message body.

Logging uses Laravel's PSR-3 logger. The resolved logger is also passed to the core `Configuration`, so connection, authentication, and delivery lifecycle logs use the same channel. Set `connect.logging.channel` to target a specific log channel, or `connect.logging.enabled` to `false` to use a null logger.

## Quality checks

Run the package checks from `packages/laravel`:

```shell
composer test
composer lint
vendor/bin/soda --no-ansi
```

`vendor/bin/soda` runs the [Cosmira Soda](https://github.com/cosmira/soda) quality gate configured in `soda.php`. CI runs the same command and fails on any finding.
