<?php
/**
 * Ebizmarts_MailChimp Magento Component
 *
 * @category    Ebizmarts
 * @package     Ebizmarts_MailChimp
 * @author      Ebizmarts Team <info@ebizmarts.com>
 * @copyright   Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ebizmarts\MailChimp\Test\Unit\Model\Service\Admin;

use Ebizmarts\MailChimp\Helper\Data as MailChimpHelper;
use Ebizmarts\MailChimp\Model\Service\Admin\ConnectedSiteProvisioner;
use Ebizmarts\MailChimp\Model\Service\Pixel\PixelStateWriter;
use Ebizmarts\MailChimp\Model\Service\Pixel\ProvisionResult;
use PHPUnit\Framework\TestCase;

/**
 * What the provisioner saves when Mailchimp refuses to turn the Pixel on.
 *
 * Nothing is saved then, on the connection hook (bound site only) and on a
 * merchant's own Yes alike. Saving the script would leave a Pixel Mailchimp
 * never enabled looking on, and nothing would retry it: a later save provisions
 * only a store view with no script saved. With nothing saved, the connection
 * hook leaves the toggle No and the merchant's own Yes calls enable-pixel
 * again; after a merchant's own Yes, every later save of the section does.
 *
 * The same goes for the store lookup before it: a failed lookup saves nothing
 * and is logged as a failed request, not as the shared-host case, which is
 * a lookup that answered with no site of the store's own.
 *
 * Every test runs against a Mailchimp store with a bound connected site that
 * has a script URL and a fragment.
 */
class ConnectedSiteProvisionerTest extends TestCase
{
    private const STORE_ID  = 3;
    private const MC_STORE  = 'mc-store-id';
    private const SITE      = 'site-foreign-id';
    private const URL       = 'https://chimpstatic.com/mcjs-connected/js/users/x/y.js';
    private const FRAGMENT  = '<script id="mcjs">x</script>';

    /** @var string[] */
    private $logged = [];

    /** @var string[] */
    private $calls = [];

    /** @var array<int|null> the store view each log line was written for */
    private $loggedFor = [];

    /** @var string[] lines also sent to Magento's system log */
    private $warned = [];

    /**
     * @param  \Throwable|null  $enablePixelError what enable-pixel throws, if anything
     * @param  PixelStateWriter $writer
     * @param  mixed            $storeAnswer      what GET ecommerce/stores answers or throws;
     *                                            null means a store with a bound site
     * @return ConnectedSiteProvisioner
     */
    private function provisioner(
        ?\Throwable $enablePixelError,
        PixelStateWriter $writer,
        $storeAnswer = null
    ): ConnectedSiteProvisioner {
        $this->logged = [];
        $this->calls  = [];

        if ($storeAnswer === null) {
            $storeAnswer = ['connected_site' => [
                'site_foreign_id' => self::SITE,
                'site_script'     => ['url' => self::URL, 'fragment' => self::FRAGMENT],
            ]];
        }

        $api = new class ($enablePixelError, $storeAnswer, $this->calls) {
            public $ecommerce;
            private $error;
            private $calls;

            public function __construct($error, $storeAnswer, array &$calls)
            {
                $this->error = $error;
                $this->calls = &$calls;
                $this->ecommerce = new \stdClass();
                $this->ecommerce->stores = new class ($storeAnswer) {
                    private $answer;

                    public function __construct($answer)
                    {
                        $this->answer = $answer;
                    }

                    public function get($id)
                    {
                        if ($this->answer instanceof \Throwable) {
                            throw $this->answer;
                        }
                        return $this->answer;
                    }
                };
            }

            public function call($path, $params, $method)
            {
                $this->calls[] = $method . ' ' . $path;
                if ($this->error && substr($path, -strlen('/actions/enable-pixel')) === '/actions/enable-pixel') {
                    throw $this->error;
                }
                return [];
            }
        };

        $helper = $this->getMockBuilder(MailChimpHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getApi', 'log', 'getLogger'])
            ->getMock();
        $helper->method('getApi')->willReturn($api);
        $helper->method('log')->willReturnCallback(function ($message, $store = null) {
            $this->logged[] = $message;
            $this->loggedFor[] = $store;
        });
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message) {
            $this->warned[] = $message;
        });
        $helper->method('getLogger')->willReturn($logger);

