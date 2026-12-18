<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\ProfileExpertiseEngine;
use App\Service\ProfileItemsContract;
use App\Service\PlatformCatalogReader;
use App\Service\PromptLoader;
use App\Service\StatsTracker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

final class ProfileController extends AbstractController
{
    #[Route('/', name: 'app_expertise', methods: ['GET'])]
    public function index(
        Request $request,
        ProfileExpertiseEngine $expert,
        PromptLoader $promptLoader,
        StatsTracker $statsTracker,
        PlatformCatalogReader $catalog,
        #[Autowire('%app.items_file%')]
        string $itemsFile,
    ): Response {
        $activeTab     = $request->query->getString('tab', 'expertise') === 'conso' ? 'conso' : 'expertise';
        $titre         = trim($request->query->getString('titre'));
        $interprete    = trim($request->query->getString('interprete'));
        $duree         = trim($request->query->getString('duree'));
        $selectedModel = trim($request->query->getString('model', $expert->getDefaultModel()));
        $bypassCache   = $request->query->getBoolean('nocache');
        $format        = trim($request->query->getString('format', 'html'));
        $lancer        = $request->query->has('go') || ($titre !== '' && $interprete !== '');

        if ($request->query->getBoolean('reset_stats')) {
            $statsTracker->reset();
            return $this->redirectToRoute('app_expertise', [
                'tab'        => 'conso',
                'titre'      => $titre,
                'interprete' => $interprete,
                'duree'      => $duree,
                'model'      => $selectedModel,
            ]);
        }

        $importNotice = null;
        if ($request->query->getBoolean('import_cache')) {
            $imp = $statsTracker->importExistingCache();
            $importNotice = $imp['imported_count'] > 0
                ? sprintf('%d élément(s) importé(s) depuis le cache local (0 token enregistré pour ces entrées historiques).', $imp['imported_count'])
                : 'Aucune nouvelle entrée à importer depuis le cache local.';
        }

        $modelsDisponibles = $expert->listAvailableModels();
        if ($selectedModel === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $selectedModel)) {
            $selectedModel = $expert->getDefaultModel();
        }

        $bundle            = null;
        $jsonlLine         = null;
        $erreur            = null;
        $systemInstruction = '';
        $catalogMatches    = [];
        $catalogSong       = null;
        $catalogAll        = $catalog->listAll();

        // Ancre catalogue plateforme (LECTURE SEULE) : sha -> titre/artiste/empreinte
        $sha = trim($request->query->getString('sha'));
        if ($sha !== '') {
            $catalogSong = $catalog->findBySha($sha);
            if ($catalogSong !== null) {
                $titre = $catalogSong['title'];
                $interprete = $catalogSong['artist'];
            }
        } elseif ($titre !== '' && $interprete !== '') {
            $catalogMatches = $catalog->search($titre, $interprete);
        }

        try {
            $systemInstruction = $promptLoader->load();
            if ($lancer && $activeTab === 'expertise') {
                if ($titre === '' || $interprete === '') {
                    $erreur = 'Les champs Titre et Interprète sont obligatoires.';
                } else {
                    $audioSha = $catalogSong['audio_sha256'] ?? null;
                    $audioFp  = $catalogSong['audio_fingerprint'] ?? null;
                    $bundle    = $expert->expertiser($titre, $interprete, $duree, $selectedModel, $bypassCache, $audioSha, $audioFp);
                    $jsonlLine = $expert->formatJsonl($titre, $interprete, $duree, $bundle);
                }
            }
        } catch (Throwable $e) {
            $erreur = $e->getMessage();
        }

        $stats = ($bundle !== null)
            ? $statsTracker->record($bundle['model'], $titre, $interprete, $bundle['from_cache'], $bundle['usage'], $bundle['cached_at'])
            : $statsTracker->load();

        if ($format === 'jsonl' && $jsonlLine !== null) {
            return new Response(
                $jsonlLine . "\n",
                Response::HTTP_OK,
                ['Content-Type' => 'application/x-ndjson; charset=UTF-8']
            );
        }

        $payloadPreview = json_encode([
            'systemInstruction' => $systemInstruction,
            'contents'          => [
                'titre'      => $titre,
                'interprete' => $interprete,
                'duree'      => $duree !== '' ? $duree : 'Non fournie',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->render('profile/index.html.twig', [
            'activeTab'         => $activeTab,
            'titre'             => $titre,
            'interprete'        => $interprete,
            'duree'             => $duree,
            'selectedModel'     => $selectedModel,
            'bypassCache'       => $bypassCache,
            'modelsDisponibles' => $modelsDisponibles,
            'stats'             => $stats,
            'systemInstruction' => $systemInstruction,
            'promptBasename'    => $promptLoader->getPromptBasename(),
            'payloadPreview'    => (string) $payloadPreview,
            'rubriques'         => ProfileItemsContract::rubriques($itemsFile),
            'bundle'            => $bundle,
            'catalogMatches'    => $catalogMatches,
            'catalogSong'       => $catalogSong,
            'catalogAll'        => $catalogAll,
            'catalogEnabled'    => $catalog->isEnabled(),
            'jsonlLine'         => $jsonlLine,
            'erreur'            => $erreur,
            'importNotice'      => $importNotice,
        ]);
    }
}
