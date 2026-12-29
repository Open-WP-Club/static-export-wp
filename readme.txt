=== Static Export WP ===
Contributors: openwpclub
Tags: static, export, html
Requires at least: 6.8
Tested up to: 7.1.4
Requires PHP: 8.3
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export your WordPress site as static HTML files with local assets.

== Description ==

Crawls public pages and exports a static copy with assets, optional search indexing,
image optimization and deployment integrations. Distributed through GitHub Releases.

== Installation ==

Upload the release ZIP through Plugins > Add New > Upload Plugin and activate it.
Configure the destination in Static Export WP, then start an export.

== Changelog ==

= 1.2.0 =
* New: a "Keep data when the plugin is deleted" setting. Tick it to keep the settings and data when the plugin is deleted; unticked, deleting it removes them as before.
* Plugin header completed: requirements, licence and links.

= 1.1.2 =
* Write pages and assets with non-ASCII (e.g. Cyrillic) URLs to decoded paths, so static hosts can serve them.
* Rewrite image references to WebP after optimization, so pages no longer point to deleted originals.
* Drop the content hash table on uninstall.

= 1.1.1 =
* Protect WordPress directories and require an export marker before recursive cleanup.
* Preserve cancellation and prevent deployment of cancelled exports.
* Rebuild missing incremental pages and invalidate hashes when export settings change.
* Persist settings snapshots across background batches.
* Report Netlify upload failures as failed deployments.
* Fix CI memory limits, test cleanup warnings and symlink path validation.
* Synchronize plugin header, runtime and package versions.
