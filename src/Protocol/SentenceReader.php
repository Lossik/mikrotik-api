<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Protocol;

use Lossik\DeviceCommunication\ProtocolException;

/**
 * Reads API sentences from a stream (TCP, or TLS - only the stream differs). ApiTransport calls takeSentence(), and
 * when there is none, isAtEnd(), judges its time limits and calls fill().
 *
 * The stream is read with `fread` in short ticks (`stream_set_timeout` of at most one second, or less when a limit
 * is closer), so a time limit never waits for a long blocking read; a read that times out is only a tick. Received
 * bytes stay in a buffer until a whole sentence is there: a word or a length prefix read in part survives any number
 * of ticks. The end of a sentence is its empty word, never an empty buffer. `feof()` decides whether the peer closed
 * the connection, also in the middle of a word or a length.
 *
 * @internal
 */
final class SentenceReader
{
    /** The longest single wait in `fread`, in seconds. */
    private const TICK = 1.0;

    private const CHUNK = 65536;

    private string $buffer = '';

    /** Where the next sentence starts in the buffer. */
    private int $offset = 0;

    /**
     * @param resource $stream a blocking stream
     */
    public function __construct(private $stream)
    {
    }

    /**
     * A monotonic clock in seconds.
     */
    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * A part of the next sentence is in the buffer (after takeSentence() returned null).
     */
    public function hasPartialSentence(): bool
    {
        return $this->offset < strlen($this->buffer);
    }

    /**
     * The peer closed the connection and everything it sent has been read.
     */
    public function isAtEnd(): bool
    {
        return feof($this->stream);
    }

    /**
     * Reads whatever arrives within $wait seconds (at most one tick) into the buffer.
     *
     * @return bool false = nothing arrived
     */
    public function fill(float $wait): bool
    {
        $tick = max(0.001, min(self::TICK, $wait));
        $seconds = (int) floor($tick);
        stream_set_timeout($this->stream, $seconds, (int) (($tick - $seconds) * 1e6));
        $chunk = @fread($this->stream, self::CHUNK);
        // false (a failed read) is handled like an empty read: isAtEnd() or a time limit ends the waiting
        if (!is_string($chunk) || $chunk === '') {
            return false;
        }
        if ($this->offset > 0) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->offset = 0;
        }
        $this->buffer .= $chunk;

        return true;
    }

    /**
     * The next complete sentence from the buffer (consumed), or null when the buffer does not hold one yet.
     *
     * @return list<string>|null
     * @throws ProtocolException
     */
    public function takeSentence(): ?array
    {
        $buffer = $this->buffer;
        $size = strlen($buffer);
        $pos = $this->offset;
        $words = [];
        while ($pos < $size) {
            $following = WordCodec::followingLengthBytes(ord($buffer[$pos]));
            if ($pos + 1 + $following > $size) {
                return null;
            }
            $length = WordCodec::decodeLength(substr($buffer, $pos, 1 + $following));
            $pos += 1 + $following;
            if ($length === 0) {
                $this->offset = $pos;

                return $words;
            }
            if ($pos + $length > $size) {
                return null;
            }
            $words[] = substr($buffer, $pos, $length);
            $pos += $length;
        }

        return null;
    }
}
