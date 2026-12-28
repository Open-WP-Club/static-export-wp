<?php
/**
 * Coordinates a full static export: discovery, crawling, processing and finalization.
 *
 * @package StaticExportWP
 */

declare(strict_types=1);

namespace StaticExportWP\Export;

use StaticExportWP\Background\ActionSchedulerBridge;
use StaticExportWP\Background\ProgressTracker;
use StaticExportWP\Core\Settings;
use StaticExportWP\Crawler\BatchFetcher;
use StaticExportWP\Crawler\CrawlQueue;
use StaticExportWP\Crawler\Fetcher;
use StaticExportWP\Crawler\FetchResult;
use StaticExportWP\Crawler\UrlDiscovery;
use StaticExportWP\Deploy\DeployerFactory;
use StaticExportWP\Utility\Logger;

/**
 * Orchestrates the export lifecycle: starting jobs, crawling URLs (synchronously
 * or in the background), processing fetched pages/assets, and finalizing the
 * output (extra files, size reporting, deploy).
 */
final class ExportManager {

	/**
	 * Constructor.
	 *
	 * @param Settings              $settings           Plugin settings accessor.
	 * @param UrlDiscovery          $url_discovery      Discovers URLs to include in the export.
	 * @param Fetcher               $fetcher            Fetches a single URL over HTTP.
	 * @param CrawlQueue            $crawl_queue        Tracks queued/completed/failed URLs for a job.
	 * @param HtmlProcessor         $html_processor     Rewrites HTML and extracts discovered URLs/assets.
	 * @param AssetCollector        $asset_collector    Collects nested asset references from CSS.
	 * @param FileWriter            $file_writer        Writes HTML and copies assets to the output directory.
	 * @param ProgressTracker       $progress           Tracks and persists export progress state.
	 * @param ActionSchedulerBridge $scheduler          Schedules and unschedules background batch processing.
	 * @param Logger                $logger             Logger for export activity.
	 * @param ?ContentHashStore     $content_hash_store Optional store used to skip unchanged content on incremental exports.
	 * @param ?BatchFetcher         $batch_fetcher      Optional fetcher used to fetch a batch of URLs in parallel.
	 * @param ?ImageOptimizer       $image_optimizer    Optional optimizer that converts images to WebP.
	 * @param ?DeployerFactory      $deployer_factory   Optional factory that creates a post-export deployer.
	 * @param ?AssetMinifier        $asset_minifier     Optional minifier for CSS/JS assets.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly UrlDiscovery $url_discovery,
		private readonly Fetcher $fetcher,
		private readonly CrawlQueue $crawl_queue,
		private readonly HtmlProcessor $html_processor,
		private readonly AssetCollector $asset_collector,
		private readonly FileWriter $file_writer,
		private readonly ProgressTracker $progress,
		private readonly ActionSchedulerBridge $scheduler,
		private readonly Logger $logger,
		private readonly ?ContentHashStore $content_hash_store = null,
		private readonly ?BatchFetcher $batch_fetcher = null,
		private readonly ?ImageOptimizer $image_optimizer = null,
		private readonly ?DeployerFactory $deployer_factory = null,
		private readonly ?AssetMinifier $asset_minifier = null,
	) {}

	/**
	 * Start a new export.
	 *
	 * @param array $overrides Optional settings overrides.
	 * @return ExportJob
	 */
	public function start( array $overrides = array() ): ExportJob {
		$all_settings = $this->settings->get_all();
		$merged       = wp_parse_args( $overrides, $all_settings );

		$export_id  = wp_generate_uuid4();
		$output_dir = $merged['output_dir'];
		$url_mode   = $merged['url_mode'];
		$base_url   = $merged['base_url'];

		$this->logger->info( 'Starting export', array( 'export_id' => $export_id ) );

		// Prepare output directory (creates it and writes .htaccess).
		$this->file_writer->initialize_output_dir( $output_dir );

		// Discover URLs.
		$urls = $this->settings->with_snapshot( $merged, fn() => $this->url_discovery->discover() );
		$this->logger->info( 'Discovered URLs', array( 'count' => count( $urls ) ) );

		// Enqueue all URLs.
		$this->crawl_queue->enqueue( $export_id, $urls );

		// Save to export log table.
		$this->save_export_log( $export_id, $output_dir, $url_mode, $base_url, count( $urls ), $merged );

		// Set progress.
		$this->progress->start( $export_id, count( $urls ), $merged );

		$job = new ExportJob(
			export_id: $export_id,
			output_dir: $output_dir,
			url_mode: $url_mode,
			base_url: $base_url,
			settings_snapshot: $merged,
			started_at: current_time( 'mysql' ),
		);

		return $job;
	}

