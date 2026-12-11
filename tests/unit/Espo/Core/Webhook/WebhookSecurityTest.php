<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace tests\unit\Espo\Core\Webhook;

use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Error;
use Espo\Core\HttpClient;
use Espo\Core\HttpClient\ConnectErrorReason;
use Espo\Core\HttpClient\Exceptions\ConnectException;
use Espo\Core\HttpClient\Exceptions\NotAllowedInternalHost;
use Espo\Core\HttpClient\Exceptions\SendException;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Cache\DataCacheAccess;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Core\Webhook\AddressUtil;
use Espo\Core\Webhook\Manager;
use Espo\Core\Webhook\Options as WebhookOptions;
use Espo\Core\Webhook\Queue;
use Espo\Core\Webhook\Sender;
use Espo\Entities\User;
use Espo\Entities\Webhook;
use Espo\Entities\WebhookEventQueueItem;
use Espo\Entities\WebhookQueueItem;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use SensitiveParameter;
use stdClass;

class WebhookSecurityTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function disallowedAllowedListUrlProvider(): array
    {
        return [
            'gopher with explicit port' => ['gopher://internal.service:8080/_PING'],
            'ftp with explicit port' => ['ftp://internal.service:8080/file'],
            'file with explicit port' => ['file://internal.service:8080/etc/passwd'],
            'dict with explicit port' => ['dict://internal.service:8080/stat'],
            'ldap with explicit port' => ['ldap://internal.service:8080/dc=example'],
            'backslash parser differential' => ['http://127.0.0.1:8080\@internal.service:8080/hook'],
            'double at parser differential' => ['http://a@127.0.0.1@internal.service:8080/hook'],
            'embedded userinfo credentials' => ['http://user:pass@internal.service:8080/hook'],
            'zero port' => ['http://internal.service:0/hook'],
            'crlf injection' => ["http://internal.service:8080/hook\r\nX-Injected: 1"],
            'leading whitespace' => [' http://internal.service:8080/hook'],
            'ipv4-mapped ipv6 vs ipv4 allowlist' => ['http://[::ffff:127.0.0.1]:8080/hook'],
        ];
    }

    #[DataProvider('disallowedAllowedListUrlProvider')]
    public function testAddressUtilRejectsNonHttpOrMalformedUrlsEvenWhenHostPortAllowlisted(string $url): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->with('webhookAllowedAddressList')
            ->willReturn(['internal.service:8080', '127.0.0.1:8080']);

        $addressUtil = new AddressUtil($config);

        $this->assertFalse($addressUtil->isAllowedUrl($url));
    }

    public function testAddressUtilNormalizesSchemeAndHostCaseForValidUrls(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->with('webhookAllowedAddressList')
            ->willReturn(['Internal.Service:443', '[::1]:8080']);

        $addressUtil = new AddressUtil($config);

        $this->assertTrue($addressUtil->isAllowedUrl('https://internal.service/hook'));
        $this->assertTrue($addressUtil->isAllowedUrl('HTTPS://INTERNAL.SERVICE/hook'));
        $this->assertTrue($addressUtil->isAllowedUrl('https://internal.service:443/hook'));
        $this->assertTrue($addressUtil->isAllowedUrl('http://[::1]:8080/hook'));
        $this->assertFalse($addressUtil->isAllowedUrl('http://internal.service/hook'));
        $this->assertFalse($addressUtil->isAllowedUrl('http://[::1]/hook'));
    }

    public function testAddressUtilMatchAllowedAddressReturnsSingleNormalizedMatch(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->with('webhookAllowedAddressList')
            ->willReturn(['Internal-Erp.Corp:443', 'internal-billing.corp:8443', '[::1]:8080']);

        $addressUtil = new AddressUtil($config);

        $this->assertSame('internal-erp.corp:443', $addressUtil->matchAllowedAddress('https://INTERNAL-ERP.CORP/hook'));
        $this->assertSame('[::1]:8080', $addressUtil->matchAllowedAddress('http://[::1]:8080/hook'));
        $this->assertNull($addressUtil->matchAllowedAddress('https://other.corp/hook'));
        $this->assertNull($addressUtil->matchAllowedAddress('gopher://internal-erp.corp:443/_PING'));
    }

    public function testSenderRejectsInactiveWebhook(): void
    {
        $config = $this->createMock(Config::class);
        $urlCheck = new UrlCheck(new HostCheck());
        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);

        $clientFactory->expects($this->never())->method('create');

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(false);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $this->expectException(Error::class);

        $sender->send($webhook, [['id' => '1']]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeWebhookUrlProvider(): array
    {
        return [
            'file scheme' => ['file:///etc/passwd'],
            'gopher scheme' => ['gopher://93.184.216.34:70/_GET'],
            'ftp scheme' => ['ftp://93.184.216.34/pub'],
            'dict scheme' => ['dict://93.184.216.34:2628/SHOW'],
            'userinfo credentials' => ['https://user:supersecret@93.184.216.34/hook'],
            'backslash differential' => ['http://127.0.0.1\@93.184.216.34/hook'],
            'port zero' => ['https://93.184.216.34:0/hook'],
            'crlf in url' => ["https://93.184.216.34/hook\r\nX-Injected: 1"],
            'loopback ipv4' => ['http://127.0.0.1/hook'],
            'aws metadata ipv4' => ['http://169.254.169.254/latest/meta-data/'],
            'zero address' => ['http://0.0.0.0/hook'],
            'rfc1918 10/8' => ['http://10.0.0.1/hook'],
            'rfc1918 172.16/12' => ['http://172.16.0.1/hook'],
            'rfc1918 192.168/16' => ['http://192.168.1.1/hook'],
            'cgnat 100.64/10' => ['http://100.64.0.1/hook'],
            'alibaba metadata' => ['http://100.100.100.200/latest/meta-data/'],
            'multicast ipv4' => ['http://224.0.0.1/hook'],
            'ipv6 loopback' => ['http://[::1]/hook'],
            'ipv4-mapped ipv6 loopback' => ['http://[::ffff:127.0.0.1]/hook'],
            'ipv4-mapped ipv6 metadata' => ['http://[::ffff:169.254.169.254]/hook'],
            'ipv6 ula fc00' => ['http://[fc00::1]/hook'],
            'aws ipv6 metadata' => ['http://[fd00:ec2::254]/latest/meta-data/'],
            'ipv6 link-local fe80' => ['http://[fe80::1]/hook'],
            'hex ip loopback' => ['http://0x7f000001/hook'],
            'shorthand ip loopback' => ['http://127.1/hook'],
            'decimal ip loopback' => ['http://2130706433/hook'],
            'octal ip loopback' => ['http://0177.0.0.1/hook'],
            'trailing dot ip loopback' => ['http://127.0.0.1./hook'],
            'localhost' => ['http://localhost/hook'],
            'localhost trailing dot' => ['http://localhost./hook'],
            'subdomain localhost' => ['http://api.localhost/hook'],
        ];
    }

    #[DataProvider('unsafeWebhookUrlProvider')]
    public function testSenderBlocksUnsafeAndInternalUrlsBeforeCreatingClient(string $url): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->never())->method('create');

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn($url);
        $webhook->method('getId')->willReturn('wh1');
        $webhook->method('getSecretKey')->willReturn('secret-key-123');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        try {
            $sender->send($webhook, [['id' => '1']]);
            $this->fail("Expected Error for unsafe URL: $url");
        } catch (Error $e) {
            $this->assertStringNotContainsString('supersecret', $e->getMessage());
            $this->assertStringNotContainsString('secret-key-123', $e->getMessage());
        }
    }

    public function testSenderDisablesRedirectsAndDoesNotExposeAllowlistToPublicUrls(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => ['internal-erp.corp:443'],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $capturedOptions = null;
        $capturedRequest = null;

        $client->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (RequestInterface $request) use (&$capturedRequest, $response): ResponseInterface {
                $capturedRequest = $request;

                return $response;
            });

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');
        $webhook->method('getSecretKey')->willReturn("secret\r\nInjected: yes");

        $sender = new Sender($config, $urlCheck, $clientFactory);
        $code = $sender->send($webhook, [['id' => '1']]);

        $this->assertSame(200, $code);
        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertFalse($capturedOptions->redirect->allow);
        $this->assertTrue($capturedOptions->internalHostRestriction->restrict);
        $this->assertSame([], $capturedOptions->internalHostRestriction->allowed);
        $this->assertInstanceOf(RequestInterface::class, $capturedRequest);
        $this->assertStringNotContainsString("\r", $capturedRequest->getHeaderLine('Signature'));
        $this->assertStringNotContainsString("\n", $capturedRequest->getHeaderLine('Signature'));
        $this->assertStringNotContainsString("\r", $capturedRequest->getHeaderLine('X-Signature'));
        $this->assertStringNotContainsString("\n", $capturedRequest->getHeaderLine('X-Signature'));
    }

    public function testSenderAllowsExplicitlyAllowlistedInternalUrlAndScopesAllowedList(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [
                    'Internal-Erp.Corp:443',
                    'internal-billing.corp:8443',
                    '10.0.0.5:9000',
                ],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $client->expects($this->once())->method('send')->willReturn($response);

        $capturedOptions = null;

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://internal-erp.corp/hook');
        $webhook->method('getId')->willReturn('wh1');
        $webhook->method('getSecretKey')->willReturn(null);

        $sender = new Sender($config, $urlCheck, $clientFactory);
        $code = $sender->send($webhook, [['id' => '1']]);

        $this->assertSame(200, $code);
        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertFalse($capturedOptions->redirect->allow);
        $this->assertTrue($capturedOptions->internalHostRestriction->restrict);
        $this->assertSame(['internal-erp.corp:443'], $capturedOptions->internalHostRestriction->allowed);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectStatusCodeProvider(): array
    {
        return [
            '301 Moved Permanently' => [301],
            '302 Found' => [302],
            '303 See Other' => [303],
            '307 Temporary Redirect' => [307],
            '308 Permanent Redirect' => [308],
        ];
    }

    #[DataProvider('redirectStatusCodeProvider')]
    public function testSenderDisablesRedirectsAndReturns3xxStatusCodeWithoutFollowing(int $statusCode): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);

        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())->method('send')->willReturn($response);

        $capturedOptions = null;

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $code = $sender->send($webhook, [['id' => '1']]);

        $this->assertSame($statusCode, $code);
        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertFalse($capturedOptions->redirect->allow);
    }

    public function testSenderDelegatesHostnameDnsCheckToHttpClientWithoutRedundantPreCheck(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrl')->willReturn(true);
        $urlCheck->expects($this->never())->method('isUrlAndNotInternal');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);

        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())->method('send')->willReturn($response);

        $capturedOptions = null;

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://hooks.example.com/webhook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);
        $code = $sender->send($webhook, [['id' => '1']]);

        $this->assertSame(200, $code);
        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertTrue($capturedOptions->internalHostRestriction->restrict);
        $this->assertSame([], $capturedOptions->internalHostRestriction->allowed);
        $this->assertFalse($capturedOptions->redirect->allow);
    }

    public function testSenderFailsClosedViaHttpClientWhenHostnameUnresolvableOrResolvesToInternalIp(): void
    {
        $cases = [
            'unresolvable dns' => ['https://nonexistent.invalid.espocrm-test/hook', []],
            'dns resolves to loopback' => ['https://rebind.example.com/hook', ['127.0.0.1']],
            'dns resolves to metadata ip' => ['https://rebind-meta.example.com/hook', ['169.254.169.254']],
        ];

        foreach ($cases as $label => [$url, $resolvedIps]) {
            $config = $this->createMock(Config::class);
            $config->method('get')->willReturnCallback(
                fn (string $key, mixed $default = null): mixed => match ($key) {
                    'webhookAllowedAddressList' => [],
                    default => $default,
                }
            );

            $stubHostCheck = new class ($resolvedIps) extends HostCheck {
                /**
                 * @param string[] $ips
                 */
                public function __construct(private array $ips) {}

                public function getHostIpAddresses(string $host): array
                {
                    return $this->ips;
                }
            };

            $clientUrlCheck = new UrlCheck($stubHostCheck);

            $senderUrlCheck = $this->createMock(UrlCheck::class);
            $senderUrlCheck->method('isUrl')->willReturn(true);
            $senderUrlCheck->expects($this->never())->method('isUrlAndNotInternal');

            $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
            $clientFactory->expects($this->once())
                ->method('create')
                ->willReturnCallback(
                    fn (HttpClient\Options $options): HttpClient\Client => new HttpClient\Client($options, $clientUrlCheck)
                );

            $webhook = $this->createMock(Webhook::class);
            $webhook->method('isActive')->willReturn(true);
            $webhook->method('getUrl')->willReturn($url);
            $webhook->method('getId')->willReturn('wh1');

            $sender = new Sender($config, $senderUrlCheck, $clientFactory);

            $thrown = false;

            try {
                $sender->send($webhook, [['id' => '1']]);
            } catch (Error $e) {
                $thrown = true;
                $this->assertSame('Webhook URL host is not allowed.', $e->getMessage(), "Case: $label");
            }

            $this->assertTrue($thrown, "Expected Error for case: $label");
        }
    }

    public function testSenderReturns408OnConnectTimeoutException(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())
            ->method('send')
            ->willThrowException(ConnectException::create(null, ConnectErrorReason::Timeout));

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $this->assertSame(408, $sender->send($webhook, [['id' => '1']]));
    }

    public function testSenderThrowsErrorOnNonTimeoutConnectException(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())
            ->method('send')
            ->willThrowException(ConnectException::create(null, null));

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Connect error.');

        $sender->send($webhook, [['id' => '1']]);
    }

    public function testSenderThrowsErrorOnGenericSendException(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())
            ->method('send')
            ->willThrowException(new class ('TLS failure') extends SendException {});

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Webhook request failed.');

        $sender->send($webhook, [['id' => '1']]);
    }

    public function testSenderWrapsNotAllowedInternalHostExceptionAsError(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())
            ->method('send')
            ->willThrowException(new NotAllowedInternalHost("Not allowed internal host in 'https://93.184.216.34/hook'."));

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);

        $this->expectException(Error::class);

        $sender->send($webhook, [['id' => '1']]);
    }

    public function testSenderEnforcesPositiveBoundedTimeouts(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                'webhookTimeout' => 0,
                'webhookConnectTimeout' => -5,
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $client->method('send')->willReturn($response);

        $capturedOptions = null;

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);
        $sender->send($webhook, [['id' => '1']]);

        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertSame(10, $capturedOptions->timeout);
        $this->assertSame(5, $capturedOptions->connectTimeout);
    }

    public function testSenderCapsExcessiveTimeouts(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                'webhookTimeout' => 99999,
                'webhookConnectTimeout' => 99999,
                default => $default,
            }
        );

        $urlCheck = new UrlCheck(new HostCheck());
        $client = $this->createMock(HttpClient\Client::class);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $client->method('send')->willReturn($response);

        $capturedOptions = null;

        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $webhook = $this->createMock(Webhook::class);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');
        $webhook->method('getId')->willReturn('wh1');

        $sender = new Sender($config, $urlCheck, $clientFactory);
        $sender->send($webhook, [['id' => '1']]);

        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertSame(60, $capturedOptions->timeout);
        $this->assertSame(30, $capturedOptions->connectTimeout);
    }

    public function testSenderMarksLegacySignatureSecretKeyAsSensitiveParameter(): void
    {
        $method = new ReflectionMethod(Sender::class, 'buildSignatureLegacy');
        $params = $method->getParameters();

        $this->assertCount(3, $params);
        $attrs = $params[2]->getAttributes(SensitiveParameter::class);
        $this->assertNotEmpty($attrs, 'buildSignatureLegacy $secretKey must have #[SensitiveParameter]');
    }

    public function testQueueDropsItemsAndDoesNotSendForDeactivatedUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(false);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsAndDoesNotSendForDeletedUser(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? true : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsWhenApiUserWebhookScopeRevoked(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturnCallback(
            fn (User $u, string $scope, ?string $action = null): bool => $scope !== Webhook::ENTITY_TYPE
        );
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsForRegularUserDeniedWebhookScope(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(false);
        $user->method('isRegular')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, Webhook::ENTITY_TYPE, null)
            ->willReturn(false);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsForPortalUserDeniedWebhookScope(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(false);
        $user->method('isPortal')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->expects($this->once())
            ->method('checkScope')
            ->with($user, Webhook::ENTITY_TYPE, null)
            ->willReturn(false);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsWhenTargetScopeReadRevoked(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturnCallback(
            fn (User $u, string $scope, ?string $action = null): bool =>
                !($scope === 'Account' && $action === Table::ACTION_READ)
        );
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsWhenFieldUpdateFieldAclRevoked(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.fieldUpdate.secretRevenue', 'Account', 'u1', 'fieldUpdate', 'secretRevenue');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'secretRevenue' => 500000]);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, 'Account', 'secretRevenue')
            ->willReturn(false);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemsWhenFieldUpdateFieldAclRevokedViaEventStringFallback(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.fieldUpdate.secretRevenue', 'Account', 'u1', null, null);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'secretRevenue' => 500000]);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->expects($this->once())
            ->method('checkField')
            ->with($user, 'Account', 'secretRevenue')
            ->willReturn(false);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueStripsGlobalRestrictedAndSensitiveAttributesWhenNoUser(): void
    {
        $webhook = $this->createWebhookMock('wh1', 'User.create', 'User', null);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'User', 'u2', (object) [
            'id' => 'u2',
            'userName' => 'jdoe',
            'password' => '$2y$10$hash',
            'passwordConfirm' => 'plaintext-pw',
            'passwordVersion' => 1,
            'token' => 'session-tok',
            'authTokenId' => 'at1',
            'authLogRecordId' => 'al1',
            'apiKey' => 'api-key-val',
            'secretKey' => 'secret-key-val',
            'auth2FA' => true,
            'auth2FAMethod' => 'Totp',
            'scopes' => ['Account'],
            'deleteId' => '0',
            'customInternalAttr' => 'internal-only',
        ]);
        $target = $this->createMock(Entity::class);

        $sentDataList = null;

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Webhook $w, array $dataList) use (&$sentDataList): int {
                $sentDataList = $dataList;

                return 200;
            });

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('User', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn(['password', 'passwordConfirm', 'customInternalAttr']);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertIsArray($sentDataList);
        $this->assertCount(1, $sentDataList);
        $payload = $sentDataList[0];
        $this->assertInstanceOf(stdClass::class, $payload);
        $this->assertSame('u2', $payload->id);
        $this->assertSame('jdoe', $payload->userName);

        foreach ([
            'password',
            'passwordConfirm',
            'passwordVersion',
            'token',
            'authTokenId',
            'authLogRecordId',
            'apiKey',
            'secretKey',
            'auth2FA',
            'auth2FAMethod',
            'scopes',
            'deleteId',
            'customInternalAttr',
        ] as $secretAttr) {
            $this->assertFalse(property_exists($payload, $secretAttr), "Payload must not leak '$secretAttr'");
        }
    }

    public function testQueuePreservesNonPasswordTokenOnCustomEntityAndStripsPasswordTypeField(): void
    {
        $defs = $this->createOrmDefs([
            'Voucher' => [
                'fields' => [
                    'name' => ['type' => FieldType::VARCHAR],
                    'token' => ['type' => FieldType::VARCHAR],
                    'cSftpPassword' => ['type' => FieldType::PASSWORD],
                ],
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'token' => ['type' => Entity::VARCHAR],
                    'cSftpPassword' => ['type' => Entity::PASSWORD],
                    'deleteId' => ['type' => Entity::VARCHAR],
                ],
            ],
        ]);

        $webhook = $this->createWebhookMock('wh1', 'Voucher.create', 'Voucher', null);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Voucher', 'v1', (object) [
            'id' => 'v1',
            'name' => 'Spring Promo',
            'token' => 'PROMO-2026',
            'cSftpPassword' => 'sftp-secret-pass',
            'deleteId' => '0',
        ]);
        $target = $this->createMock(Entity::class);

        $sentDataList = null;

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Webhook $w, array $dataList) use (&$sentDataList): int {
                $sentDataList = $dataList;

                return 200;
            });

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('Voucher', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds, $defs);
        $queue->process();

        $this->assertIsArray($sentDataList);
        $this->assertCount(1, $sentDataList);
        $payload = $sentDataList[0];
        $this->assertInstanceOf(stdClass::class, $payload);
        $this->assertSame('v1', $payload->id);
        $this->assertSame('Spring Promo', $payload->name);
        $this->assertTrue(property_exists($payload, 'token'));
        $this->assertSame('PROMO-2026', $payload->token);
        $this->assertFalse(property_exists($payload, 'cSftpPassword'));
        $this->assertFalse(property_exists($payload, 'deleteId'));
    }

    public function testQueueDropsGlobalFieldUpdateForCustomPasswordTypeField(): void
    {
        $defs = $this->createOrmDefs([
            'Voucher' => [
                'fields' => [
                    'cSftpPassword' => ['type' => FieldType::PASSWORD],
                ],
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'cSftpPassword' => ['type' => Entity::PASSWORD],
                ],
            ],
        ]);

        $webhook = $this->createWebhookMock('wh1', 'Voucher.fieldUpdate.cSftpPassword', 'Voucher', null, 'fieldUpdate', 'cSftpPassword');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Voucher', 'v1', (object) ['id' => 'v1', 'cSftpPassword' => 'sftp-secret']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedFieldList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds, $defs);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueMarksItemFailedOn3xxResponseCode(): void
    {
        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', null);

        $capturedStatus = null;
        $item = $this->createMock(WebhookQueueItem::class);
        $item->method('getId')->willReturn('qi1');
        $item->method('getWebhookId')->willReturn('wh1');
        $item->method('getTargetType')->willReturn('Account');
        $item->method('getTargetId')->willReturn('acc1');
        $item->method('getData')->willReturn((object) ['id' => 'acc1', 'name' => 'Acme']);
        $item->method('getAttempts')->willReturn(0);
        $item->method('setAttempts')->willReturnSelf();
        $item->expects($this->once())
            ->method('setStatus')
            ->willReturnCallback(function (string $status) use ($item, &$capturedStatus): WebhookQueueItem {
                $capturedStatus = $status;

                return $item;
            });
        $item->method('setProcessedAt')->willReturnSelf();
        $item->method('setProcessAt')->willReturnSelf();

        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send')->willReturn(302);

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(WebhookQueueItem::STATUS_FAILED, $capturedStatus);
        $this->assertSame([], $deletedIds);
    }

    public function testQueueWithRealSenderMarksItemFailedPermanentlyAndLogsResponseCodeOn3xx(): void
    {
        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', null);
        $webhook->method('getUrl')->willReturn('https://93.184.216.34/hook');

        $capturedStatus = null;
        $item = $this->createMock(WebhookQueueItem::class);
        $item->method('getId')->willReturn('qi1');
        $item->method('getWebhookId')->willReturn('wh1');
        $item->method('getTargetType')->willReturn('Account');
        $item->method('getTargetId')->willReturn('acc1');
        $item->method('getData')->willReturn((object) ['id' => 'acc1', 'name' => 'Acme']);
        $item->method('getAttempts')->willReturn(0);
        $item->method('setAttempts')->willReturnSelf();
        $item->expects($this->once())
            ->method('setStatus')
            ->willReturnCallback(function (string $status) use ($item, &$capturedStatus): WebhookQueueItem {
                $capturedStatus = $status;

                return $item;
            });
        $item->method('setProcessedAt')->willReturnSelf();
        $item->method('setProcessAt')->willReturnSelf();

        $target = $this->createMock(Entity::class);

        $senderConfig = $this->createMock(Config::class);
        $senderConfig->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => match ($key) {
                'webhookAllowedAddressList' => [],
                default => $default,
            }
        );

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(302);

        $client = $this->createMock(HttpClient\Client::class);
        $client->expects($this->once())->method('send')->willReturn($response);

        $capturedOptions = null;
        $clientFactory = $this->createMock(HttpClient\ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->willReturnCallback(function (HttpClient\Options $options) use (&$capturedOptions, $client): HttpClient\Client {
                $capturedOptions = $options;

                return $client;
            });

        $realSender = new Sender($senderConfig, new UrlCheck(new HostCheck()), $clientFactory);

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);

        $log = $this->createMock(Log::class);
        $log->expects($this->never())->method('error');
        $log->expects($this->once())
            ->method('debug')
            ->with(
                "Webhook Queue: Webhook '{id}' sent, response code: {code}.",
                ['id' => 'wh1', 'code' => 302]
            );

        $deletedIds = [];
        $queue = $this->createQueueForSending($realSender, $aclManager, $webhook, null, [$item], $target, $deletedIds, null, $log);
        $queue->process();

        $this->assertInstanceOf(HttpClient\Options::class, $capturedOptions);
        $this->assertFalse($capturedOptions->redirect->allow);
        $this->assertSame(WebhookQueueItem::STATUS_FAILED, $capturedStatus);
        $this->assertSame([], $deletedIds);
    }

    public function testQueueDropsUpdateItemWhenAllNonIdAttributesAreForbidden(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.update', 'Account', 'u1', 'update');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) [
            'id' => 'acc1',
            'secretField' => 'classified',
        ]);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['secretField']);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueuePreservesDeleteEventWithOnlyId(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.delete', 'Account', 'u1', 'delete');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1']);
        $target = $this->createMock(Entity::class);

        $sentDataList = null;

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Webhook $w, array $dataList) use (&$sentDataList): int {
                $sentDataList = $dataList;

                return 200;
            });

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkEntity')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['secretField']);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertIsArray($sentDataList);
        $this->assertCount(1, $sentDataList);
        $this->assertEquals((object) ['id' => 'acc1'], $sentDataList[0]);
    }

    public function testQueueDropsGlobalFieldUpdateForRestrictedField(): void
    {
        $webhook = $this->createWebhookMock('wh1', 'Account.fieldUpdate.secretNote', 'Account', null, 'fieldUpdate', 'secretNote');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'secretNote' => 'top-secret']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->expects($this->once())
            ->method('getScopeRestrictedFieldList')
            ->with('Account', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn(['secretNote']);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueDropsItemWithMismatchedTargetEntityType(): void
    {
        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', null);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'User', 'u2', (object) ['id' => 'u2', 'userName' => 'admin']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueFailsClosedWhenEntityAclThrowsNotImplemented(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkEntity')->willThrowException(new NotImplemented('No checker'));

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueFailsClosedWhenWebhookScopeAclThrowsNotImplemented(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willThrowException(new NotImplemented('No scope checker'));

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueFailsClosedWhenTargetScopeAclThrowsNotImplemented(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('get')->willReturnCallback(fn (string $attr): mixed => $attr === 'deleted' ? false : null);
        $user->method('isApi')->willReturn(true);

        $webhook = $this->createWebhookMock('wh1', 'Account.create', 'Account', 'u1');
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('checkScope')->willReturnCallback(
            function (User $u, string $scope, ?string $action = null): bool {
                if ($scope === Webhook::ENTITY_TYPE) {
                    return true;
                }

                throw new NotImplemented("No checker for $scope");
            }
        );

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, $user, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testQueueHandlesNullEntityTypeOnRealWebhookEntityWithoutTypeError(): void
    {
        $webhook = $this->createRealWebhookEntity([
            'id' => 'wh1',
            'event' => 'Account.create',
            'entityType' => null,
            'isActive' => true,
            'userId' => null,
        ]);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sentDataList = null;

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (Webhook $w, array $dataList) use (&$sentDataList): int {
                $sentDataList = $dataList;

                return 200;
            });

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame([], $deletedIds);
        $this->assertIsArray($sentDataList);
        $this->assertCount(1, $sentDataList);
        $this->assertEquals((object) ['id' => 'acc1', 'name' => 'Acme'], $sentDataList[0]);
    }

    public function testQueueDropsItemsWhenRealWebhookHasNullEntityTypeAndEmptyEvent(): void
    {
        $webhook = $this->createRealWebhookEntity([
            'id' => 'wh1',
            'event' => '',
            'entityType' => null,
            'isActive' => true,
            'userId' => null,
        ]);
        $item = $this->createQueueItemMock('qi1', 'wh1', 'Account', 'acc1', (object) ['id' => 'acc1', 'name' => 'Acme']);
        $target = $this->createMock(Entity::class);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');

        $aclManager = $this->createAclManagerMock();
        $aclManager->method('getScopeRestrictedAttributeList')->willReturn([]);

        $deletedIds = [];
        $queue = $this->createQueueForSending($sender, $aclManager, $webhook, null, [$item], $target, $deletedIds);
        $queue->process();

        $this->assertSame(['qi1'], $deletedIds);
    }

    public function testManagerStripsSensitiveAndRestrictedAttributesOnCreate(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('User', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn(['password', 'customInternalAttr']);

        $manager = $this->createManager(['User.create' => true], $savedItems, $aclManager);

        $entity = $this->createTestUserEntity([
            'id' => 'u1',
            'userName' => 'alice',
            'password' => '$2y$10$hash',
            'passwordConfirm' => 'plaintext',
            'token' => 'tok-123',
            'authTokenId' => 'at-1',
            'secretKey' => 'sec-1',
            'apiKey' => 'key-1',
            'auth2FA' => true,
            'customInternalAttr' => 'internal',
        ]);

        $manager->processCreate($entity, new WebhookOptions(userId: 'admin'));

        $this->assertCount(1, $savedItems);
        $data = $savedItems[0]['data'];
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('u1', $data->id);
        $this->assertSame('alice', $data->userName);
        $this->assertFalse(property_exists($data, 'password'));
        $this->assertFalse(property_exists($data, 'passwordConfirm'));
        $this->assertFalse(property_exists($data, 'token'));
        $this->assertFalse(property_exists($data, 'authTokenId'));
        $this->assertFalse(property_exists($data, 'secretKey'));
        $this->assertFalse(property_exists($data, 'apiKey'));
        $this->assertFalse(property_exists($data, 'auth2FA'));
        $this->assertFalse(property_exists($data, 'customInternalAttr'));
    }

    public function testManagerDoesNotEnqueueUpdateOrFieldUpdateWhenOnlySensitiveAttributesChanged(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('User', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn(['password', 'passwordConfirm']);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->with('User')->willReturn(['password', 'userName']);
        $fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );

        $manager = $this->createManager(
            ['User.update' => true, 'User.fieldUpdate.password' => true],
            $savedItems,
            $aclManager,
            $fieldUtil,
        );

        $entity = $this->createTestUserEntity([
            'id' => 'u1',
            'userName' => 'alice',
            'password' => '$2y$10$oldhash',
            'passwordConfirm' => 'oldplain',
            'token' => 'oldtok',
        ]);
        $entity->setAsFetched();
        $entity->set([
            'password' => '$2y$10$newhash',
            'passwordConfirm' => 'newplain',
            'token' => 'newtok',
        ]);

        $manager->processUpdate($entity, new WebhookOptions(userId: 'admin'));

        $this->assertSame([], $savedItems);
    }

    public function testManagerStripsSensitiveAttributesWhileKeepingSafeChangesOnMixedUpdate(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('User', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn(['password']);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->with('User')->willReturn(['password', 'userName']);
        $fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );

        $manager = $this->createManager(
            [
                'User.update' => true,
                'User.fieldUpdate.password' => true,
                'User.fieldUpdate.userName' => true,
            ],
            $savedItems,
            $aclManager,
            $fieldUtil,
        );

        $entity = $this->createTestUserEntity([
            'id' => 'u1',
            'userName' => 'alice',
            'password' => '$2y$10$oldhash',
        ]);
        $entity->setAsFetched();
        $entity->set([
            'userName' => 'alice2',
            'password' => '$2y$10$newhash',
        ]);

        $manager->processUpdate($entity, new WebhookOptions(userId: 'admin'));

        $this->assertCount(2, $savedItems);
        $this->assertSame('User.update', $savedItems[0]['event']);
        $updateData = $savedItems[0]['data'];
        $this->assertInstanceOf(stdClass::class, $updateData);
        $this->assertSame('u1', $updateData->id);
        $this->assertSame('alice2', $updateData->userName);
        $this->assertFalse(property_exists($updateData, 'password'));

        $this->assertSame('User.fieldUpdate.userName', $savedItems[1]['event']);
        $fieldData = $savedItems[1]['data'];
        $this->assertInstanceOf(stdClass::class, $fieldData);
        $this->assertSame('u1', $fieldData->id);
        $this->assertSame('alice2', $fieldData->userName);
    }

    public function testManagerPreservesNonPasswordTokenFieldAndStripsCustomPasswordField(): void
    {
        $defs = $this->createOrmDefs([
            'Voucher' => [
                'fields' => [
                    'name' => ['type' => FieldType::VARCHAR],
                    'token' => ['type' => FieldType::VARCHAR],
                    'cSftpPassword' => ['type' => FieldType::PASSWORD],
                ],
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'token' => ['type' => Entity::VARCHAR],
                    'cSftpPassword' => ['type' => Entity::PASSWORD],
                    'deleteId' => ['type' => Entity::VARCHAR],
                ],
            ],
        ]);

        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeRestrictedAttributeList')
            ->with('Voucher', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn([]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->with('Voucher')->willReturn(['name', 'token', 'cSftpPassword']);
        $fieldUtil->method('getActualAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            fn (string $type, string $field): array => [$field]
        );

        $manager = $this->createManager(
            [
                'Voucher.create' => true,
                'Voucher.update' => true,
                'Voucher.fieldUpdate.token' => true,
                'Voucher.fieldUpdate.cSftpPassword' => true,
            ],
            $savedItems,
            $aclManager,
            $fieldUtil,
            $defs,
        );

        $entity = new CoreEntity('Voucher', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'token' => ['type' => Entity::VARCHAR],
                'cSftpPassword' => ['type' => Entity::PASSWORD],
                'deleteId' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $entity->set([
            'id' => 'v1',
            'name' => 'Spring Promo',
            'token' => 'PROMO-2026',
            'cSftpPassword' => 'sftp-secret-1',
            'deleteId' => '0',
        ]);

        $manager->processCreate($entity, new WebhookOptions(userId: 'admin'));

        $this->assertCount(1, $savedItems);
        $createData = $savedItems[0]['data'];
        $this->assertInstanceOf(stdClass::class, $createData);
        $this->assertTrue(property_exists($createData, 'token'));
        $this->assertSame('PROMO-2026', $createData->token);
        $this->assertFalse(property_exists($createData, 'cSftpPassword'));
        $this->assertFalse(property_exists($createData, 'deleteId'));

        $entity->setAsFetched();
        $entity->set([
            'token' => 'PROMO-2027',
            'cSftpPassword' => 'sftp-secret-2',
        ]);

        $manager->processUpdate($entity, new WebhookOptions(userId: 'admin'));

        $this->assertCount(3, $savedItems);
        $this->assertSame('Voucher.update', $savedItems[1]['event']);
        $updateData = $savedItems[1]['data'];
        $this->assertInstanceOf(stdClass::class, $updateData);
        $this->assertTrue(property_exists($updateData, 'token'));
        $this->assertSame('PROMO-2027', $updateData->token);
        $this->assertFalse(property_exists($updateData, 'cSftpPassword'));

        $this->assertSame('Voucher.fieldUpdate.token', $savedItems[2]['event']);
        $fieldData = $savedItems[2]['data'];
        $this->assertInstanceOf(stdClass::class, $fieldData);
        $this->assertTrue(property_exists($fieldData, 'token'));
        $this->assertSame('PROMO-2027', $fieldData->token);
    }

    public function testManagerProcessUpdateReturnsEarlyWithZeroWebhooksWithoutScanningOrAclCalls(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('getScopeRestrictedAttributeList');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->expects($this->never())->method('getEntityTypeFieldList');

        $manager = $this->createManager([], $savedItems, $aclManager, $fieldUtil);

        $entity = $this->getMockBuilder(CoreEntity::class)
            ->setConstructorArgs([
                'Account',
                ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]],
            ])
            ->onlyMethods(['getAttributeList', 'isAttributeChanged'])
            ->getMock();
        $entity->expects($this->never())->method('getAttributeList');
        $entity->expects($this->never())->method('isAttributeChanged');

        $manager->processUpdate($entity, new WebhookOptions(userId: 'u1'));

        $this->assertSame([], $savedItems);
    }

    public function testManagerProcessUpdateReturnsEarlyWhenOnlyUnrelatedOrCreateWebhooksExist(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('getScopeRestrictedAttributeList');

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->expects($this->never())->method('getEntityTypeFieldList');

        $manager = $this->createManager(
            ['Contact.update' => true, 'Account.create' => true, 'Account.delete' => true],
            $savedItems,
            $aclManager,
            $fieldUtil,
        );

        $entity = $this->getMockBuilder(CoreEntity::class)
            ->setConstructorArgs([
                'Account',
                ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]],
            ])
            ->onlyMethods(['getAttributeList', 'isAttributeChanged'])
            ->getMock();
        $entity->expects($this->never())->method('getAttributeList');
        $entity->expects($this->never())->method('isAttributeChanged');

        $manager->processUpdate($entity, new WebhookOptions(userId: 'u1'));

        $this->assertSame([], $savedItems);
    }

    public function testManagerProcessUpdateCachesRestrictedAttributesAcrossUpdateAndFieldUpdate(): void
    {
        $savedItems = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('getScopeRestrictedAttributeList')
            ->with('Account', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL])
            ->willReturn([]);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getEntityTypeFieldList')->with('Account')->willReturn(['name']);
        $fieldUtil->method('getActualAttributeList')->willReturn(['name']);
        $fieldUtil->method('getAttributeList')->willReturn(['name']);

        $manager = $this->createManager(
            ['Account.update' => true, 'Account.fieldUpdate.name' => true],
            $savedItems,
            $aclManager,
            $fieldUtil,
        );

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'description' => ['type' => Entity::TEXT],
            ],
        ]);
        $entity->set(['id' => 'a1', 'name' => 'Old', 'description' => 'Unchanged']);
        $entity->setAsFetched();
        $entity->set('name', 'New');

        $manager->processUpdate($entity, new WebhookOptions(userId: 'u1'));

        $this->assertCount(2, $savedItems);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTestUserEntity(array $values): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'password' => ['type' => Entity::VARCHAR],
                'passwordConfirm' => ['type' => Entity::VARCHAR],
                'token' => ['type' => Entity::VARCHAR],
                'authTokenId' => ['type' => Entity::VARCHAR],
                'secretKey' => ['type' => Entity::VARCHAR],
                'apiKey' => ['type' => Entity::VARCHAR],
                'auth2FA' => ['type' => Entity::BOOL],
                'customInternalAttr' => ['type' => Entity::VARCHAR],
            ],
        ];

        $entity = new CoreEntity('User', $defs);
        $entity->set($values);

        return $entity;
    }

    /**
     * @return Webhook&MockObject
     */
    private function createWebhookMock(
        string $id,
        string $event,
        string $entityType,
        ?string $userId,
        ?string $type = null,
        ?string $field = null,
    ): Webhook {
        $webhook = $this->createMock(Webhook::class);
        $webhook->method('getId')->willReturn($id);
        $webhook->method('getEvent')->willReturn($event);
        $webhook->method('getTargetEntityType')->willReturn($entityType);
        $webhook->method('getUserId')->willReturn($userId);
        $webhook->method('isActive')->willReturn(true);
        $webhook->method('get')->willReturnCallback(
            fn (string $attr): mixed => match ($attr) {
                'type' => $type,
                'field' => $field,
                'entityType' => $entityType,
                'event' => $event,
                'userId' => $userId,
                'isActive' => true,
                default => null,
            }
        );

        return $webhook;
    }

    private function createQueueItemMock(
        string $id,
        string $webhookId,
        string $targetType,
        string $targetId,
        stdClass $data,
    ): WebhookQueueItem {
        $item = $this->createMock(WebhookQueueItem::class);
        $item->method('getId')->willReturn($id);
        $item->method('getWebhookId')->willReturn($webhookId);
        $item->method('getTargetType')->willReturn($targetType);
        $item->method('getTargetId')->willReturn($targetId);
        $item->method('getData')->willReturn($data);
        $item->method('getAttempts')->willReturn(0);
        $item->method('setAttempts')->willReturnSelf();
        $item->method('setStatus')->willReturnSelf();
        $item->method('setProcessedAt')->willReturnSelf();
        $item->method('setProcessAt')->willReturnSelf();

        return $item;
    }

    /**
     * Partial mock keeping real AclManager::tryCheck() and AclManager::check() dispatch.
     *
     * @return AclManager&MockObject
     */
    private function createAclManagerMock(): AclManager
    {
        return $this->getMockBuilder(AclManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'checkScope',
                'checkEntity',
                'checkField',
                'getScopeForbiddenAttributeList',
                'getScopeRestrictedAttributeList',
                'getScopeRestrictedFieldList',
            ])
            ->getMock();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRealWebhookEntity(array $values): Webhook
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'event' => ['type' => Entity::VARCHAR],
                'entityType' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'field' => ['type' => Entity::VARCHAR],
                'url' => ['type' => Entity::VARCHAR],
                'userId' => ['type' => Entity::FOREIGN_ID],
                'isActive' => ['type' => Entity::BOOL],
                'secretKey' => ['type' => Entity::VARCHAR],
                'skipOwn' => ['type' => Entity::BOOL],
            ],
        ];

        $webhook = new Webhook(Webhook::ENTITY_TYPE, $defs);
        $webhook->set($values);

        return $webhook;
    }

    /**
     * @param array<string, mixed> $rawDefs
     */
    private function createOrmDefs(array $rawDefs): Defs
    {
        $provider = new class ($rawDefs) implements MetadataDataProvider {
            /**
             * @param array<string, mixed> $data
             */
            public function __construct(private array $data) {}

            public function get(): array
            {
                return $this->data;
            }
        };

        return (new OrmMetadata($provider))->getDefs();
    }

    /**
     * @param WebhookQueueItem[] $items
     * @param string[] $deletedIds
     */
    private function createQueueForSending(
        Sender $sender,
        AclManager $aclManager,
        Webhook $webhook,
        ?User $user,
        array $items,
        Entity $target,
        array &$deletedIds,
        ?Defs $ormDefs = null,
        ?Log $log = null,
    ): Queue {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => $default
        );

        $eventQueryBuilder = $this->createMock(RDBSelectBuilder::class);
        $eventQueryBuilder->method('order')->willReturnSelf();
        $eventQueryBuilder->method('limit')->willReturnSelf();
        $eventQueryBuilder->method('find')->willReturn(new EntityCollection());

        $eventRepo = $this->createMock(RDBRepository::class);
        $eventRepo->method('where')->willReturn($eventQueryBuilder);

        $groupItem = $this->createMock(WebhookQueueItem::class);
        $groupItem->method('getWebhookId')->willReturn($webhook->getId());

        $groupBuilder = $this->createMock(RDBSelectBuilder::class);
        $groupBuilder->method('where')->willReturnSelf();
        $groupBuilder->method('limit')->willReturnSelf();
        $groupBuilder->method('order')->willReturnSelf();
        $groupBuilder->method('find')->willReturn(new EntityCollection([$groupItem]));

        $itemsBuilder = $this->createMock(RDBSelectBuilder::class);
        $itemsBuilder->method('order')->willReturnSelf();
        $itemsBuilder->method('limit')->willReturnSelf();
        $itemsBuilder->method('find')->willReturn(new EntityCollection($items));

        $queueItemRepo = $this->createMock(RDBRepository::class);
        $queueItemRepo->method('select')->willReturn($groupBuilder);
        $queueItemRepo->method('where')->willReturn($itemsBuilder);
        $queueItemRepo->method('deleteFromDb')->willReturnCallback(
            function (string $id) use (&$deletedIds): void {
                $deletedIds[] = $id;
            }
        );

        $webhookRepo = $this->createMock(RDBRepository::class);
        $webhookRepo->method('getById')->with($webhook->getId())->willReturn($webhook);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturn($user);

        $targetBuilder = $this->createMock(RDBSelectBuilder::class);
        $targetBuilder->method('where')->willReturnSelf();
        $targetBuilder->method('findOne')->willReturn($target);

        $targetRepo = $this->createMock(RDBRepository::class);
        $targetRepo->method('clone')->willReturn($targetBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getDefs')->willReturn($ormDefs ?? $this->createOrmDefs([]));
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            fn (string $className): RDBRepository => match ($className) {
                WebhookEventQueueItem::class => $eventRepo,
                WebhookQueueItem::class => $queueItemRepo,
                Webhook::class => $webhookRepo,
                User::class => $userRepo,
                default => $targetRepo,
            }
        );
        $entityManager->method('getRDBRepository')->willReturnCallback(
            fn (string $entityType): RDBRepository => match ($entityType) {
                WebhookQueueItem::ENTITY_TYPE => $queueItemRepo,
                default => $targetRepo,
            }
        );

        $log ??= $this->createMock(Log::class);

        return new Queue($sender, $config, $entityManager, $aclManager, $log);
    }

    /**
     * @param array<string, bool> $cachedEvents
     * @param array<int, array{event: ?string, data: mixed}> $savedItems
     */
    private function createManager(
        array $cachedEvents,
        array &$savedItems,
        ?AclManager $aclManager = null,
        ?FieldUtil $fieldUtil = null,
        ?Defs $ormDefs = null,
    ): Manager {
        $config = $this->createMock(Config::class);
        $fieldUtil ??= $this->createMock(FieldUtil::class);
        $log = $this->createMock(Log::class);

        /** @var DataCacheAccess<array<string, bool>>&\PHPUnit\Framework\MockObject\MockObject $dataCacheAccess */
        $dataCacheAccess = $this->createMock(DataCacheAccess::class);
        $dataCacheAccess->method('get')->willReturn($cachedEvents);

        $eventDispatcher = $this->createMock(EventDispatcher::class);

        $captured = ['event' => null, 'data' => null];

        $eventItemRepo = $this->createMock(RDBRepository::class);
        $eventItemRepo->method('getNew')->willReturnCallback(function () use (&$captured): WebhookEventQueueItem {
            $captured = ['event' => null, 'data' => null];

            $item = $this->createMock(WebhookEventQueueItem::class);
            $item->method('setEvent')->willReturnCallback(function (string $event) use ($item, &$captured): WebhookEventQueueItem {
                $captured['event'] = $event;

                return $item;
            });
            $item->method('setTarget')->willReturnSelf();
            $item->method('setUserId')->willReturnSelf();
            $item->method('setData')->willReturnCallback(function (stdClass|array $data) use ($item, &$captured): WebhookEventQueueItem {
                $captured['data'] = $data;

                return $item;
            });

            return $item;
        });

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getDefs')->willReturn($ormDefs ?? $this->createOrmDefs([]));
        $entityManager->method('getRDBRepositoryByClass')
            ->with(WebhookEventQueueItem::class)
            ->willReturn($eventItemRepo);
        $entityManager->method('saveEntity')->willReturnCallback(
            function () use (&$savedItems, &$captured): void {
                $savedItems[] = $captured;
            }
        );

        return new Manager(
            $config,
            $entityManager,
            $fieldUtil,
            $log,
            $dataCacheAccess,
            $eventDispatcher,
            $aclManager,
        );
    }
}
