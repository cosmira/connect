<?php

namespace Cosmira\Connect;

enum Status: string
{
    case HELP = '214';
    case READY = '220';
    case SERVICE_CLOSING = '221';
    case AUTH_SUCCESS = '235';
    case SUCCESS = '250';
    case CANNOT_VERIFY = '252';
    case AUTH_CHALLENGE = '334';
    case START_MAIL_INPUT = '354';
    case TEMP_SERVICE_UNAVAILABLE = '421';
    case MAILBOX_BUSY = '450';
    case PROCESSING_ERROR = '451';
    case INSUFFICIENT_STORAGE = '452';
    case TEMPORARY_FAILURE = '454';
    case COMMAND_UNRECOGNIZED = '500';
    case PARAMETERS_ERROR = '501';
    case COMMAND_NOT_IMPLEMENTED = '502';
    case BAD_SEQUENCE = '503';
    case COMMAND_NOT_SUPPORTED = '504';
    case AUTH_REQUIRED = '530';
    case AUTH_FAILED = '535';
    case MAILBOX_UNAVAILABLE = '550';
    case USER_NOT_LOCAL = '551';
    case ACTION_ABORTED = '552';
    case MAILBOX_NAME_ERROR = '553';
    case TRANSACTION_FAILED = '554';
    case MAIL_PARAMETER_UNSUPPORTED = '555';

    public function message(): string
    {
        return match ($this) {
            self::READY                      => 'Ready',
            self::HELP                       => 'Help',
            self::AUTH_SUCCESS               => '2.7.0 Authentication successful',
            self::CANNOT_VERIFY              => 'Cannot VRFY user, but will accept message and attempt delivery',
            self::AUTH_CHALLENGE             => '',
            self::TEMPORARY_FAILURE          => '4.7.0 Authentication temporarily unavailable',
            self::MAIL_PARAMETER_UNSUPPORTED => 'MAIL FROM parameter not supported',
            self::SUCCESS                    => 'OK',
            self::START_MAIL_INPUT           => 'Start mail input; end with <CRLF>.<CRLF>',
            self::SERVICE_CLOSING            => 'Bye',
            self::TEMP_SERVICE_UNAVAILABLE   => 'Service not available',
            self::MAILBOX_BUSY               => 'Requested mail action not taken: mailbox busy',
            self::PROCESSING_ERROR           => 'Requested action aborted: local error in processing',
            self::INSUFFICIENT_STORAGE       => 'Insufficient system storage',
            self::COMMAND_UNRECOGNIZED       => 'Syntax error, command unrecognized',
            self::PARAMETERS_ERROR           => 'Syntax error in parameters',
            self::COMMAND_NOT_IMPLEMENTED    => 'Command not implemented',
            self::BAD_SEQUENCE               => 'Bad sequence of commands',
            self::COMMAND_NOT_SUPPORTED      => 'Command parameter not implemented',
            self::MAILBOX_UNAVAILABLE        => 'Requested action not taken: mailbox unavailable',
            self::USER_NOT_LOCAL             => 'User not local; try a different path',
            self::ACTION_ABORTED             => 'Requested mail action aborted: exceeded storage allocation',
            self::MAILBOX_NAME_ERROR         => 'Requested action not taken: mailbox name not allowed',
            self::TRANSACTION_FAILED         => 'Transaction failed',
            self::AUTH_REQUIRED              => '5.7.0 Authentication required',
            self::AUTH_FAILED                => '5.7.8 Authentication credentials invalid',
        };
    }

    public function reply(string ...$lines): Reply
    {
        return new Reply($this, $lines === [] ? [$this->message()] : array_values($lines));
    }
}
