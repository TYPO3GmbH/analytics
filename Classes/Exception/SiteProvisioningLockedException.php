<?php

declare(strict_types=1);

namespace T3G\Analytics\Exception;

/**
 * Another request registers the site or creates its API key.
 */
final class SiteProvisioningLockedException extends \RuntimeException
{
}
