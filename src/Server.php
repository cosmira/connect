<?php

namespace Cosmira\Connect;

use Cosmira\Connect\Commands\Auth;
use Cosmira\Connect\Commands\Registry;
use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\AuthLimiter;
use Cosmira\Connect\Protocol\AuthLimiterInterface;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;
use LogicException;
use Psr\Log\LogLevel;
use RuntimeException;
use SensitiveParameter;

class Server
{
    // Wire lengths include CRLF (RFC 5321 §4.5.3.1 and RFC 4954 §§4–5).
    private const COMMAND_LINE_BYTES = 512;
    private const DATA_LINE_BYTES = 1000;
    private const AUTH_LINE_BYTES = 12288;
    private const AUTH_MAIL_LINE_BYTES = self::COMMAND_LINE_BYTES + 500;
    private const CRLF = "\r\n";
    // Flood protection comparable to Postfix hard error and junk command limits.
    private const MAX_ERRORS = 20;
    private const MAX_JUNK_COMMANDS = 100;
    private const MAX_PIPELINED_COMMANDS = 100;
    private const LIMIT_COMMANDS = ['HELO', 'EHLO', 'RSET', 'NOOP', 'VRFY', 'EXPN'];
    private const TOO_MANY_ERRORS = '4.7.0 Too many errors';
    private const TOO_MANY_PIPELINED = '4.7.0 Too many pipelined commands';
    private const INVALID_LINE = '5.5.2 Invalid line ending or NUL byte';
    private const SIZE_LIMIT = 'Message size limit exceeded; closing connection';

    private Registry $registry;
    private Auth $auth;
    private Message $message;
    private string $buffer = '';
    private int $messageBytes = 0;
    private ?Status $dataFailure = null;
    private bool $upgradingTls = false;
    private int $errorCount = 0;
    private int $junkCommands = 0;

    public function __construct(
        private Session $session,
        private Configuration $config,
        ?AuthLimiterInterface $authLimiter = null,
    ) {
        $limiter = $authLimiter ?? $config->limiter
            ?? new AuthLimiter($config->maxAuthAttempts, $config->authWindow);
        $this->auth = new Auth($limiter);
        $this->registry = Registry::create($this->auth, $config);
        $this->message = new Message($config->onMessage, $config->hostname, $config);
        $this->session->onDrain(fn () => $this->receive(''));
    }

    public function greeting(): string
    {
        $reply = Status::READY->reply($this->config->hostname.' ESMTP Connect');

        return (string) $reply->withoutEnhanced();
    }

    public function timeout(string $reason = 'Idle timeout'): void
    {
        if ($this->upgradingTls) {
            $this->session->abort();

            return;
        }

        if ($this->session->closed) {
            return;
        }

        $this->session->close();
        $this->session->reset();
        $context = $this->config->context($this->session, ['reason' => $reason]);
        $this->config->emit(Configuration::EVENT_TIMEOUT, $context);
        $this->config->log(LogLevel::INFO, 'SMTP session timed out.', $context);
        $enhanced = $reason === 'Idle timeout' ? '4.4.2' : '4.3.2';
        $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply($enhanced.' '.$reason));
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

        $this->session->authenticationRequired = true;