	/**
	 * Start a background export (via Action Scheduler or wp_cron).
	 *
	 * @param array $overrides Optional settings overrides.
	 * @return ExportJob
	 */
	public function start_background( array $overrides = array() ): ExportJob {
		$job = $this->start( $overrides );
		$this->scheduler->schedule_batch( $job->export_id );
		return $job;
	}

	/**
	 * Run the export synchronously (for CLI use).
	 *
	 * @param array         $overrides   Optional settings overrides.
	 * @param callable|null $on_progress Called after each URL with (completed, total, current_url).
	 * @return ExportJob
	 */
	public function run_sync( array $overrides = array(), ?callable $on_progress = null ): ExportJob {
		$job         = $this->start( $overrides );
		$batch_size  = (int) ( $job->settings_snapshot['batch_size'] ?? 10 );
		$rate_limit  = max( 1, (int) ( $job->settings_snapshot['rate_limit'] ?? 50 ) );
		$delay_us    = (int) ( 1_000_000 / $rate_limit );
		$max_retries = (int) ( $job->settings_snapshot['max_retries'] ?? 3 );
		$cancelled   = false;

		// Process all pending URLs, then retry failed ones, repeat until done.
		do {
			while ( $this->crawl_queue->has_pending( $job->export_id ) ) {
				if ( $this->progress->is_cancelled( $job->export_id ) ) {
					$this->progress->update_status( $job->export_id, 'cancelled' );
					$cancelled = true;
					break;
				}

				$batch       = $this->crawl_queue->get_next_batch( $job->export_id, $batch_size );
				$batch_start = microtime( true );

				$this->process_batch( $job, $batch );

				// Honour rate_limit: sleep for any remaining time in the batch window.
				$elapsed_us  = (int) ( ( microtime( true ) - $batch_start ) * 1_000_000 );
				$expected_us = count( $batch ) * $delay_us;
				if ( $elapsed_us < $expected_us ) {
					usleep( $expected_us - $elapsed_us );
				}

				$counts   = $this->crawl_queue->get_counts( $job->export_id );
				$last_url = end( $batch ) ? end( $batch )->url : '';
				$this->progress->update_counts(
					$job->export_id,
					$counts['completed'],
					$counts['failed'],
					$last_url,
				);

				if ( $on_progress ) {
					$on_progress( $counts['completed'], $counts['total'], $last_url );
				}
			}
		} while ( ! $cancelled && $this->crawl_queue->retry_failed( $job->export_id, $max_retries ) > 0 );

		$this->finalize( $job );

		return $job;
	}

	/**
	 * Process a single URL from the queue.
	 *
	 * @param ExportJob $job        The export job.
	 * @param object    $queue_item Queue row object with url and id properties.
	 */
	public function process_url( ExportJob $job, object $queue_item ): void {
		$this->settings->with_snapshot(
			$job->settings_snapshot,
			function () use ( $job, $queue_item ): void {
				$this->process_url_with_settings( $job, $queue_item );
			}
		);
	}

	/**
	 * Execute process_url with the job settings already pinned.
	 *
	 * @param ExportJob $job Export job.
	 * @param object    $queue_item Queue row.
	 */
	private function process_url_with_settings( ExportJob $job, object $queue_item ): void {
		$result = $this->fetcher->fetch( $queue_item->url );
		$this->process_fetched_result( $job, $queue_item, $result );
	}

