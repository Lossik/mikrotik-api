<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Command;
use Lossik\DeviceCommunication\FatalException;
use Lossik\DeviceCommunication\TrapException;
use Lossik\Mikrotik\Api\ApiTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * Several commands on one connection against a real RouterOS. A `listen` that has to keep running while the router
 * reboots is in ZRebootLiveTest.
 */
#[Group('live')]
#[Large]
final class ConcurrencyLiveTest extends LiveTestCase
{
    private const BRIDGE = 'lossik-live-mux';

    public function testTwoListensRunSideBySideAndACallbackPrintsThroughTheMenu(): void
    {
        $transport = $this->transport();
        $client = new Client($transport);
        $names = [];
        $printed = [];
        $addresses = [];

        $transport->startStream(
            new Command('/interface', 'listen'),
            static function (array $row) use (&$names, &$printed, $client): bool {
                $names[] = $row['name'] ?? null;
                $printed[] = array_column($client->menu('/interface')->print(proplist: ['name']), 'name');

                return true;
            },
        );
        $transport->startStream(
            new Command('/ip/address', 'listen'),
            static function (array $row) use (&$addresses): bool {
                $addresses[] = $row['address'] ?? null;

                return true;
            },
        );
        $this->changeInterfaceAndAddress($client, '10.97.4.1/24');
        self::pollUntil($transport, static function () use (&$names, &$addresses): bool {
            return in_array(self::BRIDGE, $names, true) && in_array('10.97.4.1/24', $addresses, true);
        });

        self::assertContains(self::BRIDGE, $names);
        self::assertContains('10.97.4.1/24', $addresses);
        self::assertContains(self::BRIDGE, $printed[count($printed) - 1] ?? []);
    }

    public function testCancellingOneListenLeavesTheOtherRunning(): void
    {
        $transport = $this->transport();
        $client = new Client($transport);
        $addresses = [];

        $interfaces = $transport->startStream(new Command('/interface', 'listen'), static fn (): bool => true);
        $listen = $transport->startStream(
            new Command('/ip/address', 'listen'),
            static function (array $row) use (&$addresses): bool {
                $addresses[] = $row['address'] ?? null;

                return true;
            },
        );
        self::assertTrue($transport->poll(0.5), 'poll() gives the control back while nothing happens');

        $interfaces->cancel();
        $interfaces->wait();
        self::assertFalse($listen->isDone());

        $this->changeInterfaceAndAddress($client, '10.97.5.1/24');
        self::pollUntil($transport, static function () use (&$addresses): bool {
            return in_array('10.97.5.1/24', $addresses, true);
        });
        self::assertContains('10.97.5.1/24', $addresses);
    }

    public function testCommandsInFlightEndEachWithItsOwnOutcome(): void
    {
        $transport = $this->transport();

        // a minute long: the router may stall for seconds, and the test ends it by cancel() anyway
        $ping = $transport->start(new Command('/', 'ping', ['address' => '127.0.0.1', 'count' => '60']));
        $refused = $transport->start(new Command('/', 'lossik-live-nonexistent'));
        $identity = $transport->start(new Command('/system/identity', 'print'));

        self::assertArrayHasKey('name', $identity->wait()->rows[0] ?? []);
        self::assertFalse($ping->isDone(), 'the quick command does not wait for the slow one sent before it');
        try {
            $refused->wait();
            self::fail('The router accepted an unknown command');
        } catch (TrapException $e) {
            self::assertNotSame([], $e->traps());
        }

        $ping->cancel();
        self::assertLessThan(60, count($ping->wait()->rows));
        self::assertTrue($transport->isOpen());
    }

    public function testQuitEndsEveryRunningCommand(): void
    {
        $transport = $this->transport();
        $listen = $transport->startStream(new Command('/interface', 'listen'), static fn (): bool => true);

        $reasons = [];
        foreach ([$transport->start(new Command('/', 'quit')), $listen] as $command) {
            try {
                $command->wait();
                self::fail('The router did not end the session');
            } catch (FatalException $e) {
                $reasons[] = $e->reason;
            }
        }

        self::assertNotSame('', $reasons[0]);
        self::assertSame($reasons[0], $reasons[1]);
        self::assertFalse($transport->isOpen());
    }

    /**
     * Adds a bridge and an address on it over another connection.
     */
    private function changeInterfaceAndAddress(Client $listening, string $address): void
    {
        // a round trip behind the `listen` commands: they have reached the router before anything changes
        $listening->version();
        $raw = $this->raw();
        try {
            $raw->rows('/interface/bridge/add', ['=name=' . self::BRIDGE, '=comment=' . self::TAG]);
            $raw->rows(
                '/ip/address/add',
                ['=address=' . $address, '=interface=' . self::BRIDGE, '=comment=' . self::TAG],
            );
        } finally {
            $raw->close();
        }
    }

    /**
     * @param \Closure(): bool $seen
     */
    private static function pollUntil(ApiTransport $transport, \Closure $seen): void
    {
        $deadline = microtime(true) + 20.0;
        while (!$seen() && microtime(true) < $deadline) {
            $transport->poll(1.0);
        }
    }
}
