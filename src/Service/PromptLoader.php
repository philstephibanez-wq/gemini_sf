<?php
declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Charge l'instruction système externe sans fallback silencieux.
 */
final readonly class PromptLoader
{
    public function __construct(
        private string $promptFile,
    ) {
    }

    public function getPromptPath(): string
    {
        return $this->promptFile;
    }

    public function getPromptBasename(): string
    {
        return basename($this->promptFile);
    }

    /**
     * @throws RuntimeException Si le fichier est introuvable, illisible ou vide.
     */
    public function load(): string
    {
        if (!is_file($this->promptFile) || !is_readable($this->promptFile)) {
            throw new RuntimeException('Fichier de prompt introuvable ou illisible : ' . $this->promptFile);
        }

        $raw = file_get_contents($this->promptFile);
        if ($raw === false) {
            throw new RuntimeException('Échec de lecture du fichier de prompt : ' . $this->promptFile);
        }

        $content = trim($raw);
        if ($content === '') {
            throw new RuntimeException('Le fichier de prompt est vide : ' . $this->promptFile);
        }

        return $content;
    }
}
