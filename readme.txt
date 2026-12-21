=== Javier & Amis Backup ===
Contributors: javieramis
Tags: backup, manual backup, database, integrity
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Free manual WordPress backups with direct restoration, local storage and integrity verification. No activation or artificial usage limits.

== Description ==
Create manual JAM archives containing the site's prefixed database tables and configured content, plugin, theme and upload files. Restore, download, verify SHA-256, inspect, import local JAM files or delete archives from one admin page. No scheduling, maintenance mode, unattended restoration, license checks, telemetry or third-party requests. The only HTTP checks are non-sensitive same-origin storage probes sent to the site itself. The public website remains available during a manual backup. No commercial size or count limits; storage, hosting, file-system and archive metadata limits apply. The ZIP64 streaming engine supports large archives and avoids recompressing already compressed media. The engine requires 64-bit PHP with zlib; storage and server resource limits still apply. The actual metadata read limit is 32 MiB for checksums and 1 MiB for the manifest. STORE files may be larger than with the previous compression settings. Archives are not encrypted. WordPress core, wp-config.php, symlinks, selected cache and backup directories are excluded. Configured plugin, theme and upload roots are discovered independently. External roots use separate paths under wp-content/.jamb-external-* in the archive; the restoration engine resolves those paths against the currently configured WordPress roots. Nested symbolic links are skipped. Export is not a transactional snapshot. Avoid writes during export. The archive is a ZIP64 container; database.sql and wp-content can be extracted using a compatible ZIP utility. Restore verifies the archive, prepares files and temporary database tables, then replaces archived files and publishes the tables with a single database rename. The administrator explicitly confirms restoration; no downloads or maintenance page are needed. Restore adapts the archive to the destination site URL, WordPress URL, recorded content paths and database prefix, including WordPress role and user metadata keys. URL and path replacements handle plain text, JSON-escaped and URL-encoded URLs, and ordinary PHP serialized strings, arrays and objects without instantiating arbitrary classes. Post GUIDs and user authentication fields are preserved. To recover a fresh installation or move to another domain, install this plugin, set up the destination WordPress site and import a local .jam file using Import backup; confirm Restore when prompted. Compatible full JAM v1 archives from Javier & Amis Backup and JAM Migration Pro can be restored. Imported archives retain their original job metadata and are addressed by their validated local filename. Archive integrity, destination and SQL compatibility checks still apply. Tables and files not included in the archive are not deleted; the current backup plugin and its private storage are preserved. WordPress core and wp-config.php are not replaced. Custom serialized encodings and opaque binary values containing changed paths or URLs stop preparation instead of corrupting data. Older JAM archives may lack custom content URL metadata; unusual layouts or missing external roots, foreign-key schemas, triggers, and incompatible filesystems are not handled automatically. Test the restored site, including custom plugin configuration. Cancellation before final database publication reverts journaled file changes, removes newly restored files, and drops only temporary restore tables. The completed JAM archive is preserved. Cancel is available from the dashboard or restoration dialog and can resume bounded cleanup after interruption. The atomic final database publication request cannot be interrupted. A restoration already publishing live files in version 2.0.1 has no compatible rollback journal; resume that old operation rather than cancel it. A failure or external concurrent modification can interrupt restoration or rollback; use a test site first, keep a separate backup, avoid all site writes and keep the tab open. You may need to sign in again using restored credentials. Import and restore require administrator permission to install and update plugins. Restore needs disk space for staging and previous files, SQL privileges for staging and renaming tables, and sufficient PHP/MySQL resources. SQL statements above 16 MiB or the server packet limit cannot be restored by this engine. Tables with unsupported generated or invisible columns stop export rather than silently omit values. SHA-256 integrity is not proof of recoverability.

== Installation ==
Upload the ZIP in Plugins > Add New > Upload Plugin, activate and open Javier & Amis Backup. Requires a single-site installation and a writable uploads directory with provable HTTP access denial. New backups use wp_upload_dir() / javier-amis-backup / a persistent random directory. Access-denial rules and harmless same-origin HTTP probes protect the private directory before writes; failed checks stop new backups. The plugin does not change server-wide configuration or WordPress core; an explicitly confirmed restoration writes archived content, plugin and theme files. No editing of wp-config.php is required. Ask your host to deny direct HTTP access to backup storage if needed. Hosts that do not provide verifiable same-origin HTTP denial cannot use the new store. Existing completed archives in a verified old private sibling folder remain visible, verifiable, restorable and downloadable without being moved or deleted automatically. Old unfinished operations must be completed or cancelled with their original version first. Confirm that no alternate web aliases expose private archives. Keep the administration tab open during backup; a progress dialog reports phase, table/file counts, media size and elapsed time. Resume or cancel incomplete jobs. Finish or cancel pending backups before upgrading from an earlier engine. Completed .jam archives and existing private storage are retained. Keep external secure copies. Deactivation and deletion of the plugin do not delete stored backups.

