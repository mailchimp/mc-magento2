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

namespace Ebizmarts\MailChimp\Test\Unit\Model\Config\Backend;

use Ebizmarts\MailChimp\Model\Config\Backend\ApiKey;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\ValidatorException;
use PHPUnit\Framework\TestCase;

/**
 * The API Key field saves a key that ends with a Mailchimp data center, and
 * refuses anything else before it is encrypted. The untouched field and an
 * empty one behave as with Magento's own encrypted field.
 */
class ApiKeyTest extends TestCase
{
    /** Half of a made-up key; keys are built from it so no key-shaped literal sits in the file. */
    private const HEX = '0123456789abcdef';

    /** @var string[] what was encrypted */
    private $encrypted = [];

    private function backend(string $value): ApiKey
    {
        $this->encrypted = [];

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(function ($plain) {
            $this->encrypted[] = $plain;
            return 'enc:' . $plain;
        });

        $backend = (new \ReflectionClass(ApiKey::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(Encrypted::class, '_encryptor');
        $property->setAccessible(true);
        $property->setValue($backend, $encryptor);
        $backend->setValue($value);

        return $backend;
    }

    private function saveAllowed(ApiKey $backend): bool
    {
        $property = new \ReflectionProperty(\Magento\Framework\Model\AbstractModel::class, '_dataSaveAllowed');
        $property->setAccessible(true);

        return (bool)$property->getValue($backend);
    }

    /**
     * @return array
     */
    public static function goodKeyProvider(): array
    {
        return [
            'a key created in Mailchimp'          => [self::HEX . self::HEX . '-us21'],
            'a longer token, as OAuth may give'   => [str_repeat('aB3', 17) . '-us5'],
            'a data center with four letters'     => ['abc123-abcd1'],
            'a data center with three digits'     => ['abc123-us123'],
        ];
    }

    /**
     * @dataProvider goodKeyProvider
     */
    public function testAKeyEndingWithADataCenterIsSaved(string $key): void
    {
        $backend = $this->backend($key);
        $backend->beforeSave();

        $this->assertSame([$key], $this->encrypted);
        $this->assertSame('enc:' . $key, $backend->getValue());
        $this->assertTrue($this->saveAllowed($backend));
    }

    public function testSpacesAndLineBreaksAroundAKeyAreDropped(): void
    {
        $backend = $this->backend('  ' . self::HEX . self::HEX . "-us21\n");
        $backend->beforeSave();

        $this->assertSame([self::HEX . self::HEX . '-us21'], $this->encrypted);
    }

    /**
     * @return array
     */
    public static function badKeyProvider(): array
    {
        return [
            'a host after the dash'          => [self::HEX . self::HEX . '-example.test/'],
            'a path after the data center'   => [self::HEX . self::HEX . '-us21/x'],
            'a port after the data center'   => [self::HEX . self::HEX . '-us21:443'],
            'no data center'                 => [self::HEX . self::HEX],
            'a dash and nothing after it'    => [self::HEX . self::HEX . '-'],
            'two dashes'                     => [self::HEX . '-' . self::HEX . '-us21'],
            'a data center in capitals'      => [self::HEX . self::HEX . '-US21'],
            'a data center without digits'   => [self::HEX . self::HEX . '-us'],
            'a data center with four digits' => [self::HEX . self::HEX . '-us1234'],
            'a space inside the key'         => [self::HEX . ' ' . self::HEX . '-us21'],
            'nothing before the dash'        => ['-us21'],
            'a dot before the dash'          => [self::HEX . '.' . self::HEX . '-us21'],
        ];
    }

    /**
     * @dataProvider badKeyProvider
     */
    public function testAnyOtherKeyIsRefusedBeforeItIsEncrypted(string $key): void
    {
        $backend = $this->backend($key);

        try {
            $backend->beforeSave();
            $this->fail('The key was accepted.');
        } catch (ValidatorException $e) {
            $this->assertSame([], $this->encrypted);
            $this->assertStringNotContainsString($key, $e->getMessage());
        }
    }

    public function testTheMessageSaysWhatAKeyLooksLike(): void
    {
        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage(
            'The API key was not saved. A Mailchimp API key is letters and digits, a dash, and a data center '
            . 'such as us21. Copy it again from Mailchimp, or use Get API credentials.'
        );

        $this->backend('abc-example.test/')->beforeSave();
    }

    /**
     * The form sends the obscured value when the field wasn't touched; the
     * saved key is then kept.
     */
    public function testTheUntouchedFieldKeepsTheSavedKey(): void
    {
        $backend = $this->backend('******');
        $backend->beforeSave();

        $this->assertSame([], $this->encrypted);
        $this->assertFalse($this->saveAllowed($backend));
    }

    public function testAnEmptyFieldIsSavedEmpty(): void
    {
        $backend = $this->backend('');
        $backend->beforeSave();

        $this->assertSame([], $this->encrypted);
        $this->assertSame('', $backend->getValue());
        $this->assertTrue($this->saveAllowed($backend));
    }

    public function testAFieldWithOnlySpacesIsSavedEmpty(): void
    {
        $backend = $this->backend('   ');
        $backend->beforeSave();

        $this->assertSame([], $this->encrypted);
        $this->assertSame('', $backend->getValue());
        $this->assertTrue($this->saveAllowed($backend));
    }
}
