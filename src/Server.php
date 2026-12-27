<?php

namespace Cosmira\Connect;

use Cosmira\Connect\Actions\Action;
use Cosmira\Connect\Actions\Auth;
use Cosmira\Connect\Actions\Data;
use Cosmira\Connect\Actions\Ehlo;
use Cosmira\Connect\Actions\Expn;
use Cosmira\Connect\Actions\Helo;
use Cosmira\Connect\Actions\Help;
use Cosmira\Connect\Actions\Mail;
use Cosmira\Connect\Actions\Message;
use Cosmira\Connect\Actions\Noop;
use Cosmira\Connect\Actions\Quit;
use Cosmira\Connect\Actions\Rcpt;
use Cosmira\Connect\Actions\Rset;
use Cosmira\Connect\Actions\StartTls;
use Cosmira\Connect\Actions\Vrfy;
use Cosmira\Connect\Connections\Session;
use LogicException;
use SensitiveParameter;
use Throwable;

class Server
{
    // Wire lengths include CRLF (RFC 5321 §4.5.3.1 and RFC 4954 §§4–5).
    private const COMMAND_LINE_BYTES = 512;
    private const DATA_LINE_BYTES = 1000;
    private const AUTH_LINE_BYTES = 12288;
    private const AUTH_MAIL_LINE_BYTES = self::COMMAND_LINE_BYTES + 500;
    // Flood protection comparable to Postfix hard error and junk command limits.
    private const MAX_ERRORS = 20;
    private const MAX_JUNK_COMMANDS = 100;
    private const MAX_PIPELINED_COMMANDS = 100;

    private const COMMANDS = [
        'HELO'     => Helo::class,
        'EHLO'     => Ehlo::class,
        'MAIL'     => Mail::class,
        'RCPT'     => Rcpt::class,
        'DATA'     => Data::class,
        'RSET'     => Rset::class,
        'NOOP'     => Noop::class,
        'VRFY'     => Vrfy::class,
        'QUIT'     => Quit::class,
        'STARTTLS' => StartTls::class,
        'AUTH'     => Auth::class,
        'HELP'     => Help::class,
        'EXPN'     => Expn::class,
    ];

    private const LIMIT_COMMANDS = ['HELO', 'EHLO', 'RSET', 'NOOP', 'VRFY', 'EXPN'];

    /** @var array<string, Action> */
    private array $actions = [];

    private string $buffer = '';
    private int $messageBytes = 0;
    private ?Status $dataFailure = null;
    private Message $message;
    private bool $upgradingTls = false;
    private int $errorCount = 0;
    private int $junkCommands = 0;

    public function __construct(protected Session $session, private Configuration $config, ?AuthLimiter $authLimiter = null)
    {
        $this->message = new Message($config->onMessage, $config->hostname);
        foreach (self::commands($config) as $command => $class) {
            $this->actions[$command] = $class === Auth::class
                ? new Auth($authLimiter ?? new AuthLimiter($config->maxAuthAttempts, $config->authWindow))
                : new $class;
        }

        $this->session->onDrain(fn () => $this->receive(''));
    }

    /** @return array<string, class-string<Action>> */
    public static function commands(Configuration $config): array
    {
        $commands = self::COMMANDS;

        if ($config->authenticate === null) {
            unset($commands['AUTH']);
        }

        return $commands;
    }

    public function greeting(): string
    {
        return (string) Status::READY->reply($this->config->hostname.' ESMTP Connect')->withoutEnhanced();
    }

