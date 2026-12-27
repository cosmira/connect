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

        $parameters = trim($path->parameters);
        $tokens = $parameters === '' ? [] : (preg_split('/[ \t]+/', $parameters) ?: []);

        if ($tokens !== [] && ! $session->hasExtendedGreeting()) {
            return Status::MAIL_PARAMETER_UNSUPPORTED->reply('Unsupported option: '.$tokens[0]);
        }

        $declaredUtf8 = false;
        $declaredSize = false;
        $declaredBody = false;
        $declaredAuth = false;
        $authSyntaxInvalid = false;
        $sizeLimitExceeded = false;

        foreach ($tokens as $token) {
            $upper = strtoupper($token);
            $position = strpos($token, '=');
            $keyword = $position === false ? $upper : strtoupper(substr($token, 0, $position));
            $value = $position === false ? null : substr($token, $position + 1);

            switch ($keyword) {
                case 'SMTPUTF8':
                    if ($value !== null) {
                        return Status::PARAMETERS_ERROR->reply('Bad SMTPUTF8 parameter syntax');
                    }
                    if ($declaredUtf8) {
                        return Status::PARAMETERS_ERROR->reply('Duplicate SMTPUTF8 parameter');
                    }
                    $declaredUtf8 = true;
                    break;

                case 'SIZE':
                    if ($value === null || $value === '' || ! ctype_digit($value)) {
                        return Status::PARAMETERS_ERROR->reply('Bad message size syntax');
                    }
                    if ($declaredSize) {
                        return Status::PARAMETERS_ERROR->reply('Duplicate SIZE parameter');
                    }
                    $declaredSize = true;
                    $normalized = ltrim($value, '0');
                    $normalized = $normalized === '' ? '0' : $normalized;
                    $limit = (string) $config->maxMessageBytes;
                    if (strlen($normalized) > strlen($limit)
                        || (strlen($normalized) === strlen($limit) && strcmp($normalized, $limit) > 0)) {
                        $sizeLimitExceeded = true;
                    }
                    break;

                case 'BODY':
                    if ($value === null || ! in_array(strtoupper($value), ['7BIT', '8BITMIME'], true)) {
                        return Status::MAIL_PARAMETER_UNSUPPORTED->reply('Unsupported option: '.$token);
                    }
                    if ($declaredBody) {
                        return Status::PARAMETERS_ERROR->reply('Duplicate BODY parameter');
                    }
                    $declaredBody = true;
                    break;

                case 'AUTH':
                    if ($value === null || $config->authenticate === null || ! $session->isSecure()) {
                        return Status::MAIL_PARAMETER_UNSUPPORTED->reply('Unsupported option: '.$token);
                    }
                    if ($declaredAuth) {
                        return Status::PARAMETERS_ERROR->reply('Duplicate AUTH parameter');
                    }
                    // RFC 4954 permits parsing and discarding untrusted submitter assertions.
                    if (! preg_match('/^(?:[\x21-\x2a\x2c-\x3c\x3e-\x7e]|\+[0-9a-f]{2})+$/iD', $value)) {
                        $authSyntaxInvalid = true;
                        break;
                    }
                    $declaredAuth = true;
                    break;

                default:
                    if ($declaredAuth && $position === false) {
                        // A bare word after AUTH= continues the malformed value.
                        $authSyntaxInvalid = true;
                        break 2;
                    }

                    return Status::MAIL_PARAMETER_UNSUPPORTED->reply('Unsupported option: '.$token);
            }
        }

        if ($authSyntaxInvalid) {
            return Status::PARAMETERS_ERROR->reply('Invalid AUTH parameter');
        }

        if ($sizeLimitExceeded) {
            return Status::ACTION_ABORTED->reply('Message size exceeds fixed limit');
        }

        $hasNonAscii = preg_match('/[^\x00-\x7f]/', $path->address) === 1;
        $allowUtf8 = $declaredUtf8;

        if ($hasNonAscii && ! $allowUtf8) {
            return Status::MAILBOX_NAME_ERROR->reply('5.6.7 Must declare SMTPUTF8 to send unicode address');
        }

        $email = $path->mailbox($allowUtf8);

        if ($email === null) {
            return Status::MAILBOX_NAME_ERROR->reply();
        }

        $session->setSender($email);

        if ($declaredUtf8) {
            $session->useSmtpUtf8();
        }

        return Status::SUCCESS->reply('2.1.0 Ok');
    }
}
