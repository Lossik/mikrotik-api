<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api;

use Lossik\DeviceCommunication\AuthenticationException;
use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\CommunicationException;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\FatalException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\QueryWords;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\StreamingTransport;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\DeviceCommunication\UnsupportedOperationException;
use Lossik\Mikrotik\Api\Protocol\Exchange;
use Lossik\Mikrotik\Api\Protocol\Reply;
use Lossik\Mikrotik\Api\Protocol\SentenceReader;
use Lossik\Mikrotik\Api\Protocol\WordCodec;

/**
 * The RouterOS API (binary protocol over TCP, or over TLS with ApiOptions::$tls) as a Transport.
 *
 *     $transport = ApiTransport::connect('10.0.0.1', 'admin', 'secret', new ApiOptions(idleTimeout: 120));
 *
 * Every command carries its own `.tag`; its response is read sentence by sentence up to `!done`. A `!trap` is thrown
 * as TrapException only after `!done`, so the connection stays usable. Any ConnectionException (EOF, a time limit,
 * `!fatal`, a protocol error) closes the transport; every further call then throws ConnectionException without I/O.
 * stream() delivers the rows of a long-running command (`listen`) as they arrive and cancels it with `/cancel`.
 * start() and startStream() are execute() and stream() without the waiting: any number of commands runs on the
 * connection at once. The connection is read only inside wait(), poll(), execute() and stream(); each of them serves
 * every running command, so callbacks are called from there. A callback may run further commands on this transport.
 * When the connection ends, all commands that are not finished end with the same exception.
 * Both logins are supported: the post-6.43 one, and the legacy MD5 challenge login of older RouterOS (by the
 * documented scheme; the live suite runs it on RouterOS 6.34 and 6.42.12).
 */
final class ApiTransport implements StreamingTransport
{
    private const ERRNO_ETIMEDOUT_LINUX = 110;
    private const ERRNO_ETIMEDOUT_DARWIN = 60;
    private const ERRNO_ETIMEDOUT_WINDOWS = 10060;

    /** @var resource|null */
    private $stream;

    private ?SentenceReader $reader;

    private int $lastTag = 0;

    /** @var array<Exchange> the commands that are not finished, by their `.tag` */
    private array $running = [];

    /** @var array<Exchange> the commands being cancelled, by the `.tag` of their `/cancel` */
    private array $cancels = [];

    /** Seconds spent outside of reading so far; clock() leaves them out. */
    private float $paused = 0.0;

    /** Since when the transport has not been reading (by SentenceReader::now()); null = it is reading now. */
    private ?float $pausedSince;

    /** When the last byte came from the device (by clock()). */
    private float $lastByteAt = 0.0;

    /** When the last reply to a command without a callback came (by clock()). */
    private float $lastReplyAt = 0.0;

    private readonly bool $convertCharset;

    /**
     * @param resource $stream
     */
    private function __construct($stream, private readonly ApiOptions $options)
    {
        $this->stream = $stream;
        $this->reader = new SentenceReader($stream);
        $this->pausedSince = SentenceReader::now();
        $this->convertCharset = strcasecmp($options->charset, 'UTF-8') !== 0;
    }

