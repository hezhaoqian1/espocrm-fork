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

namespace Espo\Core\HttpClient;

use Espo\Core\HttpClient\Exceptions\ConnectException;
use Espo\Core\HttpClient\Exceptions\NotAllowedInternalHost;
use Espo\Core\HttpClient\Exceptions\SendException;
use Espo\Core\HttpClient\Exceptions\TooManyRedirectsException;
use Espo\Core\Utils\Security\UrlCheck;
use GuzzleHttp;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use stdClass;
use Throwable;

use const SEEK_SET;

class Client
{
    private const int MAX_REDIRECT_NUMBER = 5;

    public const int ERROR_CODE_RESPONSE_TOO_LARGE = 413;

    /**
     * To be instantiated with the ClientFactory.
     *
     * @internal
     */
    public function __construct(
        private Options $options,
        private UrlCheck $urlCheck,
    ) {}

    /**
     * Send a request. Does not throw exceptions on error responses.
     *
     * @throws TooManyRedirectsException
     * @throws ConnectException
     * @throws SendException
     * @throws RuntimeException
     */
    public function send(RequestInterface $request): ResponseInterface
    {
        $client = $this->prepareGuzzleClient();

        try {
            return $client->send($request);
        } catch (GuzzleHttp\Exception\ConnectException $e) {
            Util::handleConnectException($e);
        } catch (GuzzleHttp\Exception\TooManyRedirectsException $e) {
            throw new TooManyRedirectsException(previous: $e);
        } catch (GuzzleHttp\Exception\GuzzleException $e) {
            throw new RuntimeException(previous: $e);
        }
    }

    /**
     * Send a request in async.
     */
    public function sendAsync(RequestInterface $request): Promise
    {
        $client = $this->prepareGuzzleClient();

        $promise = $client->sendAsync($request);

        return new Promise($promise);
    }

