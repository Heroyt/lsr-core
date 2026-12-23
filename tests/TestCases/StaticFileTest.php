<?php

declare(strict_types=1);

namespace TestCases;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * App::run() sends public files only, in a worker and behind a web server.
 */
class StaticFileTest extends TestCase
{
    private const DIR = 'assets/sf-static-test';

    private const SECRET = 'sf-static-secret.neon';

    /** @var resource */
    private static $server;

    private static int $port;

    private static bool $createdAssets = false;

    public static function setUpBeforeClass(): void {
        self::$createdAssets = ! is_dir(ROOT . 'assets');
        mkdir(ROOT . self::DIR, 0777, true);
        file_put_contents(ROOT . self::DIR . '/logo.svg', '<svg/>');
        file_put_contents(ROOT . self::SECRET, 'password: secret');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        assert(is_resource($socket));
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, ROOT . 'tests/static-server.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            ROOT,
        );
        assert(is_resource($server));
        self::$server = $server;
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', self::$port) === false; $i++) {
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void {
        proc_terminate(self::$server);
        proc_close(self::$server);
        unlink(ROOT . self::DIR . '/logo.svg');
        rmdir(ROOT . self::DIR);
        unlink(ROOT . self::SECRET);
        if (self::$createdAssets) {
            rmdir(ROOT . 'assets');
        }
    }

    public function test_a_worker_gets_a_response_for_a_public_file(): void {
        $process = proc_open(
            [PHP_BINARY, ROOT . 'tests/static-server.php', '/assets/sf-static-test/logo.svg'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            ROOT,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertSame(
            "200\nContent-Type: image/svg+xml\nX-Content-Type-Options: nosniff\n"
            . "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox\n\n<svg/>",
            $output,
        );
    }

    public function test_a_web_server_request_gets_a_public_file(): void {
        [$body, $headers] = $this->get('/assets/sf-static-test/logo.svg');

        self::assertSame('<svg/>', $body);
        self::assertContains('Content-Type: image/svg+xml', $headers);
        self::assertContains('X-Content-Type-Options: nosniff', $headers);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privatePaths(): iterable {
        yield 'file in the root' => ['/' . self::SECRET];
        yield 'dot dot' => ['/assets/../' . self::SECRET];
        yield 'encoded dot dot' => ['/assets/%2e%2e/' . self::SECRET];
        yield 'query names a file' => ['/index.php?p=/' . self::SECRET];
    }

    #[DataProvider('privatePaths')]
    public function test_other_files_are_left_to_the_routes(string $path): void {
        [$body] = $this->get($path);

        self::assertSame('ROUTED', $body);
    }

    /**
     * @return array{string, list<string>}
     */
    private function get(string $path): array {
        $socket = fsockopen('127.0.0.1', self::$port);
        self::assertIsResource($socket);
        fwrite($socket, "GET {$path} HTTP/1.0\r\nHost: localhost\r\n\r\n");
        [$head, $body] = explode("\r\n\r\n", (string) stream_get_contents($socket), 2) + [1 => ''];
        fclose($socket);

        return [$body, explode("\r\n", $head)];
    }
}
