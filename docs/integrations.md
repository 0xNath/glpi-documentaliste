# Prérequis et intégrations

## Confidentialité : aucun jeton externe, aucune sortie réseau

`glpi-documentaliste` fonctionne **entièrement en local** sur le serveur GLPI :

- **Aucun jeton d'API externe** n'est requis.
- **Aucun accès réseau sortant** n'est utilisé (ni HTTP, ni SMTP direct, ni télémétrie) : cette garantie est vérifiée automatiquement par [`NoNetworkEgressTest.php`](../plugins/documentaliste/tests/Unit/NoNetworkEgressTest.php).
- Toutes les détections de secrets et données RGPD/PII (`SensitiveContentDetector`) et l'extraction de documents/courriels `.eml` s'exécutent en PHP pur ou via le binaire local `tesseract`.

## OCR local : Tesseract 5

L'OCR des images (captures d'écran, scans) repose sur **Tesseract 5** (CPU uniquement, 1 thread par exécution, délai max 60 s). Sans lui, le plugin fonctionne normalement mais seules les dimensions des images sont extraites.

### Installation selon la distribution

| Distribution | Commande |
|---|---|
| Debian / Ubuntu | `apt install tesseract-ocr tesseract-ocr-fra tesseract-ocr-eng` |
| RHEL / AlmaLinux / Rocky | `dnf install tesseract tesseract-langpack-fra tesseract-langpack-eng` |
| Arch Linux | `pacman -S tesseract tesseract-data-fra tesseract-data-eng` |

### Vérification des langues installées

```bash
tesseract --version
tesseract --list-langs
```

Les langues détectées (hors modèle d'orientation `osd`) apparaissent automatiquement dans **Configuration > Générale > Documentaliste** pour sélection par l'administrateur GLPI.

## Clé de chiffrement GLPI (`GLPIKey` / `glpicrypt.key`)

Lorsque le workflow de demande d'exception RGPD/secrets (`ApprovalRequest`) est utilisé sur un ticket :

- La charge utile en attente d'approbation est stockée **chiffrée** dans `glpi_plugin_documentaliste_approvals.encrypted_payload` via `GLPIKey::encrypt()`.
- Elle est **effacée immédiatement** (`NULL`) dès qu'un administrateur approuve ou rejette la demande.
- **Sauvegarde** : assurez-vous que la clé `config/glpicrypt.key` de votre instance GLPI est sauvegardée avec la base de données (conformément aux bonnes pratiques GLPI) afin de pouvoir déchiffrer les demandes en attente après une restauration.

## Intégration locale avec `glpi-hive`

Lorsque `glpi-hive` est installé sur la même instance GLPI :

- `glpi-hive` consomme directement les classes PHP locales de `glpi-documentaliste` (`SensitiveContentDetector::redact()`, `Description::getForDocument()`), **sans aucun appel réseau ni jeton**.
- Les descriptions synthétiques et catégories sensibles produites par `glpi-documentaliste` enrichissent le contexte local sans jamais exposer de secret brut.
