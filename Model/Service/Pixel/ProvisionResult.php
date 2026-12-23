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

namespace Ebizmarts\MailChimp\Model\Service\Pixel;

/**
 * What became of an attempt to turn the Pixel on for a store view.
 *
 * Every value but ENABLED is also the reason a store view reports in the
 * hourly status report as `cfg_pixel_reason`, so the receiving side and this
 * module have to agree on the spelling. Do not rename one without the other.
 */
final class ProvisionResult
{
    /** The Pixel was turned on. Never reported as a reason. */
    const ENABLED = 'enabled';

    /** Mailchimp answered, and the Mailchimp store has no connected site. */
    const NO_BOUND_SITE = 'no_bound_site';

    /** GET /ecommerce/stores/{id} failed. */
    const LOOKUP_FAILED = 'lookup_failed';

    /** The enable-pixel call failed. */
    const ENABLE_FAILED = 'enable_failed';

    /** enable-pixel worked, but no script URL came back. */
    const NO_SCRIPT_URL = 'no_script_url';

    /** The merchant, or someone with config:set, set the Pixel to No. */
    const TURNED_OFF = 'turned_off';

    /** The value is fixed in env.php or config.php, so writing it would do nothing. */
    const CONFIG_LOCKED = 'config_locked';

    /** Anything else that was caught. */
    const ERROR = 'error';

    private function __construct()
    {
    }
}
