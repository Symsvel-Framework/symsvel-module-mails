<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\AppMailCustomizationPolicy;

final class AppMailCustomizationPolicyTest extends TestCase
{
    #[DataProvider('settings')]
    public function testEffectiveCapabilities(array $values, bool $customization, bool $transport): void
    {
        $policy = new AppMailCustomizationPolicy($values);
        self::assertSame($customization, $policy->customizationEnabled);
        self::assertSame($transport, $policy->customTransportEnabled);
    }

    public static function settings(): iterable
    {
        $a = AppMailCustomizationPolicy::CUSTOMIZATION_KEY;
        $b = AppMailCustomizationPolicy::TRANSPORT_KEY;
        yield 'missing' => [[], false, false];
        yield 'defaults' => [[$a => '0', $b => '0'], false, false];
        yield 'transport alone' => [[$a => '0', $b => '1'], false, false];
        yield 'platform transport' => [[$a => '1', $b => '0'], true, false];
        yield 'individual transport allowed' => [[$a => '1', $b => '1'], true, true];
        yield 'missing transport' => [[$a => '1'], true, false];
        yield 'missing customization' => [[$b => '1'], false, false];
        yield 'invalid values' => [[$a => 'true', $b => '1'], false, false];
        yield 'invalid transport' => [[$a => '1', $b => 'yes'], true, false];
    }
}
