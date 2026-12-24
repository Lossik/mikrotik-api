<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Api\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\Mikrotik\Api\ApiOptions;
use Lossik\Mikrotik\Api\ApiTransport;
use PHPUnit\Framework\TestCase;

/**
 * Base of the live tests (group `live`, see tools/chr): connects to the router named by the environment and removes
 * after every test what the test left behind - each item with the comment {@see self::TAG}, in the menus the tests
 * use. Anything else a test changes (an interface comment, the api-ssl certificate, the identity) is restored by that
 * test in `finally`.
 *
 * The clean-up runs inside the time limit of every test (PHPUnit measures setUp, the test and tearDown together):
 * a `print` of a dozen menus plus the removals, on a router that now and then stalls for seconds (GitLab issue 10:
 * 6.49.20 on GitHub, `Execution aborted after 10 seconds` in tearDown, the rest of the suite green). The live classes
 * are therefore `#[Large]` (60 s), not `#[Medium]` (10 s); a router that stops answering is still caught by the
 * per-sentence timeout of {@see RawApi}.
 *
 * The test of the router reboot (ZRebootLiveTest) must run last; it announces the reboot, and every test that runs
 * after it fails instead of talking to a router that is gone.
 */
abstract class LiveTestCase extends TestCase
{
    /** The comment of everything the live tests create on the router. */
    protected const TAG = 'lossik-live-test';

    /** The menus in which the tests create items; an item before the one it depends on (a binding before its pool). */
    private const TAGGED_MENUS = [
        '/ip/firewall/address-list',
        '/ipv6/firewall/address-list',
        '/ip/firewall/nat',
        '/ip/firewall/filter',
        '/ip/firewall/mangle',
        '/queue/tree',
        '/queue/simple',
        '/ip/arp',
        '/ip/address',
        '/ppp/secret',
        '/system/script',
        '/interface/bridge',
    ];

    /**
     * After the cycle of an IPv6 binding RouterOS may block its DHCP menus, for every client, while the other menus
     * answer: about 20 s on 7.12.2, from 10 s to over 4 minutes on 6.49.18. A blocked 6.49.x does not even reboot.
     *
     * Read after every test all the same: with KVM, 6.49.18, 6.49.20 and 6.49.23 rebooted at the end in 9 runs of 9
     * that did so, and in none of 9 in which only the tests that use these menus read them. Without KVM a router got
     * blocked now and then anyway: that fails only a test that uses the menus, the others left nothing there.
     */
    private const TAGGED_DHCP_MENUS = [
        '/ip/dhcp-server/lease',
        '/ipv6/dhcp-server/binding',
        '/ipv6/pool',
    ];

    private static bool $routerRebooted = false;

    protected Env $env;

    private bool $usesDhcpMenus = false;

    /** @var list<ApiTransport> */
    private array $transports = [];

    protected function setUp(): void
    {
        $this->env = Env::load();
        if (self::$routerRebooted) {
            self::fail('The router was rebooted by an earlier live test; the reboot test must run last');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->transports as $transport) {
            $transport->close();
        }
        // without the environment (setUp failed) there is no router to clean
        if (isset($this->env) && !self::$routerRebooted) {
            $this->removeTaggedItems();
        }
    }

    /**
     * Opens (and closes in tearDown) a library connection to the router.
     */
    protected function transport(?ApiOptions $options = null): ApiTransport
    {
        return $this->transports[] = $this->env->connect($options);
    }

    protected function client(?ApiOptions $options = null): Client
    {
        return new Client($this->transport($options));
    }

    protected function raw(): RawApi
    {
        return RawApi::connect($this->env);
    }

    /**
     * Called by a test that creates items in the DHCP menus: its clean-up has to succeed there too.
     */
    protected function usesDhcpMenus(): void
    {
        $this->usesDhcpMenus = true;
    }

    /**
     * Called by the reboot test before it makes the router restart.
     */
    protected static function routerWillReboot(): void
    {
        self::$routerRebooted = true;
    }

    private function removeTaggedItems(): void
    {
        $this->removeTaggedItemsOf(self::TAGGED_MENUS);
        try {
            $this->removeTaggedItemsOf(self::TAGGED_DHCP_MENUS);
        } catch (\RuntimeException $e) {
            if ($this->usesDhcpMenus) {
                throw $e;
            }
            fwrite(STDERR, sprintf("\nclean-up after %s: %s\n", $this->name(), $e->getMessage()));
        }
    }

    /**
     * @param list<string> $menus
     */
    private function removeTaggedItemsOf(array $menus): void
    {
        $raw = RawApi::connect($this->env);
        try {
            foreach ($menus as $menu) {
                foreach ($raw->rows($menu . '/print', ['?comment=' . self::TAG, '=.proplist=.id']) as $row) {
                    $raw->rows($menu . '/remove', ['=.id=' . $row['.id']]);
                }
            }
        } finally {
            $raw->close();
        }
    }
}
