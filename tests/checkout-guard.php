<?php

declare(strict_types=1);

namespace ClientFence\Mod\Servicedomain;

// Isolated fixture for a derivative which enforces its own retail floor at checkout.
if (PHP_SAPI !== 'cli' || getenv('OPPRICING_DISPOSABLE') !== 'yes') {
    exit(2);
}
final class OpenproviderRetail
{
}