    public function timeout(string $reason = 'Idle timeout'): void
    {
        if ($this->upgradingTls) {
            $this->session->abort();

            return;
        }

        if (! $this->session->isClosed()) {
            $this->session->close();
            $this->session->reset();
            $enhanced = $reason === 'Idle timeout' ? '4.4.2' : '4.3.2';
            $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply($enhanced.' '.$reason));
        }
    }

    public function shutdown(): void
    {
        $this->timeout('Server shutting down');
    }

    public function requireAuthentication(): static
    {
        if ($this->config->authenticate === null) {
            throw new LogicException('Configure an authentication callback before requiring AUTH.');
        }

        $this->session->requireAuthentication();

        return $this;
    }

    /** Feed arbitrary TCP chunks; only complete CRLF-terminated lines are handled. */
    public function receive(#[SensitiveParameter] string $chunk): void
    {
        if ($this->session->isClosed() || $this->upgradingTls) {
            return;
        }

        $this->buffer .= $chunk;

        if ($this->session->isBackpressured()) {
            $this->limitPendingInput();

            return;
        }

        $processed = 0;

        while (($end = strpos($this->buffer, "\r\n")) !== false) {
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);
            $this->handle($line);

            if ($this->session->isClosed() || $this->upgradingTls) {
                $this->buffer = '';

                return;
            }

            if ($this->session->isBackpressured()) {
                $this->limitPendingInput();

                return;
            }

            if (++$processed > self::MAX_PIPELINED_COMMANDS && str_contains($this->buffer, "\r\n")) {
                $this->buffer = '';
                $this->session->reset();
                $this->session->close();
                $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply('4.7.0 Too many pipelined commands'));

                return;
            }
        }

        // Allow a trailing CR belonging to the next chunk's CRLF.
        $pending = str_ends_with($this->buffer, "\r") ? substr($this->buffer, 0, -1) : $this->buffer;

        if (strlen($pending) > $this->lineLimit($pending)) {
            $this->rejectLongLine();
            $this->buffer = '';
        }
    }

    /** Handle one logical line. DATA lines produce no response until the final dot. */
    public function handle(#[SensitiveParameter] string $request): string
    {
        if ($this->session->isClosed() || $this->upgradingTls) {
            return '';
        }

        $line = str_ends_with($request, "\r\n") ? substr($request, 0, -2) : $request;

        if (strlen($line) > $this->lineLimit($line)) {
            return $this->rejectLongLine();
        }

        if (strpbrk($line, "\r\n\0") !== false) {
            $this->session->reset();
            $this->session->close();

            return $this->respond(Status::TRANSACTION_FAILED->reply('5.5.2 Invalid line ending or NUL byte'));
        }

        $auth = $this->actions['AUTH'] ?? null;
        $challenging = $auth instanceof Auth && $auth->isChallenging();

        if (! $this->session->isAwaitingData() && ! $challenging && $this->errorCount >= self::MAX_ERRORS) {
            $this->session->reset();
            $this->session->close();

            return $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply('4.7.0 Too many errors'));
        }

        if ($this->session->isAwaitingData()) {
            $reply = $this->handleData($line);

            if ($reply !== null) {
                if ($reply->status === Status::SUCCESS) {
                    $this->errorCount = 0;
                    $this->junkCommands = 0;
                } elseif ($reply->status->value >= 400) {
                    $this->errorCount++;
                }
            }

            return $this->respond($reply);
        }

        if ($challenging) {
            $reply = $auth->continue($this->session, $line, $this->config);

            if ($reply->status->value >= 400) {
                $this->errorCount++;
            }

            return $this->respond($reply);
        }

        if (! preg_match('/^([a-z]+)(?:[ \t]+(.*))?$/iD', $line, $matches)) {
            $this->errorCount++;

            return $this->respond(Status::COMMAND_UNRECOGNIZED->reply());
        }

        $command = strtoupper($matches[1]);
        $argument = trim($matches[2] ?? '', " \t");

        $handler = $this->actions[$command] ?? null;

        if ($handler === null) {
            $this->errorCount++;

            return $this->respond(Status::COMMAND_UNRECOGNIZED->reply());
        }

        $reply = $handler->handle($this->session, $argument, $this->config);

        if ($reply->status === Status::START_MAIL_INPUT) {
            $this->messageBytes = 0;
            $this->dataFailure = null;
        }

        if ($command === 'STARTTLS' && $reply->status === Status::READY) {
            $this->upgradingTls = true;
            $this->buffer = '';
            $response = $this->respond($reply);
            $this->upgradeTls();

            return $response;
        }

        $response = $this->respond($reply);

        if ($reply->status->value >= 400) {
            $this->errorCount++;
        }

        if (in_array($command, self::LIMIT_COMMANDS, true)) {
            $this->junkCommands++;

            if ($this->junkCommands > self::MAX_JUNK_COMMANDS) {
                $this->errorCount++;
            }
        }

        return $response;
    }

    private function handleData(string $line): ?Reply
    {
        $failure = $this->dataFailure;

        if ($line === '.' && $failure !== null) {
            $this->session->reset();

            return $failure->reply();
        }

        if ($line !== '.') {
            $this->messageBytes += strlen($line) + 2 - (int) str_starts_with($line, '.');

            if ($this->messageBytes > $this->config->maxMessageBytes) {
                $this->session->reset();
                $this->session->close();

                return Status::ACTION_ABORTED->reply('Message size limit exceeded; closing connection');
            }

            if ($this->dataFailure !== null) {
                return null;
            }
        }

        try {
            if (! $this->session->hasExtendedGreeting()) {
                $protocol = 'SMTP';
            } elseif ($this->session->hasSmtpUtf8()) {
                $protocol = 'UTF8SMTP';
            } else {
                $protocol = 'ESMTP'
                    .($this->session->isSecure() ? 'S' : '')
                    .($this->session->getAuthenticatedIdentity() !== null ? 'A' : '');
            }

            return $this->message->handle($this->session, $line, $protocol);
        } catch (Throwable) {
            error_log('SMTP message buffer failed.');
            $this->dataFailure = Status::PROCESSING_ERROR;
            $this->session->discardMessage();

            return null;
        }
    }

    private function limitPendingInput(): void
    {
        if (strlen($this->buffer) > $this->config->maxPendingBytes) {
            $this->buffer = '';
            $this->session->abort();
        }
    }

    private function lineLimit(string $line): int
    {
        if ($this->session->isAwaitingData()) {
            // The transparency dot does not count toward the DATA line limit.
            return self::DATA_LINE_BYTES - strlen("\r\n") + (int) str_starts_with($line, '.');
        }

        $auth = $this->actions['AUTH'] ?? null;

        if (($auth instanceof Auth && $auth->isChallenging()) || preg_match('/^AUTH(?:[ \t]|$)/i', $line)) {
            return self::AUTH_LINE_BYTES - strlen("\r\n");
        }

        if ($this->config->authenticate !== null
            && $this->session->hasExtendedGreeting()
            && $this->session->isSecure()
            && preg_match('/^MAIL[ \t]/i', $line)
        ) {
            return self::AUTH_MAIL_LINE_BYTES - strlen("\r\n");
        }

        return self::COMMAND_LINE_BYTES - strlen("\r\n");
    }

    private function rejectLongLine(): string
    {
        $response = $this->session->isAwaitingData()
            ? Status::ACTION_ABORTED->reply('Data line too long')
            : Status::COMMAND_UNRECOGNIZED->reply('Command line too long');

        $this->session->reset();
        $this->session->close();

        return $this->respond($response);
    }

    private function respond(?Reply $reply): string
    {
        if ($reply === null) {
            return '';
        }

        $response = (string) $reply;
        $this->session->write($response);

        return $response;
    }

    private function upgradeTls(): void
    {
        try {
            $this->session->startTls(function () {
                if (! $this->session->isSecure()) {
                    $this->session->abort();

                    return;
                }

                $this->session->restart();
                $this->upgradingTls = false;
            });
        } catch (Throwable) {
            $this->session->abort();
        }
    }
}
