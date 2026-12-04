# Changelog

All notable changes to this project will be documented in this file.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Fixed

- Hardened `SensitiveContentDetector`: validate payment-card IIN/BIN prefixes and lengths (eliminating Luhn false positives on Unix timestamps, SIRET numbers, ticket IDs, and IBAN digits), enforce ISO 13616 IBAN check-digit bounds (`02`–`98`) and dashed/lowercase IBAN & NIR inputs, and switch `redact()` / `redactDisallowed()` to single-pass byte-offset span replacement so overlapping secrets never corrupt each other or leak into allowed spans; bumped `Analyzer::VERSION` to 6.
- Hardened `EmlExtractor`: cap `explode()` on MIME boundaries to `MAX_PARTS + 2`, fall back to `text/html` when a `multipart/alternative` `text/plain` part is whitespace-only, and guard charset conversion against malformed inputs.
- Hardened `ComplianceEvent::neutralizeCsvCell()` against leading newlines and leading-whitespace formula injection (`" =CMD()"`, `"\n=CMD()"`, `"\t..."`, `"\r..."`).

### Added

- 1-click **"Redact & submit"** (`ApprovalRequest::submitRedacted()` + `SensitiveContentDetector::redactDisallowed()`): lets users publish a redacted version (`[REDACTED:<TYPE>]` for disallowed categories only) directly on the ticket without waiting for admin approval.
- **DPO / RSSI compliance dashboard** (`ComplianceEvent`, `glpi_plugin_documentaliste_compliance`, `front/compliance.php` + CSV export): privacy-preserving daily aggregated counters by `(entity, category, action, itemtype)` with strictly zero raw secret/PII values stored.
- Extended `SensitiveContentDetector` with GDPR/PII categories (`nir` with mod-97 + Corsica 2A/2B, `email`, `phone`, labeled `birth_date`) and additional credential types (Bearer/JWT, GCP/Azure keys, `connection_string` `://user:pass@host`); bumped `Analyzer::VERSION` to 5.
- Admin **Allowed sensitive categories** allowlist in plugin settings (`allowed_categories`, empty by default so all credentials and GDPR/PII categories are denied under `block` policy) and `ITILSolution` coverage in `SecretGuard`.
- Admin exception / approval workflow (`ApprovalRequest`, `glpi_plugin_documentaliste_approvals`, Ticket tab, `plugin_documentaliste_approve` profile right, `documentaliste_approval_requested` / `documentaliste_approval_decided` notification events): pending payloads are encrypted via `GLPIKey` and wiped immediately upon approval (one-shot replay) or rejection.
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
