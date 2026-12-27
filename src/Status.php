<?php

namespace Cosmira\Connect;

enum Status: int
{
    case HELP = 214;
    case READY = 220;
    case SERVICE_CLOSING = 221;
    case AUTH_SUCCESS = 235;
    case SUCCESS = 250;
    case CANNOT_VERIFY = 252;
    case AUTH_CHALLENGE = 334;
    case START_MAIL_INPUT = 354;
    case TEMP_SERVICE_UNAVAILABLE = 421;
    case MAILBOX_BUSY = 450;
    case PROCESSING_ERROR = 451;
    case INSUFFICIENT_STORAGE = 452;
    case TEMPORARY_FAILURE = 454;
    case COMMAND_UNRECOGNIZED = 500;
    case PARAMETERS_ERROR = 501;
    case COMMAND_NOT_IMPLEMENTED = 502;
    case BAD_SEQUENCE = 503;
    case COMMAND_NOT_SUPPORTED = 504;
    case AUTH_REQUIRED = 530;
    case AUTH_FAILED = 535;
    case MAILBOX_UNAVAILABLE = 550;
    case USER_NOT_LOCAL = 551;
    case ACTION_ABORTED = 552;
    case MAILBOX_NAME_ERROR = 553;
    case TRANSACTION_FAILED = 554;
    case MAIL_PARAMETER_UNSUPPORTED = 555;

    public function message(): string
    {
        return match ($this) {
            self::HELP                       => 'Help',
            self::READY                      => 'Ready',
            self::SERVICE_CLOSING            => 'Bye',
            self::AUTH_SUCCESS               => 'Authentication successful',
            self::SUCCESS                    => 'OK',
            self::CANNOT_VERIFY              => 'Cannot VRFY user, but will accept message and attempt delivery',
            self::AUTH_CHALLENGE             => '',
            self::START_MAIL_INPUT           => 'Start mail input; end with <CRLF>.<CRLF>',
            self::TEMP_SERVICE_UNAVAILABLE   => 'Service not available',
            self::MAILBOX_BUSY               => 'Requested mail action not taken: mailbox busy',
            self::PROCESSING_ERROR           => 'Requested action aborted: local error in processing',
            self::INSUFFICIENT_STORAGE       => 'Insufficient system storage',
            self::TEMPORARY_FAILURE          => 'Authentication temporarily unavailable',
            self::COMMAND_UNRECOGNIZED       => 'Syntax error, command unrecognized',
            self::PARAMETERS_ERROR           => 'Syntax error in parameters',
            self::COMMAND_NOT_IMPLEMENTED    => 'Command not implemented',
            self::BAD_SEQUENCE               => 'Bad sequence of commands',
            self::COMMAND_NOT_SUPPORTED      => 'Command parameter not implemented',
            self::AUTH_REQUIRED              => 'Authentication required',
            self::AUTH_FAILED                => 'Authentication credentials invalid',
            self::MAILBOX_UNAVAILABLE        => 'Requested action not taken: mailbox unavailable',
            self::USER_NOT_LOCAL             => 'User not local; try a different path',
            self::ACTION_ABORTED             => 'Requested mail action aborted: exceeded storage allocation',
            self::MAILBOX_NAME_ERROR         => 'Requested action not taken: mailbox name not allowed',
            self::TRANSACTION_FAILED         => 'Transaction failed',
            self::MAIL_PARAMETER_UNSUPPORTED => 'Unsupported option',
        };
    }

    public function enhanced(): string
    {
        return match ($this) {
            self::HELP, self::READY, self::SERVICE_CLOSING, self::SUCCESS                         => '2.0.0',
            self::AUTH_CHALLENGE                                                                  => '',
            self::START_MAIL_INPUT                                                                => '3.0.0',
            self::CANNOT_VERIFY                                                                   => '2.5.2',
            self::AUTH_SUCCESS                                                                    => '2.7.0',
            self::TEMP_SERVICE_UNAVAILABLE                                                        => '4.3.0',
            self::MAILBOX_BUSY                                                                    => '4.2.0',
            self::PROCESSING_ERROR                                                                => '4.3.0',
            self::INSUFFICIENT_STORAGE                                                            => '4.5.3',
            self::TEMPORARY_FAILURE                                                               => '4.7.0',
            self::COMMAND_UNRECOGNIZED                                                            => '5.5.2',
            self::PARAMETERS_ERROR, self::COMMAND_NOT_SUPPORTED, self::MAIL_PARAMETER_UNSUPPORTED => '5.5.4',
            self::COMMAND_NOT_IMPLEMENTED, self::BAD_SEQUENCE                                     => '5.5.1',
            self::AUTH_REQUIRED                                                                   => '5.7.0',
            self::AUTH_FAILED                                                                     => '5.7.8',
            self::MAILBOX_UNAVAILABLE                                                             => '5.1.1',
            self::USER_NOT_LOCAL                                                                  => '5.7.1',
            self::ACTION_ABORTED                                                                  => '5.3.4',
            self::MAILBOX_NAME_ERROR                                                              => '5.1.3',
            self::TRANSACTION_FAILED                                                              => '5.5.1',
        };
    }

    public function reply(string ...$lines): Reply
    {
        return new Reply($this, $lines === [] ? [$this->message()] : array_values($lines));
    }
}
