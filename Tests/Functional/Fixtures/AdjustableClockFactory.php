<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Fixtures;

use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Factory\Clock\ClockFactoryInterface;
use Psr\Clock\ClockInterface;

/**
 * The clock of the content repository in the Testing context: the system time like Neos's
 * SystemClock, unless a test sets a time with {@see AdjustableClockFactory::setNow()} to control the node timestamps.
 */
final class AdjustableClockFactory implements ClockFactoryInterface
{
    private static ?\DateTimeImmutable $now = null;

    /** @param array<string, mixed> $options */
    public function build(ContentRepositoryId $contentRepositoryIdentifier, array $options): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return AdjustableClockFactory::now();
            }
        };
    }

    /**
     * @param \DateTimeImmutable|null $now null for the system time
     */
    public static function setNow(?\DateTimeImmutable $now): void
    {
        self::$now = $now?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public static function now(): \DateTimeImmutable
    {
        return self::$now ?? new \DateTimeImmutable();
    }
}
