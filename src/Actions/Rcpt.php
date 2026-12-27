<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\EnvelopePath;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;
use Throwable;
use UnexpectedValueException;

class Rcpt implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($session->getSender() === null) {
            return Status::BAD_SEQUENCE->reply();
        }

        if (! preg_match('/^TO:[ \t]*(<.*)$/iD', $argument, $matches)
            || ($path = EnvelopePath::parse($matches[1])) === null || $path->address === '' || $path->parameters !== '') {
            return Status::PARAMETERS_ERROR->reply('RCPT TO:<address>');
        }

        $email = $path->address;
        $postmaster = strcasecmp($email, 'postmaster') === 0;

        if ($postmaster) {
            $alias = 'postmaster@'.$config->hostname;
            $email = strlen($alias) <= 254 ? $alias : 'postmaster';
        } else {
            $email = $path->mailbox();
            if ($email !== null && preg_match('/^postmaster@/i', $email)) {
                $email = 'postmaster'.substr($email, strlen('postmaster'));
            }
        }

        if ($email === null || $email === '') {
            return Status::MAILBOX_NAME_ERROR->reply();
        }

        if (count($session->getRecipients()) >= $config->maxRecipients && ! in_array($email, $session->getRecipients(), true)) {
            return Status::INSUFFICIENT_STORAGE->reply('Too many recipients');
        }

        try {
            if ($config->acceptRecipient !== null) {
                $accepted = ($config->acceptRecipient)($email, $session);
                if (! is_bool($accepted)) {
                    throw new UnexpectedValueException('Recipient callback must return a boolean.');
                }
                if ($accepted === false) {
                    return Status::MAILBOX_UNAVAILABLE->reply();
                }
            }
        } catch (Throwable) {
            error_log('SMTP recipient callback failed.');

            return Status::PROCESSING_ERROR->reply();
        }

        $session->addRecipient($email);

        return Status::SUCCESS->reply();
    }
}
