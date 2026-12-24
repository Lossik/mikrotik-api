<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Protocol;

use Lossik\DeviceCommunication\ConnectionException;

/**
 * The state of one command on the connection, from sending it until its last `!done` arrived and its last row was
 * handed over. ApiTransport drives it.
 *
 * @internal
 */
final class Exchange
{
    /** @var list<array<string, string>> the rows of a command without a callback */
    public array $rows = [];

    /** @var \SplQueue<array<string, string>> rows waiting for the callback (it runs a command of its own meanwhile) */
    public \SplQueue $queue;

    /** @var list<array<string, string>> the attributes of every `!trap` */
    public array $traps = [];

    /** The `=ret=` of `!done`. */
    public ?string $ret = null;

    /** The callback is running now. */
    public bool $inCallback = false;

    /** What the callback threw; the command was cancelled then, unless the device had finished it. */
    public ?\Throwable $callbackError = null;

    /** What ended the connection before the command was finished. */
    public ?ConnectionException $failure = null;

    /** The `!done` of the command arrived. */
    public bool $commandDone = false;

    /** The `.tag` of the `/cancel` of this command; null = not cancelled. */
    public ?string $cancelTag = null;

    /** The `!done` of the `/cancel` arrived. */
    public bool $cancelDone = false;

    /**
     * @param (\Closure(array<string, string>): mixed)|null $onRow null = collect the rows
     * @param float|null $idleTimeout the longest silence, in seconds; null = no limit
     * @param float|null $deadline the time by which the replies must be complete; null = none
     * @param string $deadlineName the name of the limit behind $deadline, for the TimeoutException
     * @param float $idleFrom silence before this time does not count: when the command was sent, later when its
     *                        callback returned the last time; the times are those of the clock of ApiTransport
     */
    public function __construct(
        public readonly string $tag,
        public readonly ?\Closure $onRow,
        public readonly ?float $idleTimeout,
        public ?float $deadline,
        public string $deadlineName,
        public float $idleFrom,
    ) {
        $this->queue = new \SplQueue();
    }

    /**
     * Nothing more comes from the device: the command is done, and so is its `/cancel` (the order is not fixed).
     */
    public function repliesComplete(): bool
    {
        return $this->commandDone && ($this->cancelTag === null || $this->cancelDone);
    }

    public function isFinished(): bool
    {
        return $this->failure !== null
            || ($this->repliesComplete() && $this->queue->isEmpty() && !$this->inCallback);
    }
}