== Source code ==
All original, readable PHP, JavaScript and CSS source files are included in this package. No build process or external development tools are required.

The backup engine uses native local file handles for bounded-memory streaming, exclusive file creation, advisory locking, truncation after failures and atomic publication. WP_Filesystem does not expose equivalent stream/lock semantics. New storage is resolved through WordPress uploads and requires verified direct HTTP denial; the old external private directory is read only except explicit authorized deletion of an old backup. No standalone PHP recovery entry or generated executable code is used. Direct database reads inventory prefixed tables and export fresh rows; caching is intentionally avoided. For a confirmed restoration, the restricted SQL parser stages data in temporary tables and atomically renames them into place. Native stream copies and atomic file renames preserve original files in private staging until database publication. The parser does not execute archive DROP, SET or arbitrary SQL statements.

== Changelog ==
= 2.0.7 =
* Fix direct restoration of compatible full JAM archives imported from another installation or JAM Migration Pro: resolve destination layout using the locally assigned archive filename rather than the original backup job identifier. Existing imported archives do not need to be uploaded again. Archive contents, checksums, path checks and SQL validation are unchanged.

= 2.0.6 =
* Centered dashboard button and panel icons with WordPress-compatible alignment. Backup and restore engines unchanged.

= 2.0.5 =
Escape dialog text at output; verify AJAX nonces explicitly before import request parsing; use WordPress filesystem methods for permissions and timestamps; constrain internal restore SQL to staging and atomic table publication; prepare temporary table cleanup; document only required native stream calls. Refine the free backup dashboard with sage-green panels and accessible status labels. No changes to the JAM archive format.

= 2.0.4 =
Adapt restoration to the destination domain, WordPress URL, filesystem paths and database prefix. Record configured content locations and URLs in new JAM manifests while retaining compatibility with older JAM backups. Recalculate serialized string byte lengths when replacing site URLs and paths; preserve GUIDs and user credentials. Open the restore confirmation directly after importing a local JAM archive. No maintenance mode, new external services or proprietary archive formats.

= 2.0.3 =
Accept the local MEMORY storage engine in validated CREATE TABLE statements, independently of the plugin or database prefix. Preserve the declared engine and check that the database did not silently substitute a different engine when creating a staging table. All existing validation, cancellation and rollback protections remain unchanged.

= 2.0.2 =
Correct SQL mode detection when MySQL or MariaDB has an empty session SQL mode; do not treat an empty result as an error. Enable cancellation of pending restores from the main dashboard and error dialog. Add durable private per-file rollback records and bounded cancellation, allowing changes to be reverted before final database publication. Keep the saved JAM archive and live database untouched when cancellation succeeds before that boundary.

= 2.0.1 =
Replace the manual recovery guide with confirmed, direct restoration of local full JAM backups, progress reporting and optional chunked local import. Verify all entries before live writes, validate archive paths and SQL, stage the database, and adapt core WordPress table prefixes, role options and user metadata. Preserve the active backup plugin and private storage. No maintenance or domain migration.

= 2.0.0 =
Adopt the ZIP64 streaming archive engine with selective STORE/DEFLATE, adaptive time budgets, up to 5,000 file queue items per batch, resumable large entries and SHA-256 calculated while writing and independently verified before publication. Optimize database reads using adaptive row batches and integer primary-key cursors where available; retain the non-transactional scope. Add a live progress dialog and non-destructive manual recovery guide. Preserve the archive format, existing backups and language options. Resolve configured source directories independently and use protected random uploads storage for new backups. Existing private storage is not silently moved. No maintenance, scheduled jobs, automatic restoration or commercial promotion.

= 1.0.6 =
Align the plugin name, assigned slug and contributor with its WordPress.org listing. Remove commercial promotion from the About page and clarify documentation. Retain the manual-only backup workflow, archive format and existing private storage.

= 1.0.5 =
Shorten the directory summary and update version identifiers. No engine changes.

= 1.0.4 =
Update version identifiers. No engine changes.

= 1.0.3 =
Use the WordPress direct filesystem API for private directory creation and writability checks. Document narrowly scoped native stream and atomic rename exceptions inline for review. No change to the archive format or manual workflow.

= 1.0.2 =
Escape output at rendering, prepare database reads, validate request data and nonces, and use WordPress file deletion API. Retain the native streaming engine.

= 1.0.1 =
Added a bilingual About us page and a per-user English/Spanish language selector. Manual backup engine unchanged.

= 1.0.0 =
Initial manual backup edition.
