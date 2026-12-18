<?php

declare(strict_types=1);

namespace App\Service;

use PDO;
use Throwable;

/**
 * Lecteur READ-ONLY du catalogue de la plateforme EZStudio (noyau lab).
 * Aucune écriture : connexion SQLite en mode=ro + PRAGMA query_only=ON.
 * Sert à récupérer titre / interprète / audio_sha256 / audio_fingerprint
 * pour ancrer l'expertise gemini_sf sur l'enregistrement exact du catalogue.
 */
final class PlatformCatalogReader
{
    private ?PDO $pdo = null;

    public function __construct(
        private string $dbPath,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->dbPath !== '' && is_file($this->dbPath);
    }

    /**
     * @return list<array{id:int, title:string, artist:string, audio_sha256:string, audio_fingerprint:?string}>
     */
    public function search(string $titre, string $interprete): array
    {
        if (!$this->isEnabled() || trim($titre) === '') {
            return [];
        }
        try {
            $st = $this->pdo()->prepare(
                "SELECT id, title, artist, audio_sha256, audio_fingerprint FROM songs
                 WHERE lower(title) LIKE :t AND lower(artist) LIKE :a
                 ORDER BY id DESC LIMIT 20"
            );
            $st->execute([
                ':t' => '%' . mb_strtolower(trim($titre)) . '%',
                ':a' => '%' . mb_strtolower(trim($interprete)) . '%',
            ]);
            return $this->hydrate($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /** Catalogue complet (version réduite pour la select box), ordre alphabétique. */
    public function listAll(int $limit = 500): array
    {
        if (!$this->isEnabled()) {
            return [];
        }
        try {
            $st = $this->pdo()->query('SELECT id, title, artist, audio_sha256, audio_fingerprint FROM songs ORDER BY lower(title), lower(artist) LIMIT ' . $limit);
            return $this->hydrate($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    private function hydrate(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'title' => (string) $r['title'],
                'artist' => (string) $r['artist'],
                'audio_sha256' => (string) $r['audio_sha256'],
                'audio_fingerprint' => $r['audio_fingerprint'] !== null ? (string) $r['audio_fingerprint'] : null,
            ];
        }
        return $out;
    }

    /** @return array{id:int, title:string, artist:string, audio_sha256:string, audio_fingerprint:?string}|null */
    public function findBySha(string $sha): ?array
    {
        if (!$this->isEnabled() || $sha === '') {
            return null;
        }
        try {
            $st = $this->pdo()->prepare('SELECT id, title, artist, audio_sha256, audio_fingerprint FROM songs WHERE audio_sha256 = :s ORDER BY id DESC LIMIT 1');
            $st->execute([':s' => $sha]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            $out = is_array($r) ? $this->hydrate([$r]) : [];
            return $out[0] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $pdo = new PDO('sqlite:file:' . $this->dbPath . '?mode=ro', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA query_only = ON');
            $this->pdo = $pdo;
        }
        return $this->pdo;
    }
}
