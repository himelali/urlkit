<?php

declare(strict_types=1);

namespace Himelali\URLKit\Tests\Support;

/**
 * A backed enum used as a query value in tests.
 */
enum Sort: string
{
    case Latest = 'latest';
}
