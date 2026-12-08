<?php

declare(strict_types=1);

namespace T3G\Analytics\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use T3G\Analytics\Cache\TrackingCodePageCacheInterface;
use T3G\Analytics\Service\SiteDataStorageInterface;
use TYPO3\CMS\Core\Cache\CacheDataCollectorInterface;
use TYPO3\CMS\Core\Cache\CacheTag;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Page\Event\BeforeJavaScriptsRenderingEvent;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Adds the script of the tracking code to the frontend page. The core renders
 * it before </body> with the nonce of the Content-Security-Policy.
 */
final readonly class TrackingCodeListener
{
    private const IDENTIFIER = 't3g-analytics-tracking-code';

    public function __construct(
        private SiteDataStorageInterface $siteDataStorage,
        private TrackingCodePageCacheInterface $pageCache,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(BeforeJavaScriptsRenderingEvent $event): void
    {
        if (!$event->isInline() || $event->isPriority()) {
            return;
        }

        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface
            || $request->getAttribute('applicationType') === null
            || !ApplicationType::fromRequest($request)->isFrontend()
        ) {
            return;
        }

        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return;
        }

        $cacheDataCollector = $request->getAttribute('frontend.cache.collector');
        if ($cacheDataCollector instanceof CacheDataCollectorInterface) {
            $cacheDataCollector->addCacheTags(new CacheTag($this->pageCache->getTag($site)));
        }

        $trackingCode = $this->siteDataStorage->getString($site, 'trackingCode');
        if ($trackingCode === '' || $this->siteDataStorage->getString($site, 'status') !== 'active') {
            return;
        }

        $script = $this->extractScript($trackingCode);
        if ($script === null) {
            $this->logger->warning('The tracking code does not contain exactly one script element without attributes.', [
                'siteIdentifier' => $site->getIdentifier(),
            ]);
            return;
        }

        $cspOption = (new Typo3Version())->getMajorVersion() >= 14 ? 'csp' : 'useNonce';
        $event->getAssetCollector()->addInlineJavaScript(self::IDENTIFIER, $script, [], [$cspOption => true]);
    }

    private function extractScript(string $trackingCode): ?string
    {
        if (preg_match_all('#<script>(.*?)</script>#s', $trackingCode, $matches) !== 1) {
            return null;
        }
        $script = $matches[1][0];
        return trim($script) !== '' ? $script : null;
    }
}
