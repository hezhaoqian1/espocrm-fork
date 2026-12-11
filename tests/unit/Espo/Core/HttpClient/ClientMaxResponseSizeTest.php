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

namespace tests\unit\Espo\Core\HttpClient;

use Espo\Core\HttpClient\Client;
use Espo\Core\HttpClient\Exceptions\SendException;
use Espo\Core\HttpClient\Options;
use Espo\Core\HttpClient\Options\InternalHostRestriction;
use Espo\Core\HttpClient\Options\Redirect;
use Espo\Core\HttpClient\Protocol;
use Espo\Core\HttpClient\RequestCreator;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use RuntimeException;
use Throwable;

class ClientMaxResponseSizeTest extends TestCase
{
    /** @var string[] */
    private array $tempFiles = [];

    /** @var array<int, array{proc: resource, pipes: array<int, resource>}> */
    private array $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                @fclose($pipe);
            }

            @proc_terminate($entry['proc']);
            @proc_close($entry['proc']);
        }

        $this->processes = [];

        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->tempFiles = [];
    }

    /**
     * Spawns an ephemeral local TCP HTTP server in a child PHP process so
     * Espo\Core\HttpClient\Client executes a real Guzzle CurlHandler transfer.
     *
     * @param array<string, mixed> $config
     * @return array{port: int, statsFile: string, procIndex: int}
     */
    private function startLocalHttpServer(array $config): array
    {
        $suffix = bin2hex(random_bytes(8));
        $scriptFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "espo_http_srv_{$suffix}.php";
        $configFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "espo_http_cfg_{$suffix}.json";
        $statsFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "espo_http_stats_{$suffix}.json";

        $this->tempFiles[] = $scriptFile;
        $this->tempFiles[] = $configFile;
        $this->tempFiles[] = $statsFile;

        file_put_contents($configFile, json_encode($config, JSON_THROW_ON_ERROR));

        $serverCode = <<<'PHP'
<?php
declare(strict_types=1);

$configFile = $argv[1] ?? '';
$statsFile = $argv[2] ?? '';
$config = json_decode((string) file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Bind failed: {$errstr}\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);
$parts = explode(':', (string) $name);
$port = (int) end($parts);

fwrite(STDOUT, "PORT:{$port}\n");
fflush(STDOUT);

$maxRequests = (int) ($config['maxRequests'] ?? 1);
$bodyBytesSent = 0;
$requestsHandled = 0;

for ($reqIndex = 0; $reqIndex < $maxRequests; $reqIndex++) {
    $acceptTimeout = $reqIndex === 0 ? 10.0 : (float) ($config['nextAcceptTimeout'] ?? 5.0);
    $conn = @stream_socket_accept($server, $acceptTimeout);

    if ($conn === false) {
        break;
    }

    $requestsHandled++;
    stream_set_timeout($conn, 5);
    stream_set_write_buffer($conn, 0);

    // Read HTTP request headers.
    $req = '';
    while (!str_contains($req, "\r\n\r\n")) {
        $chunk = @fread($conn, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $req .= $chunk;
    }

    $mode = (string) ($config['mode'] ?? '');

    if ($mode === 'content_length_oversized') {
        $totalSize = (int) ($config['totalSize'] ?? (2 * 1024 * 1024));
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: image/png\r\n"
            . "Content-Length: {$totalSize}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);

        // Give client a brief window to abort on headers before streaming body chunks.
        usleep(20000);

        $chunkData = str_repeat('A', 8192);
        while ($bodyBytesSent < $totalSize) {
            $remaining = $totalSize - $bodyBytesSent;
            $slice = $remaining < 8192 ? substr($chunkData, 0, $remaining) : $chunkData;
            $written = @fwrite($conn, $slice);
            if ($written === false || $written === 0) {
                break;
            }
            $bodyBytesSent += $written;
            if ($written < strlen($slice)) {
                break;
            }
            @fflush($conn);
            usleep(1000);
        }
    } elseif ($mode === 'overflow_content_length') {
        $rawLength = (string) ($config['rawContentLength'] ?? '99999999999999999999999');
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Length: {$rawLength}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);

        usleep(20000);

        $chunkData = str_repeat('A', 8192);
        $totalToTry = 512 * 1024;
        while ($bodyBytesSent < $totalToTry) {
            $written = @fwrite($conn, $chunkData);
            if ($written === false || $written === 0) {
                break;
            }
            $bodyBytesSent += $written;
            @fflush($conn);
            usleep(1000);
        }
    } elseif ($mode === 'duplicate_content_length') {
        $clHeaders = is_array($config['contentLengthHeaders'] ?? null)
            ? $config['contentLengthHeaders']
            : ['100', '2097152'];
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/octet-stream\r\n";
        foreach ($clHeaders as $clValue) {
            $headers .= "Content-Length: {$clValue}\r\n";
        }
        $headers .= "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);

        usleep(20000);

        $chunkData = str_repeat('A', 8192);
        $totalToTry = 512 * 1024;
        while ($bodyBytesSent < $totalToTry) {
            $written = @fwrite($conn, $chunkData);
            if ($written === false || $written === 0) {
                break;
            }
            $bodyBytesSent += $written;
            @fflush($conn);
            usleep(1000);
        }
    } elseif ($mode === 'chunked_oversized') {
        $totalSize = (int) ($config['totalSize'] ?? (2 * 1024 * 1024));
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: image/png\r\n"
            . "Transfer-Encoding: chunked\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);

        $chunkData = str_repeat('A', 8192);
        while ($bodyBytesSent < $totalSize) {
            $remaining = $totalSize - $bodyBytesSent;
            $slice = $remaining < 8192 ? substr($chunkData, 0, $remaining) : $chunkData;
            $frame = dechex(strlen($slice)) . "\r\n" . $slice . "\r\n";
            $written = @fwrite($conn, $frame);
            if ($written === false || $written < strlen($frame)) {
                break;
            }
            $bodyBytesSent += strlen($slice);
            @fflush($conn);
            usleep(1000);
        }

        if ($bodyBytesSent >= $totalSize) {
            @fwrite($conn, "0\r\n\r\n");
            @fflush($conn);
        }
    } elseif ($mode === 'exact_size') {
        $size = (int) ($config['totalSize'] ?? 16384);
        $body = str_repeat('B', $size);
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Length: {$size}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers . $body);
        @fflush($conn);
        $bodyBytesSent = $size;
    } elseif ($mode === 'one_over_chunked') {
        $limit = (int) ($config['limit'] ?? 16384);
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Transfer-Encoding: chunked\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);

        $part1 = str_repeat('C', $limit);
        $frame1 = dechex(strlen($part1)) . "\r\n" . $part1 . "\r\n";
        $frame2 = "1\r\nX\r\n0\r\n\r\n";

        if (@fwrite($conn, $frame1) !== false) {
            $bodyBytesSent += strlen($part1);
            @fflush($conn);
            if (@fwrite($conn, $frame2) !== false) {
                $bodyBytesSent += 1;
                @fflush($conn);
            }
        }
    } elseif ($mode === 'gzip_bomb') {
        $uncompressedSize = (int) ($config['uncompressedSize'] ?? 131072);
        $compressed = gzencode(str_repeat('Z', $uncompressedSize));
        if ($compressed === false) {
            exit(2);
        }
        $len = strlen($compressed);
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Encoding: gzip\r\n"
            . "Content-Length: {$len}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers . $compressed);
        @fflush($conn);
        $bodyBytesSent = $len;
    } elseif ($mode === 'head_oversized_content_length') {
        $totalSize = (int) ($config['totalSize'] ?? (2 * 1024 * 1024));
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: image/png\r\n"
            . "Content-Length: {$totalSize}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);
    } elseif ($mode === 'redirect_to_oversized') {
        if ($reqIndex === 0) {
            $hop1Body = str_repeat('R', (int) ($config['hop1Size'] ?? 64));
            $hop1Len = strlen($hop1Body);
            $headers = "HTTP/1.1 302 Found\r\n"
                . "Location: http://127.0.0.1:{$port}/target\r\n"
                . "Content-Type: text/plain\r\n"
                . "Content-Length: {$hop1Len}\r\n"
                . "Connection: close\r\n\r\n";

            @fwrite($conn, $headers . $hop1Body);
            @fflush($conn);
            $bodyBytesSent += $hop1Len;
        } else {
            $totalSize = (int) ($config['totalSize'] ?? (2 * 1024 * 1024));
            $headers = "HTTP/1.1 200 OK\r\n"
                . "Content-Type: application/octet-stream\r\n"
                . "Transfer-Encoding: chunked\r\n"
                . "Connection: close\r\n\r\n";

            @fwrite($conn, $headers);
            @fflush($conn);

            $hop2Sent = 0;
            $chunkData = str_repeat('E', 8192);
            while ($hop2Sent < $totalSize) {
                $remaining = $totalSize - $hop2Sent;
                $slice = $remaining < 8192 ? substr($chunkData, 0, $remaining) : $chunkData;
                $frame = dechex(strlen($slice)) . "\r\n" . $slice . "\r\n";
                $written = @fwrite($conn, $frame);
                if ($written === false || $written < strlen($frame)) {
                    break;
                }
                $hop2Sent += strlen($slice);
                $bodyBytesSent += strlen($slice);
                @fflush($conn);
                usleep(1000);
            }

            if ($hop2Sent >= $totalSize) {
                @fwrite($conn, "0\r\n\r\n");
                @fflush($conn);
            }
        }
    } elseif ($mode === 'redirect_to_within_limit') {
        if ($reqIndex === 0) {
            $hop1Size = (int) ($config['hop1Size'] ?? 10000);
            $hop1Body = str_repeat('R', $hop1Size);
            $headers = "HTTP/1.1 302 Found\r\n"
                . "Location: http://127.0.0.1:{$port}/target\r\n"
                . "Content-Type: text/plain\r\n"
                . "Content-Length: {$hop1Size}\r\n"
                . "Connection: close\r\n\r\n";

            @fwrite($conn, $headers . $hop1Body);
            @fflush($conn);
            $bodyBytesSent += $hop1Size;
        } else {
            $hop2Size = (int) ($config['hop2Size'] ?? 10000);
            $hop2Body = str_repeat('D', $hop2Size);
            $headers = "HTTP/1.1 200 OK\r\n"
                . "Content-Type: application/octet-stream\r\n"
                . "Content-Length: {$hop2Size}\r\n"
                . "Connection: close\r\n\r\n";

            @fwrite($conn, $headers . $hop2Body);
            @fflush($conn);
            $bodyBytesSent += $hop2Size;
        }
    } elseif ($mode === 'oversized_redirect_hop1') {
        $totalSize = (int) ($config['totalSize'] ?? (2 * 1024 * 1024));
        $headers = "HTTP/1.1 302 Found\r\n"
            . "Location: http://127.0.0.1:{$port}/target\r\n"
            . "Content-Type: text/plain\r\n"
            . "Content-Length: {$totalSize}\r\n"
            . "Connection: close\r\n\r\n";

        @fwrite($conn, $headers);
        @fflush($conn);

        usleep(20000);

        $chunkData = str_repeat('F', 8192);
        while ($bodyBytesSent < $totalSize) {
            $remaining = $totalSize - $bodyBytesSent;
            $slice = $remaining < 8192 ? substr($chunkData, 0, $remaining) : $chunkData;
            $written = @fwrite($conn, $slice);
            if ($written === false || $written === 0) {
                break;
            }
            $bodyBytesSent += $written;
            @fflush($conn);
            usleep(1000);
        }
    }

    @fclose($conn);
}

