<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

/** Keep provider back-off across workers without persisting any request details. */
final class RetryLater extends \RuntimeException
{
    /** Provider-directed cooldowns may persist for at most one hour. */
    public const MAX_SECONDS = 3600;

    public readonly int $until;

    public static function delay(string $value): int
    {
        if (ctype_digit($value)) {
            return min(self::MAX_SECONDS, (int) $value);
        }
        $now = time();
        $until = strtotime($value);
        if (!$until) {
            return 60;
        }
        if ($until <= $now) {
            return 0;
        }

        return $until >= $now + self::MAX_SECONDS ? self::MAX_SECONDS : $until - $now;
    }

    public function __construct(int $seconds)
    {
        $this->until = time() + min(self::MAX_SECONDS, max(1, $seconds));
        parent::__construct('Provider requested a later retry.', 429);
    }
}
