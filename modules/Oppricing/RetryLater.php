<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

/** Keep provider back-off across workers without persisting any request details. */
final class RetryLater extends \RuntimeException
{
    public readonly int $until;

    public function __construct(int $seconds)
    {
        $this->until = time() + min(2147483647, max(1, $seconds));
        parent::__construct('Provider requested a later retry.', 429);
    }
}
