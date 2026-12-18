<?php

declare(strict_types=1);

namespace T3G\Analytics\Controller;

use Doctrine\DBAL\Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use T3G\Analytics\Exception\AnalyticsApiException;
use T3G\Analytics\Exception\SiteAlreadyRegisteredException;
use T3G\Analytics\Exception\SiteNotAttachedException;
use T3G\Analytics\Exception\SiteProvisioningLockedException;
use T3G\Analytics\Backend\ModuleConfigurator;
use T3G\Analytics\Service\ApiKeyServiceInterface;
use T3G\Analytics\Service\BackendPageAccessCheckerInterface;
use T3G\Analytics\Service\SiteDataNamespaceMigration;
use T3G\Analytics\Service\SiteDataStorageInterface;
use T3G\Analytics\Service\SiteDataProviderInterface;
use T3G\Analytics\Service\AnalyticsStatusServiceInterface;
use T3G\Analytics\Service\InstanceRegistrationServiceInterface;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\Exception\MissingArrayPathException;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Resource\Security\SvgSanitizer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

final readonly class BackendModuleController
{
    /**
     * Sub-paths that may be appended to the dashboard iframe URL via the
     * `dashboardPath` request parameter. Anything else is ignored.
     */
    private const ALLOWED_DASHBOARD_PATHS = ['', 'dashboard/pages', 'traffic/share', 'devices', 'visitors/locations'];

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private UriBuilder $uriBuilder,
        private FlashMessageService $flashMessageService,
        private SiteFinder $siteFinder,
        private InstanceRegistrationServiceInterface $registrationService,
        private AnalyticsStatusServiceInterface $analyticsStatusService,
        private ApiKeyServiceInterface $apiKeyService,
        private ModuleConfigurator $moduleHelper,
        private SiteDataProviderInterface $siteDataProvider,
        private LoggerInterface $logger,
        private BackendPageAccessCheckerInterface $pageAccessChecker,
        private SiteDataNamespaceMigration $siteDataNamespaceMigration,
        private SiteDataStorageInterface $siteDataStorage,
    ) {
    }

    /**
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $this->moduleHelper->configureModuleTemplate(
            $moduleTemplate,
            $this->translate('backend.headline'),
            moduleClass: 'module-layout-normal'
        );

        $sites = $this->siteDataProvider->fetchSites();
        $this->addLegacySiteDataMessage($moduleTemplate);

        $moduleTemplate->assignMultiple([
            'sites' => $sites,
            'siteGroups' => $this->groupSitesByAnalyticsStatus($this->nestAttachedSites($sites)),
            'attachTargets' => $this->attachTargets($sites),
            'registerUri' => (string)$this->uriBuilder->buildUriFromRoute('site_analytics.register'),
            'statusUri' => (string)$this->uriBuilder->buildUriFromRoute('site_analytics.status'),
            'detachUri' => (string)$this->uriBuilder->buildUriFromRoute('site_analytics.detach'),
            'isManager' => $this->isAnalyticsManager(),
            'logoSvg' => $this->readLogoSvg(),
            'plansUrl' => (string)$this->uriBuilder->buildUriFromRoute('ajax_analytics_plans_content'),
            'plansCollapsed' => $this->isCollapsed('plans', false),
        ]);

        return $moduleTemplate->renderResponse('Backend/Index');
    }

    /**
     * @throws RouteNotFoundException
     */
    public function registerAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAnalyticsManager()) {
            return new JsonResponse($this->errorPayload('flash.accessDenied'), 403);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $this->logger->warning('Register action called with invalid request body.');
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        $siteIdentifier = (string)($body['siteIdentifier'] ?? '');
        if (($body['mode'] ?? '') === 'attach') {
            return $this->attachSite($siteIdentifier, (string)($body['targetSiteIdentifier'] ?? ''));
        }
        $email = (string)($body['email'] ?? '');

        if ($siteIdentifier === '' || !GeneralUtility::validEmail($email)) {
            $this->logger->warning('Register action called with missing siteIdentifier or invalid email.');
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        $site = $this->findAccessibleSite($siteIdentifier);
        if (!$site instanceof Site) {
            return new JsonResponse($this->errorPayload('flash.siteNotFound'), 404);
        }

        // An attached site also has a websiteId. A new registration would keep its attach settings.
        if ($this->siteDataStorage->getString($site, 'websiteId') !== '') {
            $this->logger->warning('Register rejected: the site is already registered or attached.', ['siteIdentifier' => $siteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.siteChanged'), 409);
        }

        try {
            $this->registrationService->register($site, $email);
        } catch (SiteAlreadyRegisteredException) {
            return new JsonResponse($this->errorPayload('flash.alreadyRegistered'), 409);
        } catch (SiteProvisioningLockedException) {
            return new JsonResponse($this->errorPayload('flash.registrationInProgress'), 409);
        } catch (AnalyticsApiException $e) {
            return new JsonResponse($this->errorPayload('flash.registrationFailed', [$e->getMessage()]), 500);
        }

        // Re-load the site so the freshly written credentials are visible, then
        // fetch and persist the initial status (including trackingCode) immediately.
        try {
            $registeredSite = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
            $status = $this->analyticsStatusService->getStatus($registeredSite, forceRefresh: true);
            if ($status !== null) {
                $this->analyticsStatusService->syncSiteSettingsFromStatus($registeredSite, $status);
            }
            // The registration sends only the host of the site base. The hosts of the languages go on the whitelist.
            // A failure is not fatal: the site list shows that the domains changed, and the next status refresh tries again.
            $this->analyticsStatusService->syncWhitelistedHosts($registeredSite);
        } catch (SiteNotFoundException) {
            // Non-fatal: tracking code will be synced on the next manual refresh.
        }

        return new JsonResponse([
            'success' => true,
            'title' => $this->translate('flash.success.title'),
            'message' => $this->translate('flash.success.registered', [$site->getIdentifier()]),
            'dashboardUri' => (string)$this->uriBuilder->buildUriFromRoute('site_analytics.dashboard', ['siteIdentifier' => $siteIdentifier]),
        ]);
    }

    /**
     * Lets an unregistered site use the analytics of an active site (form mode "attach").
     */
    private function attachSite(string $siteIdentifier, string $targetSiteIdentifier): ResponseInterface
    {
        if ($siteIdentifier === '' || $targetSiteIdentifier === '' || $siteIdentifier === $targetSiteIdentifier) {
            $this->logger->warning('Attach called with missing or equal site identifiers.');
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        // Attach changes the settings of both sites, so the user must have access to both.
        $site = $this->findAccessibleSite($siteIdentifier);
        $target = $this->findAccessibleSite($targetSiteIdentifier);
        if (!$site instanceof Site || !$target instanceof Site) {
            return new JsonResponse($this->errorPayload('flash.siteNotFound'), 404);
        }

        // Detach removes the host from the whitelist, so the host must belong to this site only.
        if (!$this->siteDataProvider->isAttachable($site)) {
            $this->logger->warning('Attach rejected: the site has no own host without a path.', ['siteIdentifier' => $siteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.siteNotAttachable', [$siteIdentifier]), 400);
        }

        if ($this->siteDataStorage->getString($site, 'websiteId') !== '') {
            $this->logger->warning('Attach rejected: the site is registered or attached.', ['siteIdentifier' => $siteIdentifier, 'target' => $targetSiteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.siteChanged'), 409);
        }
        // registeredSiteOptions() lists only the sites that the user can access.
        if (!in_array($targetSiteIdentifier, array_column($this->siteDataProvider->registeredSiteOptions(), 'identifier'), true)) {
            $this->logger->warning('Attach rejected: the target site is not registered.', ['siteIdentifier' => $siteIdentifier, 'target' => $targetSiteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }
        $targetStatus = $this->analyticsStatusService->getStatus($target);
        if ($targetStatus === null) {
            $this->logger->error('Attach: status fetch of the target site failed.', ['siteIdentifier' => $siteIdentifier, 'target' => $targetSiteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.statusFetchFailed'), 500);
        }
        if (($targetStatus['status'] ?? '') !== 'active') {
            $this->logger->warning('Attach rejected: the target site is not active.', ['siteIdentifier' => $siteIdentifier, 'target' => $targetSiteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        try {
            $this->registrationService->attach($site, $target);
        } catch (SiteAlreadyRegisteredException) {
            return new JsonResponse($this->errorPayload('flash.siteChanged'), 409);
        } catch (SiteProvisioningLockedException) {
            return new JsonResponse($this->errorPayload('flash.siteChangeInProgress'), 409);
        } catch (AnalyticsApiException $e) {
            return new JsonResponse($this->errorPayload('flash.attachFailed', [$e->getMessage()]), 500);
        }

        // Re-load the site so the copied credentials are visible, then store its status.
        try {
            $attachedSite = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
            $status = $this->analyticsStatusService->getStatus($attachedSite, forceRefresh: true);
            if ($status !== null) {
                $this->analyticsStatusService->syncSiteSettingsFromStatus($attachedSite, $status);
            }
        } catch (SiteNotFoundException) {
            // The next manual refresh syncs the status.
        }

        return new JsonResponse([
            'success' => true,
            'title' => $this->translate('flash.success.attached.title'),
            'message' => $this->translate('flash.success.attached', [$siteIdentifier, $targetSiteIdentifier]),
        ]);
    }

    /**
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function dashboardAction(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $siteIdentifier = (string)($queryParams['siteIdentifier'] ?? '');

        if ($siteIdentifier === '') {
            $this->logger->warning('Dashboard action called without siteIdentifier.');
            $this->addFlashMessage('flash.invalidInput', 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->indexUri());
        }

        $dateParams = $this->buildDateParams((int)($queryParams['days'] ?? 0));
        $pageUrl = (string)($queryParams['pageUrl'] ?? '');
        $pageUrlMatch = ($queryParams['pageUrlMatch'] ?? '') === 'contains' ? 'contains' : 'is';
        $dashboardPath = (string)($queryParams['dashboardPath'] ?? '');
        if (!in_array($dashboardPath, self::ALLOWED_DASHBOARD_PATHS, true)) {
            $dashboardPath = '';
        }

        return $this->renderIframeModule(
            request: $request,
            siteIdentifier: $siteIdentifier,
            urlResolver: function (Site $site) use ($dateParams, $pageUrl, $pageUrlMatch, $dashboardPath): ?string {
                $url = $this->analyticsStatusService->getDashboardUrl($site, !$this->isAnalyticsManager());
                if ($url === null) {
                    return null;
                }
                if ($dashboardPath !== '') {
                    $parsed = parse_url($url);
                    if ($parsed === false) {
                        return null;
                    }
                    $url = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
                    if (isset($parsed['port'])) {
                        $url .= ':' . $parsed['port'];
                    }
                    $url .= '/' . ltrim($dashboardPath, '/');
                    if (!empty($parsed['query'])) {
                        $url .= '?' . $parsed['query'];
                    }
                }
                $extra = $dateParams;
                if ($pageUrl !== '') {
                    // Without resetFilters, the dashboard keeps the page filter also for later visits.
                    $extra .= ($extra !== '' ? '&' : '') . 'mainDashboardPageUrl=' . rawurlencode($pageUrl)
                        . '&mainDashboardPageUrlMatch=' . $pageUrlMatch . '&allWidgets=true&resetFilters=true';
                }
                if ($extra !== '') {
                    $url .= (str_contains($url, '?') ? '&' : '?') . $extra;
                }
                return $url;
            },
            template: 'Dashboard',
            routeName: 'site_analytics.dashboard',
            actionLabelKey: 'button.dashboard',
            urlUnavailableKey: 'flash.dashboardUrlUnavailable',
            breadcrumbId: 'dashboard',
            breadcrumbIcon: 'actions-view',
            urlVar: 'dashboardUrl',
            extraTemplateVars: static function (Site $site, string $pn): array {
                return [
                    'site' => [
                        'identifier' => $site->getIdentifier(),
                        'title' => $site->getConfiguration()['websiteTitle'] ?? $site->getIdentifier(),
                        'pageName' => $pn,
                    ],
                ];
            },
        );
    }

    /**
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function managePlanAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAnalyticsManager()) {
            $this->addFlashMessage('flash.accessDenied', 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->indexUri());
        }

        $siteIdentifier = (string)($request->getQueryParams()['siteIdentifier'] ?? '');

        if ($siteIdentifier === '') {
            $this->logger->warning('Manage plan action called without siteIdentifier.');
            $this->addFlashMessage('flash.invalidInput', 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->indexUri());
        }

        return $this->renderIframeModule(
            request: $request,
            siteIdentifier: $siteIdentifier,
            urlResolver: fn (Site $site): ?string => $this->analyticsStatusService->getManagePlanUrl($site),
            template: 'ManagePlan',
            routeName: 'site_analytics.manage_plan',
            actionLabelKey: 'button.managePlan',
            urlUnavailableKey: 'flash.managePlanUrlUnavailable',
            breadcrumbId: 'manage-plan',
            breadcrumbIcon: 'actions-credit-card',
            urlVar: 'managePlanUrl',
        );
    }

    public function statusAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAnalyticsManager()) {
            return new JsonResponse($this->errorPayload('flash.accessDenied'), 403);
        }

        $body = $request->getParsedBody();
        $siteIdentifier = is_array($body) ? (string)($body['siteIdentifier'] ?? '') : '';

        if ($siteIdentifier === '') {
            $this->logger->warning('Status action called without siteIdentifier.');
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        $site = $this->findAccessibleSite($siteIdentifier);
        if (!$site instanceof Site) {
            return new JsonResponse($this->errorPayload('flash.siteNotFound'), 404);
        }

        $status = $this->analyticsStatusService->getStatus($site, forceRefresh: true);
        if ($status === null) {
            $this->logger->error('Status action: status fetch failed.', ['siteIdentifier' => $siteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.statusFetchFailed'), 500);
        }

        $this->analyticsStatusService->syncSiteSettingsFromStatus($site, $status);
        $this->apiKeyService->provisionIfNeeded($site, $status);
        $notAttachedAgain = $this->analyticsStatusService->attachAgainWithOtherWebsite($site);
        if ($notAttachedAgain !== []) {
            return new JsonResponse($this->errorPayload('flash.attachAgainFailed', [implode(', ', $notAttachedAgain)]), 500);
        }
        $notSynchronized = $this->analyticsStatusService->syncWhitelistedHosts($site);
        if ($notSynchronized !== []) {
            return new JsonResponse($this->errorPayload('flash.whitelistSyncFailed', [implode(', ', $notSynchronized)]), 500);
        }

        return new JsonResponse([
            'success' => true,
            'title' => $this->translate('notification.statusRefreshed.title'),
        ]);
    }

    /**
     * Stops an attached site from using the analytics of the active site.
     */
    public function detachAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAnalyticsManager()) {
            return new JsonResponse($this->errorPayload('flash.accessDenied'), 403);
        }

        $body = $request->getParsedBody();
        $siteIdentifier = is_array($body) ? (string)($body['siteIdentifier'] ?? '') : '';
        if ($siteIdentifier === '') {
            $this->logger->warning('Detach action called without siteIdentifier.');
            return new JsonResponse($this->errorPayload('flash.invalidInput'), 400);
        }

        // Access to the site is enough: detach removes only the domain of this site from the active site.
        $site = $this->findAccessibleSite($siteIdentifier);
        if (!$site instanceof Site) {
            return new JsonResponse($this->errorPayload('flash.siteNotFound'), 404);
        }
        if ($this->siteDataStorage->getString($site, 'attachedTo') === '') {
            $this->logger->warning('Detach rejected: the site is not attached.', ['siteIdentifier' => $siteIdentifier]);
            return new JsonResponse($this->errorPayload('flash.siteDetached'), 409);
        }

        try {
            $this->registrationService->detach($site);
        } catch (SiteNotAttachedException) {
            return new JsonResponse($this->errorPayload('flash.siteDetached'), 409);
        } catch (SiteProvisioningLockedException) {
            return new JsonResponse($this->errorPayload('flash.siteChangeInProgress'), 409);
        } catch (AnalyticsApiException $e) {
            return new JsonResponse($this->errorPayload('flash.detachFailed', [$e->getMessage()]), 500);
        }
        $this->analyticsStatusService->clearCache($site);

        return new JsonResponse([
            'success' => true,
            'title' => $this->translate('flash.success.detached.title'),
            'message' => $this->translate('flash.success.detached', [$siteIdentifier]),
        ]);
    }

    public function invalidateStatusCacheAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAnalyticsManager()) {
            return new JsonResponse($this->errorPayload('flash.accessDenied'), 403);
        }

        $siteIdentifier = (string)($request->getQueryParams()['siteIdentifier'] ?? '');

        if ($siteIdentifier === '') {
            return new JsonResponse(['success' => false], 400);
        }

        $site = $this->findAccessibleSite($siteIdentifier);
        if (!$site instanceof Site) {
            return new JsonResponse(['success' => false], 404);
        }

        $this->analyticsStatusService->clearCache($site);
        return new JsonResponse(['success' => true]);
    }

    /**
     * @param callable(Site): ?string $urlResolver
     * @param callable(Site, string): array<string, mixed>|null $extraTemplateVars
     * @throws RouteNotFoundException
     * @throws Exception
     */
    private function renderIframeModule(
        ServerRequestInterface $request,
        string $siteIdentifier,
        callable $urlResolver,
        string $template,
        string $routeName,
        string $actionLabelKey,
        string $urlUnavailableKey,
        string $breadcrumbId,
        string $breadcrumbIcon,
        string $urlVar,
        ?callable $extraTemplateVars = null,
    ): ResponseInterface {
        $indexUri = $this->indexUri();

        $site = $this->resolveSite($siteIdentifier);
        if (!$site instanceof Site) {
            return new RedirectResponse($indexUri);
        }

        // The dashboard and the plan of a site attached to an active site belong to the active site.
        $attachedTo = $this->siteDataStorage->getString($site, 'attachedTo');
        if ($attachedTo !== '') {
            if ($this->findAccessibleSite($attachedTo) instanceof Site) {
                $this->addFlashMessage('flash.siteAttached', '', ContextualFeedbackSeverity::INFO, [$siteIdentifier, $attachedTo]);
            } else {
                $this->addFlashMessage('flash.siteAttachedToHiddenSite', '', ContextualFeedbackSeverity::INFO, [$siteIdentifier]);
            }
            return new RedirectResponse($indexUri);
        }

        $pageName = $this->siteDataProvider->getRootPageTitle($site->getRootPageId());
        $siteLabel = $this->siteDataProvider->siteLabel($pageName, $site->getIdentifier());

        $url = $urlResolver($site);
        $iframeOrigin = $url !== null ? $this->buildIframeOrigin($url) : '';
        if ($url === null || $iframeOrigin === '') {
            $this->logger->error($template . ' action: URL unavailable or not https.', ['siteIdentifier' => $siteIdentifier]);
            $this->addFlashMessage($urlUnavailableKey, 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($indexUri);
        }

        $status = $this->analyticsStatusService->getStatus($site);
        if ($status !== null) {
            $this->analyticsStatusService->syncSiteSettingsFromStatus($site, $status);
            $this->apiKeyService->provisionIfNeeded($site, $status);
        }

        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $headline = $this->translate('backend.headline');
        $actionLabel = $this->translate($actionLabelKey);

        $this->moduleHelper->configureModuleTemplate(
            $moduleTemplate,
            $headline,
            $actionLabel . ': ' . $siteLabel,
            'tx-analytics-iframe-module',
            $routeName,
            ['siteIdentifier' => $siteIdentifier],
            $this->shortcutLabel($headline, $actionLabel, $siteLabel),
            $siteIdentifier,
            $routeName
        );
        $this->moduleHelper->addBreadcrumbSuffix($moduleTemplate, $breadcrumbId, $actionLabel . ': ' . $siteLabel, $breadcrumbIcon);

        $vars = array_merge(
            [
                $urlVar => $url,
                'iframeOrigin' => $iframeOrigin,
                'invalidateStatusCacheUri' => (string)$this->uriBuilder->buildUriFromRoute(
                    'site_analytics.invalidate_status_cache',
                    ['siteIdentifier' => $siteIdentifier]
                ),
            ],
            $extraTemplateVars !== null ? $extraTemplateVars($site, $pageName) : []
        );
        $moduleTemplate->assignMultiple($vars);

        return $moduleTemplate->renderResponse('Backend/' . $template);
    }

    private function buildDateParams(int $days): string
    {
        if ($days <= 0) {
            return '';
        }
        $now = new \DateTimeImmutable('today');
        $from = $now->modify('-' . ($days - 1) . ' days');
        return 'startDate=' . $from->format('Y-m-d') . '&endDate=' . $now->format('Y-m-d');
    }

    /**
     * Returns an empty string when the URL is not an absolute https URL.
     */
    private function buildIframeOrigin(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false || strtolower($parsed['scheme'] ?? '') !== 'https' || ($parsed['host'] ?? '') === '') {
            return '';
        }
        $origin = 'https://' . strtolower($parsed['host']);
        if (isset($parsed['port'])) {
            $origin .= ':' . $parsed['port'];
        }
        return $origin;
    }

    private function resolveSite(string $siteIdentifier): ?Site
    {
        return $this->findAccessibleSite($siteIdentifier, true);
    }

    private function findAccessibleSite(string $siteIdentifier, bool $addFlashMessage = false): ?Site
    {
        try {
            $site = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
        } catch (SiteNotFoundException) {
            $this->logger->error('Site not found.', ['siteIdentifier' => $siteIdentifier]);
            if ($addFlashMessage) {
                $this->addFlashMessage('flash.siteNotFound', 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            }
            return null;
        }

        if (!$this->pageAccessChecker->userCanAccessPage($site->getRootPageId())) {
            $this->logger->warning('Site access denied.', ['siteIdentifier' => $siteIdentifier]);
            if ($addFlashMessage) {
                $this->addFlashMessage('flash.siteNotFound', 'flash.error.title', ContextualFeedbackSeverity::ERROR);
            }
            return null;
        }

        return $site;
    }

    /**
     * @throws RouteNotFoundException
     */
    private function indexUri(): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute('site_analytics');
    }

    private function shortcutLabel(string $headline, string $actionLabel, string $siteLabel): string
    {
        return $headline . ' - ' . $actionLabel . ': ' . $siteLabel;
    }

    /**
     * @param list<array<string, mixed>> $sites
     * @return list<array{id: string, title: string, collapsed: bool, sites: list<array<string, mixed>>}>
     */
    private function groupSitesByAnalyticsStatus(array $sites): array
    {
        $activeSites = [];
        $inactiveSites = [];

        foreach ($sites as $site) {
            $status = is_array($site['status'] ?? null) ? $site['status'] : [];
            if (($status['status'] ?? '') === 'active') {
                $activeSites[] = $site;
                continue;
            }

            $inactiveSites[] = $site;
        }

        return [
            [
                'id' => 'active',
                'title' => $this->translate('label.activeSites'),
                'collapsed' => $this->isCollapsed('siteGroup.active', false),
                'sites' => $activeSites,
            ],
            [
                'id' => 'inactive',
                'title' => $this->translate('label.inactiveSites'),
                'collapsed' => $this->isCollapsed('siteGroup.inactive', true),
                'sites' => $inactiveSites,
            ],
        ];
    }

    private function addLegacySiteDataMessage(ModuleTemplate $moduleTemplate): void
    {
        $identifiers = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($this->pageAccessChecker->userCanAccessPage($site->getRootPageId())
                && $this->siteDataNamespaceMigration->isNecessary($site)
            ) {
                $identifiers[] = $site->getIdentifier();
            }
        }
        if ($identifiers !== []) {
            $moduleTemplate->addFlashMessage(
                $this->translate('flash.legacySiteData', [implode(', ', $identifiers)]),
                $this->translate('flash.legacySiteData.title'),
                ContextualFeedbackSeverity::WARNING,
                storeInSession: false,
            );
        }
    }

    /**
     * Moves each site attached to an active site into the "attachedSiteRows" of that site, so the
     * module shows it below the active site. A site whose active site is not in the list, for
     * example without access to it, keeps its own row and does not show the active site.
     *
     * @param list<array<string, mixed>> $sites
     * @return list<array<string, mixed>>
     */
    private function nestAttachedSites(array $sites): array
    {
        $positions = [];
        foreach ($sites as $index => $site) {
            $positions[(string)($site['identifier'] ?? '')] = $index;
            $sites[$index]['attachedSiteRows'] = [];
        }

        $nested = [];
        foreach ($sites as $index => $site) {
            $attachedTo = (string)($site['attachedTo'] ?? '');
            if ($attachedTo === '') {
                continue;
            }
            if (!isset($positions[$attachedTo])) {
                $sites[$index]['activeSiteHidden'] = true;
                continue;
            }
            if ($positions[$attachedTo] === $index) {
                continue;
            }
            $sites[$positions[$attachedTo]]['attachedSiteRows'][] = $site;
            $nested[$index] = true;
        }

        return array_values(array_diff_key($sites, $nested));
    }

    /**
     * Active sites with own analytics. A site attached to an active site cannot take other sites.
     *
     * @param list<array<string, mixed>> $sites
     * @return list<array<string, mixed>>
     */
    private function attachTargets(array $sites): array
    {
        return array_values(array_filter(
            $sites,
            static fn (array $site): bool => ($site['attachedTo'] ?? '') === ''
                && is_array($site['status'] ?? null)
                && ($site['status']['status'] ?? '') === 'active'
        ));
    }

    /** @param list<mixed> $arguments */
    private function addFlashMessage(
        string $messageKey,
        string $titleKey = '',
        ContextualFeedbackSeverity $severity = ContextualFeedbackSeverity::OK,
        array $arguments = []
    ): void {
        $message = new FlashMessage(
            $this->translate($messageKey, $arguments),
            $titleKey !== '' ? $this->translate($titleKey) : '',
            $severity,
            true,
        );
        $this->flashMessageService->getMessageQueueByIdentifier()->addMessage($message);
    }

    private function readLogoSvg(): string
    {
        $envLogoPath = getenv('TYPO3_ANALYTICS_LOGO_PATH');
        $configured = ($envLogoPath !== false && $envLogoPath !== '')
            ? $envLogoPath
            : (string)($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['logoPath'] ?? '');
        $path = $configured !== ''
            ? GeneralUtility::getFileAbsFileName($configured)
            : GeneralUtility::getFileAbsFileName('EXT:analytics/Resources/Public/Images/analytics-logo.svg');

        if ($path === '' || !is_file($path)) {
            return '';
        }
        $svg = (string)file_get_contents($path);
        // A custom, admin-configured logo is inlined via <f:format.raw>; sanitize it to
        // strip scripts/event handlers. The shipped default logo is trusted as-is.
        if ($configured !== '') {
            $svg = (new SvgSanitizer())->sanitizeContent($svg);
        }
        return $svg;
    }

    /**
     * Collapsed state the module JavaScript stores per backend user under tx_analytics.collapsed.
     */
    private function isCollapsed(string $key, bool $default): bool
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if (!$backendUser instanceof BackendUserAuthentication) {
            return $default;
        }
        $state = $backendUser->uc['tx_analytics']['collapsed'] ?? [];
        if (!is_array($state) || $state === []) {
            return $default;
        }
        try {
            $state = ArrayUtility::getValueByPath($state, $key, '.');
        } catch (MissingArrayPathException) {
            $state = null;
        }
        return $state === null ? $default : $state === '1';
    }

    private function isAnalyticsManager(): bool
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if ($backendUser === null) {
            return false;
        }
        return $backendUser->isAdmin() || (bool)$backendUser->check('custom_options', 'tx_analytics:manager');
    }

    /**
     * @param list<mixed> $arguments
     * @return array{success: false, title: string, message: string}
     */
    private function errorPayload(string $messageKey, array $arguments = []): array
    {
        return [
            'success' => false,
            'title' => $this->translate('flash.error.title'),
            'message' => $this->translate($messageKey, $arguments),
        ];
    }

    /** @param list<mixed> $args */
    private function translate(string $key, array $args = []): string
    {
        $lll = 'LLL:EXT:analytics/Resources/Private/Language/locallang.xlf:' . $key;
        $value = (string)($GLOBALS['LANG']->sL($lll) ?? '');
        if ($value === '') {
            return $key;
        }
        return $args !== [] ? vsprintf($value, $args) : $value;
    }
}
