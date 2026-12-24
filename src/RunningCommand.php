<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api;

use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\TrapException;
use Lossik\Mikrotik\Api\Protocol\Exchange;

/**
 * A command that runs on the connection next to others; ApiTransport::start() and startStream() return it.
 *
 * Its outcome is reported by wait() only: call it for every command in the end, otherwise nobody learns that the
 * device refused it or that its callback threw. While this object exists the transport is not destroyed; end the
 * connection with ApiTransport::close().
 */
final class RunningCommand
{
    /**
     * @param \Closure(Exchange): Result $wait
     * @param \Closure(Exchange): void $cancel
     * @internal
     */
    public function __construct(
        private readonly Exchange $exchange,
        private readonly \Closure $wait,
        private readonly \Closure $cancel,
    ) {
    }

    /**
     * Reads the connection until this command is finished; the rows of the other running commands reach their
     * callbacks meanwhile. A further call returns or throws the same again.
     *
     * @return Result the rows (of a cancelled command those read before cancel(): a reply that waited unread is
     *                lost); a command of startStream() has none, its callback got them
     * @throws TrapException the device refused the command (the transport stays open)
     * @throws ConnectionException the connection ended before the command was finished: EOF, a time limit of any
     *                             running command, `!fatal`, a protocol error, ApiTransport::close()
     * @throws \LogicException called while the callback of this command is running (the transport stays open)
     * @throws \Throwable what the callback of the command threw (the command was cancelled then); a
     *                    ConnectionException instead when the connection ended before the cancel was finished
     */
    public function wait(): Result
    {
        return ($this->wait)($this->exchange);
    }

    /**
     * Sends `/cancel` for this command and returns at once: the end is reported by wait() or isDone(). The device has
     * to finish the command within cancelTimeout, which replaces its other limits. No further row reaches the
     * callback, not even one that has already arrived. Sends nothing when the device has finished the command, the
     * command was cancelled before or the connection has ended.
     *
     * @throws ConnectionException writing failed; the transport is closed
     */
    public function cancel(): void
    {
        ($this->cancel)($this->exchange);
    }

    /**
     * The command is finished, well or not (see wait()): its last reply came and its callback returned from the last
     * row, or the connection ended. Reads nothing; only wait(), ApiTransport::poll(), execute() and stream() do.
     *
     * @phpstan-impure
     */
    public function isDone(): bool
    {
        return $this->exchange->isFinished();
    }
}
