# Documentaliste

[![CI](https://github.com/0xNath/glpi-documentaliste/actions/workflows/ci.yml/badge.svg)](https://github.com/0xNath/glpi-documentaliste/actions/workflows/ci.yml)
[![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-2f6feb)](plugins/documentaliste/documentaliste.xml)
[![PHP >= 8.2](https://img.shields.io/badge/PHP-%E2%89%A58.2-777bb4)](plugins/documentaliste/composer.json)
[![Local-only / No egress](https://img.shields.io/badge/privacy-local--only%20%2F%20no--egress-2da44e)](plugins/documentaliste/tests/Unit/NoNetworkEgressTest.php)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](plugins/documentaliste/LICENSE)

Plugin GLPI 11 et 12 qui décrit automatiquement les pièces jointes (images, Word, Excel, PowerPoint, OpenDocument,
texte, avec OCR local des images) et stocke une **description synthétique, des mots-clés et les catégories de contenu sensible détectées**
pour la recherche, les notifications et d'autres plugins.

**Aucune donnée ne quitte le serveur** : tous les traitements sont locaux (PHP et Tesseract), ce qui est garanti par un test automatique.

Prérequis sur un serveur de production : `apt install tesseract-ocr tesseract-ocr-fra tesseract-ocr-eng` (optionnel : sans lui, les images ne sont pas lues).

## Captures d'écran (GLPI 12)

| Configuration OCR & détection locale | Description automatique d'un document (Tesseract OCR) |
|---|---|
| ![Configuration Documentaliste dans GLPI 12](docs/img/config.png) | ![Onglet Description de document avec OCR local et détection de mot de passe](docs/img/document-description.png) |

| Blocage temps réel sur ticket (RGPD / secrets) | Tableau de bord conformité DPO / RSSI |
|---|---|
| ![Blocage synchrone sur création de ticket avec mot de passe et IBAN](docs/img/secret-guard-block.png) | ![Tableau de bord conformité DPO / RSSI avec export CSV sans donnée brute](docs/img/dpo-compliance-dashboard.png) |

## Démarrage rapide

Prérequis : Podman + podman-compose (ou Docker : ajouter `COMPOSE_BIN="docker compose"` aux commandes `make`).

```bash
git clone --depth 1 --branch 12.0.2  https://github.com/glpi-project/glpi.git glpi-src     # références en lecture seule
git clone --depth 1 --branch 11.0.13 https://github.com/glpi-project/glpi.git glpi-src-11
make build GLPI=12 && make build GLPI=11       # images officielles + Tesseract
make up && make plugin-install                 # GLPI 12 sur http://localhost:8090 (glpi / glpi)
make up GLPI=11 && make plugin-install GLPI=11 # GLPI 11 sur http://localhost:8091
make cron                                      # lance l'analyse des documents en attente

make qa-setup GLPI=12 && make qa-setup GLPI=11 # une seule fois : environnements de test identiques à la CI officielle
make check-all                                 # lint, style, rector, en-têtes, phpstan max, phpunit, sur les 2 versions
```

`make help` liste toutes les commandes.

## Documentation

- [docs/architecture.md](docs/architecture.md) : flux, composants, table, API pour les autres plugins
- [docs/integrations.md](docs/integrations.md) : prérequis (Tesseract OCR, `glpicrypt.key`), garantie zéro sortie réseau et intégrations fail-open avec la Suite GLPI
- [plugins/documentaliste/CHANGELOG.md](plugins/documentaliste/CHANGELOG.md) : journal des changements (`v0.1.0`)
- [docs/roadmap.md](docs/roadmap.md) : jalons suivants (configuration, PDF/OCR, IA, notifications, blocage)
- [CLAUDE.md](CLAUDE.md) : conventions du projet (également lues par Claude Code)
