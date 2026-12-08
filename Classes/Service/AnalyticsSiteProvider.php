<?php

declare(strict_types=1);

namespace T3G\Analytics\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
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
            if ($credentials !== null) {
                return [...$credentials, 'pageUrlFilter' => $this->pageUrlFilter($site)];
            }
        }

        return null;
    }

    /**
     * Only the data of a website that several sites share needs a filter. Without the filter,
     * the widgets also show the visits on other domains, as the dashboard does.
     *
     * @return list<string>
     */
    private function pageUrlFilter(Site $site): array
    {
        if ($this->siteDataStorage->getString($site, 'attachedTo') !== '') {
            return PageUrlFilter::forSite($site);
        }
        foreach ($this->siteFinder->getAllSites() as $otherSite) {
            if ($this->siteDataStorage->getString($otherSite, 'attachedTo') === $site->getIdentifier()) {
                return PageUrlFilter::forSite($site);
            }
        }
        return [];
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
