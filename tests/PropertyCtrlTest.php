<?php
/**
 * PropertyCtrlTest.php - PHPUnit tests for PropertyCtrl
 *
 * Covers deny lists, varMap, massGetter/massSetter opSuccess, and slash-path nested
 * access.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Trait\PropertyCtrl;
use PHPUnit\Framework\TestCase;

/**
 * Minimal object using PropertyCtrl for unit tests.
 */
final class PropertyCtrlFixture {
    use PropertyCtrl;

    protected string $name = 'default';
    protected bool $flag = false;
    protected int $count = 0;
    public array $options = ['theme' => 'light', 'lang' => 'en'];

    protected string $secret = 'hidden';
    protected string $lastError = '';

    public function __construct() {
        $this->denyRead[] = 'secret';
    }

    public function getLabel(): string {
        return 'from-getter';
    }

    public function setLabel(string $value): void {
        $this->name = $value;
    }

    public function readSecret(): string {
        return $this->secret;
    }

    /** Read opSuccess without going through __get (which would set the flag true). */
    public function readOpSuccess(): bool {
        return $this->opSuccess;
    }
}

final class PropertyCtrlDenyWriteFixture {
    use PropertyCtrl;

    protected string $name = 'default';
    protected string $secret = 'hidden';

    protected string $lastError = '';

    public function __construct() {
        $this->denyWrite[] = 'name';
        $this->denyWrite[] = 'secret';
    }

    public function readSecret(): string {
        return $this->secret;
    }

    public function readOpSuccess(): bool {
        return $this->opSuccess;
    }
}

final class PropertyCtrlTest extends TestCase {

    public function testGetReadsPublicProperty(): void {
        $obj = new PropertyCtrlFixture();

        self::assertSame('default', $obj->name);
        self::assertTrue($obj->readOpSuccess());
    }

    public function testSetUpdatesPublicProperty(): void {
        $obj = new PropertyCtrlFixture();
        $obj->name = 'updated';

        self::assertSame('updated', $obj->name);
        self::assertTrue($obj->readOpSuccess());
    }

    public function testDenyReadReturnsNullAndClearsOpSuccess(): void {
        $obj = new PropertyCtrlFixture();

        self::assertNull($obj->secret);
        self::assertFalse($obj->readOpSuccess());
    }

    public function testDenyWriteBlocksAssignmentAndClearsOpSuccess(): void {
        $obj = new PropertyCtrlDenyWriteFixture();

        $obj->name = 'blocked';

        self::assertFalse($obj->readOpSuccess());
        self::assertSame('default', $obj->name);
    }

    public function testGetterMethodIsUsedWhenDefined(): void {
        $obj = new PropertyCtrlFixture();

        self::assertSame('from-getter', $obj->label);
        self::assertTrue($obj->readOpSuccess());
    }

    public function testSetterMethodIsUsedWhenDefined(): void {
        $obj = new PropertyCtrlFixture();
        $obj->label = 'via-setter';

        self::assertSame('via-setter', $obj->name);
        self::assertTrue($obj->readOpSuccess());
    }

    public function testBoolPropertyAcceptsTruthyStrings(): void {
        $obj = new PropertyCtrlFixture();
        $obj->flag = 'yes';

        self::assertTrue($obj->flag);
    }

    public function testIntPropertyCoercesNumericString(): void {
        $obj = new PropertyCtrlFixture();
        $obj->count = '42';

        self::assertSame(42, $obj->count);
    }

    public function testGetElemByPathReturnsNestedValue(): void {
        $obj = new PropertyCtrlFixture();

        self::assertSame('light', $obj->getElemByPath('options', 'theme'));
    }

    public function testSetElemByPathUpdatesNestedValue(): void {
        $obj = new PropertyCtrlFixture();

        self::assertTrue($obj->setElemByPath('options', 'theme', 'dark'));
        self::assertSame('dark', $obj->getElemByPath('options', 'theme'));
    }

    public function testMassGetterFillsValues(): void {
        $obj = new PropertyCtrlFixture();
        $props = ['name' => null, 'count' => null];

        $result = $obj->massGetter($props);

        self::assertSame('default', $result['name']);
        self::assertSame(0, $result['count']);
    }

    public function testMassGetterKeepsDefaultWhenDenyRead(): void {
        $obj = new PropertyCtrlFixture();

        $result = $obj->massGetter([
            'name' => '(unset)',
            'secret' => '(denied)',
        ]);

        self::assertFalse($obj->readOpSuccess());
        self::assertSame('default', $result['name']);
        self::assertSame('(denied)', $result['secret']);
    }

    public function testMassSetterUpdatesMultipleProperties(): void {
        $obj = new PropertyCtrlFixture();

        $failed = $obj->massSetter([
            'name' => 'batch',
            'count' => 7,
        ]);

        self::assertSame([], $failed);
        self::assertSame('batch', $obj->name);
        self::assertSame(7, $obj->count);
        self::assertTrue($obj->readOpSuccess());
    }

    public function testMassSetterReturnsAttemptedValueWhenDenyWrite(): void {
        $obj = new PropertyCtrlDenyWriteFixture();

        $failed = $obj->massSetter([
            'secret' => 'hack',
            'name' => 'blocked',
        ]);

        self::assertFalse($obj->readOpSuccess());
        self::assertSame(['secret' => 'hack', 'name' => 'blocked'], $failed);
        self::assertSame('hidden', $obj->readSecret());
        self::assertSame('default', $obj->name);
    }

    public function testOpSuccessIsDeniedFromExternalWrite(): void {
        $obj = new PropertyCtrlFixture();

        $obj->opSuccess = true;
        self::assertFalse($obj->readOpSuccess(), 'denyWrite blocks __set of opSuccess');

        $obj->name = 'ok';
        self::assertTrue($obj->readOpSuccess());
        $obj->opSuccess = false;
        // Failed __set still resets the flag at the start of _setProperty
        self::assertFalse($obj->readOpSuccess());
        self::assertSame('ok', $obj->name);
    }

    public function testIsTrueRecognizesCommonTruthyValues(): void {
        $obj = new PropertyCtrlFixture();

        self::assertTrue($obj->isTrue(true));
        self::assertTrue($obj->isTrue('yes'));
        self::assertTrue($obj->isTrue('1'));
        self::assertTrue($obj->isTrue(1));
        self::assertFalse($obj->isTrue(false));
        self::assertFalse($obj->isTrue('no'));
        self::assertFalse($obj->isTrue('0'));
    }
}
