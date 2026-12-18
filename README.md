# 🎵 gemini_sf — Documentation musicale par API Gemini

[![Symfony](https://img.shields.io/badge/Symfony-8.2-black?logo=symfony)](https://symfony.com)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.4-777bb4?logo=php)](https://php.net)
[![License](https://img.shields.io/badge/license-proprietary-red)](#)

Mini-application **Symfony 8** (`ezstudio/music-doc-gemini`) qui interroge l'**API Gemini**
avec *Google Search Grounding* pour documenter une chanson et produit une **fiche structurée**
(items `1`, `1a`, `1b`, `1c`, `2`, `3`, `4`, `5`, **`5a`**, **`5b`**, `6`, `7`, `8`, `9`) :
rendu HTML dans le navigateur + export **JSONL** pour exploitation en masse.

---

## ✨ Fonctionnalités

- 🔎 **Expertise musicologique** d'une chanson (crédits, durée, mesure, tempo, tonalité, **capo**, genre, voix, instruments) sourcée web en temps réel
- 🧩 **Fiche à items typés** avec références cliquables (grounding) par rubrique
- 💾 **Cache SHA-256** des réponses (rejouable sans réappel API) + `--no-cache` pour forcer
- 📊 **Suivi de consommation** (tokens, historique) dans l'onglet « Conso & Tokens »
- 🖥️ **Double interface** : page web (`/`) et CLI (`app:expertise-song`)
- 🔒 **Secrets hors dépôt** : `.env` / `.env.local` gitignorés, jamais commités

## 🚀 Démarrage rapide

```bash
# 1. Configuration (une seule fois) — clé AI Studio : https://aistudio.google.com/app/apikey
cp .env.example .env.local        # puis renseigner GEMINI_API_KEY="AIza..."

# 2. Interface web
php -S localhost:8000 -t public    # → http://localhost:8000/

# 3. Ou en ligne de commande
php bin/console app:expertise-song "La maladie d'amour" "Michel Sardou" "" --no-cache
```

> ⚠️ La clé API commence par `AIza…`. Ne jamais la coller dans un chat ni la committer.

## 🏗️ Architecture

```
public/index.php              front controller
config/
  routes.yaml                 routes (attributs PHP)
  services.yaml               wiring : clé API, modèle, prompt, fichier JSONL
  prompts/prompt-*.txt        instruction système versionnée (horodatée)
  packages/, bundles.php      configuration Symfony standard
src/
  Controller/ExpertiseController.php   page unique : formulaire + fiche + onglet conso
  Command/AnalyzeSongCommand.php       CLI app:expertise-song → append JSONL
  Service/
    ProfileExpertiseEngine.php          cœur : appel generateContent, parsing, grounding, cache
    PromptLoader.php                 charge le prompt sans fallback silencieux
    StatsTracker.php                 stats tokens / historique (var/)
templates/expertise/index.html.twig    rendu de la fiche (table des rubriques)
public/assets/                         CSS + JS d'UI uniquement (zéro calcul métier en JS)
var/                                   cache SHA-256, stats, export JSONL (gitignoré sauf .gitkeep)
```

```mermaid
flowchart LR
    A[Formulaire web / CLI] --> B[ProfileExpertiseEngine::analyze]
    B --> C{Cache SHA-256 ?}
    C -- oui --> E[Fiche]
    C -- non --> D[API Gemini + Search Grounding]
    D --> E
    E --> F[Rendu Twig HTML]
    E --> G[Append var/export/fiche_chanson.jsonl]
    E --> H[StatsTracker : tokens]
```

## 📋 Les items de la fiche

| Clé | Rubrique | Format `valeur` |
|-----|----------|-----------------|
| `1` | Enregistrement | `{title, artist, recording_version}` |
| `1a` / `1b` / `1c` | Parolier / Compositeur / Arrangeur | liste de noms |
| `2` | Durée | nombre (secondes) |
| `3` | Mesure | `{numerator, denominator}` |
| `4` | Tempo | `{bpm, unit}` |
| `5` | Tonalité écrite | `{tonic, mode}` |
| **`5a`** | **Capo (capodastre + case)** | **chaîne** — ex. `"capo 3"`, `"aucun"` |
| **`5b`** | **Accordage (tuning)** | **chaîne** — ex. `"standard (EADGBE)"`, `"Drop D"`, `"DADGAD"` |
| `6` | Genre | liste |
| `7` | Voix principale | chaîne |
| `8` / `9` | Autres voix / Instruments | listes |

L'ordre canonique est `CLES_ORDRE` et les libellés d'affichage `RUBRIQUES`
dans `src/Service/ProfileExpertiseEngine.php` (la table Twig itère sur `RUBRIQUES`).

### 🎸 Item 5a — Capo

Défini dans le contrat déclaratif `contracts/PROFILE_ITEMS.json` (clé `"5a"`), injecté dans le prompt `contracts/engines/gemini.v1.txt` via les tokens `{{ITEMS_KEYS}}` / `{{ITEMS_DEFS}}` :
le modèle cherche les mentions de capo/capodastre sur grilles et partitions,
renvoie la case (`"capo 3"`, `"aucun"`…) et précise dans `detail` si la case est
**attestée** ou **déduite** par transposition (formes d'accords ouvertes + capo).

*Exemple validé en conditions réelles* — « La maladie d'amour » (Michel Sardou) :
`5` = Mi bémol majeur, `5a` = « Capo 3e case (formes de Do majeur) » → Do + 3 demi-tons = Mi bémol ✔

### 🎸 Item 5b — Accordage (tuning)

Clé `"5b"` dans le prompt : accordage usuel du morceau (`"standard (EADGBE)"`, `"Drop D"`, `"Open G"`, `"DADGAD"`…), `"standard (EADGBE)"` par défaut si rien n'est attesté. **Règle de cohérence** : le capo (`5a`) s'interprète dans l'accordage donné par `5b`, jamais en standard implicite.

## ⚙️ Configuration 100 % déclarative (versionnée dans git)

| Fichier | Rôle |
|---|---|
| `contracts/engines/gemini.v1.txt` | prompt système éditable ; tokens `{{ITEMS_KEYS}}`, `{{ITEMS_DEFS}}`, `{{SOURCES_HINT}}` remplacés à chaque chargement |
| `contracts/PROFILE_ITEMS.json` | contrat des items (ordre, libellés, types, `enabled`, `llm`, `description`) + **whitelist/blacklist d'items** |
| `contracts/PROFILE_SOURCES.json` | **whitelist/blacklist de domaines sources** (match `exact`/`subdomains`, blacklist `exclude`/`penalize`) — filtre les références (grounding + URLs du LLM) et alimente le hint du prompt |

Le cache des réponses est keyé par le **hash du prompt généré** : modifier `items.json`/`sources.json` change le prompt, donc invalide automatiquement le cache. Historique complet via git.

## ⚙️ Configuration

| Variable | Rôle | Où |
|----------|------|-----|
| `GEMINI_API_KEY` | clé AI Studio (`AIza…`) | `.env.local` (jamais commité) |
| `GEMINI_DEFAULT_MODEL` | modèle par défaut | `.env` |
| `APP_SECRET` | secret Symfony | `.env` |

`.env.example` (tracké) sert de modèle ; `.env` et `.env.local` sont dans `.gitignore`.

## 💾 Cache & export

- **Cache** : hash SHA-256 de `(titre, interprète, durée, modèle, hash du prompt)` sous `var/` ; `--no-cache` / `nocache=1` pour forcer un appel réel.
- **Export** : chaque analyse ajoute une ligne JSONL dans `var/export/fiche_chanson.jsonl` (titre, modèle, usage tokens, items, sources).
- **Conso** : onglet « Conso & Tokens » alimenté par `StatsTracker`.

## 🔐 Sécurité

- Aucun secret dans le dépôt ni dans les logs applicatifs.
- Clé exposée = clé à révoquer immédiatement (AI Studio).

## 🤝 Contribution

- Branche `master` ; ne **jamais** committer `.env` / `.env.local`.
- Format de commit :

```bash
git commit -m "<message>

Generated by Mistral Vibe.
Co-Authored-By: Mistral Vibe <vibe@mistral.ai>"
```
