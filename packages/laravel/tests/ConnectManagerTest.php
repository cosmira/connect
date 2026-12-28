<?php

namespace Cosmira\Connect\Laravel\Tests;

use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Laravel\Server\ConnectManager;
use Cosmira\Connect\Laravel\Tests\Fixtures\InvalidHandler;
use Cosmira\Connect\Laravel\Tests\Fixtures\PasswordAuthenticationHandler;
use Cosmira\Connect\Laravel\Tests\Fixtures\RecipientPolicyHandler;
use Cosmira\Connect\Laravel\Tests\Fixtures\RecordingMessageHandler;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\Session;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ConnectManagerTest extends TestCase
{
    public function test_configuration_maps_config_to_library_options(): void
    {
        config()->set('connect.hostname', 'smtp.example.com');
        config()->set('connect.address', '127.0.0.2');
        config()->set('connect.port', 2526);
        config()->set('connect.max_connections', 25);
        config()->set('connect.max_per_ip', 5);
        config()->set('connect.max_recipients', 50);
        config()->set('connect.max_message_bytes', 1_000_000);
        config()->set('connect.buffer_bytes', 32_768);
        config()->set('connect.idle_timeout', 120);
        config()->set('connect.tls_timeout', 15);
        config()->set('connect.close_timeout', 3);
        config()->set('connect.session_timeout', 300);
        config()->set('connect.max_auth_attempts', 4);
        config()->set('connect.auth_window', 30);

        $configuration = $this->app->make(ConnectManager::class)->configuration();

        $this->assertSame('smtp.example.com', $configuration->hostname);
        $this->assertSame('127.0.0.2', $configuration->address);
        $this->assertSame(2526, $configuration->port);
        $this->assertSame(25, $configuration->maxConnections);
        $this->assertSame(5, $configuration->maxPerIp);
        $this->assertSame(50, $configuration->maxRecipients);
        $this->assertSame(1_000_000, $configuration->maxMessageBytes);
        $this->assertSame(32_768, $configuration->bufferBytes);
        $this->assertSame(120, $configuration->idleTimeout);
        $this->assertSame(15, $configuration->tlsTimeout);
        $this->assertSame(3, $configuration->closeTimeout);
        $this->assertSame(300, $configuration->sessionTimeout);
        $this->assertSame(4, $configuration->maxAuthAttempts);
        $this->assertSame(30, $configuration->authWindow);
        $this->assertInstanceOf(LoggerInterface::class, $configuration->logger);
        $this->assertNull($configuration->tls);
        $this->assertNull($configuration->acceptRecipient);
        $this->assertNull($configuration->authenticate);
    }

    public function test_overrides_are_merged_into_configuration(): void
    {
        $configuration = $this->app->make(ConnectManager::class)->configuration([
            'port'     => '0',
            'hostname' => 'override.example.com',
            'tls'      => ['certificate' => null, 'private_key' => null],
        ]);

        $this->assertSame(0, $configuration->port);
        $this->assertSame('override.example.com', $configuration->hostname);
        $this->assertNull($configuration->tls);
    }

    public function test_message_handler_class_is_resolved_from_the_container(): void
    {
        $handler = new RecordingMessageHandler;
        $this->app->instance(RecordingMessageHandler::class, $handler);
        config()->set('connect.handlers.message', RecordingMessageHandler::class);

        $configuration = $this->app->make(Configuration::class);
        $message = new IncomingMessage('sender@example.com', ['recipient@example.com'], 'Hello', 'client.example');
        ($configuration->onMessage)($message);

        $this->assertSame([$message], $handler->messages);
    }

    public function test_message_handler_closure_is_used_directly(): void
    {
        $received = null;
        config()->set('connect.handlers.message', function (IncomingMessage $message) use (&$received): void {
            $received = $message;
        });

        $message = new IncomingMessage('sender@example.com', ['recipient@example.com'], 'Hello', 'client.example');
        ($this->app->make(Configuration::class)->onMessage)($message);

        $this->assertSame($message, $received);
    }

    public function test_default_message_handler_logs_accepted_messages(): void
    {
        $logger = new class extends AbstractLogger
        {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };
        $this->app->instance(LoggerInterface::class, $logger);
        config()->set('connect.logging.level', 'notice');

        $message = new IncomingMessage(
            'sender@example.com',
            ['recipient@example.com'],
            'Secret body',
            'client.example',
            'user@example.com',
            '192.0.2.1',
        );
        ($this->app->make(Configuration::class)->onMessage)($message);

        $this->assertCount(1, $logger->records);
        [$level, $text, $context] = $logger->records[0];
        $this->assertSame('notice', $level);
        $this->assertSame('Incoming SMTP message accepted.', $text);
        $this->assertSame('sender@example.com', $context['sender']);
        $this->assertSame(['recipient@example.com'], $context['recipients']);
        $this->assertSame(11, $context['size']);
        $this->assertSame('client.example', $context['client_hostname']);
        $this->assertSame('user@example.com', $context['authenticated_identity']);
        $this->assertSame('192.0.2.1', $context['peer_address']);
        $this->assertStringNotContainsString('Secret body', json_encode($context));
    }

    public function test_recipient_and_authentication_handlers_are_resolved(): void
    {
        config()->set('connect.handlers.recipient', RecipientPolicyHandler::class);
        config()->set('connect.handlers.authenticate', PasswordAuthenticationHandler::class);

        $configuration = $this->app->make(Configuration::class);
        $session = $this->createMock(Session::class);

        $this->assertNotNull($configuration->acceptRecipient);
        $this->assertTrue(($configuration->acceptRecipient)('postmaster@example.com', $session));
        $this->assertFalse(($configuration->acceptRecipient)('other@example.com', $session));
        $this->assertNotNull($configuration->authenticate);
        $this->assertTrue(($configuration->authenticate)('user@example.com', 'secret'));
        $this->assertFalse(($configuration->authenticate)('user@example.com', 'wrong'));
    }

    public function test_recipient_and_authentication_handlers_accept_callables(): void
    {
        config()->set('connect.handlers.recipient', fn (string $recipient): bool => str_ends_with($recipient, '@example.com'));
        config()->set('connect.handlers.authenticate', fn (string $username, string $password): bool => $username === $password);

        $configuration = $this->app->make(Configuration::class);
        $session = $this->createMock(Session::class);

        $this->assertTrue(($configuration->acceptRecipient)('user@example.com', $session));
        $this->assertFalse(($configuration->acceptRecipient)('user@other.test', $session));
        $this->assertTrue(($configuration->authenticate)('same', 'same'));
        $this->assertFalse(($configuration->authenticate)('a', 'b'));
    }

    public function test_invalid_handler_is_rejected(): void
    {
        config()->set('connect.handlers.recipient', InvalidHandler::class);

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(Configuration::class);
    }

    public function test_null_message_handler_is_rejected(): void
    {
        config()->set('connect.handlers.message', null);

        $this->expectException(InvalidArgumentException::class);
        $this->app->make(Configuration::class);
    }

    public function test_tls_is_built_from_certificate_and_private_key(): void
    {
        $directory = sys_get_temp_dir().'/connect-laravel-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            openssl_pkey_export($key, $privateKey);
            $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
            $certificate = openssl_csr_sign($csr, null, $key, 365);
            openssl_x509_export($certificate, $certificatePem);

            $certificatePath = $directory.'/certificate.pem';
            $privateKeyPath = $directory.'/private-key.pem';
            file_put_contents($certificatePath, $certificatePem);
            file_put_contents($privateKeyPath, $privateKey);

            config()->set('connect.tls.certificate', $certificatePath);
            config()->set('connect.tls.private_key', $privateKeyPath);

            $this->assertInstanceOf(Tls::class, $this->app->make(Configuration::class)->tls);
        } finally {
            @unlink($directory.'/certificate.pem');
            @unlink($directory.'/private-key.pem');
            @rmdir($directory);
        }
    }

    public function test_partial_tls_configuration_is_rejected(): void
    {
        config()->set('connect.tls.certificate', '/path/to/certificate.pem');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Both the TLS certificate and private key are required.');
        $this->app->make(Configuration::class);
    }

    public function test_logger_can_be_disabled(): void
    {
        $manager = $this->app->make(ConnectManager::class);

        $this->assertInstanceOf(LoggerInterface::class, $manager->logger());

        config()->set('connect.logging.enabled', false);
        $this->assertInstanceOf(NullLogger::class, $manager->logger());
    }
}
