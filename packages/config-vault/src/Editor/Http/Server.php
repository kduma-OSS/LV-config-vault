<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Editor\Http;

use KDuma\ConfigVault\Editor\EditorOptions;
use KDuma\ConfigVault\Editor\Security\Guard;
use KDuma\ConfigVault\VaultException;

/**
 * Single-process HTTP/1.1 server on 127.0.0.1: non-blocking sockets and a stream_select loop, one request per connection
 * (Connection: close). It never logs or prints anything.
 */
final class Server
{
    /** After the response the connection is half-closed and the client's remaining bytes are discarded for a short while. */
    private const float LINGER_SECONDS = 2.0;

    private const int LINGER_BYTES = 1048576;

    /** @var resource|null */
    private $listener = null;

    private ?string $stopReason = null;

    private bool $stopAfterResponse = false;

    /** @var array<int, array{stream: resource, reader: RequestReader, out: string, deadline: float, drained: int, lingering: bool}> */
    private array $connections = [];

    public function __construct(private readonly EditorOptions $options) {}

    /**
     * Binds 127.0.0.1 (never another address) and returns the port.
     */
    public function listen(): int
    {
        if ($this->listener !== null) {
            throw new \LogicException('The server is already listening.');
        }

        $listener = @stream_socket_server('tcp://127.0.0.1:'.$this->options->port, $errorCode, $errorMessage);

        if ($listener === false) {
            throw VaultException::cannotListen($this->options->port, $errorMessage);
        }

        stream_set_blocking($listener, false);
        $this->listener = $listener;

        $name = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** Stops the loop as soon as possible. */
    public function stop(string $reason = 'stopped'): void
    {
        $this->stopReason ??= $reason;
    }

    /** Stops once every response that is currently being written has been sent (for POST /api/quit). */
    public function stopAfterResponse(): void
    {
        $this->stopAfterResponse = true;
    }

    /**
     * Serves until stopped; returns the reason ("quit", "idle timeout", "interrupted", ...).
     *
     * @param  ?\Closure(): void  $onTick  called after every pass of the loop (about once a second when idle)
     * @param  ?\Closure(): void  $onStop  called once when the loop ends, whatever the reason
     */
    public function serve(Guard $guard, ?\Closure $onTick = null, ?\Closure $onStop = null): string
    {
        if ($this->listener === null) {
            throw new \LogicException('Call listen() first.');
        }

        $restore = $this->installSignalHandlers();
        $lastActivity = self::now(); // startup counts as activity

        try {
            while ($this->stopReason === null) {
                $this->tick($guard, $lastActivity);

                if ($onTick !== null) {
                    $onTick();
                }

                if ($this->stopReason === null && $this->stopAfterResponse && ! $this->hasPendingOutput()) {
                    $this->stop('quit');
                }

                if ($this->stopReason === null && self::now() - $lastActivity >= $this->options->idleSeconds) {
                    $this->stop('idle timeout');
                }
            }
        } finally {
            if ($onStop !== null) {
                $onStop();
            }

            foreach ($this->connections as $id => $connection) {
                $this->close($id);
            }

            fclose($this->listener);
            $this->listener = null;
            $restore();
        }

        $reason = $this->stopReason;
        $this->stopReason = null;
        $this->stopAfterResponse = false;

        return $reason;
    }

    /** One pass of the loop: waits at most one second (the tick) for activity. */
    private function tick(Guard $guard, float &$lastActivity): void
    {
        $read = [];
        $write = [];

        if (count($this->connections) < $this->options->maxConnections) {
            $read[] = $this->listener;
        }

        foreach ($this->connections as $id => $connection) {
            if ($connection['out'] === '') {
                $read[] = $connection['stream'];
            } else {
                $write[] = $connection['stream'];
            }
        }

        $except = null;

        // a signal interrupting the select is expected: it returns false with a warning
        if (@stream_select($read, $write, $except, 1) === false) {
            $read = [];
            $write = [];
        }

        foreach ($read as $stream) {
            if ($stream === $this->listener) {
                $this->accept();

                continue;
            }

            $id = $this->idOf($stream);

            if ($id !== null) {
                $this->receive($id, $guard, $lastActivity);
            }
        }

        foreach ($write as $stream) {
            $id = $this->idOf($stream);

            if ($id !== null) {
                $this->send($id);
            }
        }

        $now = self::now();

        foreach (array_keys($this->connections) as $id) {
            if (! isset($this->connections[$id])) {
                continue; // closed meanwhile
            }

            $connection = $this->connections[$id];

            if ($now < $connection['deadline']) {
                continue;
            }

            if ($connection['out'] === '' && ! $connection['lingering']) {
                $this->respond($id, Response::empty(408));
            } else {
                $this->close($id);
            }
        }
    }

    private function accept(): void
    {
        while (count($this->connections) < $this->options->maxConnections) {
            $stream = @stream_socket_accept($this->listener, 0);

            if ($stream === false) {
                return;
            }

            stream_set_blocking($stream, false);
            $this->connections[] = [
                'stream' => $stream,
                'reader' => new RequestReader($this->options),
                'out' => '',
                'deadline' => self::now() + $this->options->readTimeoutSeconds,
                'drained' => 0,
                'lingering' => false,
            ];
        }
    }

    private function receive(int $id, Guard $guard, float &$lastActivity): void
    {
        if (! isset($this->connections[$id])) {
            return;
        }

        $connection = $this->connections[$id];
        $bytes = @fread($connection['stream'], 65536);

        if ($bytes === false || ($bytes === '' && feof($connection['stream']))) {
            $this->close($id);

            return;
        }

        if ($connection['lingering']) {
            $this->connections[$id]['drained'] += strlen($bytes);

            if ($this->connections[$id]['drained'] > self::LINGER_BYTES) {
                $this->close($id);
            }

            return;
        }

        try {
            $request = $connection['reader']->feed($bytes);
        } catch (HttpError $e) {
            $this->respond($id, Response::empty($e->status));

            return;
        }

        if ($request === null) {
            return;
        }

        try {
            $response = $guard->handle($request);

            if ($response->status < 400 && $guard->isAuthenticated($request)) {
                $lastActivity = self::now();
            }
        } catch (\Throwable) {
            $response = Response::empty(500); // no details, they could contain secrets
        }

        $this->respond($id, $response);
    }

    private function respond(int $id, Response $response): void
    {
        if (! isset($this->connections[$id])) {
            return;
        }

        $this->connections[$id]['out'] = $response->secure()->toWire();
        $this->connections[$id]['deadline'] = self::now() + $this->options->readTimeoutSeconds;
        $this->send($id);
    }

    private function send(int $id): void
    {
        if (! isset($this->connections[$id])) {
            return;
        }

        $connection = $this->connections[$id];
        $written = @fwrite($connection['stream'], $connection['out']);

        if ($written === false) {
            $this->close($id);

            return;
        }

        $this->connections[$id]['out'] = (string) substr($connection['out'], $written);

        if ($this->connections[$id]['out'] === '') {
            @stream_socket_shutdown($connection['stream'], STREAM_SHUT_WR);
            $this->connections[$id]['lingering'] = true;
            $this->connections[$id]['deadline'] = self::now() + self::LINGER_SECONDS;
        }
    }

    private function close(int $id): void
    {
        if (isset($this->connections[$id])) {
            @fclose($this->connections[$id]['stream']);
            unset($this->connections[$id]);
        }
    }

    /**
     * @param  resource  $stream
     */
    private function idOf($stream): ?int
    {
        foreach ($this->connections as $id => $connection) {
            if ($connection['stream'] === $stream) {
                return $id;
            }
        }

        return null;
    }

    private function hasPendingOutput(): bool
    {
        foreach ($this->connections as $connection) {
            if ($connection['out'] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \Closure(): void restores the previous signal handling
     */
    private function installSignalHandlers(): \Closure
    {
        if (! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')) {
            return static function (): void {};
        }

        $async = pcntl_async_signals();
        $previous = [];

        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, fn () => $this->stop('interrupted'));
        }

        return static function () use ($async, $previous): void {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }

            pcntl_async_signals($async);
        };
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
