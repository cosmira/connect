<?php

namespace Cosmira\Connect\Laravel\Console;

use Cosmira\Connect\Laravel\Server\ConnectManager;
use Illuminate\Console\Command;

class ServeCommand extends Command
{
    protected $signature = 'connect:serve
        {--host= : The IP address to bind to}
        {--port= : The port to listen on}
        {--hostname= : The hostname announced in the SMTP greeting}
        {--tls-cert= : Path to the TLS certificate}
        {--tls-key= : Path to the TLS private key}
        {--max-connections= : Maximum number of simultaneous connections}
        {--max-per-ip= : Maximum simultaneous connections per IP address}
        {--max-recipients= : Maximum recipients per message}
        {--max-message-bytes= : Maximum message size in bytes}
        {--idle-timeout= : Idle timeout in seconds}
        {--tls-timeout= : TLS handshake timeout in seconds}
        {--close-timeout= : Connection close timeout in seconds}
        {--session-timeout= : Maximum connection lifetime in seconds}
        {--max-auth-attempts= : Maximum AUTH exchanges per IP within the window}
        {--auth-window= : AUTH rate-limit window in seconds}';

    protected $description = 'Run the Connect SMTP server';

    public function handle(ConnectManager $connect): int
    {
        $connect->listener($this->overrides())->run();

        return self::SUCCESS;
    }

    private function overrides(): array
    {
        $overrides = array_filter([
            'address'           => $this->option('host'),
            'port'              => $this->option('port'),
            'hostname'          => $this->option('hostname'),
            'max_connections'   => $this->option('max-connections'),
            'max_per_ip'        => $this->option('max-per-ip'),
            'max_recipients'    => $this->option('max-recipients'),
            'max_message_bytes' => $this->option('max-message-bytes'),
            'idle_timeout'      => $this->option('idle-timeout'),
            'tls_timeout'       => $this->option('tls-timeout'),
            'close_timeout'     => $this->option('close-timeout'),
            'session_timeout'   => $this->option('session-timeout'),
            'max_auth_attempts' => $this->option('max-auth-attempts'),
            'auth_window'       => $this->option('auth-window'),
        ], 'filled');

        $tls = array_filter([
            'certificate' => $this->option('tls-cert'),
            'private_key' => $this->option('tls-key'),
        ], 'filled');

        if ($tls !== []) {
            $overrides['tls'] = $tls;
        }

        return $overrides;
    }
}
