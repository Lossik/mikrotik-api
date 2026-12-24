<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Tests;

use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\ConnectionException;
use Lossik\DeviceCommunication\FatalException;
use Lossik\DeviceCommunication\ProtocolException;
use Lossik\DeviceCommunication\Result;
use Lossik\DeviceCommunication\TimeoutException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\Mikrotik\Api\ApiOptions;
use Lossik\Mikrotik\Api\ApiTransport;
use Lossik\Mikrotik\Api\RunningCommand;
use Lossik\Mikrotik\Api\Tests\Support\FakeRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/**
 * Several commands on one connection: ApiTransport::start(), startStream(), poll() and RunningCommand, and commands
 * issued from a callback. The scripts of the fake router number the commands in the order they are sent (a `/cancel`
 * is one of them); the shapes of the replies and their interleaving were recorded on CHR 7.24.5 and 6.49.18.
 * Medium: a broken wait hangs. The time limits are tested by what they end, not by how long it took.
 *
 * @phpstan-import-type Step from FakeRouter
 */
#[Medium]
final class ConcurrencyTest extends TestCase
{
    private const DONE = ['!done'];

    private const INTERRUPTED = ['!trap', '=category=2', '=message=interrupted'];

    public function testInterleavedRepliesReachTheirOwnCommands(): void
    {
        $router = FakeRouter::script(['recv', 2], ['send', [
            [1, self::row('a1')],
            [2, self::row('b1')],
            [1, self::row('a2')],
            [2, ['!done', '=ret=*B']],
            [1, self::DONE],
        ]]);
        $transport = self::connect($router);

        $a = $transport->start(self::print());
        $b = $transport->start(self::print());

        self::assertSame(['a1', 'a2'], self::values($a->wait()));
        self::assertTrue($b->isDone());
        self::assertSame(['b1'], self::values($b->wait()));
        self::assertSame('*B', $b->wait()->ret);
        self::assertSame(['a1', 'a2'], self::values($a->wait()), 'a repeated wait() returns the same');
    }

