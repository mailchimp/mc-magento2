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

namespace Ebizmarts\MailChimp\Cron;

use Ebizmarts\MailChimp\Model\Service\Pixel\DefaultOn;

/**
 * Turns the Pixel on for connected store views. See Model/Service/Pixel/DefaultOn.
 */
class PixelDefaultOn
{
    /**
     * @var DefaultOn
     */
    private $defaultOn;

    /**
     * @param DefaultOn $defaultOn
     */
    public function __construct(DefaultOn $defaultOn)
    {
        $this->defaultOn = $defaultOn;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $this->defaultOn->run();
    }
}