    /**
     * Opens the connection and logs in.
     *
     * @throws TimeoutException connect timed out (ETIMEDOUT, or errno 0 after connectTimeout; 'connectTimeout'), or
     *                          the login response ran out of idleTimeout / responseTimeout
     * @throws ConnectionException the device is unreachable, refused the connection, closed the connection, or the
     *                             TLS handshake failed (the certificate or its fingerprint did not verify, no common
     *                             cipher)
     * @throws AuthenticationException wrong user name or password (also at the legacy MD5 login)
     * @throws ProtocolException the legacy login challenge of the device is malformed
     * @throws CommunicationException
     */
    public static function connect(
        string $host,
        string $user,
        string $password,
        ApiOptions $options = new ApiOptions(),
    ): self {
        $tls = $options->tls;
        $address = sprintf(
            '%s://%s:%d',
            $tls === null ? 'tcp' : 'ssl',
            str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host,
            $options->effectivePort(),
        );
        $context = stream_context_create($tls === null ? [] : ['ssl' => $tls->contextOptions($host)]);
        $started = SentenceReader::now();
        // a failed TLS handshake leaves errno 0 and no errstr; its reason is only in the warnings
        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;

            return true;
        }, E_WARNING);
        try {
            $stream = stream_socket_client(
                $address,
                $errno,
                $errstr,
                $options->connectTimeout,
                STREAM_CLIENT_CONNECT,
                $context,
            );
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            $message = sprintf(
                'Cannot connect to %s: %s',
                $address,
                implode('; ', array_filter([$errstr !== '' ? sprintf('%s (%d)', $errstr, $errno) : '', ...$warnings])),
            );
            $elapsed = SentenceReader::now() - $started;
            if (self::connectExceptionClass($errno, $elapsed, $options->connectTimeout) === TimeoutException::class) {
                throw new TimeoutException($message, 'connectTimeout');
            }
            throw new ConnectionException($message);
        }

        $transport = new self($stream, $options);
        try {
            $transport->login($user, $password);
        } catch (\Throwable $e) {
            $transport->close();
            throw $e;
        }

        return $transport;
    }

    /**
     * Decides whether a failed connect() attempt should be classified as a TimeoutException or a ConnectionException.
     *
     * Only explicit timeout errnos (Linux 110, Darwin/macOS 60, Windows 10060) or an errno 0 failure whose elapsed
     * time reached connectTimeout (e.g. TLS handshake stall) are treated as timeouts. Any other errno is a
     * ConnectionException (e.g. ECONNREFUSED 111/61/10061) regardless of elapsed time.
     *
     * @return class-string<ConnectionException>
     * @internal
     */
    public static function connectExceptionClass(?int $errno, float $elapsed, float $connectTimeout): string
    {
        $code = $errno ?? 0;
        if (
            $code === self::ERRNO_ETIMEDOUT_LINUX
            || $code === self::ERRNO_ETIMEDOUT_DARWIN
            || $code === self::ERRNO_ETIMEDOUT_WINDOWS
            || ($code === 0 && $elapsed >= $connectTimeout)
        ) {
            return TimeoutException::class;
        }

        return ConnectionException::class;
    }

    /**
     * @throws TrapException the device refused the command (the transport stays open)
     * @throws ConnectionException the transport is closed, or got closed by this call (EOF, time limit, `!fatal`,
     *                             protocol error)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     * @throws UnsupportedOperationException a query key that would read as another query word (nothing was sent)
     */
    public function execute(Command $command): Result
    {
        return $this->waitFor($this->begin(self::words($command)));
    }

    /**
     * Runs a long-running command (`listen`, `monitor`, …) and hands every row to $onRow as it arrives.
     *
     * The stream ends when the device finishes the command (`!done`). When $onRow returns false, or throws, the
     * command is cancelled: `/cancel` with its own `.tag` is sent (unless the device has finished the command),
     * no further row reaches $onRow, and the replies are read until both the command and `/cancel` are done (in any
     * order, within cancelTimeout). The transport is then usable again; an exception of $onRow is rethrown after that
     * (when the connection ends before that, the ConnectionException is thrown instead). The `!trap` of the command
     * that reports the cancel (`interrupted`) and a `!trap` of `/cancel` itself (the command had already finished) are
     * not errors. $onRow may run other commands on this transport; the rows that arrive meanwhile reach it after it
     * returns, in order. There is no keepalive.
     *
     * @param callable(array<string, string>): bool $onRow returns false = cancel
     * @param float|null $idleTimeout the longest silence of the device while streaming, without the time spent in
     *                                callbacks; null = no limit
     * @throws TrapException the device refused the command (the transport stays open)
     * @throws TimeoutException idleTimeout ran out while streaming ('idleTimeout'), the device did not finish the
     *                          cancelled command within cancelTimeout ('cancelTimeout'), or a limit of another
     *                          running command ran out; the transport is closed
     * @throws ConnectionException the transport is closed, or got closed by this call (EOF, `!fatal`, protocol
     *                             error)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     * @throws UnsupportedOperationException a query key that would read as another query word (nothing was sent)
     */
    public function stream(Command $command, callable $onRow, ?float $idleTimeout = null): void
    {
        $this->waitFor($this->begin(self::words($command), $onRow(...), $idleTimeout));
    }

    /**
     * Sends the command and returns without waiting: execute() is start() and wait(). Only for commands that end by
     * themselves; `listen` belongs to startStream() (here its rows would pile up in memory and its silence would run
     * out of ApiOptions::$idleTimeout).
     *
     * @throws ConnectionException the transport is closed, or writing failed (then it is closed)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     * @throws UnsupportedOperationException a query key that would read as another query word (nothing was sent)
     */
    public function start(Command $command): RunningCommand
    {
        return $this->handle($this->begin(self::words($command)));
    }

    /**
     * Sends a long-running command and returns without waiting: stream() is startStream() and wait(). $onRow gets the
     * rows while the connection is being read (see poll()).
     *
     * @param callable(array<string, string>): bool $onRow returns false = cancel
     * @param float|null $idleTimeout the longest silence of the device on the whole connection, without the time spent
     *                                outside of reading and without the time of $onRow, also when that waits for a
     *                                command of its own; null = no limit
     * @throws ConnectionException the transport is closed, or writing failed (then it is closed)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     * @throws UnsupportedOperationException a query key that would read as another query word (nothing was sent)
     */
    public function startStream(Command $command, callable $onRow, ?float $idleTimeout = null): RunningCommand
    {
        return $this->handle($this->begin(self::words($command), $onRow(...), $idleTimeout));
    }

    /**
     * Serves the running commands: returns after one reply was handled (with its callback), or after $timeout seconds
     * without one. The outcome of the commands is not thrown here, see RunningCommand::wait().
     *
     * @phpstan-impure
     * @return bool false = no command was running when poll() was called, nothing was read
     * @throws ConnectionException the transport is closed, or the connection ended (EOF, a time limit, `!fatal`,
     *                             protocol error)
     */
    public function poll(float $timeout): bool
    {
        if ($this->stream === null) {
            throw new ConnectionException('The transport is closed');
        }
        if ($this->running === []) {
            return false;
        }
        $until = SentenceReader::now() + $timeout;
        do {
            $handled = $this->pump($until);
        } while (!$handled && SentenceReader::now() < $until);

        return true;
    }

    public function close(): void
    {
        $this->fail(new ConnectionException('The transport is closed'));
    }

    public function isOpen(): bool
    {
        return $this->stream !== null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Logs in with `/login =name= =password=` (RouterOS 6.43 and newer). A reply that carries `=ret=<32 hex>` is the
     * challenge of the legacy login of older RouterOS, which is answered with `/login =name= =response=00<md5>`,
     * md5 over a zero byte, the password and the decoded challenge. The exchange (`=ret=` of 32 hex digits, then
     * `=response=00` and 32 hex digits) is shown in the examples of the API manual,
     * https://help.mikrotik.com/docs/spaces/ROS/pages/47579160/API ("Initial login"); the formula comes from the former
     * MikroTik wiki page Manual:API, which the manual no longer spells out.
     * The first sentence already carries the password in clear (a router that answers with a challenge ignores it),
     * so plain TCP shows it to the network even when the response is sent; use TLS for any router that is not on a
     * trusted segment.
     *
     * @throws AuthenticationException the device refused the user name or the password
     * @throws ProtocolException the challenge is not 32 hexadecimal digits
     * @throws CommunicationException
     */
    private function login(string $user, string $password): void
    {
        try {
            $challenge = $this->waitFor($this->begin(['/login', '=name=' . $user, '=password=' . $password]))->ret;
            if ($challenge === null) {
                return;
            }
            if (preg_match('/^[0-9a-f]{32}\z/i', $challenge) !== 1) {
                throw new ProtocolException('The login challenge of the device is not 32 hexadecimal digits');
            }
            // the digest covers the password as the router receives it, i.e. after the charset conversion
            $digest = md5("\x00" . $this->toDevice($password) . (string) hex2bin($challenge));
            $this->waitFor($this->begin(['/login', '=name=' . $user, '=response=00' . $digest]));
        } catch (TrapException $e) {
            throw new AuthenticationException($e->getMessage(), 0, $e);
        }
    }

    private function handle(Exchange $exchange): RunningCommand
    {
        return new RunningCommand($exchange, $this->waitFor(...), $this->cancel(...));
    }

    /**
     * Sends a command with a new `.tag`; its replies are handled by pump().
     *
     * @param list<string> $words the command without `.tag`
     * @param (\Closure(array<string, string>): mixed)|null $onRow null = collect the rows for the Result
     * @param float|null $idleTimeout the longest silence of the device while streaming to $onRow
     * @throws ConnectionException the transport is closed, or writing failed (then it is closed)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     */
    private function begin(array $words, ?\Closure $onRow = null, ?float $idleTimeout = null): Exchange
    {
        $tag = $this->send($words);
        $now = $this->clock();
        $responseTimeout = $onRow === null ? $this->options->responseTimeout : null;

        return $this->running[$tag] = new Exchange(
            $tag,
            $onRow,
            $onRow === null ? $this->options->idleTimeout : $idleTimeout,
            $responseTimeout === null ? null : $now + $responseTimeout,
            'responseTimeout',
            $now,
        );
    }

    /**
     * @param list<string> $words the command without `.tag`
     * @return string the new `.tag` it was sent with
     * @throws ConnectionException the transport is closed, or writing failed (then it is closed)
     * @throws \InvalidArgumentException a word cannot be converted to the configured charset (nothing was sent)
     */
    private function send(array $words): string
    {
        $stream = $this->stream ?? throw new ConnectionException('The transport is closed');
        $tag = (string) ++$this->lastTag;
        $bytes = '';
        foreach ([...$words, '.tag=' . $tag] as $word) {
            $bytes .= WordCodec::encodeWord($this->toDevice($word));
        }
        $bytes .= "\x00";

        try {
            $this->write($stream, $bytes);
        } catch (ConnectionException $e) {
            $this->fail($e);
            throw $e;
        }

        return $tag;
    }

    /**
     * Hands over no further row of the command, not even one that has already arrived, and sends `/cancel` unless the
     * device has finished the command (or it was cancelled before).
     *
     * @throws ConnectionException writing failed; the transport is closed
     */
    private function cancel(Exchange $exchange): void
    {
        $exchange->queue = new \SplQueue();
        if ($exchange->failure !== null || $exchange->commandDone || $exchange->cancelTag !== null) {
            return;
        }
        $cancelTag = $this->send(['/cancel', '=tag=' . $exchange->tag]);
        $exchange->cancelTag = $cancelTag;
        $exchange->deadline = $this->clock() + $this->options->cancelTimeout;
        $exchange->deadlineName = 'cancelTimeout';
        $this->cancels[$cancelTag] = $exchange;
    }

    /**
     * Reads the connection until the command is finished.
     *
     * @throws TrapException
     * @throws ConnectionException
     * @throws \LogicException the callback of the command is running: it could never finish
     */
    private function waitFor(Exchange $exchange): Result
    {
        if ($exchange->inCallback) {
            throw new \LogicException('A command cannot be waited for while its callback is running');
        }
        while (!$exchange->isFinished()) {
            $this->pump(INF);
        }
        $error = $exchange->failure ?? $exchange->callbackError;
        if ($error !== null) {
            throw $error;
        }
        if ($exchange->traps !== []) {
            throw self::trap($exchange->traps);
        }

        return new Result($exchange->rows, $exchange->ret);
    }

    /**
     * The one place that reads the connection, for every running command: handles one reply sentence, or (when none
     * is complete) reads once, for at most one tick of SentenceReader. The time limits are judged before every read.
     *
     * @param float $until do not wait for data past this time (by SentenceReader::now())
     * @return bool true = a sentence was handled
     * @throws ConnectionException the connection ended; the transport is closed and every running command failed
     */
    private function pump(float $until): bool
    {
        $reader = $this->reader ?? throw new ConnectionException('The transport is closed');
        $this->resumeClock();
        try {
            $words = $reader->takeSentence();
            if ($words !== null) {
                $this->dispatch(Reply::fromWords(array_map(
                    fn (string $word): string => $this->fromDevice($word),
                    $words,
                )));

                return true;
            }
            if ($reader->isAtEnd()) {
                throw new ConnectionException('The device closed the connection');
            }
            if ($reader->fill(min($until - SentenceReader::now(), $this->timeLeft()))) {
                $this->lastByteAt = $this->clock();
            }

            return false;
        } catch (ConnectionException $e) {
            $this->fail($e);
            throw $e;
        } finally {
            $this->pauseClock();
        }
    }

    /**
     * Hands one reply to the command it belongs to, by its `.tag`. `!fatal` is taken whatever its tag (the device
     * closes the connection after it). A missing tag counts as a foreign one. Every reply carries the tag except
     * `!fatal`: the live suite passes on CHR 6.34 … 7.25rc3.
     *
     * @throws ConnectionException
     */
    private function dispatch(Reply $reply): void
    {
        if ($reply->type === '!fatal') {
            throw self::fatal($reply);
        }
        $cancelled = $this->cancels[$reply->tag ?? ''] ?? null;
        if ($cancelled !== null) {
            // a !trap of /cancel means the command had already finished; only its !done matters
            if ($reply->type === '!done') {
                $cancelled->cancelDone = true;
                $this->forgetFinished($cancelled);
            }

            return;
        }
        $exchange = $this->running[$reply->tag ?? ''] ?? null;
        if ($exchange === null || $exchange->repliesComplete()) {
            throw new ProtocolException(
                sprintf('A reply with .tag %s that belongs to no running command', $reply->tag ?? '(none)'),
            );
        }
        if ($exchange->onRow === null) {
            $this->lastReplyAt = $this->clock();
        }
        switch ($reply->type) {
            case '!re':
                if ($exchange->cancelTag !== null) {
                    break;
                }
                if ($exchange->onRow === null) {
                    $exchange->rows[] = $reply->attributes;
                    break;
                }
                $exchange->queue->enqueue($reply->attributes);
                $this->deliver($exchange, $exchange->onRow);
                break;
            case '!trap':
                // the trap that reports our own /cancel is not an error
                if ($exchange->cancelTag === null || ($reply->attributes['message'] ?? null) !== 'interrupted') {
                    $exchange->traps[] = $reply->attributes;
                }
                break;
            case '!empty':
                break;
            case '!done':
                $exchange->ret = $reply->attributes['ret'] ?? null;
                $exchange->commandDone = true;
                $this->forgetFinished($exchange);
                break;
            default:
                throw new ProtocolException('Unknown reply sentence type ' . $reply->type);
        }
    }

    /**
     * Calls the callback with the waiting rows. A callback is never nested in itself: a row that arrives while it
     * runs a command of its own stays in the queue until it returns.
     *
     * @param \Closure(array<string, string>): mixed $onRow
     * @throws ConnectionException
     */
    private function deliver(Exchange $exchange, \Closure $onRow): void
    {
        if ($exchange->inCallback) {
            return;
        }
        while ($exchange->failure === null && !$exchange->queue->isEmpty()) {
            $row = $exchange->queue->dequeue();
            $exchange->inCallback = true;
            $this->pauseClock();
            try {
                $continue = $onRow($row) !== false;
            } catch (\Throwable $e) {
                $exchange->callbackError = $e;
                $continue = false;
            } finally {
                $exchange->inCallback = false;
                $this->resumeClock();
                // the callback may have read the connection for a command of its own; its time does not count
                $exchange->idleFrom = $this->clock();
            }
            if (!$continue) {
                $this->cancel($exchange);
            }
        }
        $this->forgetFinished($exchange);
    }

    private function forgetFinished(Exchange $exchange): void
    {
        if ($exchange->isFinished()) {
            unset($this->running[$exchange->tag], $this->cancels[$exchange->cancelTag ?? '']);
        }
    }

    /**
     * Closes the connection and ends every command that is not finished with $error; rows that were not handed over
     * yet are dropped.
     */
    private function fail(ConnectionException $error): void
    {
        foreach ($this->running as $exchange) {
            $exchange->failure = $error;
        }
        $this->running = [];
        $this->cancels = [];
        if ($this->stream !== null) {
            @fclose($this->stream);
        }
        $this->stream = null;
        $this->reader = null;
    }

    /**
     * The clock of the time limits, in seconds. It stands still while the transport is not reading (a callback runs,
     * the caller does something else): what the device sent meanwhile waits in the socket.
     */
    private function clock(): float
    {
        return ($this->pausedSince ?? SentenceReader::now()) - $this->paused;
    }

    private function pauseClock(): void
    {
        $this->pausedSince ??= SentenceReader::now();
    }

    private function resumeClock(): void
    {
        if ($this->pausedSince !== null) {
            $this->paused += SentenceReader::now() - $this->pausedSince;
            $this->pausedSince = null;
        }
    }

    /**
     * Seconds until the first time limit of the running commands runs out; INF = no limit.
     *
     * @throws TimeoutException one has run out
     */
    private function timeLeft(): float
    {
        $now = $this->clock();
        $left = INF;
        foreach ($this->running as $exchange) {
            if ($exchange->repliesComplete()) {
                continue;
            }
            if ($exchange->deadline !== null && $now >= $exchange->deadline) {
                throw new TimeoutException(
                    sprintf('The response did not complete within %s', $exchange->deadlineName),
                    $exchange->deadlineName,
                );
            }
            // a cancelled command has only the limit of the cancel; the time of a callback does not count, not even
            // when it waits for a command of its own (that one has its own limits)
            $idleTimeout = $exchange->cancelTag === null && !$exchange->inCallback ? $exchange->idleTimeout : null;
            $silentSince = $this->silentSince($exchange);
            $idleDeadline = $silentSince + ($idleTimeout ?? INF);
            if ($now >= $idleDeadline) {
                throw new TimeoutException(
                    sprintf('No reply from the device for %.1f s (idleTimeout)', $now - $silentSince),
                    'idleTimeout',
                );
            }
            $left = min($left, $idleDeadline - $now, ($exchange->deadline ?? INF) - $now);
        }

        return $left;
    }

    /**
     * Since when the device has been silent for the command (by clock()). A stream asks whether the device is alive:
     * any byte counts. A command without a callback waits for its answer, which the rows of a stream must not hide:
     * only replies to such commands count (to any of them, because the device answers a long line of commands one
     * after another), and a sentence received in part, which may be one.
     */
    private function silentSince(Exchange $exchange): float
    {
        $heardAt = $exchange->onRow !== null || $this->reader?->hasPartialSentence() === true
            ? $this->lastByteAt
            : $this->lastReplyAt;

        return max($exchange->idleFrom, $heardAt);
    }

    /**
     * @param non-empty-list<array<string, string>> $traps the attributes of every `!trap` of the response
     */
    private static function trap(array $traps): TrapException
    {
        $category = $traps[0]['category'] ?? null;

        return new TrapException(
            $traps[0]['message'] ?? 'The device refused the command',
            $category !== null && ctype_digit($category) ? (int) $category : null,
            $traps,
        );
    }

    private static function fatal(Reply $reply): FatalException
    {
        $reason = $reply->otherWords[0] ?? $reply->attributes['message'] ?? '';

        return new FatalException($reason !== '' ? $reason : 'The device ended the session', $reason);
    }

    /**
     * The words of a command, without `.tag`.
     *
     * @return list<string>
     */
    private static function words(Command $command): array
    {
        $words = [rtrim($command->menu, '/') . '/' . $command->verb];
        foreach ($command->attributes as $key => $value) {
            $words[] = '=' . $key . '=' . $value;
        }
        if ($command->proplist !== []) {
            $words[] = '=.proplist=' . implode(',', $command->proplist);
        }
        if ($command->query !== null) {
            array_push($words, ...QueryWords::compile($command->query));
        }

        return $words;
    }

    /**
     * @param resource $stream
     * @throws ConnectionException
     */
    private function write($stream, string $bytes): void
    {
        $timeout = $this->options->idleTimeout;
        stream_set_timeout($stream, (int) floor($timeout), (int) (($timeout - floor($timeout)) * 1e6));
        while ($bytes !== '') {
            $written = @fwrite($stream, $bytes);
            if ($written === false || $written === 0) {
                throw new ConnectionException('Writing to the device failed');
            }
            $bytes = substr($bytes, $written);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function toDevice(string $word): string
    {
        if (!$this->convertCharset) {
            return $word;
        }
        $converted = @iconv('UTF-8', $this->options->charset, $word);
        if ($converted === false) {
            throw new \InvalidArgumentException(
                sprintf('A word of the command cannot be converted from UTF-8 to %s', $this->options->charset),
            );
        }

        return $converted;
    }

    /**
     * @throws ProtocolException
     */
    private function fromDevice(string $word): string
    {
        if (!$this->convertCharset) {
            return $word;
        }
        $converted = @iconv($this->options->charset, 'UTF-8', $word);
        if ($converted === false) {
            throw new ProtocolException(sprintf('A word from the device is not valid %s', $this->options->charset));
        }

        return $converted;
    }
}