	/**
	 * Process a batch of queue items with parallel HTTP fetching.
	 *
	 * @param ExportJob $job        The export job.
	 * @param object[]  $queue_items Queue rows from get_next_batch().
	 */
	public function process_batch( ExportJob $job, array $queue_items ): void {
		$this->settings->with_snapshot(
			$job->settings_snapshot,
			function () use ( $job, $queue_items ): void {
				$this->process_batch_with_settings( $job, $queue_items );
			}
		);
	}

	/**
	 * Execute process_batch with the job settings already pinned.
	 *
	 * @param ExportJob $job Export job.
	 * @param object[]  $queue_items Queue rows.
	 */
	private function process_batch_with_settings( ExportJob $job, array $queue_items ): void {
		if ( null === $this->batch_fetcher || empty( $queue_items ) ) {
			// Fallback to sequential if no batch fetcher.
			foreach ( $queue_items as $queue_item ) {
				$this->process_url( $job, $queue_item );
			}
			return;
		}

		$urls    = array_map( fn( $item ) => $item->url, $queue_items );
		$results = $this->batch_fetcher->fetch_batch( $urls );

		// Map queue items by URL for quick lookup.
		$items_by_url = array();
		foreach ( $queue_items as $item ) {
			$items_by_url[ $item->url ] = $item;
		}

		foreach ( $results as $url => $result ) {
			$queue_item = $items_by_url[ $url ] ?? null;
			if ( null === $queue_item ) {
				continue;
			}

			$this->process_fetched_result( $job, $queue_item, $result );
		}
	}

	/**
	 * Handle an already-fetched result for a queue item: incremental-export
	 * skip check, HTML processing/asset copying, or as-is write for non-HTML,
	 * then mark the item completed or failed. Shared by process_url() (single
	 * synchronous fetch) and process_batch() (parallel BatchFetcher results).
	 *
	 * @param ExportJob   $job        The export job.
	 * @param object      $queue_item Queue row object with url and id properties.
	 * @param FetchResult $result     The fetch result for the queue item's URL.
	 */
	private function process_fetched_result( ExportJob $job, object $queue_item, FetchResult $result ): void {
		if ( $this->progress->is_cancelled( $job->export_id ) ) {
			return;
		}

		$this->logger->info( 'Processing URL', array( 'url' => $queue_item->url ) );

		if ( ! $result->is_success() ) {
			$this->crawl_queue->mark_failed(
				(int) $queue_item->id,
				$result->error ?? "HTTP {$result->http_status}",
				$result->http_status,
			);
			return;
		}

		// Only reuse an existing, safe output file produced with identical settings.
		$helper        = new \StaticExportWP\Utility\PathHelper();
		$relative_path = $helper->url_to_filepath( $queue_item->url );
		$existing_path = $helper->safe_path( $job->output_dir, $relative_path );
		$unchanged     = false;
		$incremental   = (bool) $this->settings->get( 'incremental_export', false );
		if ( $incremental && null !== $this->content_hash_store && false !== $existing_path && is_file( $existing_path ) ) {
			$new_hash    = ContentHashStore::hash_export_content( $result->body, $job->settings_snapshot );
			$stored_hash = $this->content_hash_store->get_hash( $queue_item->url );
			$unchanged   = null !== $stored_hash && $stored_hash === $new_hash;
		}

		if ( $result->is_html() ) {
			$processed = $this->html_processor->process(
				$result->body,
				$queue_item->url,
				$job->url_mode,
				$job->base_url,
			);

			$output_path = $unchanged ? $relative_path : $this->file_writer->write_html(
				$job->output_dir,
				$queue_item->url,
				$processed['html'],
			);

			// Enqueue newly discovered URLs (filtered by pagination depth).
			$discovered = $this->filter_pagination( $processed['discovered_urls'] );
			if ( ! empty( $discovered ) ) {
				$this->crawl_queue->enqueue( $job->export_id, $discovered, $queue_item->url );
				$counts = $this->crawl_queue->get_counts( $job->export_id );
				$this->progress->update_total( $job->export_id, $counts['total'] );
			}

			// Copy assets and recursively crawl CSS for nested references.
			$site_url = untrailingslashit( home_url() );
			foreach ( $processed['assets'] as $asset_url ) {
				$copied = $this->file_writer->copy_asset( $job->output_dir, $asset_url, $site_url );

				if ( false !== $copied && $this->is_css_url( $asset_url ) ) {
					$this->crawl_css_assets( $job->output_dir, $asset_url, $site_url );
				}
			}

			// Post-process: convert images to WebP and rewrite HTML references.
			$this->maybe_optimize_images( $job->output_dir, $output_path, $processed['assets'], $site_url );

			// Post-process: minify CSS/JS assets in-place.
			$this->maybe_minify_assets( $job->output_dir, $processed['assets'], $site_url );
		} else {
			$output_path = $this->file_writer->write_html(
				$job->output_dir,
				$queue_item->url,
				$result->body,
			);
		}

		if ( false !== $output_path ) {
			$this->crawl_queue->mark_completed(
				(int) $queue_item->id,
				$result->http_status,
				$result->content_type,
				$output_path,
			);

			if ( null !== $this->content_hash_store ) {
				$content_hash = ContentHashStore::hash_export_content( $result->body, $job->settings_snapshot );
				$this->content_hash_store->store_hash(
					$queue_item->url,
					$content_hash,
					$output_path,
					$job->export_id,
				);
			}
		} else {
			$this->crawl_queue->mark_failed(
				(int) $queue_item->id,
				'Failed to write output file',
				$result->http_status,
			);
		}
	}

