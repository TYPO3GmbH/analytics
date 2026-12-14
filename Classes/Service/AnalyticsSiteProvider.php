<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class AnalyticsSiteProvider implements AnalyticsSiteProviderInterface
{
    public function __construct(
        private SiteFinder $siteFinder,
        private CipherServiceInterface $cipherService,
        private BackendPageAccessCheckerInterface $pageAccessChecker,
        private LoggerInterface $logger,
        private SiteDataStorageInterface $siteDataStorage,
        #[Autowire(service: 'cache.runtime')]
        private FrontendInterface $runtimeCache,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function siteOptions(): array
    {
        $options = [];

        try {
            foreach ($this->siteFinder->getAllSites() as $site) {
                if (!$this->isAnalyticsSite($site)) {
                    continue;
                }
                if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
                    continue;
                }
                $siteTitle = trim((string)($site->getConfiguration()['websiteTitle'] ?? ''));
                $options[$site->getIdentifier()] = $siteTitle === ''
                    ? $site->getIdentifier()
                    : $siteTitle . ' (' . $site->getIdentifier() . ')';
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to load analytics sites: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }

        return $options;
    }

    /**
     * @return array{site: Site, websiteId: string, apiKey: string, pageUrlFilter: list<string>}|null
     */
    public function resolveAnalyticsSite(string $siteIdentifier): ?array
    {
        try {
            $sites = $siteIdentifier !== ''
                ? [$this->siteFinder->getSiteByIdentifier($siteIdentifier)]
                : $this->siteFinder->getAllSites();
        } catch (\Throwable) {
            return null;
        }

        foreach ($sites as $site) {
            if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
                continue;
            }
            $credentials = $this->extractSiteCredentials($site);
            if ($credentials === null) {
                continue;
            }
            $pageUrlFilter = $this->pageUrlFilter($site);
            if ($pageUrlFilter === null) {
                // Without a filter, the widgets would show the data of all sites of the website.
                $this->logger->warning('The site shares its website, but no base of the site has a host. The widgets show no data for the site.', ['siteIdentifier' => $site->getIdentifier()]);
                continue;
            }
            return [...$credentials, 'pageUrlFilter' => $pageUrlFilter];
        }

        return null;
    }

    /**
     * Only the data of a website that several sites share needs a filter. Without the filter,
     * the widgets also show the visits on other domains, as the dashboard does.
     *
     * @return list<string>|null null when the site shares its website, but has no value for the filter
     */
    private function pageUrlFilter(Site $site): ?array
    {
        if ($this->siteDataStorage->getString($site, 'attachedTo') === ''
            && !in_array($site->getIdentifier(), $this->activeSitesWithAttachedSites(), true)) {
            return [];
        }
        $filter = PageUrlFilter::forSite($site);
        return $filter !== [] ? $filter : null;
    }

    /**
     * Each widget resolves its site, so the result stays in the runtime cache for the request.
     *
     * @return list<string>
     */
    private function activeSitesWithAttachedSites(): array
    {
        $cacheIdentifier = 'tx_analytics_active_sites_with_attached_sites';
        $identifiers = $this->runtimeCache->get($cacheIdentifier);
        if (is_array($identifiers)) {
            return array_values(array_filter($identifiers, is_string(...)));
        }
        $identifiers = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $attachedTo = $this->siteDataStorage->getString($site, 'attachedTo');
            if ($attachedTo !== '') {
                $identifiers[$attachedTo] = $attachedTo;
            }
        }
        $identifiers = array_values($identifiers);
        $this->runtimeCache->set($cacheIdentifier, $identifiers);
        return $identifiers;
    }

    private function isAnalyticsSite(Site $site): bool
    {
        return $this->extractSiteCredentials($site) !== null;
    }

    /**
     * A site attached to an active site has the copied credentials of that site.
     *
     * @return array{site: Site, websiteId: string, apiKey: string}|null
     */
    private function extractSiteCredentials(Site $site): ?array
    {
        try {
            $websiteId = $this->siteDataStorage->getString($site, 'externalWebsiteId');
            $encryptedApiKey = $this->siteDataStorage->getString($site, 'apiKey');
            if ($websiteId === '' || $encryptedApiKey === '') {
                return null;
            }
            if (!Uuid::isValid($websiteId)) {
                return null;
            }
            $apiKey = $this->cipherService->decrypt($encryptedApiKey);
            return ['site' => $site, 'websiteId' => $websiteId, 'apiKey' => $apiKey];
        } catch (\Throwable) {
            return null;
        }
    }
}
