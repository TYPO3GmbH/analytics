<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteAlreadyRegisteredException;
use T3G\Analytics\Exception\SiteNotAttachedException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use TYPO3\CMS\Core\Site\Entity\Site;

interface InstanceRegistrationServiceInterface
{
    /**
     * @throws AnalyticsApiException
     * @throws SiteProvisioningLockedException when another request registers the site
     * @throws SiteAlreadyRegisteredException when the site data already contain a websiteId
     */
    public function register(Site $site, string $email): void;

    /**
     * Lets an unregistered site use the analytics of an active site: whitelists the domain of the
     * site for the website of the target and copies the credentials of the target to the site.
     *
     * @throws AnalyticsApiException when the target has no credentials or the API call fails
     * @throws SiteProvisioningLockedException when another request changes the site
     * @throws SiteAlreadyRegisteredException when the site data already contain a websiteId
     */
    public function attach(Site $site, Site $target): void;

    /**
     * Stops an attached site from using the analytics of the active site: removes the domain
     * of the site from the whitelist and removes the copied credentials from the site.
     *
     * @throws AnalyticsApiException when the site has no credentials or the API call fails
     * @throws SiteProvisioningLockedException when another request changes the site
     * @throws SiteNotAttachedException when the site data do not contain an active site
     */
    public function detach(Site $site): void;

    /**
     * Moves an attached site to the current website of the target in one lock: whitelists its hosts
     * for the new website, copies the credentials of the target and then removes the hosts from the
     * old website. Does nothing when the site is no longer attached to the target or already uses
     * the website of the target.
     *
     * @throws AnalyticsApiException when the API call fails
     * @throws SiteProvisioningLockedException when another request changes the site
     */
    public function attachAgain(Site $site, Site $target): void;

    /**
     * Brings the whitelist of the website in line with the current hosts of the site: adds the
     * missing hosts and removes the hosts that the extension added and that the site no longer
     * has. The website of an active site keeps the host of the base at the registration as its primary domain.
     * Does nothing for a site without a website.
     *
     * @param list<string> $hostsOfOtherSites the hosts that the other sites of the website need; the method does not remove them
     * @param bool $removeObsoleteHosts false to only add hosts; the site keeps the obsolete hosts until a call with true
     * @throws AnalyticsApiException when the site has no credentials or the API call fails
     * @throws SiteProvisioningLockedException when another request changes the site
     */
    public function syncWhitelistedHosts(Site $site, array $hostsOfOtherSites = [], bool $removeObsoleteHosts = true): void;
}
