# Feuille de route

## ✅ Jalon 1 : socle (fait)

- Table, file d'attente sur les hooks `Document`, nettoyage à la purge
- Action automatique `analyze` (traitement par lots, dédoublonnage par sha1sum, 3 tentatives)
- Extraction locale : texte, docx/pptx/odt/odp, xlsx/xls/ods, métadonnées d'image
- `LocalDescriber` + `SensitiveContentDetector`
- Onglet « Description du document », options de recherche sur Document, hook `documentaliste_document_described`
- Environnement Podman (runtime + QA identique à la CI officielle), `make check` vert

## ✅ Jalon 1 bis : compatibilité, OCR, confidentialité (fait)

- Compatibilité **GLPI 11.0.x et 12.0.x**, `make check-all` vert sur les deux versions
- OCR local des images avec **Tesseract 5** (captures d'écran, photos de documents) : mots-clés et détection de secrets sur le texte reconnu
- Garde-fou `NoNetworkEgressTest` : aucune donnée ne sort du serveur

## ✅ Jalon 2 : configuration et rattrapage (fait)

- Page de configuration (`Hooks::CONFIG_PAGE` + onglet dans Configuration > Générale) : describer actif, taille maximale, entités exclues, types MIME exclus
- Langues OCR configurables (`tesseract --list-langs`)
- Commande console `plugins:documentaliste:queue-all` pour analyser les documents existants (préfixe `plugins:documentaliste:` exigé par `CommandLoader` de GLPI 11/12)
- Droits dédiés (`plugin_documentaliste_description`, `plugin_documentaliste_sensitivity`) et onglet sur les profils (voir les descriptions et les niveaux de sensibilité)

## Jalon 3 : extraction étendue

- PDF : `pdftotext` (poppler) si présent, sinon une bibliothèque PHP (vérifier qu'elle n'entre pas en conflit avec les dépendances du cœur)
- OCR des PDF scannés : conversion des pages en images (`pdftoppm`), puis Tesseract
- ✅ Courriels `.eml` (extracteur PHP pur `EmlExtractor`, en-têtes + MIME texte/HTML + compteur de pièces jointes) ; `.msg` reste à faire

## Jalon 4 : describer IA **local**

- `LlmDescriber` utilisant un modèle **installé sur le serveur GLPI** (ex. llama.cpp ou Ollama avec un petit modèle quantifié de 1 à 4 Md de paramètres, CPU uniquement)
- Connexion autorisée **uniquement** en boucle locale (`127.0.0.1`, `::1` ou socket Unix), vérifiée par le code ET par `NoNetworkEgressTest` (liste blanche à revoir explicitement)
- Prompt de résumé en JSON structuré (résumé, mots-clés, catégories), validé avant stockage
- Texte expurgé des secrets détectés AVANT l'envoi au modèle (protection en profondeur, même en local)
- Repli automatique sur `LocalDescriber` en cas d'erreur ou si le modèle est absent

## ✅ Jalon 5 : notifications (fait)

- Hooks `Hooks::ITEM_GET_EVENTS` / `Hooks::ITEM_GET_DATA` : balises `##document.description##`, `##document.sensitivity##` et `##document.detected_types##` sur les notifications ITIL
- Événement `documentaliste_sensitive` (« document sensible ajouté ») déclenché sur `Ticket` lors de l'analyse d'une pièce jointe sensible

## ✅ Jalon 6 : blocage, RGPD et validation admin (fait)

- `Hooks::PRE_ITEM_ADD` / `Hooks::PRE_ITEM_UPDATE` sur `ITILFollowup`, `ITILSolution`, `Ticket`, `TicketTask` : avertissement (`warn`) ou refus (`block`) avec conseil si un secret ou une donnée RGPD est détecté (catégories uniquement, jamais la valeur)
- Détection étendue : identifiants/secrets (mots de passe, clés privées, jetons API/Bearer/JWT/GCP/Azure, chaînes de connexion `://user:pass@host`) et RGPD/PII (IBAN mod-97, CB Luhn, NIR mod-97, e-mail, téléphone, date de naissance) + liste blanche de catégories autorisées dans la configuration du plugin (vide par défaut)
- Pièces jointes : contrôle synchrone limité aux fichiers texte légers (`<= 64 Ko`) dans `pre_item_add`/`pre_item_update` sur `Document`
- Configuration par entité (`glpi_plugin_documentaliste_entityconfigs`, onglet « Documentaliste » sur les entités) : `off` / `warn` / `block` avec héritage depuis l'entité parente
- Workflow de demande d'exception dans le ticket (`glpi_plugin_documentaliste_approvals`, charge utile chiffrée via `GLPIKey` puis effacée dès décision, droit `plugin_documentaliste_approve`, événements de notification `documentaliste_approval_requested` / `documentaliste_approval_decided`)
- Bouton 1-clic « Caviarder et envoyer » (`redactDisallowed()` → `[REDACTED:<TYPE>]` sur les seules catégories interdites)
- Tableau de bord de conformité DPO / RSSI (`glpi_plugin_documentaliste_compliance`, `front/compliance.php` + export CSV) : compteurs journaliers agrégés uniquement (zéro valeur brute stockée)

## Points ouverts

- Réserver officiellement une plage d'ID d'options de recherche
- Licence : MIT (modèle officiel) ou GPLv3 comme le cœur ?
- Quels hooks manquent dans le cœur ? (à documenter au fil de l'eau, en vue d'une PR amont)
