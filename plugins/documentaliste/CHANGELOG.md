# Changelog

All notable changes to this project will be documented in this file.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.1.0] - 2026-12-04

First pre-production release covering Milestones 1 through 6, with full GLPI 11.0.x (PHP >= 8.2) and GLPI 12.0.x (PHP >= 8.3) support and enforced zero network egress.

### Added

- **Core analysis pipeline & local OCR (Milestone 1)**:
  - `glpi_plugin_documentaliste_descriptions` table (one row per document) with SHA-1 deduplication and `analyzer_version` tracking so outdated results are automatically re-analyzed.
  - `Document` hooks (`item_add`, `item_update`, `item_purge`) queuing files for the asynchronous `analyze` automatic action (`Description::cronAnalyze`).
  - Pure-PHP local text extraction (plain text, DOCX/PPTX/ODT/ODP, XLSX/XLS/ODS, image metadata) and local Tesseract 5 OCR for images (auto-detected, bounded single-thread execution, recorded in `model`).
  - `LocalDescriber` producing factual summaries, redacted keywords, and detected sensitive content categories (no external AI, no raw secrets stored).
  - "Document description" tab on `Document`, Document search options, and `documentaliste_document_described` hook for sibling plugins.
  - `NoNetworkEgressTest`: automated test guaranteeing no network primitives, remote URLs, or unapproved external binaries exist in plugin code.
- **Configuration, CLI & profile rights (Milestone 2)**:
  - Configuration page (`Hooks::CONFIG_PAGE` + Setup > General tab): active describer, max file size, excluded entities, excluded MIME types (exact and `type/*` wildcards), and selectable Tesseract OCR languages detected via `tesseract --list-langs`.
  - Console command `plugins:documentaliste:queue-all` (`--force`, `--entity`, `--limit`, `--dry-run`) to queue existing documents while respecting exclusions.
  - Dedicated profile rights (`plugin_documentaliste_description`, `plugin_documentaliste_sensitivity`, `plugin_documentaliste_approve`) and a "Documentaliste" tab on GLPI profiles.
- **Pure-PHP `.eml` extractor & ITIL notifications (Milestones 3 & 5)**:
  - `EmlExtractor` (`message/rfc822`): parses headers (`Subject`, `From`, `To`, `Date`), MIME parts (`text/plain`, `text/html`, `multipart/*`), and attachment counts with bounded recursion depth, bounded MIME part splitting, `text/plain` -> `text/html` whitespace fallback, and safe charset conversion.
  - `NotificationHandler`: exposes `##document.description##`, `##document.sensitivity##`, and `##document.detected_types##` on ITIL notification targets (`Ticket`, `Change`, `Problem`), and registers/raises the `documentaliste_sensitive` event on `Ticket`.
- **Synchronous Secret / GDPR Guard & approval workflow (Milestones 6 & 6b)**:
  - `SecretGuard` + `EntityConfig`: synchronous `pre_item_add`/`pre_item_update` inspection on `Ticket`, `ITILFollowup`, `ITILSolution`, `TicketTask`, and lightweight text `Document` uploads (<= 64 KiB) with inherited per-entity policy (`off` / `warn` / `block`). User messages only name detected categories and never echo raw secrets.
  - Hardened `SensitiveContentDetector` (`Analyzer::VERSION = 6`): detects credentials (passwords, private keys, API tokens, Bearer/JWT, GCP/Azure keys, `://user:pass@host` connection strings), payment cards (IIN/BIN prefix + length + Luhn validation), ISO 13616 IBANs (check-digit bounds `02`–`98`, dashed/lowercase support), and GDPR/PII categories (French NIR with mod-97 + Corsica `2A`/`2B`, email, phone, labeled birth date), using single-pass byte-offset span redaction.
  - Admin **Allowed sensitive categories** allowlist (`allowed_categories`, empty by default) in plugin settings.
  - Admin exception / approval workflow (`ApprovalRequest`, `glpi_plugin_documentaliste_approvals`, Ticket tab, `documentaliste_approval_requested` / `documentaliste_approval_decided` notification events): pending payloads are encrypted with `GLPIKey` and wiped (`NULL`) immediately upon one-shot approval or rejection.
- **1-click Redact & Submit & DPO / RSSI compliance dashboard (Milestone 6c)**:
  - 1-click **"Redact & submit"** (`ApprovalRequest::submitRedacted()` + `SensitiveContentDetector::redactDisallowed()`): publishes a redacted version (`[REDACTED:<TYPE>]` for disallowed categories only) directly on the ticket without waiting for admin approval.
  - **DPO / RSSI compliance dashboard** (`ComplianceEvent`, `glpi_plugin_documentaliste_compliance`, `front/compliance.php`): privacy-preserving daily aggregated counters by `(entity, category, action, itemtype)` with strictly zero raw secret/PII values stored, plus CSV export with formula-injection neutralization (`ComplianceEvent::neutralizeCsvCell()` against leading `=`, `+`, `-`, `@`, whitespace, and newlines).
- **Documentation & screenshots**:
  - Real GLPI 12 screenshots in `README.md` covering configuration, Tesseract OCR document description, synchronous Secret Guard blocking, and the DPO/RSSI compliance dashboard.
  - `docs/integrations.md` documenting local Tesseract setup, `GLPIKey` backup considerations, zero-egress compliance, and fail-open integrations across the GLPI Suite.
