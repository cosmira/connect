<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\EnvelopePath;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;
use Throwable;
use UnexpectedValueException;

class Rcpt implements Action
{
    private const SYNTAX = 'RCPT TO:<address>';
    private const UNICODE = '5.6.7 Must declare SMTPUTF8 to send unicode address';
    private const POSTMASTER = 'postmaster';

    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($session->sender === null) {
            return Status::BAD_SEQUENCE->reply();
        }

        $path = $this->parse($argument);

        if ($path === null) {
            return Status::PARAMETERS_ERROR->reply(self::SYNTAX);
        }

        $reply = $this->rejectParameters($path);

        if ($reply !== null) {
            return $reply;
        }

        if ($this->undeclaredUnicode($session, $path)) {
            return Status::MAILBOX_NAME_ERROR->reply(self::UNICODE);
        }

        $email = $this->resolve($session, $path, $config);

        if ($email === null) {
            return Status::MAILBOX_NAME_ERROR->reply();
        }

        if ($this->isFull($session, $email, $config)) {
            return Status::INSUFFICIENT_STORAGE->reply('Too many recipients');
        }

        $reply = $this->accept($session, $email, $config);

        if ($reply !== null) {
            return $reply;
        }

        $session->addRecipient($email);

        return Status::SUCCESS->reply('2.1.5 Ok');
    }

    private function parse(string $argument): ?EnvelopePath
    {
        if (preg_match('/^TO:[ \t]*(<.*)$/iD', $argument, $matches) !== 1) {
            return null;
        }

        $path = EnvelopePath::parse($matches[1]);

        if ($path === null || $path->address === '') {
            return null;
        }

        return $path;
    }

    private function rejectParameters(EnvelopePath $path): ?Reply
    {
        $parameters = trim($path->parameters);

        if ($parameters === '') {
            return null;
        }

        $tokens = preg_split('/[ \t]+/', $parameters);
        $token = $tokens === false || $tokens === [] ? '' : $tokens[0];

        return Status::MAIL_PARAMETER_UNSUPPORTED->reply('Unsupported option: '.$token);
    }

    private function undeclaredUnicode(Session $session, EnvelopePath $path): bool
    {
        if (strcasecmp($path->address, self::POSTMASTER) === 0) {
            return false;
        }

        return preg_match('/[^\x00-\x7f]/', $path->address) === 1 && ! $session->smtpUtf8;
    }

    private function resolve(Session $session, EnvelopePath $path, Configuration $config): ?string
    {
        if (strcasecmp($path->address, self::POSTMASTER) === 0) {
            $alias = self::POSTMASTER.'@'.$config->hostname;

            return strlen($alias) <= 254 ? $alias : self::POSTMASTER;
        }

        $email = $path->mailbox($session->smtpUtf8);

        if ($email === null || $email === '') {
            return null;
        }

        if (preg_match('/^postmaster@/i', $email) === 1) {
            return self::POSTMASTER.substr($email, strlen(self::POSTMASTER));
        }

        return $email;
    }

    private function isFull(Session $session, string $email, Configuration $config): bool
    {
        return count($session->recipients) >= $config->maxRecipients
            && ! in_array($email, $session->recipients, true);
    }

    private function accept(Session $session, string $email, Configuration $config): ?Reply
    {
        if ($config->acceptRecipient === null) {
            return null;
        }

        try {
            $accepted = ($config->acceptRecipient)($email, $session);

            if (! is_bool($accepted)) {
                throw new UnexpectedValueException('Recipient callback must return a boolean.');
            }
        } catch (Throwable) {
            error_log('SMTP recipient callback failed.');

            return Status::PROCESSING_ERROR->reply();
        }

        return $accepted ? null : Status::MAILBOX_UNAVAILABLE->reply();
    }
}
