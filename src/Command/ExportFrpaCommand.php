<?php

namespace App\Command;

use App\Service\Frpa\ExportFrpaService;
use App\Service\Frpa\FrpaFtpUploader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ExportFrpaCommand extends Command
{
    protected static $defaultName = 'app:export-frpa';

    private const REMOTE_NAME = 'soluval-stock.csv';

    public function __construct(
        private ExportFrpaService $exportService,
        private FrpaFtpUploader $uploader,
        private string $projectDir,
    ) {
        parent::__construct(self::$defaultName);
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Génère le stock FRPA (CSV 12 colonnes) et le dépose à la racine de leur FTP.')
            ->addOption('no-upload', null, InputOption::VALUE_NONE, 'Génère le fichier sans l\'envoyer.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('memory_limit', '-1');

        $dir = $this->projectDir . '/var/frpa';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $output->writeln('<error>Création de ' . $dir . ' impossible.</error>');
            return Command::FAILURE;
        }
        $file = $dir . '/' . self::REMOTE_NAME;

        try {
            $result = $this->exportService->export($file);
            $output->writeln(sprintf('<info>%d pièces écrites dans %s</info>', $result['written'], $file));
            foreach ($result['skipped'] as $reason => $count) {
                $output->writeln(sprintf('  ignorées (%s) : %d', $reason, $count));
            }

            // Import FRPA en annule-et-remplace : un fichier vide viderait tout le stock.
            if ($result['written'] === 0) {
                $output->writeln('<error>Aucune pièce exportable, dépôt annulé.</error>');
                return Command::FAILURE;
            }

            if ($input->getOption('no-upload')) {
                return Command::SUCCESS;
            }

            $this->uploader->upload($file, self::REMOTE_NAME);
            $output->writeln('<info>Déposé : ' . self::REMOTE_NAME . '</info>');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>Erreur export FRPA : ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }
}
