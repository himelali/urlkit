<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Support;

/**
 * Starts the PHP built-in web server on 127.0.0.1 for transport tests (no internet access needed).
 */
final class LocalServer
{
    /** @var resource|null */
    private $process;

    public readonly int $port;

    private function __construct(int $port)
    {
        $this->port = $port;
    }

    /**
     * Returns null when the server cannot be started in this environment.
     */
    public static function start(string $router): ?self
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            return null;
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = new self($port);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            // -n: the router needs only core functions, so the server must not depend on php.ini.
            [PHP_BINARY, '-n', '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return null;
        }
        $server->process = $process;

        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return $server;
            }
            usleep(50_000);
        }

        $server->stop();

        return null;
    }

    /**
     * Request lines ("HEAD /path") the server has received so far.
     *
     * @return list<string>
     */
    public function received(): array
    {
        $log = sys_get_temp_dir() . '/urlkit-server-' . $this->port . '.log';

        return is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    }

    public function url(string $path = '/'): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }
}
