<?php

declare(strict_types=1);

namespace CoolPay\Whmcs\Tests\Support;

/**
 * `php -S` serving the harness docroot, so the real callback file runs in its own process (it may exit()).
 */
final class HarnessServer
{
    private static ?self $instance = null;

    /** @var resource */
    private $process;

    private int $port;

    private function __construct(string $docroot)
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No free port');
        }
        $name = (string) stream_socket_get_name($socket, false);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);

        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $docroot, $docroot . '/router.php'];
        $env = getenv() + ['PHP_CLI_SERVER_WORKERS' => '4'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $docroot, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start php -S');
        }
        $this->process = $process;
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('php -S did not start on port ' . $this->port);
    }

    public static function get(string $docroot): self
    {
        if (self::$instance === null) {
            self::$instance = new self($docroot);
            register_shutdown_function(static function (): void {
                if (self::$instance !== null) {
                    proc_terminate(self::$instance->process);
                    proc_close(self::$instance->process);
                    self::$instance = null;
                }
            });
        }

        return self::$instance;
    }

    public function url(string $path = '/'): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $handle = curl_init($this->url($path));
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($method !== 'GET') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'body' => is_string($response) ? $response : ''];
    }

    /**
     * Sends several POSTs at the same moment.
     *
     * @param list<array{body: string, headers: array<string, string>}> $requests
     * @return list<array{status: int, body: string}>
     */
    public function concurrent(string $path, array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $request) {
            $handle = curl_init($this->url($path));
            $lines = [];
            foreach ($request['headers'] as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $request['body'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_TIMEOUT => 30,
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        $results = [];
        foreach ($handles as $handle) {
            $results[] = ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => (string) curl_multi_getcontent($handle)];
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);

        return $results;
    }
}