	/**
	 * Finalize an export: generate extras, update status, deploy.
	 * Retries are handled by the caller (run_sync / BatchProcessor) before finalize is invoked.
	 *
	 * @param ExportJob $job The export job being finalized.
	 */
	public function finalize( ExportJob $job ): void {
		$this->settings->with_snapshot(
			$job->settings_snapshot,
			function () use ( $job ): void {
				$this->finalize_with_settings( $job );
			}
		);
	}

	/**
	 * Execute finalize with the job settings already pinned.
	 *
	 * @param ExportJob $job Export job.
	 */
	private function finalize_with_settings( ExportJob $job ): void {
		if ( $this->progress->is_cancelled( $job->export_id ) ) {
			$this->progress->finish( $job->export_id, 'cancelled' );
			$this->update_export_log( $job->export_id, 'cancelled', $this->crawl_queue->get_counts( $job->export_id ) );
			return;
		}

		// Generate extra files.
		$this->generate_404_page( $job );
		$this->generate_robots_txt( $job );
		$this->generate_sitemap( $job );
		$this->generate_redirects_file( $job );
		$this->generate_headers_file( $job );

		/**
		 * Fires after sitemap generation, before progress finalization.
		 * Used for post-export processing like search indexing.
		 *
		 * @param ExportJob $job The export job.
		 */
		do_action( 'sewp_post_export_process', $job );

		if ( $this->progress->is_cancelled( $job->export_id ) ) {
			return;
		}

		$counts = $this->crawl_queue->get_counts( $job->export_id );

		$status = $counts['failed'] > 0 && 0 === $counts['completed']
			? 'failed'
			: 'completed';

		$this->progress->finish( $job->export_id, $status );
		$this->update_export_log( $job->export_id, $status, $counts );

		// Collect file sizes by category for the size report.
		$size_report = SizeReport::scan( $job->output_dir );
		$this->save_size_report( $job->export_id, $size_report );

		// Run post-export deploy if configured and export has completed pages.
		if ( 'completed' === $status ) {
			$this->run_deploy( $job );
		}

		$this->logger->info(
			'Export finalized',
			array(
				'export_id' => $job->export_id,
				'status'    => $status,
				'completed' => $counts['completed'],
				'failed'    => $counts['failed'],
			)
		);

		// Compute duration for notifications.
		$started_at = $job->started_at ? strtotime( $job->started_at ) : 0;
		$duration   = $started_at > 0 ? human_time_diff( $started_at, time() ) : __( 'unknown', 'static-export-wp' );

		/**
		 * Fires after export is fully finalized (completed or failed).
		 *
		 * @param string $export_id The export UUID.
		 * @param string $status    'completed' or 'failed'.
		 * @param array  $counts    {total, completed, failed}.
		 * @param string $duration  Human-readable duration.
		 */
		do_action( 'sewp_export_finalized', $job->export_id, $status, $counts, $duration );
	}