        return new ConnectedSiteProvisioner($helper, $writer);
    }

    /**
     * @return array
     */
    public static function mailchimpFailureProvider(): array
    {
        return [
            'Mailchimp answers with an error' => [
                new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope'),
            ],
            'Mailchimp cannot be reached: DNS, TLS or a timeout' => [
                new \Mailchimp_HttpError('/', 'POST', '', '', 'Operation timed out'),
            ],
        ];
    }

    /**
     * @dataProvider mailchimpFailureProvider
     */
    public function testAFailedEnablePixelOnConnectionSavesNothing(\Throwable $error): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->never())->method('enable');

        $this->provisioner($error, $writer)->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);
    }

    /**
     * The log is the only trace of it now, so it says which store view and
     * how to get the Pixel on.
     */
    public function testAFailedEnablePixelOnConnectionIsLoggedForThatStoreView(): void
    {
        $error = new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope');

        $this->provisioner($error, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertStringContainsString('enable-pixel failed', $this->logged[0]);
        $this->assertStringContainsString('store ' . self::STORE_ID, $this->logged[1]);
        $this->assertStringContainsString('Turning it on in the admin will try again', $this->logged[1]);
    }

    public function testASuccessfulEnablePixelOnConnectionSavesTheScript(): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->once())->method('enable')->with(self::STORE_ID, self::URL, self::FRAGMENT);

        $this->provisioner(null, $writer)->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(['POST /connected-sites/' . self::SITE . '/actions/enable-pixel'], $this->calls);
    }

    // ── The store lookup, before enable-pixel ────────────────────────────────

    /**
     * A failed lookup says nothing about whether the store has a site of its
     * own, so it must not be logged as the shared-host case.
     *
     * @dataProvider mailchimpFailureProvider
     */
    public function testAFailedStoreLookupOnConnectionIsLoggedAsAFailedRequest(\Throwable $error): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->never())->method('enable');

        $this->provisioner(null, $writer, $error)
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertStringStartsWith('ConnectedSiteProvisioner: GET /ecommerce/stores failed: ', $this->logged[0]);
        $this->assertSame(
            'The API request to Mailchimp Store ' . self::MC_STORE . ' failed in Magento Store View '
            . self::STORE_ID . '. Turning Pixel on manually on the configuration page will attempt the request again',
            $this->logged[1]
        );
        $this->assertCount(2, $this->logged);
        $this->assertSame([], $this->calls, 'enable-pixel must not be called without a site');
    }

    /**
     * The real shared-host case keeps its own line: the lookup answered, and
     * the store has no connected site of its own.
     */
    public function testAStoreWithNoSiteOfItsOwnOnConnectionIsLoggedAsTheSharedHostCase(): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->never())->method('enable');

        $this->provisioner(null, $writer, ['id' => self::MC_STORE, 'connected_site' => []])
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(
            ['ConnectedSiteProvisioner: no connected site bound to Mailchimp store ' . self::MC_STORE
                . ' for store ' . self::STORE_ID . ' — leaving the Pixel off. One host attributes through one site.'],
            $this->logged
        );
        $this->assertSame([], $this->calls);
    }

    /**
     * @dataProvider mailchimpFailureProvider
     */
    public function testAFailedEnablePixelOnAMerchantsOwnYesSavesNothing(\Throwable $error): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->never())->method('enable');

        $result = $this->provisioner($error, $writer)
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', false);

        $this->assertSame(ProvisionResult::ENABLE_FAILED, $result);
    }

    /**
     * The toggle keeps the merchant's Yes, so the line says what retries it.
     */
    public function testAFailedEnablePixelOnAMerchantsOwnYesSaysASaveRetries(): void
    {
        $error = new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope');

        $this->provisioner($error, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', false);

        $this->assertStringContainsString('enable-pixel failed', $this->logged[0]);
        $this->assertStringContainsString('store ' . self::STORE_ID, $this->logged[1]);
        $this->assertStringContainsString('Saving the Mailchimp configuration again will try again', $this->logged[1]);
        $this->assertSame([$this->logged[1]], $this->warned);
    }

    public function testASuccessfulEnablePixelOnAMerchantsOwnYesSavesTheScript(): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->once())->method('enable')->with(self::STORE_ID, self::URL, self::FRAGMENT);

        $result = $this->provisioner(null, $writer)
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', false);

        $this->assertSame(ProvisionResult::ENABLED, $result);
    }

    // ── Where the reason is written ──────────────────────────────────

    /**
     * Every line names the store view, so "Enable log" is read for the store
     * view concerned and not for the admin request's own scope.
     *
     * @dataProvider mailchimpFailureProvider
     */
    public function testEveryLineIsLoggedForTheStoreViewConcerned(\Throwable $error): void
    {
        $this->provisioner(null, $this->createMock(PixelStateWriter::class), $error)
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertNotEmpty($this->loggedFor);
        $this->assertSame(array_fill(0, count($this->loggedFor), self::STORE_ID), $this->loggedFor);
    }

    /**
     * "Enable log" is off by default, so the reason the Pixel stays off also
     * goes to Magento's system log -- and only the reason, not every API line.
     */
    public function testTheReasonThePixelStaysOffAlsoReachesTheSystemLog(): void
    {
        $error = new \Mailchimp_Error('/', 'POST', '', 'Bad Request', 'nope');

        $this->provisioner($error, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame([$this->logged[1]], $this->warned);
    }

    public function testTheSharedHostCaseAlsoReachesTheSystemLog(): void
    {
        $this->provisioner(null, $this->createMock(PixelStateWriter::class), ['id' => self::MC_STORE, 'connected_site' => []])
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame($this->logged, $this->warned);
    }

    public function testASuccessfulProvisioningWritesNothingToTheSystemLog(): void
    {
        $this->provisioner(null, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame([], $this->warned);
    }

    // ── The result provision() returns ───────────────────────────────────────

    public function testItReturnsEnabledWhenTheScriptAndToggleAreSaved(): void
    {
        $result = $this->provisioner(null, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(ProvisionResult::ENABLED, $result);
    }

    /**
     * @dataProvider mailchimpFailureProvider
     */
    public function testItReturnsLookupFailedWhenTheStoreLookupFails(\Throwable $error): void
    {
        $result = $this->provisioner(null, $this->createMock(PixelStateWriter::class), $error)
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(ProvisionResult::LOOKUP_FAILED, $result);
    }

    public function testItReturnsNoBoundSiteWhenTheStoreHasNoSite(): void
    {
        $result = $this->provisioner(null, $this->createMock(PixelStateWriter::class), ['connected_site' => []])
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(ProvisionResult::NO_BOUND_SITE, $result);
    }

    /**
     * @dataProvider mailchimpFailureProvider
     */
    public function testItReturnsEnableFailedWhenEnablePixelFails(\Throwable $error): void
    {
        $result = $this->provisioner($error, $this->createMock(PixelStateWriter::class))
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(ProvisionResult::ENABLE_FAILED, $result);
    }

    public function testItReturnsNoScriptUrlWhenMailchimpGivesNoScript(): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->never())->method('enable');

        $result = $this->provisioner(null, $writer, ['connected_site' => ['site_foreign_id' => self::SITE]])
            ->provision(self::STORE_ID, self::MC_STORE, 'example.com', true);

        $this->assertSame(ProvisionResult::NO_SCRIPT_URL, $result);
    }

    /**
     * The cron job cleans the config cache once per batch, so it asks the
     * writer not to clean it per store view.
     */
    public function testTheCacheCleaningChoiceIsPassedToTheWriter(): void
    {
        $writer = $this->createMock(PixelStateWriter::class);
        $writer->expects($this->once())->method('enable')->with(self::STORE_ID, self::URL, self::FRAGMENT, false);

        $this->provisioner(null, $writer)->provision(self::STORE_ID, self::MC_STORE, 'example.com', true, false);
    }
}