@fclose($server);

file_put_contents(
    $statsFile,
    json_encode([
        'bodyBytesSent' => $bodyBytesSent,
        'requestsHandled' => $requestsHandled,
    ], JSON_THROW_ON_ERROR)
);
PHP;

        file_put_contents($scriptFile, $serverCode);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(
            [PHP_BINARY, $scriptFile, $configFile, $statsFile],
            $descriptors,
            $pipes,
        );

        $this->assertIsResource($proc, 'Failed to start local HTTP test server.');

        fclose($pipes[0]);
        unset($pipes[0]);

        stream_set_timeout($pipes[1], 5);
        $line = fgets($pipes[1]);

        $procIndex = count($this->processes);
        $this->processes[$procIndex] = [
            'proc' => $proc,
            'pipes' => $pipes,
        ];

        $this->assertIsString($line, 'Local HTTP test server did not report listening port.');
        $this->assertStringStartsWith('PORT:', $line);

        $port = (int) trim(substr($line, 5));
        $this->assertGreaterThan(0, $port);

        return [
            'port' => $port,
            'statsFile' => $statsFile,
            'procIndex' => $procIndex,
        ];
    }

    /**
     * @return array{bodyBytesSent: int, requestsHandled: int}
     */
    private function waitForServerStats(int $procIndex, string $statsFile): array
    {
        $entry = $this->processes[$procIndex] ?? null;

        if ($entry !== null) {
            foreach ($entry['pipes'] as $pipe) {
                @fclose($pipe);
            }

            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($entry['proc']);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            }

            @proc_terminate($entry['proc']);
            @proc_close($entry['proc']);
            unset($this->processes[$procIndex]);
        }

        $this->assertFileExists($statsFile);
        $decoded = json_decode((string) file_get_contents($statsFile), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return [
            'bodyBytesSent' => (int) ($decoded['bodyBytesSent'] ?? 0),
            'requestsHandled' => (int) ($decoded['requestsHandled'] ?? 0),
        ];
    }

    private function createClient(?int $maxResponseSize, ?Redirect $redirect = null): Client
    {
        $options = new Options(
            protocols: [Protocol::http],
            redirect: $redirect ?? new Redirect(),
            timeout: 5,
            connectTimeout: 5,
            internalHostRestriction: new InternalHostRestriction(restrict: false),
            stream: true,
            maxResponseSize: $maxResponseSize,
        );

        return new Client($options, new UrlCheck(new HostCheck()));
    }

    public function testAbortsImmediatelyOnOversizedContentLengthHeaderBeforeReadingBody(): void
    {
        $totalSize = 2 * 1024 * 1024; // 2 MB
        $maxSize = 16384; // 16 KB

        $server = $this->startLocalHttpServer([
            'mode' => 'content_length_oversized',
            'totalSize' => $totalSize,
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/huge.png");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertLessThan(65536, $stats['bodyBytesSent'], 'Transfer should abort on headers before reading 2 MB body.');
    }

    public function testAbortsChunkedTransferMidStreamWhenMaxResponseSizeExceeded(): void
    {
        $totalSize = 2 * 1024 * 1024; // 2 MB
        $maxSize = 16384; // 16 KB

        $server = $this->startLocalHttpServer([
            'mode' => 'chunked_oversized',
            'totalSize' => $totalSize,
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/stream.png");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertLessThan(262144, $stats['bodyBytesSent'], 'Chunked transfer should abort well before 2 MB.');
    }

    public function testAbortsChunkedResponseOneByteOverMaxResponseSize(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'one_over_chunked',
            'limit' => $maxSize,
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/one-over");

        try {
            $client->send($request);
            $this->fail('Expected SendException for response 1 byte over maxResponseSize.');
        } catch (SendException $e) {
            $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $e->getCode());
        } finally {
            $this->waitForServerStats($server['procIndex'], $server['statsFile']);
        }
    }

    public function testAbortsGzipCompressedBodyWhenDecompressedSizeExceedsMaxResponseSize(): void
    {
        if (!function_exists('gzencode')) {
            $this->markTestSkipped('ext-zlib is not available.');
        }

        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'gzip_bomb',
            'uncompressedSize' => 131072, // 128 KB uncompressed, < 300 bytes compressed
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/bomb.gz");

        try {
            $client->send($request);
            $this->fail('Expected SendException for gzip response expanding past maxResponseSize.');
        } catch (SendException $e) {
            $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $e->getCode());
        } finally {
            $this->waitForServerStats($server['procIndex'], $server['statsFile']);
        }
    }

    public function testSendAsyncAlsoEnforcesMaxResponseSize(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'chunked_oversized',
            'totalSize' => 2 * 1024 * 1024,
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/async-huge");

        try {
            $client->sendAsync($request)->wait();
            $this->fail('Expected SendException from sendAsync()->wait().');
        } catch (SendException $e) {
            $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $e->getCode());
        } finally {
            $this->waitForServerStats($server['procIndex'], $server['statsFile']);
        }
    }

    public function testAllowsResponseAtExactMaxResponseSizeBoundaryPositiveControl(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'exact_size',
            'totalSize' => $maxSize,
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/exact");

        $response = $client->send($request);
        $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($maxSize, strlen($body));
        $this->assertSame(str_repeat('B', $maxSize), $body);
    }

    public function testAllowsHeadRequestWithLargeContentLengthPositiveControl(): void
    {
        $server = $this->startLocalHttpServer([
            'mode' => 'head_oversized_content_length',
            'totalSize' => 2 * 1024 * 1024,
        ]);

        $client = $this->createClient(16384);
        $request = RequestCreator::create('HEAD', "http://127.0.0.1:{$server['port']}/head");

        $response = $client->send($request);
        $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testNullMaxResponseSizePreservesBackwardsCompatibilityPositiveControl(): void
    {
        $size = 32768;

        $server = $this->startLocalHttpServer([
            'mode' => 'exact_size',
            'totalSize' => $size,
        ]);

        $client = $this->createClient(null);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/unlimited");

        $response = $client->send($request);
        $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($size, strlen((string) $response->getBody()));
    }

    public function testOptionsMaxResponseSizeGetterAndWitherAreImmutable(): void
    {
        $base = new Options();
        $this->assertNull($base->maxResponseSize);
        $this->assertNull($base->getMaxResponseSize());

        $limited = $base->withMaxResponseSize(4096);
        $this->assertNull($base->getMaxResponseSize());
        $this->assertSame(4096, $limited->maxResponseSize);
        $this->assertSame(4096, $limited->getMaxResponseSize());

        $cleared = $limited->withMaxResponseSize(null);
        $this->assertNull($cleared->getMaxResponseSize());
        $this->assertSame(4096, $limited->getMaxResponseSize());
    }

    public function testOptionsRejectsZeroAndNegativeMaxResponseSize(): void
    {
        $invalidCases = [
            static fn (): Options => new Options(maxResponseSize: 0),
            static fn (): Options => new Options(maxResponseSize: -1),
            static fn (): Options => (new Options())->withMaxResponseSize(0),
            static fn (): Options => (new Options())->withMaxResponseSize(-128),
        ];

        foreach ($invalidCases as $index => $factory) {
            try {
                $factory();
                $this->fail("Expected InvalidArgumentException for invalid Options case #{$index}.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('positive integer', $e->getMessage());
            }
        }
    }

    public function testAbortsImmediatelyOnOverflowing64BitContentLengthHeader(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'overflow_content_length',
            'rawContentLength' => '99999999999999999999999',
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/overflow");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertLessThan(65536, $stats['bodyBytesSent']);
    }

    public function testAbortsImmediatelyOnDuplicateAndCommaSeparatedContentLengthHeaders(): void
    {
        $maxSize = 16384;

        // 1. Real cURL transfer with duplicate identical Content-Length headers (allowed by RFC 9110 §8.6).
        $server = $this->startLocalHttpServer([
            'mode' => 'duplicate_content_length',
            'contentLengthHeaders' => ['2097152', '2097152'],
        ]);

        $client = $this->createClient($maxSize);
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/dup-cl");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertLessThan(65536, $stats['bodyBytesSent']);

        // 2. Direct middleware on_headers verification for conflicting duplicate & comma-separated Content-Length
        //    (covers proxies / older libcurl builds that forward conflicting or comma-joined Content-Length headers).
        $method = new ReflectionMethod($client, 'createMaxResponseSizeMiddleware');
        /** @var callable(callable(RequestInterface, array<string, mixed>): PromiseInterface): (callable(RequestInterface, array<string, mixed>): PromiseInterface) $middleware */
        $middleware = $method->invoke($client, $maxSize);

        $headerCases = [
            ['100', '2097152'],
            ['100, 2097152'],
            ['99999999999999999999999'],
        ];

        foreach ($headerCases as $headerValues) {
            $handler = static function (RequestInterface $req, array $options) use ($headerValues): PromiseInterface {
                $onHeaders = $options['on_headers'] ?? null;
                if (!is_callable($onHeaders)) {
                    throw new RuntimeException('Missing on_headers callback.');
                }

                try {
                    $onHeaders(new Response(200, ['Content-Length' => $headerValues]));
                } catch (RuntimeException $e) {
                    return Create::rejectionFor($e);
                }

                return Create::promiseFor(new Response(200));
            };

            $wrapped = $middleware($handler);
            $promise = $wrapped(RequestCreator::create('GET', 'http://127.0.0.1/dup-header-check'), []);

            $middlewareCaught = null;

            try {
                $promise->wait();
            } catch (Throwable $e) {
                $middlewareCaught = $e;
            }

            $this->assertInstanceOf(SendException::class, $middlewareCaught);
            $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $middlewareCaught->getCode());
        }
    }

    public function testRedirectHop2OversizedBodyIsInterceptedWith413(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'redirect_to_oversized',
            'maxRequests' => 2,
            'hop1Size' => 64,
            'totalSize' => 2 * 1024 * 1024,
        ]);

        $client = $this->createClient(
            $maxSize,
            new Redirect(allow: true, protocols: [Protocol::http]),
        );
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/start");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertSame(2, $stats['requestsHandled']);
        $this->assertLessThan(262144, $stats['bodyBytesSent']);
    }

    public function testRedirectHop1OversizedBodyIsInterceptedBeforeFollowingRedirect(): void
    {
        $maxSize = 16384;

        $server = $this->startLocalHttpServer([
            'mode' => 'oversized_redirect_hop1',
            'maxRequests' => 2,
            'nextAcceptTimeout' => 0.3,
            'totalSize' => 2 * 1024 * 1024,
        ]);

        $client = $this->createClient(
            $maxSize,
            new Redirect(allow: true, protocols: [Protocol::http]),
        );
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/start");

        $caught = null;

        try {
            $client->send($request);
        } catch (SendException $e) {
            $caught = $e;
        }

        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $this->assertInstanceOf(SendException::class, $caught);
        $this->assertSame(Client::ERROR_CODE_RESPONSE_TOO_LARGE, $caught->getCode());
        $this->assertSame(1, $stats['requestsHandled']);
        $this->assertLessThan(65536, $stats['bodyBytesSent']);
    }

    public function testRedirectWithinPerHopLimitSucceedsAndResetsByteCounterPositiveControl(): void
    {
        $maxSize = 16384;
        $hop1Size = 10000;
        $hop2Size = 10000; // Combined 20000 > 16384, verifying per-hop counter reset.

        $server = $this->startLocalHttpServer([
            'mode' => 'redirect_to_within_limit',
            'maxRequests' => 2,
            'hop1Size' => $hop1Size,
            'hop2Size' => $hop2Size,
        ]);

        $client = $this->createClient(
            $maxSize,
            new Redirect(allow: true, protocols: [Protocol::http]),
        );
        $request = RequestCreator::create('GET', "http://127.0.0.1:{$server['port']}/start");

        $response = $client->send($request);
        $stats = $this->waitForServerStats($server['procIndex'], $server['statsFile']);

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $stats['requestsHandled']);
        $this->assertSame($hop2Size, strlen($body));
        $this->assertSame(str_repeat('D', $hop2Size), $body);
    }

    public function testClosesTempStreamOnNonExceededRejection(): void
    {
        $client = $this->createClient(1024);

        $method = new ReflectionMethod($client, 'createMaxResponseSizeMiddleware');
        /** @var callable(callable(RequestInterface, array<string, mixed>): PromiseInterface): (callable(RequestInterface, array<string, mixed>): PromiseInterface) $middleware */
        $middleware = $method->invoke($client, 1024);

        $capturedSink = null;
        $simulatedFailure = new RuntimeException('Simulated network timeout');

        $handler = static function (RequestInterface $request, array $options) use (&$capturedSink, $simulatedFailure): PromiseInterface {
            $capturedSink = $options['sink'] ?? null;

            return Create::rejectionFor($simulatedFailure);
        };

        $wrapped = $middleware($handler);
        $promise = $wrapped(RequestCreator::create('GET', 'http://127.0.0.1/fail'), []);

        $caught = null;

        try {
            $promise->wait();
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertSame($simulatedFailure, $caught);
        $this->assertInstanceOf(StreamInterface::class, $capturedSink);
        $this->assertFalse($capturedSink->isReadable(), 'Temp sink stream must be closed on non-exceeded rejection.');
        $this->assertFalse($capturedSink->isWritable(), 'Temp sink stream must be closed on non-exceeded rejection.');
    }
}
