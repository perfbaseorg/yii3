<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Unit;

use Perfbase\SDK\FeatureFlags;
use Perfbase\Yii3\ConfigProvider;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use PHPUnit\Framework\TestCase;

class DefaultFlagsTest extends TestCase
{
    public function testTheDefaultsLeaveOutTheListOfRunningProgramsAndDescribeTheServer(): void
    {
        $provider = new PerfbaseClientProvider(['api_key' => 'made-up-key'], new PerfbaseErrorHandler(false, false));

        foreach ([ConfigProvider::defaults()['flags'], $provider->createSdkConfig()->getFlags()] as $flags) {
            self::assertSame(33028193, $flags);
            self::assertSame(0, $flags & FeatureFlags::TrackProcessList);
            self::assertSame(1 << 24, $flags & (1 << 24));
        }
    }
}
