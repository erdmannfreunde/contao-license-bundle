<?php

declare(strict_types=1);

namespace ErdmannFreunde\ContaoLicenseBundle\Command;

use ErdmannFreunde\ContaoLicenseBundle\License\LicenseManager;
use ErdmannFreunde\ContaoLicenseBundle\License\ProductRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'erdmannfreunde:license:set', description: 'Hinterlegt einen Lizenzschlüssel und prüft ihn.')]
final class LicenseSetCommand extends Command
{
    public function __construct(
        private readonly ProductRegistry $registry,
        private readonly LicenseManager $manager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('product', InputArgument::REQUIRED, 'Produktschlüssel, z. B. "mail-automation"')
            ->addArgument('key', InputArgument::REQUIRED, 'Lizenzschlüssel')
            ->addOption('domain', null, InputOption::VALUE_REQUIRED, 'Domain der Installation, für die geprüft wird')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $productKey = (string) $input->getArgument('product');
        $domain = (string) $input->getOption('domain');

        if (!$this->registry->has($productKey)) {
            $io->error(sprintf('Unbekanntes Produkt "%s". Verfügbar: %s', $productKey, implode(', ', array_keys($this->registry->all()))));

            return Command::FAILURE;
        }

        if ('' === $domain) {
            $io->error('Bitte die Domain der Installation angeben, z. B. --domain=example.org. Auf der Konsole ist sie nicht bekannt.');

            return Command::FAILURE;
        }

        $this->manager->setKey($productKey, (string) $input->getArgument('key'));
        $status = $this->manager->refresh($productKey, $domain);

        $text = sprintf('Lizenzstatus für %s: %s', $domain, $status->state).($status->message ? ' – '.$status->message : '');

        if (!$status->isValid()) {
            $io->error($text);

            return Command::FAILURE;
        }

        $io->success($text);

        return Command::SUCCESS;
    }
}
