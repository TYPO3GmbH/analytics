<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

enum WhitelistRemoval
{
    /** The domain is not on the whitelist any more. The API also answers so for a domain that was not on it. */
    case Removed;
    case WebsiteNotFound;
}