    public function testCommandFromACallbackRunsAndRowsThatArriveMeanwhileFollowInOrder(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::row('2')], [1, self::row('3')], [2, self::row('p')], [2, self::DONE]]],
            ['recv', 3],
            ['send', [[1, self::INTERRUPTED], [3, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);

        $log = [];
        $transport->stream(self::listen(), static function (array $row) use (&$log, $transport): bool {
            $log[] = 'begin ' . $row['v'];
            if ($row['v'] === '1') {
                $log[] = 'print ' . implode(',', self::values($transport->execute(self::print())));
            }
            $log[] = 'end ' . $row['v'];

            return $row['v'] !== '3';
        });

        self::assertSame(['begin 1', 'print p', 'end 1', 'begin 2', 'end 2', 'begin 3', 'end 3'], $log);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function stopsWithRowsWaiting(): iterable
    {
        yield 'false, the command still runs' => [false, false];
        yield 'false, the device has finished the command' => [false, true];
        yield 'cancel(), the command still runs' => [true, false];
        yield 'cancel(), the device has finished the command' => [true, true];
    }

    /**
     * A row arrives while the callback runs a command; then the callback stops the stream. The waiting row is not
     * delivered, and /cancel is sent only when the device has not finished the command.
     */
    #[DataProvider('stopsWithRowsWaiting')]
    public function testNoRowIsDeliveredAfterTheStreamWasStopped(bool $byCancel, bool $doneArrived): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::row('2')], ...($doneArrived ? [[1, self::DONE]] : []), [2, self::DONE]]],
            ['recv', 3],
            ['send', [[1, self::row('3')], [1, self::INTERRUPTED], [3, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);

        $seen = [];
        $listen = null;
        $listen = $transport->startStream(
            self::listen(),
            static function (array $row) use (&$seen, &$listen, $transport, $byCancel): bool {
                $seen[] = $row['v'];
                $transport->execute(self::print());
                if ($byCancel) {
                    self::assertInstanceOf(RunningCommand::class, $listen);
                    $listen->cancel();
                }

                return $byCancel;
            },
        );
        $listen->wait();
        $transport->close();

        self::assertSame(['1'], $seen);
        self::assertSame(
            ['/interface/listen', '/ip/address/print', ...($doneArrived ? [] : ['/cancel'])],
            self::commands($router),
        );
    }

    /**
     * @return iterable<string, array{list<array{int, list<string>}>}>
     */
    public static function cancelOrders(): iterable
    {
        yield 'documented order' => [[[1, self::INTERRUPTED], [3, self::DONE], [1, self::DONE]]];
        yield 'the command done first' => [[[1, self::INTERRUPTED], [1, self::DONE], [3, self::DONE]]];
        yield 'no trap' => [[[1, self::DONE], [3, self::DONE]]];
    }

    /**
     * @param list<array{int, list<string>}> $replies
     */
    #[DataProvider('cancelOrders')]
    public function testCancellingOneOfTwoStreamsLeavesTheOtherRunning(array $replies): void
    {
        $router = FakeRouter::script(
            ['recv', 3],
            ['send', $replies],
            ['sleep', 0.2],
            ['send', [[2, self::row('x')], [2, self::DONE]]],
        );
        $transport = self::connect($router);

        $seen = [];
        $a = $transport->startStream(self::listen(), static fn (): bool => true);
        $b = $transport->startStream(self::listen(), static function (array $row) use (&$seen): bool {
            $seen[] = $row['v'];

            return true;
        });
        $a->cancel();
        $a->cancel();
        $a->wait();
        self::assertFalse($b->isDone());
        $b->wait();
        $b->cancel();
        $transport->close();

        self::assertSame(['x'], $seen);
        $sent = $router->received();
        self::assertCount(4, $sent);
        self::assertSame(['/cancel', '=tag=' . self::tagOf($sent[1])], array_slice($sent[3], 0, 2));
    }

    public function testCancelledCommandWithoutACallbackReturnsTheRowsThatArrivedBefore(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::row('2')], [1, self::INTERRUPTED], [2, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);

        $command = $transport->start(self::print());
        $transport->poll(5.0);
        $command->cancel();

        self::assertSame(['1'], self::values($command->wait()));
    }

    /** Somebody else's /cancel is an error of the command; only the trap of our own cancel is not. */
    public function testInterruptedCommandThatWasNotCancelledHereIsATrap(): void
    {
        $router = FakeRouter::script(['recv', 3], ['send', [
            [1, self::INTERRUPTED],
            [2, self::INTERRUPTED],
            [3, self::DONE],
            [1, self::DONE],
            [2, self::DONE],
        ]]);
        $transport = self::connect($router);

        $cancelled = $transport->startStream(self::listen(), static fn (): bool => true);
        $other = $transport->start(self::print());
        $cancelled->cancel();
        $cancelled->wait();

        self::assertSame('interrupted', self::thrownBy($other->wait(...), TrapException::class)->getMessage());
    }

    public function testErrorsOfOtherCommandsAreThrownOnlyByTheirOwnWait(): void
    {
        $router = FakeRouter::script(
            ['recv', 3],
            ['send', [[1, ['!trap', '=message=nope']], [1, self::DONE], [2, self::row('event')]]],
            ['recv', 4],
            ['send', [[2, self::INTERRUPTED], [4, self::DONE], [2, self::DONE], [3, self::row('p')], [3, self::DONE]]],
        );
        $transport = self::connect($router);
        $thrown = new \DomainException('callback failed');

        $refused = $transport->start(self::print());
        $broken = $transport->startStream(self::listen(), static fn (): bool => throw $thrown);

        self::assertSame(['p'], self::values($transport->execute(self::print())));
        self::assertSame('nope', self::thrownBy($refused->wait(...), TrapException::class)->getMessage());
        self::assertSame($thrown, self::thrownBy($broken->wait(...), \DomainException::class));
        self::assertTrue($transport->isOpen());
    }

    public function testFatalEndsAllUnfinishedCommandsAndAFinishedOneKeepsItsResult(): void
    {
        $router = FakeRouter::script(
            ['recv', 3],
            ['send', [
                [1, self::row('a')],
                [1, self::DONE],
                [2, self::row('b')],
                [null, ['!fatal', 'session terminated on request']],
            ]],
            ['eof'],
        );
        $transport = self::connect($router);

        $finished = $transport->start(self::print());
        $print = $transport->start(self::print());
        $listen = $transport->startStream(self::listen(), static fn (): bool => true);

        $fatal = self::thrownBy($listen->wait(...), FatalException::class);
        self::assertSame($fatal, self::thrownBy($print->wait(...), FatalException::class));
        self::assertSame(['a'], self::values($finished->wait()));
        self::assertFalse($transport->isOpen());
        self::thrownBy(static fn () => $transport->start(self::print()), ConnectionException::class);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function strayTags(): iterable
    {
        yield 'a tag no command has' => ['777'];
        yield 'the tag of a finished command' => [1];
    }

    #[DataProvider('strayTags')]
    public function testReplyThatBelongsToNoRunningCommandEndsThemAll(int|string $tag): void
    {
        $router = FakeRouter::script(['recv', 3], ['send', [[1, self::DONE], [$tag, self::row('stray')]]]);
        $transport = self::connect($router);

        $finished = $transport->start(self::print());
        $print = $transport->start(self::print());
        $listen = $transport->startStream(self::listen(), static fn (): bool => true);

        self::thrownBy($print->wait(...), ProtocolException::class);
        self::thrownBy($listen->wait(...), ProtocolException::class);
        self::assertSame([], self::values($finished->wait()));
        self::assertFalse($transport->isOpen());
    }

    /** The command is done, only its callback is still running: a further row is a protocol error, not an event. */
    public function testRowAfterTheEndOfAStreamWhoseCallbackIsRunningIsAProtocolError(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::DONE], [1, self::row('late')], [2, self::DONE]]],
        );
        $transport = self::connect($router);

        $seen = [];
        $listen = $transport->startStream(self::listen(), static function (array $row) use (&$seen, $transport): bool {
            $seen[] = $row['v'];
            if ($row['v'] === '1') {
                $transport->execute(self::print());
            }

            return true;
        });

        self::thrownBy($listen->wait(...), ProtocolException::class);
        self::assertSame(['1'], $seen);
    }

    /**
     * What arrives while the callback runs `print`: a row of the listen, then these sentences.
     *
     * @return iterable<string, array{list<array{int, list<string>}>, bool}>
     */
    public static function endsWithRowsWaiting(): iterable
    {
        yield 'EOF read by the print of the callback' => [[], false];
        yield 'the same after the listen was done' => [[[1, self::DONE]], false];
        yield 'close() in the callback after the listen was done' => [[[1, self::DONE], [2, self::DONE]], true];
    }

    /**
     * @param list<array{int, list<string>}> $replies
     */
    #[DataProvider('endsWithRowsWaiting')]
    public function testRowsWaitingWhenTheCallbackSeesTheConnectionEndAreDropped(array $replies, bool $close): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::row('2')], ...$replies]],
            ...($close ? [] : [['eof']]),
        );
        $transport = self::connect($router);

        $seen = [];
        $listen = $transport->startStream(
            self::listen(),
            static function (array $row) use (&$seen, $transport, $close): bool {
                $seen[] = $row['v'];
                try {
                    $transport->execute(self::print());
                } catch (ConnectionException) {
                    // the callback does not care; the listen has to report it all the same
                }
                if ($close) {
                    $transport->close();
                }

                return true;
            },
        );

        self::thrownBy($listen->wait(...), ConnectionException::class);
        self::assertSame(['1'], $seen);
    }

    public function testStreamIsNotDoneUntilTheCallbackOfItsLastRowReturns(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::DONE], [2, self::DONE]]],
        );
        $transport = self::connect($router);

        $done = null;
        $listen = null;
        $listen = $transport->startStream(self::listen(), static function () use (&$listen, &$done, $transport): bool {
            self::assertInstanceOf(RunningCommand::class, $listen);
            $transport->execute(self::print());
            $done = $listen->isDone();

            return true;
        });
        $listen->wait();

        self::assertFalse($done);
        self::assertTrue($listen->isDone());
    }

    /** The callback threw, but the connection ended before the stream was cancelled. */
    public function testEndOfTheConnectionWinsOverTheExceptionOfTheCallback(): void
    {
        $router = FakeRouter::script(['recv', 1], ['send', [[1, self::row('1')]]], ['recv', 2], ['eof']);
        $transport = self::connect($router);

        $listen = $transport->startStream(self::listen(), static fn (): bool => throw new \DomainException('callback'));

        $end = self::thrownBy($listen->wait(...), ConnectionException::class);
        self::assertSame($end, self::thrownBy($listen->wait(...), ConnectionException::class));
    }

    public function testCompleteReplyIsDeliveredWholeWhenNobodyHasReadTheEndOfTheConnection(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::row('2')], [1, self::row('3')], [1, self::DONE], [2, self::DONE]]],
            ['eof'],
        );
        $transport = self::connect($router);

        $seen = [];
        $transport->stream(self::listen(), static function (array $row) use (&$seen, $transport): bool {
            $seen[] = $row['v'];
            if ($row['v'] === '1') {
                $transport->execute(self::print());
            }

            return true;
        });

        self::assertSame(['1', '2', '3'], $seen);
    }

    public function testWaitingForACommandFromItsOwnCallbackIsALogicException(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::INTERRUPTED], [2, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);

        $listen = null;
        $listen = $transport->startStream(self::listen(), static function () use (&$listen): bool {
            self::assertInstanceOf(RunningCommand::class, $listen);
            $listen->wait();

            return true;
        });

        self::thrownBy($listen->wait(...), \LogicException::class);
        self::assertTrue($transport->isOpen());
    }

    public function testCallbacksWaitingForEachOtherAreALogicException(): void
    {
        $router = FakeRouter::script(
            ['recv', 2],
            ['send', [[1, self::row('a')], [2, self::row('b')]]],
            ['recv', 3],
            ['send', [[2, self::INTERRUPTED], [3, self::DONE], [2, self::DONE]]],
            ['recv', 4],
            ['send', [[1, self::INTERRUPTED], [4, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);

        $first = $second = null;
        $first = $transport->startStream(self::listen(), static function () use (&$second): bool {
            self::assertInstanceOf(RunningCommand::class, $second);
            $second->wait();

            return true;
        });
        $second = $transport->startStream(self::listen(), static function () use ($first): bool {
            $first->wait();

            return true;
        });

        self::thrownBy($first->wait(...), \LogicException::class);
        self::thrownBy($second->wait(...), \LogicException::class);
        self::assertTrue($transport->isOpen());
    }

    public function testPollReturnsAfterAReplyAfterItsTimeoutAndFalseWhenNothingRuns(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 2],
            ['send', [[1, self::INTERRUPTED], [2, self::DONE], [1, self::DONE]]],
        );
        $transport = self::connect($router);
        self::assertFalse($transport->poll(5.0), 'nothing runs yet');

        $seen = 0;
        $listen = $transport->startStream(self::listen(), static function () use (&$seen): bool {
            $seen++;

            return true;
        });
        // INF: only the row can end this poll()
        self::assertTrue($transport->poll(INF));
        self::assertSame(1, $seen);

        // the router stays silent until /cancel: only the timeout can end this poll(), and before the 1 s read tick
        $started = hrtime(true);
        self::assertTrue($transport->poll(0.1));
        $elapsed = (hrtime(true) - $started) / 1e9;
        self::assertGreaterThanOrEqual(0.1, $elapsed);
        self::assertLessThan(1.0, $elapsed);

        $listen->cancel();
        while ($transport->poll(5.0)) {
            // until nothing runs
        }
        self::assertTrue($listen->isDone());
    }

    /** The loop of the README: its body has to run once more after the reply that finished the last command. */
    public function testLoopWithPollSeesTheEndOfTheLastCommand(): void
    {
        $router = FakeRouter::script(['recv', 1], ['send', [[1, ['!trap', '=message=nope']], [1, self::DONE]]]);
        $transport = self::connect($router);

        $listen = $transport->startStream(self::listen(), static fn (): bool => true);
        $sawTheEnd = false;
        while ($transport->poll(5.0)) {
            $sawTheEnd = $listen->isDone();
        }

        self::assertTrue($sawTheEnd);
        self::assertSame('nope', self::thrownBy($listen->wait(...), TrapException::class)->getMessage());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function readersOfTheEnd(): iterable
    {
        yield 'read by poll()' => [false];
        yield 'read by a command of the callback' => [true];
    }

    #[DataProvider('readersOfTheEnd')]
    public function testLoopWithPollLearnsAboutTheEndOfTheConnection(bool $inCallback): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ...($inCallback ? [['recv', 2]] : []),
            ...[['eof']],
        );
        $transport = self::connect($router);

        $listen = $transport->startStream(self::listen(), static function () use ($inCallback, $transport): bool {
            if ($inCallback) {
                $transport->execute(self::print());
            }

            return true;
        });

        self::thrownBy(static function () use ($transport): void {
            while ($transport->poll(5.0)) {
                // until nothing runs
            }
        }, ConnectionException::class);
        self::thrownBy($listen->wait(...), ConnectionException::class);
        self::thrownBy(static fn () => $transport->poll(5.0), ConnectionException::class);
    }

    /**
     * What the stream sends while the print gets no reply; at the end the print would succeed.
     *
     * @return iterable<string, array{list<Step>}>
     */
    public static function talkNextToAStuckCommand(): iterable
    {
        yield 'rows with pauses' => [self::rowsEvery(0.2, command: 1, count: 25)];
        yield 'rows without a pause' => [[['flood', 1, '!re', 6.0]]];
    }

    /**
     * @param list<Step> $talk
     */
    #[DataProvider('talkNextToAStuckCommand')]
    public function testTalkativeStreamDoesNotHideThatAnotherCommandGotStuck(array $talk): void
    {
        $router = FakeRouter::script(['recv', 2], ...$talk, ...[['send', [[2, self::DONE], [1, self::DONE]]]]);
        $transport = self::connect($router, idleTimeout: 1.0);

        $listen = $transport->startStream(self::listen(), static fn (): bool => true);

        $e = self::thrownBy(static fn () => $transport->execute(self::print()), TimeoutException::class);
        self::assertSame('idleTimeout', $e->limit);
        self::assertSame($e, self::thrownBy($listen->wait(...), TimeoutException::class));
    }

    public function testSilentStreamIsFineWhileTheDeviceTalksToAnotherOne(): void
    {
        $router = FakeRouter::script(
            ['recv', 2],
            ...self::rowsEvery(0.25, command: 1, count: 8),
            ...[['send', [[2, self::DONE], [1, self::DONE]]]],
        );
        $transport = self::connect($router);

        $talkative = $transport->startStream(self::listen(), static fn (): bool => true, 1.0);
        $silent = $transport->startStream(self::listen(), static fn (): bool => true, 1.0);
        $silent->wait();
        $talkative->wait();

        self::assertTrue($transport->isOpen());
    }

    /** The device answers a long line of commands one after another: the last one waits longer than idleTimeout. */
    public function testCommandAtTheEndOfALongLineDoesNotRunOutOfIdleTimeout(): void
    {
        $replies = [];
        for ($i = 1; $i <= 6; $i++) {
            $replies[] = ['sleep', 0.3];
            $replies[] = ['send', [[$i, self::row((string) $i)], [$i, self::DONE]]];
        }
        $router = FakeRouter::script(['recv', 6], ...$replies);
        $transport = self::connect($router, idleTimeout: 1.0);

        $commands = [];
        for ($i = 1; $i <= 6; $i++) {
            $commands[] = $transport->start(self::print());
        }

        self::assertSame(['6'], self::values($commands[5]->wait()));
    }

    /** What the caller does between start() and wait() is not silence of the device: the reply waits in the socket. */
    public function testPauseOfTheCallerDoesNotCountIntoTheTimeLimits(): void
    {
        $router = FakeRouter::script(['recv', 1], ['send', [[1, self::row('1')], [1, self::DONE]]]);
        $transport = self::connect($router, idleTimeout: 0.5, responseTimeout: 0.5);

        $command = $transport->start(self::print());
        usleep(900_000);

        self::assertSame(['1'], self::values($command->wait()));
    }

    /** The reply of the print waits in the socket while the callback of another command is busy. */
    public function testTimeOfACallbackDoesNotCountIntoTheLimitsOfOtherCommands(): void
    {
        $router = FakeRouter::script(
            ['recv', 2],
            ['send', [[1, self::row('event')]]],
            ['sleep', 0.1],
            ['send', [[2, self::row('p')], [2, self::DONE]]],
        );
        $transport = self::connect($router, idleTimeout: 0.5, responseTimeout: 0.5);

        $transport->startStream(self::listen(), static function (): bool {
            usleep(900_000);

            return true;
        });

        self::assertSame(['p'], self::values($transport->execute(self::print())));
    }

    public function testResponseTimeoutAppliesToCommandsAndNotToStreams(): void
    {
        $router = FakeRouter::script(['recv', 1], ['sleep', 0.8], ['send', [[1, self::DONE]]]);
        $transport = self::connect($router, responseTimeout: 0.5);

        $transport->startStream(self::listen(), static fn (): bool => true)->wait();
        $e = self::thrownBy($transport->start(self::print())->wait(...), TimeoutException::class);

        self::assertSame('responseTimeout', $e->limit);
    }

    /**
     * @return iterable<string, array{\Closure(ApiTransport): RunningCommand}>
     */
    public static function commandsWithAShortLimit(): iterable
    {
        yield 'idleTimeout of a stream' => [
            static fn (ApiTransport $t) => $t->startStream(self::listen(), static fn (): bool => true, 0.4),
        ];
        yield 'responseTimeout of a command' => [static fn (ApiTransport $t) => $t->start(self::print())];
    }

    /**
     * The device may take its time to finish a cancelled command: only cancelTimeout applies then.
     *
     * @param \Closure(ApiTransport): RunningCommand $start
     */
    #[DataProvider('commandsWithAShortLimit')]
    public function testOtherLimitsOfACommandEndWithItsCancel(\Closure $start): void
    {
        $router = FakeRouter::script(['recv', 2], ['sleep', 1.0], ['send', [[2, self::DONE], [1, self::DONE]]]);
        $transport = self::connect($router, responseTimeout: 0.4);

        $command = $start($transport);
        $command->cancel();
        $command->wait();

        self::assertTrue($transport->isOpen());
    }

    /** The device answers neither the cancel nor the command the callback waits for. */
    public function testCancelTimeoutRunsAlsoWhileTheCallbackWaitsForACommand(): void
    {
        $router = FakeRouter::script(['recv', 1], ['send', [[1, self::row('1')]]]);
        $transport = self::connect($router, cancelTimeout: 0.4);

        $listen = null;
        $listen = $transport->startStream(self::listen(), static function () use (&$listen, $transport): bool {
            self::assertInstanceOf(RunningCommand::class, $listen);
            $listen->cancel();
            $transport->execute(self::print());

            return true;
        });

        self::assertSame('cancelTimeout', self::thrownBy($listen->wait(...), TimeoutException::class)->limit);
    }

    /**
     * What the callback does with the connection, and what the router does meanwhile.
     *
     * @return iterable<string, array{\Closure(ApiTransport): mixed, list<Step>}>
     */
    public static function slowWorkOfACallback(): iterable
    {
        yield 'a slow command' => [
            static fn (ApiTransport $t): Result => $t->execute(self::print()),
            [['recv', 2], ['sleep', 1.0], ['send', [[2, self::DONE]]]],
        ];
        yield 'poll() until its timeout' => [static fn (ApiTransport $t): bool => $t->poll(0.8), [['sleep', 1.0]]];
    }

    /**
     * The idleTimeout of a stream does not count the time of its callback, whatever the callback does meanwhile.
     *
     * @param \Closure(ApiTransport): mixed $work
     * @param list<Step> $meanwhile
     */
    #[DataProvider('slowWorkOfACallback')]
    public function testIdleTimeoutOfAStreamDoesNotRunWhileItsCallbackUsesTheConnection(
        \Closure $work,
        array $meanwhile,
    ): void {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ...$meanwhile,
            ...[['send', [[1, self::row('2')], [1, self::DONE]]]],
        );
        $transport = self::connect($router);

        $seen = [];
        $transport->stream(self::listen(), static function (array $row) use (&$seen, $transport, $work): bool {
            $seen[] = $row['v'];
            if ($row['v'] === '1') {
                $work($transport);
            }

            return true;
        }, 0.6);

        self::assertSame(['1', '2'], $seen);
    }

    /** Only the stream whose callback runs is spared: the limit of another one guards against a dead router. */
    public function testIdleTimeoutOfAnotherStreamRunsWhileACallbackWaitsForACommand(): void
    {
        $router = FakeRouter::script(
            ['recv', 2],
            ['send', [[1, self::row('1')]]],
            ['recv', 3],
            ['sleep', 1.5],
            ['send', [[3, self::DONE], [1, self::DONE], [2, self::DONE]]],
        );
        $transport = self::connect($router);

        $waiting = $transport->startStream(self::listen(), static function () use ($transport): bool {
            $transport->execute(self::print());

            return true;
        });
        $other = $transport->startStream(self::listen(), static fn (): bool => true, 0.4);

        $e = self::thrownBy($other->wait(...), TimeoutException::class);
        self::assertSame('idleTimeout', $e->limit);
        self::assertSame($e, self::thrownBy($waiting->wait(...), TimeoutException::class));
    }

    /** The device goes silent after the row: the limit of startStream() ends the stream. */
    public function testIdleTimeoutOfAStartedStreamRunsOut(): void
    {
        $router = FakeRouter::script(['recv', 1], ['send', [[1, self::row('1')]]]);
        $transport = self::connect($router);

        $listen = $transport->startStream(self::listen(), static fn (): bool => true, 0.4);

        self::assertSame('idleTimeout', self::thrownBy($listen->wait(...), TimeoutException::class)->limit);
    }

    /** The callback cancels its stream and runs a slow command: the finished cancel has no limit any more. */
    public function testCancelTimeoutEndsWithTheLastReplyOfTheCancelledStream(): void
    {
        $router = FakeRouter::script(
            ['recv', 1],
            ['send', [[1, self::row('1')]]],
            ['recv', 3],
            ['send', [[1, self::INTERRUPTED], [2, self::DONE], [1, self::DONE]]],
            ['sleep', 1.0],
            ['send', [[3, self::row('p')], [3, self::DONE]]],
        );
        $transport = self::connect($router, cancelTimeout: 0.5);

        $printed = [];
        $listen = null;
        $listen = $transport->startStream(
            self::listen(),
            static function () use (&$listen, &$printed, $transport): bool {
                self::assertInstanceOf(RunningCommand::class, $listen);
                $listen->cancel();
                $printed = self::values($transport->execute(self::print()));

                return true;
            },
        );
        $listen->wait();

        self::assertSame(['p'], $printed);
    }

    /**
     * What another stream sends meanwhile, and only then the end of the cancelled one.
     *
     * @return iterable<string, array{list<Step>}>
     */
    public static function talkOfTheOtherStream(): iterable
    {
        yield 'rows with pauses' => [self::rowsEvery(0.2, command: 2, count: 12)];
        yield 'rows without a pause' => [[['flood', 2, '!re', 2.5]]];
    }

    /**
     * @param list<Step> $talk
     */
    #[DataProvider('talkOfTheOtherStream')]
    public function testCancelTimeoutHoldsWhileTheDeviceTalksToAnotherStream(array $talk): void
    {
        $router = FakeRouter::script(['recv', 3], ...$talk, ...[['send', [[3, self::DONE], [1, self::DONE]]]]);
        $transport = self::connect($router, cancelTimeout: 0.7);

        $cancelled = $transport->startStream(self::listen(), static fn (): bool => true);
        $other = $transport->startStream(self::listen(), static fn (): bool => true);
        $cancelled->cancel();

        $e = self::thrownBy($cancelled->wait(...), TimeoutException::class);
        self::assertSame('cancelTimeout', $e->limit);
        self::assertSame($e, self::thrownBy($other->wait(...), TimeoutException::class));
    }

    /**
     * @return list<string>
     */
    private static function row(string $value): array
    {
        return ['!re', '=v=' . $value];
    }

    /**
     * @return list<Step>
     */
    private static function rowsEvery(float $seconds, int $command, int $count): array
    {
        $steps = [];
        for ($i = 1; $i <= $count; $i++) {
            $steps[] = ['send', [[$command, self::row((string) $i)]]];
            $steps[] = ['sleep', $seconds];
        }

        return $steps;
    }

    private static function print(): Command
    {
        return new Command('/ip/address', 'print');
    }

    private static function listen(): Command
    {
        return new Command('/interface', 'listen');
    }

    /**
     * @return list<string>
     */
    private static function values(Result $result): array
    {
        return array_column($result->rows, 'v');
    }

    /**
     * @template T of \Throwable
     * @param callable(): mixed $call
     * @param class-string<T> $class
     * @return T
     */
    private static function thrownBy(callable $call, string $class): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);

            return $e;
        }
        self::fail($class . ' expected');
    }

    /**
     * The first words of what the router received after the login; close the transport first.
     *
     * @return list<string>
     */
    private static function commands(FakeRouter $router): array
    {
        return array_map(static fn (array $words): string => $words[0], array_slice($router->received(), 1));
    }

    /**
     * @param list<string> $sentence
     */
    private static function tagOf(array $sentence): string
    {
        foreach ($sentence as $word) {
            if (str_starts_with($word, '.tag=')) {
                return substr($word, 5);
            }
        }
        self::fail('No .tag in ' . implode(' ', $sentence));
    }

    /**
     * Keep the router in a variable for the whole test: a destroyed FakeRouter stops its process.
     */
    private static function connect(
        FakeRouter $router,
        float $idleTimeout = 8.0,
        ?float $responseTimeout = null,
        float $cancelTimeout = 8.0,
    ): ApiTransport {
        return ApiTransport::connect('127.0.0.1', FakeRouter::USER, FakeRouter::PASSWORD, new ApiOptions(
            port: $router->port(),
            idleTimeout: $idleTimeout,
            responseTimeout: $responseTimeout,
            cancelTimeout: $cancelTimeout,
        ));
    }
}