	/**
	 * Cancel a running export.
	 *
	 * @param string $export_id The export UUID to cancel.
	 */
	public function cancel( string $export_id ): void {
		$this->progress->cancel( $export_id );
		$this->scheduler->unschedule_all();
		$this->update_export_log( $export_id, 'cancelled', $this->crawl_queue->get_counts( $export_id ) );
	}

	/**
	 * Get the current export job from progress data.
	 */
	public function get_current_job(): ?ExportJob {
		$progress = $this->progress->get();
		if ( ! $progress || ! isset( $progress['export_id'] ) ) {
			return null;
		}

		$settings = ! empty( $progress['settings_snapshot'] )
			? $progress['settings_snapshot']
			: $this->settings->get_all();

		return new ExportJob(
			export_id: $progress['export_id'],
			output_dir: $settings['output_dir'],
			url_mode: $settings['url_mode'],
			base_url: $settings['base_url'],
			settings_snapshot: $settings,
			started_at: $progress['started_at'] ?? null,
		);
	}

	/**
	 * Fetch the WP 404 page and save as 404.html.
	 *
	 * @param ExportJob $job The export job.
	 */
	private function generate_404_page( ExportJob $job ): void {
		$url_404 = home_url( '/sewp-nonexistent-page-' . wp_rand() . '/' );
		$result  = $this->fetcher->fetch( $url_404 );

		if ( '' !== $result->body && $result->is_html() ) {
			$processed = $this->html_processor->process(
				$result->body,
				home_url( '/404.html' ),
				$job->url_mode,
				$job->base_url,
			);

			$this->file_writer->write_html( $job->output_dir, '/404.html', $processed['html'] );
			$this->logger->info( '404 page generated' );
		}
	}

	/**
	 * Copy robots.txt from the live site.
	 *
	 * @param ExportJob $job The export job.
	 */
	private function generate_robots_txt( ExportJob $job ): void {
		$result = $this->fetcher->fetch( home_url( '/robots.txt' ) );

		if ( $result->is_success() && '' !== $result->body ) {
			$body = $result->body;

			// Rewrite sitemap URL if present.
			if ( 'absolute' === $job->url_mode && '' !== $job->base_url ) {
				$body = str_replace( home_url(), untrailingslashit( $job->base_url ), $body );
			}

			$this->file_writer->write_html( $job->output_dir, '/robots.txt', $body );
			$this->logger->info( 'robots.txt generated' );
		}
	}

