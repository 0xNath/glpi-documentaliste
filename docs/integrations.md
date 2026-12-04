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

## Intégrations locales fail-open avec la Suite GLPI

`glpi-documentaliste` est conçu pour s'intégrer en mode **fail-open** (aucune dépendance obligatoire, aucune sortie réseau, aucun jeton) avec les autres composants de **`glpi-suite`** déployés sur la même instance GLPI :

| Plugin / Composant | Version Suite | Mode d'intégration (fail-open) |
|---|---|---|
| **`glpi-hive`** | `v0.3.0` | Consomme directement les classes PHP locales de `glpi-documentaliste` (`SensitiveContentDetector::redact()`, `Description::getForDocument()`) sans aucun appel réseau ni jeton ; enrichit le contexte local sans jamais exposer de secret brut. |
| **`glpi-warroom`** | `v0.2.0` | Les tickets et suivis liés aux incidents majeurs / war rooms bénéficient automatiquement du garde-fou synchrone `SecretGuard` et des descriptions synthétiques des pièces jointes (dégradation transparente si l'un des deux plugins est absent). |
| **`glpi-chatbridge`** | `v0.2.0` | `SecretGuard` bloque ou caviarde en amont les secrets et données RGPD sur les tickets/suivis avant tout relais vers la messagerie externe ; les deux plugins restent totalement indépendants (fail-open). |
| **`glpi-csat-pulse`** | `v0.2.0` | Complète le cycle de vie des tickets résolus en empêchant l'exposition de PII ou d'identifiants dans les tickets, solutions et pièces jointes, sans couplage fort. |
| **`glpi-siem-bridge`** | `v0.2.0` | Les équipes DPO/RSSI peuvent corréler la télémétrie d'audit GLPI avec les compteurs agrégés sans donnée brute du tableau de bord conformité (`ComplianceEvent` / export CSV neutralisé contre l'injection de formules). |
| **`glpi-realtime`** | `v0.10.0` | Les mises à jour temps réel des tickets restent protégées par les hooks synchrones `pre_item_add` / `pre_item_update` de `SecretGuard`, tandis que l'OCR et l'extraction lourde s'exécutent de façon asynchrone via `Description::cronAnalyze` sans ralentir la diffusion temps réel. |
| **`glpi-suite`** | Meta-suite | Déployable de façon autonome ou au sein du bundle complet `glpi-suite` : `glpi-documentaliste` n'impose aucune dépendance dure et préserve intégralement sa garantie zéro sortie réseau. |
