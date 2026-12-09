<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Provider\tests\Integration;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\UserCountry\Columns\Base as LocationBase;
use Piwik\Plugins\UserCountry\LocationProvider;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\LocationProvider as MockLocationProvider;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache as TrackerCache;

/**
 * Where consent brought into a visit lets its IP be taken again, the provider follows the new IP
 * as the rest of the location does.
 *
 * @group Provider
 * @group Plugins
 */
class ProviderConsentTest extends IntegrationTestCase
{
    private const IP = '192.168.10.20';

    // an IP for which the location provider finds no ISP
    public const IP_WITHOUT_ISP = '192.168.10.30';

    /** @var int */
    private $idSite;

    /** @var Date */
    private $testDate;

    /** @var \MatomoTracker */
    private $tracker;

    /** @var LocationProvider[]|null */
    private $previousProviders;

    public function setUp(): void
    {
        parent::setUp();

        $this->previousProviders = LocationProvider::$providers;

        if (!method_exists(LocationBase::class, 'isLocatedAgainBy')) {
            $this->markTestSkipped('This Matomo does not locate a visit again on consent');
        }

        $provider = new class extends MockLocationProvider {
            public function __construct()
            {
            }

            public function getLocation($info)
            {
                $location = [LocationProvider::COUNTRY_CODE_KEY => 'fr'];
                if (ProviderConsentTest::IP_WITHOUT_ISP !== $info['ip']) {
                    $location[LocationProvider::ISP_KEY] = 'isp-of-' . $info['ip'];
                }

                return $location;
            }
        };
        LocationProvider::$providers = [$provider];
        LocationProvider::setCurrentProvider(MockLocationProvider::ID);

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Provider consent', 'http://example.com');
        $this->testDate = Date::factory('2024-01-02 10:00:00');
        $this->tracker = Fixture::getTracker($this->idSite, $this->testDate->getDatetime(), $defaultInit = true, $useLocal = true);
        $this->tracker->setUrlReferrer('');

        // the CNIL policy anonymises the IP, the admin does not
        $siteConfig = new PrivacyManagerConfig($this->idSite);
        $siteConfig->ipAnonymizerEnabled = false;
        $globalConfig = new PrivacyManagerConfig();
        $globalConfig->useAnonymizedIpForVisitEnrichment = true;
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true, $this->idSite);
    }

    public function tearDown(): void
    {
        LocationProvider::$providers = $this->previousProviders;

        // setUp() skips the test before creating the site on a Matomo without the feature
        if (null !== $this->idSite) {
            PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSite);
            $globalConfig = new PrivacyManagerConfig();
            $globalConfig->useAnonymizedIpForVisitEnrichment = false;
        }
        TrackerCache::deleteTrackerCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: bool, 1: ?string, 2: string}>
     */
    public function getCases(): iterable
    {
        // site opted in, consent on the second request, provider
        yield 'consent on the arrival page detects the provider of the full IP' => [true, '1', 'isp-of-' . self::IP];
        yield 'a second request without consent keeps the provider' => [true, null, 'isp-of-192.168.0.0'];
        yield 'a site that has not opted in keeps the provider' => [false, '1', 'isp-of-192.168.0.0'];
    }

    /**
     * @dataProvider getCases
     */
    public function testTheProviderFollowsTheIpConsentBringsIntoAVisit(bool $optedIn, ?string $consent, string $expected): void
    {
        ConsentAwareAnalytics::setEnabled($optedIn, $this->idSite);
        TrackerCache::deleteTrackerCache();

        $this->trackPageView(null);
        $this->assertSame('isp-of-192.168.0.0', $this->fetchProvider(), 'precondition');

        $this->trackPageView($consent);

        $this->assertSame($expected, $this->fetchProvider());
    }

    public function testNothingFoundForTheIpConsentBringsInClearsTheProvider(): void
    {
        ConsentAwareAnalytics::setEnabled(true, $this->idSite);
        TrackerCache::deleteTrackerCache();

        $this->trackPageView(null, self::IP_WITHOUT_ISP);
        $this->assertSame('isp-of-192.168.0.0', $this->fetchProvider(), 'precondition');

        $this->trackPageView('1', self::IP_WITHOUT_ISP);

        $this->assertSame('', $this->fetchProvider());
    }

    private function trackPageView(?string $consent, string $ip = self::IP): void
    {
        $this->testDate = $this->testDate->addPeriod(1, 'minute');
        $this->tracker->setForceVisitDateTime($this->testDate->getDatetime());
        $this->tracker->clearCustomTrackingParameters();
        $this->tracker->setIp($ip);

        if (null !== $consent) {
            $this->tracker->setCustomTrackingParameter('consent', $consent);
        }

        $this->tracker->setUrl('http://example.com/landing');
        Fixture::checkResponse($this->tracker->doTrackPageView('Landing'));
    }

    private function fetchProvider(): string
    {
        $rows = Db::fetchAll(
            'SELECT location_provider FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = ?',
            [$this->idSite]
        );
        $this->assertCount(1, $rows, 'one visit');

        return (string) $rows[0]['location_provider'];
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }
}