	/**
	 * Generate a sitemap.xml from all completed URLs in the queue.
	 *
	 * @param ExportJob $job The export job.
	 */
	private function generate_sitemap( ExportJob $job ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'sewp_crawl_queue';
		$urls  = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is a fixed, plugin-controlled identifier, not user input.
				"SELECT url FROM {$table} WHERE export_id = %s AND status = 'completed' AND content_type LIKE %s ORDER BY id ASC",
				$job->export_id,
				'%text/html%',
			)
		);

		if ( empty( $urls ) ) {
			return;
		}

		$site_url = untrailingslashit( home_url() );
		$base     = ( 'absolute' === $job->url_mode && '' !== $job->base_url )
			? untrailingslashit( $job->base_url )
			: $site_url;

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		foreach ( $urls as $url ) {
			$loc  = str_replace( $site_url, $base, $url );
			$xml .= "\t<url>\n";
			$xml .= "\t\t<loc>" . esc_url( $loc ) . "</loc>\n";
			$xml .= "\t\t<lastmod>" . gmdate( 'Y-m-d' ) . "</lastmod>\n";
			$xml .= "\t</url>\n";
		}

		$xml .= '</urlset>' . "\n";

		$this->file_writer->write_html( $job->output_dir, '/sitemap.xml', $xml );
		$this->logger->info( 'sitemap.xml generated', array( 'urls' => count( $urls ) ) );
	}

	/**
	 * Write a _redirects file from user-provided content.
	 *
	 * @param ExportJob $job The export job.
	 */
	private function generate_redirects_file( ExportJob $job ): void {
		$content = trim( (string) ( $job->settings_snapshot['redirects_content'] ?? '' ) );

		if ( '' === $content ) {
			return;
		}

		$this->file_writer->write_html( $job->output_dir, '/_redirects', $content . "\n" );
		$this->logger->info( '_redirects file generated' );
	}

	/**
	 * Write a _headers file from user-provided content.
	 *
	 * @param ExportJob $job The export job.
	 */
	private function generate_headers_file( ExportJob $job ): void {
		$content = trim( (string) ( $job->settings_snapshot['headers_content'] ?? '' ) );

		if ( '' === $content ) {
			return;
		}

		$this->file_writer->write_html( $job->output_dir, '/_headers', $content . "\n" );
		$this->logger->info( '_headers file generated' );
	}

	/**
	 * Crawl a CSS file for nested asset references (@import, url()).
	 *
	 * @param string $output_dir Export output directory.
	 * @param string $css_url    URL of the CSS file to crawl.
	 * @param string $site_url   The WordPress site URL (no trailing slash).
	 */
	private function crawl_css_assets( string $output_dir, string $css_url, string $site_url ): void {
		$result = $this->fetcher->fetch( $css_url );

		if ( ! $result->is_success() || '' === $result->body ) {
			return;
		}

		$nested_assets = $this->asset_collector->collect_from_css( $result->body, $css_url, $site_url );

		foreach ( $nested_assets as $asset_url ) {
			$this->file_writer->copy_asset( $output_dir, $asset_url, $site_url );
		}

		// Minify the CSS file itself after nested assets are copied.
		$this->maybe_minify_single_asset( $output_dir, $css_url, $site_url );
	}

	/**
	 * Filter out pagination URLs beyond the configured depth.
	 *
	 * @param string[] $urls Discovered URLs.
	 * @return string[] Filtered URLs.
	 */
	private function filter_pagination( array $urls ): array {
		$max_depth = (int) $this->settings->get( 'pagination_depth', 0 );

		// 0 = unlimited — no filtering.
		if ( 0 === $max_depth ) {
			return $urls;
		}

		return array_values(
			array_filter(
				$urls,
				function ( string $url ) use ( $max_depth ): bool {
					// Match WordPress pagination patterns: /page/N/ or /comment-page-N/.
					if ( preg_match( '#/page/(\d+)/?#', $url, $m ) ) {
						return (int) $m[1] <= $max_depth;
					}
					if ( preg_match( '#/comment-page-(\d+)/?#', $url, $m ) ) {
						return (int) $m[1] <= $max_depth;
					}
					// ?paged=N query parameter.
					$query = wp_parse_url( $url, PHP_URL_QUERY ) ?? '';
					if ( preg_match( '/(?:^|&)paged=(\d+)/', $query, $m ) ) {
						return (int) $m[1] <= $max_depth;
					}
					return true;
				}
			)
		);
	}

	/**
	 * Convert a full asset URL to a relative path within the output directory.
	 *
	 * @param string $url      The asset URL.
	 * @param string $site_url The WordPress site URL (no trailing slash).
	 * @return string Relative path within the output directory.
	 */
	private function asset_url_to_relative_path( string $url, string $site_url ): string {
		$site_path = wp_parse_url( $site_url, PHP_URL_PATH ) ?? '';
		$url_path  = \StaticExportWP\Utility\PathHelper::decode_url_path( wp_parse_url( $url, PHP_URL_PATH ) ?? '' );

		if ( '' !== $site_path && str_starts_with( $url_path, $site_path ) ) {
			$url_path = substr( $url_path, strlen( $site_path ) );
		}

		return ltrim( $url_path, '/' );
	}

	/**
	 * Optimize images to WebP and rewrite references in the HTML file.
	 *
	 * @param string   $output_dir  Export output directory.
	 * @param string   $output_path Path to the written HTML file.
	 * @param string[] $asset_urls  Asset URLs collected from this page.
	 * @param string   $site_url    The WordPress site URL (no trailing slash).
	 */
	private function maybe_optimize_images( string $output_dir, string $output_path, array $asset_urls, string $site_url ): void {
		if ( null === $this->image_optimizer ) {
			return;
		}

		if ( ! (bool) $this->settings->get( 'image_optimization', false ) ) {
			return;
		}

		// Convert eligible images and accumulate mappings.
		foreach ( $asset_urls as $asset_url ) {
			$relative = $this->asset_url_to_relative_path( $asset_url, $site_url );

			if ( '' !== $relative && $this->image_optimizer->is_optimizable( $relative ) ) {
				$this->image_optimizer->optimize_and_track( $output_dir, $relative, (int) $this->settings->get( 'image_quality', 80 ) );
			}
		}

		// Rewrite HTML references using all accumulated replacements.
		$replacements = $this->image_optimizer->get_replacements();

		// $output_path is relative to the output directory (as write_html()
		// returns it), not to the current working directory.
		$html_path = trailingslashit( $output_dir ) . ltrim( $output_path, '/' );
		if ( empty( $replacements ) || '' === $output_path || ! is_file( $html_path ) ) {
			return;
		}

		$html = file_get_contents( $html_path );

		if ( false === $html ) {
			return;
		}

		// Pages reference non-ASCII file names percent-encoded as well as raw.
		$search  = array();
		$replace = array();
		foreach ( $replacements as $original => $webp ) {
			$search[]  = $original;
			$replace[] = $webp;
			$encoded   = implode( '/', array_map( 'rawurlencode', explode( '/', $original ) ) );
			if ( $encoded !== $original ) {
				$search[]  = $encoded;
				$replace[] = implode( '/', array_map( 'rawurlencode', explode( '/', $webp ) ) );
				$search[]  = strtolower( $encoded );
				$replace[] = strtolower( implode( '/', array_map( 'rawurlencode', explode( '/', $webp ) ) ) );
			}
		}

		$html = str_replace( $search, $replace, $html );

		file_put_contents( $html_path, $html );
	}

	/**
	 * Minify CSS/JS asset files in-place.
	 *
	 * @param string   $output_dir Export output directory.
	 * @param string[] $asset_urls Asset URLs collected from this page.
	 * @param string   $site_url   The WordPress site URL (no trailing slash).
	 */
	private function maybe_minify_assets( string $output_dir, array $asset_urls, string $site_url ): void {
		if ( null === $this->asset_minifier ) {
			return;
		}

		$css_enabled = (bool) $this->settings->get( 'minify_css', false );
		$js_enabled  = (bool) $this->settings->get( 'minify_js', false );

		if ( ! $css_enabled && ! $js_enabled ) {
			return;
		}

		foreach ( $asset_urls as $asset_url ) {
			$relative = $this->asset_url_to_relative_path( $asset_url, $site_url );

			if ( '' === $relative ) {
				continue;
			}

			$absolute = trailingslashit( $output_dir ) . $relative;

			if ( file_exists( $absolute ) ) {
				$this->asset_minifier->minify_asset( $absolute, $css_enabled, $js_enabled );
			}
		}
	}

	/**
	 * Minify a single asset file by URL (used for CSS files discovered via crawl_css_assets).
	 *
	 * @param string $output_dir Export output directory.
	 * @param string $asset_url  URL of the asset to minify.
	 * @param string $site_url   The WordPress site URL (no trailing slash).
	 */
	private function maybe_minify_single_asset( string $output_dir, string $asset_url, string $site_url ): void {
		if ( null === $this->asset_minifier ) {
			return;
		}

		$css_enabled = (bool) $this->settings->get( 'minify_css', false );

		if ( ! $css_enabled ) {
			return;
		}

		$relative = $this->asset_url_to_relative_path( $asset_url, $site_url );

		if ( '' === $relative ) {
			return;
		}

		$absolute = trailingslashit( $output_dir ) . $relative;

		if ( file_exists( $absolute ) ) {
			$this->asset_minifier->minify_css( $absolute );
		}
	}

	/**
	 * Determine whether a URL points to a CSS file (by path extension).
	 *
	 * @param string $url The URL to check.
	 * @return bool True if the URL's path ends in ".css".
	 */
	private function is_css_url( string $url ): bool {
		$path = wp_parse_url( $url, PHP_URL_PATH ) ?? '';
		return str_ends_with( strtolower( $path ), '.css' );
	}

	/**
	 * Run post-export deploy if configured.
	 *
	 * @param ExportJob $job The completed export job.
	 */
	private function run_deploy( ExportJob $job ): void {
		if ( null !== $this->deployer_factory ) {
			$deployer = $this->deployer_factory->create();

			if ( null !== $deployer ) {
				$this->logger->info( 'Deploy: starting', array( 'method' => $deployer->label() ) );
				$result = $deployer->deploy( $job );

				if ( $result->success ) {
					$this->logger->info( 'Deploy: ' . $result->message, $result->context );
				} else {
					$this->logger->error( 'Deploy: ' . $result->message, $result->context );
				}
			}
		}

		/**
		 * Fires after a successful export, for custom deploy integrations.
		 *
		 * @param ExportJob $job The completed export job.
		 */
		do_action( 'sewp_after_export', $job );
	}

	/**
	 * Insert the initial export log row for a newly started export.
	 *
	 * @param string $export_id  The export UUID.
	 * @param string $output_dir Export output directory.
	 * @param string $url_mode   'relative' or 'absolute'.
	 * @param string $base_url   Custom base URL (for absolute mode).
	 * @param int    $total      Total number of URLs enqueued.
	 * @param array  $settings   Full settings snapshot to store with the log row.
	 */
	private function save_export_log( string $export_id, string $output_dir, string $url_mode, string $base_url, int $total, array $settings ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'sewp_export_log',
			array(
				'export_id'         => $export_id,
				'status'            => 'running',
				'output_dir'        => $output_dir,
				'base_url'          => $base_url,
				'url_mode'          => $url_mode,
				'total_urls'        => $total,
				'started_at'        => current_time( 'mysql' ),
				'settings_snapshot' => wp_json_encode( $settings ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
		);
	}

	/**
	 * Update the export log row once an export has finished.
	 *
	 * @param string $export_id The export UUID.
	 * @param string $status    'completed' or 'failed'.
	 * @param array  $counts    {total, completed, failed}.
	 */
	private function update_export_log( string $export_id, string $status, array $counts ): void {
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'sewp_export_log',
			array(
				'status'         => $status,
				'total_urls'     => $counts['total'],
				'completed_urls' => $counts['completed'],
				'failed_urls'    => $counts['failed'],
				'completed_at'   => current_time( 'mysql' ),
			),
			array( 'export_id' => $export_id ),
			array( '%s', '%d', '%d', '%d', '%s' ),
			array( '%s' ),
		);
	}

	/**
	 * Persist the size report for an export onto its export log row.
	 *
	 * @param string $export_id   The export UUID.
	 * @param array  $size_report File sizes by category, as returned by SizeReport::scan().
	 */
	private function save_size_report( string $export_id, array $size_report ): void {
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'sewp_export_log',
			array( 'size_report' => wp_json_encode( $size_report ) ),
			array( 'export_id' => $export_id ),
			array( '%s' ),
			array( '%s' ),
		);
	}
}
