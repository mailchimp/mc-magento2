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
 * When the cron job tries a store view again after Mailchimp did not let it
 * turn the Pixel on, and when it stops.
 *
 * A failed request (lookup_failed, enable_failed, no_script_url, error) is
 * usually a passing problem at Mailchimp or on the network: tried again after
 * 15 minutes, 1, 4, 12 and 24 hours, six attempts over about 41 hours.
 *
 * no_bound_site is an answer, not a failure: the Mailchimp store has no
 * connected site. It can still change if Mailchimp creates the site after the
 * store, so it is tried again after 1, 6 and 24 hours, four attempts over
 * about 31 hours.
 *
 * The count of attempts is shared, so a store view whose reason changes
 * between attempts continues on the schedule of its latest reason.
 */
class RetryPolicy
{
    /** Seconds to wait after the 1st, 2nd, ... failed attempt. */
    const WAITS_AFTER_FAILURE = [900, 3600, 14400, 43200, 86400];

    const WAITS_AFTER_NO_BOUND_SITE = [3600, 21600, 86400];

    /**
     * Unix time of the next attempt, or null when this was the last one.
     *
     * @param  string $reason    the result of the attempt just made
     * @param  int    $attempts  attempts made so far, this one included
     * @param  int    $now       unix time
     * @return int|null
     */
    public function nextAttemptAt(string $reason, int $attempts, int $now): ?int
    {
        $waits = $reason === ProvisionResult::NO_BOUND_SITE
            ? self::WAITS_AFTER_NO_BOUND_SITE
            : self::WAITS_AFTER_FAILURE;

        if ($attempts < 1 || $attempts > count($waits)) {
            return null;
        }

        return $now + $waits[$attempts - 1];
    }
}
