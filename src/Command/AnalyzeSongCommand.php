<?php
declare(strict_types=1);

namespace App\Command;

use App\Service\ProfileExpertiseEngine;
use App\Service\PlatformCatalogReader;
use App\Service\StatsTracker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

#[AsCommand(
    name: 'app:analyze-song',
    description: 'Documente une chanson via l’API Gemini et ajoute la ligne JSONL dans var/export/fiche_chanson.jsonl',
)]
final class AnalyzeSongCommand extends Command
{
    public function __construct(
        private readonly ProfileExpertiseEngine $expert,
        private readonly StatsTracker $statsTracker,
        private readonly PlatformCatalogReader $catalog,
        #[Autowire('%app.jsonl_file%')]
        private readonly string $jsonlFile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('titre', InputArgument::OPTIONAL, 'Titre de la chanson', 'Sur la route de Memphis')
            ->addArgument('interprete', InputArgument::OPTIONAL, 'Interprète principal', 'Eddy Mitchell')
            ->addArgument('duree', InputArgument::OPTIONAL, 'Durée optionnelle (ex. 02:52)', '')
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED, 'Modèle Gemini à utiliser')
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Ignorer le cache local')
            ->addOption('sha', null, InputOption::VALUE_REQUIRED, 'audio_sha256 du catalogue plateforme (ancre lecture seule)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io         = new SymfonyStyle($input, $output);
        $titre      = (string) $input->getArgument('titre');
        $interprete = (string) $input->getArgument('interprete');
        $duree      = (string) $input->getArgument('duree');
        $model      = $input->getOption('model') ? (string) $input->getOption('model') : $this->expert->getDefaultModel();
        $noCache    = (bool) $input->getOption('no-cache');
        $sha        = trim((string) $input->getOption('sha'));
        $audioSha   = null;
        $audioFp    = null;
        if ($sha !== '') {
            $song = $this->catalog->findBySha($sha);
            if ($song !== null) {
                $titre = $song['title'];
                $interprete = $song['artist'];
                $audioSha = $song['audio_sha256'];
                $audioFp = $song['audio_fingerprint'];
            }
        } elseif ($this->catalog->isEnabled()) {
            $matches = $this->catalog->search($titre, $interprete);
            if (count($matches) === 1) {
                $audioSha = $matches[0]['audio_sha256'];
                $audioFp = $matches[0]['audio_fingerprint'];
            }
        }

        try {
            $bundle    = $this->expert->expertiser($titre, $interprete, $duree, $model, $noCache, $audioSha, $audioFp);
            $this->statsTracker->record($bundle['model'], $titre, $interprete, $bundle['from_cache'], $bundle['usage'], $bundle['cached_at']);
            $jsonlLine = $this->expert->formatJsonl($titre, $interprete, $duree, $bundle);

            $exportDir = dirname($this->jsonlFile);
            if (!is_dir($exportDir)) {
                mkdir($exportDir, 0775, true);
            }
            file_put_contents($this->jsonlFile, $jsonlLine . PHP_EOL, FILE_APPEND);

            $output->writeln($jsonlLine);
            $io->success('Ligne JSONL ajoutée dans : ' . $this->jsonlFile);

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }
    }
}
