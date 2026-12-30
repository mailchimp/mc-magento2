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

namespace Ebizmarts\MailChimp\Model\Config\Backend;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\ValidatorException;

/**
 * Refuses an API key that doesn't end with a Mailchimp data center.
 *
 * What follows the dash becomes part of the API host, so only a data center
 * may get there: the same check the library makes before any call.
 * Here it stops the key on save, with a message the merchant can act on,
 * rather than leaving the configuration page to show "---No Data---".
 *
 * The part before the dash is only checked for letters and digits, with no
 * fixed length: the keys the connect button gives are Mailchimp's OAuth
 * tokens, whose length isn't documented.
 *
 * The obscured value (`******`), which the form sends when the field wasn't
 * touched, and an empty value, which disconnects, are saved as before.
 */
class ApiKey extends Encrypted
{
    /**
     * Letters and digits, a dash, and a data center such as us21.
     */
    public const FORMAT = '/^[0-9A-Za-z]+-[a-z]{2,4}[0-9]{1,3}$/';

    /**
     * @return void
     * @throws ValidatorException
     */
    public function beforeSave()
    {
        $value = (string)$this->getValue();

        if ($value !== '' && !preg_match('/^\*+$/', $value)) {
            // A key pasted with a space or a line break around it is the
            // same key.
            $value = trim($value);
            if ($value !== '' && !preg_match(self::FORMAT, $value)) {
                // One literal, so the phrase can be collected for translation.
                // The key itself is left out of the message.
                // phpcs:ignore Generic.Files.LineLength.TooLong
                throw new ValidatorException(__('The API key was not saved. A Mailchimp API key is letters and digits, a dash, and a data center such as us21. Copy it again from Mailchimp, or use Get API credentials.'));
            }
            $this->setValue($value);
        }

        parent::beforeSave();
    }
}
