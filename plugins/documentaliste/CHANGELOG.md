# Changelog

All notable changes to this project will be documented in this file.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- Synchronous sensitive-content guard (`SecretGuard` + `EntityConfig`): `pre_item_add`/`pre_item_update` on `Ticket`, `ITILFollowup`, `TicketTask`, and lightweight text `Document` uploads (<= 64 KiB) with per-entity policy (`off` / `warn` / `block`, inherited from parent entity, configured via the Entity "Documentaliste" tab). Messages only name detected categories and never echo secrets.
- Pure-PHP `.eml` (`message/rfc822`) email extractor (`EmlExtractor`): parses headers (`Subject`, `From`, `To`, `Date`), MIME parts (`text/plain`, `text/html`, `multipart/*`), and attachment count with bounded depth/size; bumped `Analyzer::VERSION` to 4.
- GLPI notification integration (`NotificationHandler`): exposes `##document.description##`, `##document.sensitivity##`, and `##document.detected_types##` on ITIL targets (`Ticket`, `Change`, `Problem`), and registers/raises the `documentaliste_sensitive` event on `Ticket` when a sensitive document is analyzed.
- Configuration page (`Hooks::CONFIG_PAGE` + tab in Setup > General): active describer, maximum file size, excluded entities, excluded MIME types (exact and `type/*` wildcards), and selectable Tesseract OCR languages detected via `tesseract --list-langs`.
- Console command `plugins:documentaliste:queue-all` to queue existing GLPI documents for analysis (with `--force`, `--entity`, `--limit`, and `--dry-run`, respecting exclusions and skipping already up-to-date descriptions).
- Dedicated profile rights (`plugin_documentaliste_description` and `plugin_documentaliste_sensitivity`) and a "Documentaliste" tab on GLPI profiles controlling visibility of descriptions, sensitivity levels, and search options.

- `analyzer_version` column: deduplication only reuses results of the current analyzer, outdated results are re-analyzed.
- Sensitive values (passwords, logins, keys, tokens, IBAN, cards) are redacted before keyword extraction.

- GLPI 11.0.x support (in addition to GLPI 12.0.x).
- Local OCR of images with Tesseract 5 (auto-detected; OCR engine recorded in the `model` column).
- `NoNetworkEgressTest`: guarantees no document data can leave the GLPI server.

- `glpi_plugin_documentaliste_descriptions` table, one row per document.
- Documents are queued on add / file replacement, cleaned on purge.
- `analyze` automatic action processing the queue (with sha1sum deduplication).
- Local text extraction: plain text, docx/pptx/odt/odp, xlsx/xls/ods, images metadata.
- `LocalDescriber`: factual summary, keywords, sensitive content detection (no AI).
- `SensitiveContentDetector`: passwords, private keys, API tokens, IBAN, card numbers.
- "Document description" tab on documents and search options on Document.
- `documentaliste_document_described` hook for other plugins.
