<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\EnvelopePath;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Mail implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($session->requiresAuthentication() && $session->getAuthenticatedIdentity() === null) {
            return Status::AUTH_REQUIRED->reply();
        }

        if ($session->getClientHostname() === null || $session->getSender() !== null) {
            return Status::BAD_SEQUENCE->reply();
        }

        if (! preg_match('/^FROM:[ \t]*(<.*)$/iD', $argument, $matches)
            || ($path = EnvelopePath::parse($matches[1])) === null) {
            return Status::PARAMETERS_ERROR->reply('MAIL FROM:<address>');
        }

        $parameters = $path->parameters;

        if ($parameters !== '') {
            if ($config->authenticate === null
                || ! $session->hasExtendedGreeting()
                || ! $session->isSecure()
                || ! preg_match('/^AUTH=/i', $parameters)
            ) {
                return Status::MAIL_PARAMETER_UNSUPPORTED->reply();
            }

            // RFC 4954 permits parsing and discarding untrusted submitter assertions.
            if (! preg_match('/^AUTH=(?:[\x21-\x2a\x2c-\x3c\x3e-\x7e]|\+[0-9a-f]{2})+$/iD', $parameters)) {
                return Status::PARAMETERS_ERROR->reply('Invalid AUTH parameter');
            }
        }

        $email = $path->mailbox();
        if ($email === null) {
            return Status::MAILBOX_NAME_ERROR->reply();
        }

        $session->setSender($email);

        return Status::SUCCESS->reply();
    }
}
