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

namespace Espo\Core\Webhook;

use Espo\Core\Api\Method;
use Espo\Core\Api\Route\ContentType;
use Espo\Core\Exceptions\Error;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Webhook;
use Espo\Core\HttpClient;
use LogicException;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;

/**
 * Sends a portion.
 */
class Sender
{
    private const int CONNECT_TIMEOUT = 5;
    private const int TIMEOUT = 10;
    private const int MAX_CONNECT_TIMEOUT = 30;
    private const int MAX_TIMEOUT = 60;

    private ?HostCheck $hostCheck = null;

    public function __construct(
        private Config $config,
        private UrlCheck $urlCheck,
        private HttpClient\ClientFactory $clientFactory,
        private ?AddressUtil $addressUtil = null,
    ) {}

    /**
     * @param array<int, mixed> $dataList
     * @throws Error
     */
    public function send(Webhook $webhook, array $dataList): int
    {
        if (!$webhook->isActive()) {
            throw new Error("Webhook is not active.");
        }

        $url = $this->getUrl($webhook);
        $matchedAllowed = $this->getAddressUtil()->matchAllowedAddress($url);

        if ($matchedAllowed === null) {
            $this->assertHostNotStaticallyInternal($url);
        }

        $payload = Json::encode($dataList);

        [$signature, $legacySignature] = $this->prepareSignatures($webhook, $payload);

        $options = new HttpClient\Options(
            protocols: [HttpClient\Protocol::https, HttpClient\Protocol::http],
            redirect: new HttpClient\Options\Redirect(
                allow: false,
            ),
            timeout: $this->getTimeout(),
            connectTimeout: $this->getConnectTimeout(),
            internalHostRestriction: new HttpClient\Options\InternalHostRestriction(
                restrict: true,
                allowed: $matchedAllowed !== null ? [$matchedAllowed] : [],
            ),
        );

        $request = $this->prepareRequest(
            url: $url,
            payload: $payload,
            signature: $signature,
            legacySignature: $legacySignature,
        );

        $client = $this->clientFactory->create($options);

        try {
            $response = $client->send($request);
        } catch (HttpClient\Exceptions\SendException $e) {
            if ($e instanceof HttpClient\Exceptions\ConnectException) {
                if ($e->getReason() === HttpClient\ConnectErrorReason::Timeout) {
                    return 408;
                }

                throw new Error("Connect error.", previous: $e);
            }

            if ($e instanceof HttpClient\Exceptions\NotAllowedInternalHost) {
                throw new Error("Webhook URL host is not allowed.", previous: $e);
            }

            throw new Error("Webhook request failed.", previous: $e);
        }

        return $response->getStatusCode();
    }

    private function buildSignature(Webhook $webhook, string $payload, #[SensitiveParameter] string $secretKey): string
    {
        $webhookId = $webhook->getId();
        $hash = hash_hmac('sha256', $payload, $secretKey);

        return base64_encode("$webhookId:$hash");
    }

    /**
     * @todo Remove in v11.0.
     */
    private function buildSignatureLegacy(
        Webhook $webhook,
        string $payload,
        #[SensitiveParameter] string $secretKey,
    ): string {
        return base64_encode($webhook->getId() . ':' . hash_hmac('sha256', $payload, $secretKey, true));
    }

    /**
     * @return string
     * @throws Error
     */
    private function getUrl(Webhook $webhook): string
    {
        $url = $webhook->getUrl() ?? throw new Error("Webhook does not have URL.");

        if (AddressUtil::parseValidUrl($url) === null || !$this->urlCheck->isUrl($url)) {
            throw new Error("Webhook URL is not valid.");
        }

        return $url;
    }

    private function getAddressUtil(): AddressUtil
    {
        return $this->addressUtil ??= new AddressUtil($this->config);
    }

    private function getHostCheck(): HostCheck
    {
        return $this->hostCheck ??= new HostCheck();
    }

    /**
     * Zero-DNS pre-check blocking literal internal/special IP addresses, alternate numeric IP
     * encodings, and localhost before creating the HTTP client. Public hostnames are left to
     * HttpClient\Client's InternalHostRestriction for single-pass DNS validation and pinning.
     *
     * @throws Error
     */
    private function assertHostNotStaticallyInternal(string $url): void
    {
        $parsed = AddressUtil::parseValidUrl($url);

        if ($parsed === null) {
            throw new Error("Webhook URL is not valid.");
        }

        $host = $parsed['host'];
        $hostCheck = $this->getHostCheck();

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);

            if (filter_var($ip, FILTER_VALIDATE_IP) === false || !$hostCheck->ipAddressIsNotInternal($ip)) {
                throw new Error("Webhook URL host is not allowed.");
            }

            return;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$hostCheck->ipAddressIsNotInternal($host)) {
                throw new Error("Webhook URL host is not allowed.");
            }

            return;
        }

        $trimmedHost = rtrim($host, '.');

        if (
            $trimmedHost === '' ||
            $trimmedHost === 'localhost' ||
            str_ends_with($trimmedHost, '.localhost') ||
            !$hostCheck->isDomainHost($host) ||
            !$hostCheck->isDomainHost($trimmedHost)
        ) {
            throw new Error("Webhook URL host is not allowed.");
        }
    }

    private function prepareRequest(
        string $url,
        string $payload,
        ?string $signature,
        ?string $legacySignature,
    ): RequestInterface {

        $request = HttpClient\RequestCreator::create(Method::POST, $url)
            ->withHeader('Content-Type', ContentType::APPLICATION_JSON)
            ->withHeader('Content-Length', (string) strlen($payload));

        if ($signature) {
            $request = $request->withHeader('Signature', $signature);
        }

        if ($legacySignature) {
            $request = $request->withHeader('X-Signature', $legacySignature);
        }

        $request = $request->withBody(HttpClient\Util::streamFor($payload));

        if (!$request instanceof RequestInterface) {
            throw new LogicException();
        }

        return $request;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function prepareSignatures(Webhook $webhook, string $payload): array
    {
        $signature = null;
        $legacySignature = null;

        $secretKey = $webhook->getSecretKey();

        if ($secretKey) {
            $signature = $this->buildSignature($webhook, $payload, $secretKey);
            $legacySignature = $this->buildSignatureLegacy($webhook, $payload, $secretKey);
        }

        return [$signature, $legacySignature];
    }

    private function getConnectTimeout(): int
    {
        $timeout = $this->config->get('webhookConnectTimeout', self::CONNECT_TIMEOUT);

        if (!is_int($timeout) || $timeout <= 0) {
            return self::CONNECT_TIMEOUT;
        }

        return min($timeout, self::MAX_CONNECT_TIMEOUT);
    }

    private function getTimeout(): int
    {
        $timeout = $this->config->get('webhookTimeout', self::TIMEOUT);

        if (!is_int($timeout) || $timeout <= 0) {
            return self::TIMEOUT;
        }

        return min($timeout, self::MAX_TIMEOUT);
    }
}