    /**
     * @param string[] $allowed
     * @throws NotAllowedInternalHost
     */
    private function checkUrl(string $url, array $allowed): void
    {
        if (
            !Util::matchUrlToAddressList($url, $allowed) &&
            !$this->urlCheck->isUrlAndNotInternal($url)
        ) {
            throw new NotAllowedInternalHost("Not allowed internal host in '$url'.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareOptions(): array
    {
        $options = [
            'protocols' => array_map(
                fn (Protocol $protocol) => $protocol->value,
                $this->options->protocols
            ),
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => $this->options->stream,
        ];

        if ($this->options->redirect->allow) {
            $options['allow_redirects'] = [
                'max' => $this->options->redirect->maxNumber ?? self::MAX_REDIRECT_NUMBER,
                'strict' => $this->options->redirect->strict,
                'protocols' => array_map(
                    fn (Protocol $protocol) => $protocol->value,
                    $this->options->redirect->protocols
                ),
            ];
        }

        if ($this->options->timeout !== null) {
            $options['timeout'] = $this->options->timeout;
        }

        if ($this->options->connectTimeout !== null) {
            $options['connect_timeout'] = $this->options->connectTimeout;
        }

        $stack = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\CurlHandler());

        if ($this->options->internalHostRestriction->restrict) {
            $stack->push(
                GuzzleHttp\Middleware::mapRequest(function (RequestInterface $request) {
                    $url = (string) $request->getUri();

                    $this->checkUrl($url, $this->options->internalHostRestriction->allowed);

                    return $request;
                })
            );

            $stack->push(function (callable $handler) {
                return function (RequestInterface $request, array $options) use ($handler) {
                    $url = (string) $request->getUri();

                    $resolve = $this->urlCheck->getCurlResolve($url);

                    if ($resolve === []) {
                        throw new NotAllowedInternalHost("Could not resolve host for '$url'.");
                    }

                    $allowed = $this->options->internalHostRestriction->allowed;

                    if ($resolve !== null && !$this->urlCheck->validateCurlResolveNotInternal($resolve, $allowed)) {
                        throw new NotAllowedInternalHost("Not allowed internal host in '$url'.");
                    }

                    if ($resolve) {
                        $options['curl'] ??= [];
                        $options['curl'][CURLOPT_RESOLVE] = $resolve;
                    }

                    return $handler($request, $options);
                };
            });
        }

        if ($this->options->maxResponseSize !== null) {
            $stack->push($this->createMaxResponseSizeMiddleware($this->options->maxResponseSize));
        }

        $options['handler'] = $stack;

        return $options;
    }

    public static function createResponseTooLargeException(
        int $maxResponseSize,
        ?Throwable $previous = null,
    ): SendException {
        return new class (
            "Response size exceeded maximum allowed limit of {$maxResponseSize} bytes.",
            self::ERROR_CODE_RESPONSE_TOO_LARGE,
            $previous,
        ) extends SendException {};
    }

    /**
     * @return callable(callable(RequestInterface, array<string, mixed>): PromiseInterface): (callable(RequestInterface, array<string, mixed>): PromiseInterface)
     */
    private function createMaxResponseSizeMiddleware(int $maxResponseSize): callable
    {
        return function (callable $handler) use ($maxResponseSize): callable {
            return function (RequestInterface $request, array $options) use ($handler, $maxResponseSize): PromiseInterface {
                $state = new stdClass();
                $state->exceeded = false;

                $innerStream = GuzzleHttp\Psr7\Utils::streamFor(
                    GuzzleHttp\Psr7\Utils::tryFopen('php://temp', 'w+')
                );

                $options['sink'] = $this->createLimitedSinkStream($innerStream, $maxResponseSize, $state);

                $existingOnHeaders = $options['on_headers'] ?? null;

                $options['on_headers'] = static function (ResponseInterface $response) use (
                    $request,
                    $maxResponseSize,
                    $state,
                    $existingOnHeaders,
                ): void {
                    if (is_callable($existingOnHeaders)) {
                        $existingOnHeaders($response);
                    }

                    $statusCode = $response->getStatusCode();

                    if (
                        strtoupper($request->getMethod()) === 'HEAD' ||
                        ($statusCode >= 100 && $statusCode < 200) ||
                        $statusCode === 204 ||
                        $statusCode === 304
                    ) {
                        return;
                    }

                    foreach ($response->getHeader('Content-Length') as $headerValue) {
                        foreach (explode(',', $headerValue) as $part) {
                            $trimmed = trim($part);

                            if (!ctype_digit($trimmed)) {
                                continue;
                            }

                            $normalized = ltrim($trimmed, '0');
                            $intValue = $normalized === '' ? 0 : (int) $normalized;
                            $overflowed = $normalized !== '' && (string) $intValue !== $normalized;

                            if ($overflowed || $intValue > $maxResponseSize) {
                                $state->exceeded = true;

                                throw new RuntimeException(
                                    "Response Content-Length exceeded maximum allowed limit of {$maxResponseSize} bytes."
                                );
                            }
                        }
                    }
                };

                try {
                    /** @var PromiseInterface $promise */
                    $promise = $handler($request, $options);
                } catch (Throwable $e) {
                    $innerStream->close();

                    throw $e;
                }

                return $promise->then(
                    static function (mixed $response) use ($state, $maxResponseSize, $innerStream): mixed {
                        if ($state->exceeded) {
                            $innerStream->close();

                            return GuzzleHttp\Promise\Create::rejectionFor(
                                self::createResponseTooLargeException($maxResponseSize)
                            );
                        }

                        return $response;
                    },
                    static function (mixed $reason) use ($state, $maxResponseSize, $innerStream): PromiseInterface {
                        $innerStream->close();

                        if ($state->exceeded) {
                            $previous = $reason instanceof Throwable ? $reason : null;

                            return GuzzleHttp\Promise\Create::rejectionFor(
                                self::createResponseTooLargeException($maxResponseSize, $previous)
                            );
                        }

                        return GuzzleHttp\Promise\Create::rejectionFor($reason);
                    }
                );
            };
        };
    }

    private function createLimitedSinkStream(
        StreamInterface $stream,
        int $maxResponseSize,
        stdClass $state,
    ): StreamInterface {
        return new class ($stream, $maxResponseSize, $state) implements StreamInterface {
            private int $writtenBytes = 0;

            public function __construct(
                private StreamInterface $stream,
                private int $maxResponseSize,
                private stdClass $state,
            ) {}

            public function __toString(): string
            {
                return (string) $this->stream;
            }

            public function close(): void
            {
                $this->stream->close();
            }

            public function detach()
            {
                return $this->stream->detach();
            }

            public function getSize(): ?int
            {
                return $this->stream->getSize();
            }

            public function tell(): int
            {
                return $this->stream->tell();
            }

            public function eof(): bool
            {
                return $this->stream->eof();
            }

            public function isSeekable(): bool
            {
                return $this->stream->isSeekable();
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
                $this->stream->seek($offset, $whence);
            }

            public function rewind(): void
            {
                $this->stream->rewind();
            }

            public function isWritable(): bool
            {
                return $this->stream->isWritable();
            }

            public function write(string $string): int
            {
                $length = strlen($string);

                if ($length === 0) {
                    return 0;
                }

                if ($this->state->exceeded || $length > $this->maxResponseSize - $this->writtenBytes) {
                    $this->state->exceeded = true;
                    $this->stream->close();

                    return 0;
                }

                $written = $this->stream->write($string);
                $this->writtenBytes += $written;

                return $written;
            }

            public function isReadable(): bool
            {
                return $this->stream->isReadable();
            }

            public function read(int $length): string
            {
                return $this->stream->read($length);
            }

            public function getContents(): string
            {
                return $this->stream->getContents();
            }

            public function getMetadata(?string $key = null)
            {
                return $this->stream->getMetadata($key);
            }
        };
    }

    private function prepareGuzzleClient(): GuzzleHttp\Client
    {
        $options = $this->prepareOptions();

        return new GuzzleHttp\Client($options);
    }
}
