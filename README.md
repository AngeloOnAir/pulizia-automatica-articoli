# Pulizia Automatica Articoli

WordPress plugin for scheduled and manual cleanup of old articles, old revisions and unused data, with explicit opt-in, a preview before manual runs, and the trash as the default destination for articles.

> **Warning:** cleanup removes content. Make a full database backup before enabling the automatic cleanup or running it manually. Permanent deletion is available only as an explicit opt-in and cannot be undone.

## Requirements

- WordPress with WP-Cron enabled
- PHP 7.4+

## Installation

1. Download the latest release from the [Releases](../../releases) page, or clone this repository.
2. Upload the plugin folder to `/wp-content/plugins/`.
3. Activate the plugin through the WordPress "Plugins" screen. **Activation alone schedules nothing and deletes nothing.**
4. Go to **Settings → Pulizia Automatica**, review the warning and settings, and only then enable the automatic cleanup if you want it.

## Behaviour and defaults

- **Automatic cleanup is off by default.** When you enable it, the first run happens after the chosen interval (daily, weekly, or every 30 days), never immediately. The settings page shows the next scheduled run; changing frequency or toggling the option reschedules it.
- **Minimum age is 30 days** (default 365). Invalid values are rejected with an error, and an invalid previously stored value blocks cleanup instead of widening it. The threshold uses the publication date of published posts and applies to revisions as well.
- **Articles go to the trash by default** and stay recoverable until the trash is emptied. Permanent deletion requires enabling a separate, clearly labelled option.
- **Revisions** are deleted only when older than the same threshold.
- **Empty terms** (categories, tags and other taxonomies without content) are **not** touched unless you enable the separate option; the default category is always protected.
- Orphan post meta is removed and database tables are optimized on each run.
- **Manual cleanup always starts with a preview** showing counts (and sample titles). Nothing is removed until you tick the explicit confirmation and run it; cancelling changes nothing.
- The settings page shows a permanent warning about consequences and backups, and a log of the last run.

## Author

Angelo Cicchiello — [angelocicchiello.dev](https://angelocicchiello.dev) · [GitHub](https://github.com/AngeloOnAir)
