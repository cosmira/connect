<?php

namespace Cosmira\Connect\Protocol;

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

    private const MESSAGES = [
        'HELP'                       => 'Help',
        'READY'                      => 'Ready',
        'SERVICE_CLOSING'            => 'Bye',
        'AUTH_SUCCESS'               => 'Authentication successful',
        'SUCCESS'                    => 'OK',
        'CANNOT_VERIFY'              => 'Cannot VRFY user, but will accept message '
            .'and attempt delivery',
        'AUTH_CHALLENGE'             => '',
        'START_MAIL_INPUT'           => 'Start mail input; end with <CRLF>.<CRLF>',
        'TEMP_SERVICE_UNAVAILABLE'   => 'Service not available',
        'MAILBOX_BUSY'               => 'Requested mail action not taken: mailbox busy',
        'PROCESSING_ERROR'           => 'Requested action aborted: local error in processing',
        'INSUFFICIENT_STORAGE'       => 'Insufficient system storage',
        'TEMPORARY_FAILURE'          => 'Authentication temporarily unavailable',
        'COMMAND_UNRECOGNIZED'       => 'Syntax error, command unrecognized',
        'PARAMETERS_ERROR'           => 'Syntax error in parameters',
        'COMMAND_NOT_IMPLEMENTED'    => 'Command not implemented',
        'BAD_SEQUENCE'               => 'Bad sequence of commands',
        'COMMAND_NOT_SUPPORTED'      => 'Command parameter not implemented',
        'AUTH_REQUIRED'              => 'Authentication required',
        'AUTH_FAILED'                => 'Authentication credentials invalid',
        'MAILBOX_UNAVAILABLE'        => 'Requested action not taken: mailbox unavailable',
        'USER_NOT_LOCAL'             => 'User not local; try a different path',
        'ACTION_ABORTED'             => 'Mail action aborted: exceeded storage allocation',
        'MAILBOX_NAME_ERROR'         => 'Requested action not taken: mailbox name not allowed',
        'TRANSACTION_FAILED'         => 'Transaction failed',
        'MAIL_PARAMETER_UNSUPPORTED' => 'Unsupported option',
    ];

    private const ENHANCED = [
        'HELP'                       => '2.0.0',
        'READY'                      => '2.0.0',
        'SERVICE_CLOSING'            => '2.0.0',
        'AUTH_SUCCESS'               => '2.7.0',
        'SUCCESS'                    => '2.0.0',
        'CANNOT_VERIFY'              => '2.5.2',
        'AUTH_CHALLENGE'             => '',
        'START_MAIL_INPUT'           => '3.0.0',
        'TEMP_SERVICE_UNAVAILABLE'   => '4.3.0',
        'MAILBOX_BUSY'               => '4.2.0',
        'PROCESSING_ERROR'           => '4.3.0',
        'INSUFFICIENT_STORAGE'       => '4.5.3',
        'TEMPORARY_FAILURE'          => '4.7.0',
        'COMMAND_UNRECOGNIZED'       => '5.5.2',
        'PARAMETERS_ERROR'           => '5.5.4',
        'COMMAND_NOT_IMPLEMENTED'    => '5.5.1',
        'BAD_SEQUENCE'               => '5.5.1',
        'COMMAND_NOT_SUPPORTED'      => '5.5.4',
        'AUTH_REQUIRED'              => '5.7.0',
        'AUTH_FAILED'                => '5.7.8',
        'MAILBOX_UNAVAILABLE'        => '5.1.1',
        'USER_NOT_LOCAL'             => '5.7.1',
        'ACTION_ABORTED'             => '5.3.4',
        'MAILBOX_NAME_ERROR'         => '5.1.3',
        'TRANSACTION_FAILED'         => '5.5.1',
        'MAIL_PARAMETER_UNSUPPORTED' => '5.5.4',
    ];

    public function message(): string
    {
        return self::MESSAGES[$this->name];
    }

    public function enhanced(): string
    {
        return self::ENHANCED[$this->name];
    }

    public function reply(string ...$lines): Reply
    {
        return new Reply($this, $lines === [] ? [$this->message()] : array_values($lines));
    }
}