        return $this;
    }

    /** Feed arbitrary TCP chunks; only complete CRLF-terminated lines are handled. */
    public function receive(#[SensitiveParameter] string $chunk): void
    {
        if ($this->session->closed || $this->upgradingTls) {
            return;
        }

        $this->buffer .= $chunk;

        if (! $this->drainBuffer()) {
            return;
        }

        $this->validatePendingLine();
    }

    /** Handle one logical line. DATA lines produce no response until the final dot. */
    public function handle(#[SensitiveParameter] string $request): string
    {
        if ($this->session->closed || $this->upgradingTls) {
            return '';
        }

        $line = str_ends_with($request, self::CRLF) ? substr($request, 0, -2) : $request;
        $limitReply = $this->lineGuard($line);

        if ($limitReply !== null) {
            return $limitReply;
        }

        if ($this->session->awaitingData) {
            return $this->respond($this->handleData($line));
        }

        if ($this->isChallenging()) {
            return $this->continueAuth($line);
        }

        if ($this->errorCount >= self::MAX_ERRORS) {
            return $this->tooManyErrors();
        }

        return $this->handleCommand($line);
    }

    private function drainBuffer(): bool
    {
        $processed = 0;

        while (true) {
            if ($this->session->isBackpressured()) {
                $this->limitPendingInput();

                return false;
            }

            $end = strpos($this->buffer, self::CRLF);

            if ($end === false) {
                return true;
            }

            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);
            $processed = $this->countCommand($line, $processed);
            $this->handle($line);

            if ($this->session->closed || $this->upgradingTls) {
                $this->buffer = '';

                return false;
            }

            if ($this->pipelineOverflow($processed)) {
                $this->rejectPipelinedFlood();

                return false;
            }
        }
    }

    private function countCommand(string $line, int $processed): int
    {
        return $this->session->awaitingData && $line !== '.' ? $processed : $processed + 1;
    }

    private function pipelineOverflow(int $processed): bool
    {
        return $processed > self::MAX_PIPELINED_COMMANDS && str_contains($this->buffer, self::CRLF);
    }

    private function validatePendingLine(): void
    {
        // Allow a trailing CR belonging to the next chunk's CRLF.
        $pending = str_ends_with($this->buffer, "\r")
            ? substr($this->buffer, 0, -1)
            : $this->buffer;

        if (strlen($pending) > $this->lineLimit($pending)) {
            $this->rejectLongLine();
            $this->buffer = '';
        }
    }

    private function rejectPipelinedFlood(): void
    {
        $this->buffer = '';
        $this->session->reset();
        $this->session->close();
        $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply(self::TOO_MANY_PIPELINED));
    }

    private function lineGuard(string $line): ?string
    {
        if (strlen($line) > $this->lineLimit($line)) {
            return $this->rejectLongLine();
        }

        if (strpbrk($line, "\r\n\0") !== false) {
            $this->session->reset();
            $this->session->close();

            return $this->respond(Status::TRANSACTION_FAILED->reply(self::INVALID_LINE));
        }

        return null;
    }

    private function tooManyErrors(): string
    {
        $this->session->reset();
        $this->session->close();

        return $this->respond(Status::TEMP_SERVICE_UNAVAILABLE->reply(self::TOO_MANY_ERRORS));
    }

    private function isChallenging(): bool
    {
        return $this->config->authenticate !== null && $this->auth->isChallenging();
    }

    private function continueAuth(string $line): string
    {
        $reply = $this->auth->continue($this->session, $line, $this->config);

        return $this->respondWithCount($reply);
    }

    private function handleCommand(string $line): string
    {
        if (! preg_match('/^([a-z]+)(?:[ \t]+(.*))?$/iD', $line, $matches)) {
            return $this->commandError();
        }

        $command = strtoupper($matches[1]);
        $handler = $this->registry->find($command);

        if ($handler === null) {
            return $this->commandError();
        }

        return $this->dispatch($command, $handler, trim($matches[2] ?? '', " \t"));
    }

    private function commandError(): string
    {
        $this->errorCount++;

        return $this->respond(Status::COMMAND_UNRECOGNIZED->reply());
    }

    private function dispatch(string $command, Action $handler, string $argument): string
    {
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

        $response = $this->respondWithCount($reply);

        if (in_array($command, self::LIMIT_COMMANDS, true)) {
            $this->junkCommands++;

            if ($this->junkCommands > self::MAX_JUNK_COMMANDS) {
                $this->errorCount++;
            }
        }

        return $response;
    }

    private function respondWithCount(Reply $reply): string
    {
        if ($reply->status->value >= 400) {
            $this->errorCount++;
        }

        return $this->respond($reply);
    }

    private function handleData(string $line): ?Reply
    {
        $failure = $this->dataFailure;

        if ($line === '.') {
            return $this->finishData($failure);
        }

        $this->messageBytes += strlen($line) + 2 - (int) str_starts_with($line, '.');

        if ($this->messageBytes > $this->config->maxMessageBytes) {
            $this->session->reset();
            $this->session->close();

            return Status::ACTION_ABORTED->reply(self::SIZE_LIMIT);
        }

        if ($failure !== null) {
            return null;
        }

        return $this->bufferDataLine($line);
    }

    private function finishData(?Status $failure): ?Reply
    {
        if ($failure !== null) {
            $this->session->reset();

            return $failure->reply();
        }

        return $this->bufferDataLine('.');
    }

    private function bufferDataLine(string $line): ?Reply
    {
        try {
            return $this->message->handle($this->session, $line, $this->protocol());
        } catch (\Throwable) {
            $this->dataFailure = Status::PROCESSING_ERROR;
            $this->session->discardMessage();
            $context = $this->config->context($this->session, [
                'reason' => 'message buffer failed',
            ]);
            $this->config->emit(Configuration::EVENT_ERROR, $context);
            $this->config->log(LogLevel::ERROR, 'SMTP message buffer failed.', $context);

            return null;
        }
    }

    private function protocol(): string
    {
        if (! $this->session->extendedGreeting) {
            return 'SMTP';
        }

        $base = $this->session->smtpUtf8 ? 'UTF8SMTP' : 'ESMTP';

        return $base
            .($this->session->isSecure() ? 'S' : '')
            .($this->session->authIdentity !== null ? 'A' : '');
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
        if ($this->session->awaitingData) {
            // The transparency dot does not count toward the DATA line limit.
            return self::DATA_LINE_BYTES - strlen(self::CRLF) + (int) str_starts_with($line, '.');
        }

        if ($this->isChallenging() || preg_match('/^AUTH(?:[ \t]|$)/i', $line)) {
            return self::AUTH_LINE_BYTES - strlen(self::CRLF);
        }

        $authMail = $this->config->authenticate !== null
            && $this->session->extendedGreeting
            && $this->session->isSecure()
            && preg_match('/^MAIL[ \t]/i', $line);

        if ($authMail) {
            return self::AUTH_MAIL_LINE_BYTES - strlen(self::CRLF);
        }

        return self::COMMAND_LINE_BYTES - strlen(self::CRLF);
    }

    private function rejectLongLine(): string
    {
        $response = $this->session->awaitingData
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
                $this->session->completeTls();

                if (! $this->session->closed) {
                    $this->upgradingTls = false;
                }
            });
        } catch (LogicException|RuntimeException) {
            $this->session->abort();

            return;
        }
    }
}
