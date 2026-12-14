<?php

declare(strict_types=1);

namespace T3G\Analytics\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use T3G\Analytics\Service\AnalyticsStatusServiceInterface;
use T3G\Analytics\Service\SiteDataStorageInterface;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Does the whitelist part of the status refresh for each active site, for example after a deployment
 * that changed the domains of a site. The command only adds domains: the base variants can depend on
 * the application context, and the context on the command line can differ from the context of the web server.
 */
#[AsCommand(name: 'analytics:whitelist:sync', description: 'Add the missing domains of the active sites and of their attached sites to the whitelisted domains.')]
final class SyncWhitelistedHostsCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly SiteDataStorageInterface $siteDataStorage,
        private readonly AnalyticsStatusServiceInterface $analyticsStatusService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('site', InputArgument::OPTIONAL, 'Identifier of an active site. Without it, the command updates all active sites.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $siteIdentifier = $input->getArgument('site');

        if (is_string($siteIdentifier) && $siteIdentifier !== '') {
            try {
                $site = $this->siteFinder->getSiteByIdentifier($siteIdentifier);
            } catch (SiteNotFoundException) {
                $io->error(sprintf('The site "%s" does not exist.', $siteIdentifier));
                return Command::INVALID;
            }
            if (!$this->isActiveSite($site)) {
                $io->error(sprintf('The site "%s" is not an active site. Give the identifier of a registered site that is not attached.', $siteIdentifier));
                return Command::INVALID;
            }
            $sites = [$site];
        } else {
            $sites = array_values(array_filter($this->siteFinder->getAllSites(), $this->isActiveSite(...)));
        }

        $failed = [];
        foreach ($sites as $site) {
            $failed = [
                ...$failed,
                ...$this->analyticsStatusService->attachAgainWithOtherWebsite($site),
                ...$this->analyticsStatusService->syncWhitelistedHosts($site, removeObsoleteHosts: false),
            ];
        }

        if ($failed !== []) {
            $io->error(sprintf('The command could not update the whitelisted domains of these sites: %s. Details are in the TYPO3 log.', implode(', ', array_unique($failed))));
            return Command::FAILURE;
        }
        $io->success(sprintf('The command added the missing domains of %d active sites and their attached sites to the whitelisted domains.', count($sites)));
        return Command::SUCCESS;
    }

    private function isActiveSite(Site $site): bool
    {
        return $this->siteDataStorage->getString($site, 'websiteId') !== ''
            && $this->siteDataStorage->getString($site, 'attachedTo') === '';
    }
}
