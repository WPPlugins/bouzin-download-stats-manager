<?php
/**
 * Plugin Name: Bouzin Download Stats Manager
 * Description: Tracks downloads from a chosen folder and displays secure, sortable statistics in the WordPress administration.
 * Version: 1.8.8
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Bouzin
 * Author URI: https://bouzin.ch/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bouzin-download-stats-manager
 * Domain Path: /languages
 *
 * @package FolderDownloadStatsBouzin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FDSB_VERSION' ) ) {
	define( 'FDSB_VERSION', '1.8.8' );
}

/**
 * Main plugin class.
 */
final class FDSB_Download_Stats_Manager {

	/**
	 * Singleton instance.
	 *
	 * @var FDSB_Download_Stats_Manager|null
	 */
	private static $instance = null;

	/**
	 * Option names.
	 *
	 * @var string
	 */
	private $option_folder          = 'fdsb_folder';
	private $option_ext             = 'fdsb_extensions';
	private $option_clean           = 'fdsb_clean_uninstall';
	private $option_instant         = 'fdsb_instant_search';
	private $option_filter_bots     = 'fdsb_filter_bots';
	private $option_bot_filter_mode = 'fdsb_bot_filter_mode';
	private $option_collect_country = 'fdsb_collect_country';
	private $option_collect_device  = 'fdsb_collect_device';
	private $option_per_page        = 'fdsb_per_page';
	private $option_version         = 'fdsb_version';
	private $option_storage_mode    = 'fdsb_storage_mode';
	private $option_db_migration    = 'fdsb_db_migration';
	private $option_db_schema       = 'fdsb_db_schema_version';
	private $option_dual_write_fail = 'fdsb_db_dual_write_failed';
	private $option_migration_lock  = 'fdsb_db_migration_lock';

	/**
	 * Defaults.
	 *
	 * @var string|int
	 */
	private $default_folder          = 'download';
	private $default_ext             = 'pdf, epub, mobi, zip';
	private $default_instant         = '1';
	private $default_filter_bots     = '1';
	private $default_bot_filter_mode = 'enhanced';
	private $default_per_page        = 50;

	/**
	 * Current and legacy journal directory names below the uploads base directory.
	 *
	 * @var string
	 */
	private $log_directory        = 'bouzin-download-stats-manager';
	private $legacy_log_directory = 'journal-telechargements-bouzin';

	/**
	 * Output-buffer level used for automatic front-end link rewriting.
	 *
	 * @var int
	 */
	private $buffer_level = 0;

	/**
	 * Cached database-table availability for the current request.
	 *
	 * @var bool|null
	 */
	private $database_tables_available = null;

	/**
	 * Registered admin screen hook suffixes.
	 *
	 * @var array<int,string>
	 */
	private $admin_hooks = array();

	/**
	 * Get singleton instance.
	 *
	 * @return FDSB_Download_Stats_Manager
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_public_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_public_routes' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );

		add_action( 'admin_post_fdsb_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_fdsb_use_media_library', array( $this, 'handle_use_media_library' ) );
		add_action( 'admin_post_fdsb_reset_stats', array( $this, 'handle_reset_stats' ) );
		add_action( 'admin_post_fdsb_download_log', array( $this, 'handle_download_log' ) );
		add_action( 'admin_post_fdsb_start_db_migration', array( $this, 'handle_start_db_migration' ) );
		add_action( 'wp_ajax_fdsb_migrate_database_batch', array( $this, 'handle_migrate_database_batch' ) );

		add_action( 'template_redirect', array( $this, 'process_download' ), 0 );
		add_action( 'template_redirect', array( $this, 'start_buffer' ), 999 );
	}

	/**
	 * Activation routine.
	 *
	 * @return void
	 */
	public static function activate() {
		$plugin = self::instance();

		$folder_added = add_option( $plugin->option_folder, $plugin->default_folder, '', false );
		add_option( $plugin->option_ext, $plugin->default_ext, '', false );
		add_option( $plugin->option_clean, '0', '', false );
		add_option( $plugin->option_instant, $plugin->default_instant, '', false );
		add_option( $plugin->option_filter_bots, $plugin->default_filter_bots, '', false );
		$bot_filter_mode = '1' === (string) get_option( $plugin->option_filter_bots, $plugin->default_filter_bots )
			? $plugin->default_bot_filter_mode
			: 'off';
		add_option( $plugin->option_bot_filter_mode, $bot_filter_mode, '', false );
		add_option( $plugin->option_collect_country, '0', '', false );
		add_option( $plugin->option_collect_device, '0', '', false );
		add_option( $plugin->option_per_page, $plugin->default_per_page, '', false );
		$storage_mode_added = add_option( $plugin->option_storage_mode, 'csv', '', false );
		add_option( $plugin->option_db_migration, $plugin->get_default_migration_state(), '', false );
		add_option( $plugin->option_db_schema, '0', '', false );
		add_option( $plugin->option_dual_write_fail, '0', '', false );
		add_option( $plugin->option_version, FDSB_VERSION, '', false );

		if ( $folder_added ) {
			$plugin->ensure_monitored_folder( $plugin->default_folder );
		}

		$has_historical_csv = $plugin->has_historical_csv_data();
		$schema             = $plugin->install_database_schema();
		if ( $folder_added && $storage_mode_added && ! $has_historical_csv && ! is_wp_error( $schema ) ) {
			$migration_state                 = $plugin->get_default_migration_state();
			$migration_state['status']       = 'complete';
			$migration_state['completed_at'] = current_time( 'mysql' );
			update_option( $plugin->option_storage_mode, 'database', false );
			$plugin->save_migration_state( $migration_state );
		} else {
			$plugin->ensure_log_storage();
		}
	}

	/**
	 * Run lightweight upgrades after plugin updates.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		$installed_version = (string) get_option( $this->option_version, '0.0.0' );

		if ( version_compare( $installed_version, FDSB_VERSION, '>=' ) ) {
			return;
		}

		add_option( $this->option_folder, $this->default_folder, '', false );
		add_option( $this->option_ext, $this->default_ext, '', false );
		add_option( $this->option_clean, '0', '', false );
		add_option( $this->option_instant, $this->default_instant, '', false );
		add_option( $this->option_filter_bots, $this->default_filter_bots, '', false );
		$bot_filter_mode = '1' === (string) get_option( $this->option_filter_bots, $this->default_filter_bots )
			? $this->default_bot_filter_mode
			: 'off';
		add_option( $this->option_bot_filter_mode, $bot_filter_mode, '', false );
		add_option( $this->option_collect_country, '0', '', false );
		add_option( $this->option_collect_device, '0', '', false );
		add_option( $this->option_per_page, $this->default_per_page, '', false );
		add_option( $this->option_storage_mode, 'csv', '', false );
		add_option( $this->option_db_migration, $this->get_default_migration_state(), '', false );
		add_option( $this->option_db_schema, '0', '', false );
		add_option( $this->option_dual_write_fail, '0', '', false );

		if ( version_compare( $installed_version, '1.7.9', '<' ) ) {
			$this->ensure_monitored_folder( $this->get_configured_folder() );
		}

		$migrated = $this->migrate_log_storage();
		if ( is_wp_error( $migrated ) ) {
			return;
		}

		$storage = $this->ensure_log_storage();
		if ( is_wp_error( $storage ) ) {
			return;
		}

		if ( version_compare( $installed_version, '1.6.0', '<' ) ) {
			$this->migrate_legacy_log();
		}

		$schema = $this->install_database_schema();
		if ( is_wp_error( $schema ) ) {
			return;
		}

		update_option( $this->option_version, FDSB_VERSION, false );
	}

	/**
	 * Register admin menus.
	 *
	 * @return void
	 */
	public function admin_menu() {
		$top_hook = add_menu_page(
			esc_html__( 'Download Statistics', 'bouzin-download-stats-manager' ),
			esc_html__( 'Downloads', 'bouzin-download-stats-manager' ),
			'read',
			'fdsb-stats',
			array( $this, 'page_stats' ),
			'dashicons-download'
		);

		$settings_hook = add_submenu_page(
			'fdsb-stats',
			esc_html__( 'Download Settings', 'bouzin-download-stats-manager' ),
			esc_html__( 'Settings', 'bouzin-download-stats-manager' ),
			'manage_options',
			'fdsb-settings',
			array( $this, 'page_settings' )
		);

		$this->admin_hooks = array_filter( array( $top_hook, $settings_hook ) );
	}

	/**
	 * Enqueue admin assets only on plugin screens.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, $this->admin_hooks, true ) ) {
			return;
		}

		wp_enqueue_script(
			'fdsb-admin',
			plugins_url( 'assets/fdsb-admin.js', __FILE__ ),
			array( 'jquery' ),
			FDSB_VERSION,
			true
		);

		wp_enqueue_style(
			'fdsb-admin',
			plugins_url( 'assets/fdsb-admin.css', __FILE__ ),
			array(),
			FDSB_VERSION
		);

		wp_localize_script(
			'fdsb-admin',
			'fdsbAdmin',
			array(
				'ajaxUrl'        => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'migrationNonce' => wp_create_nonce( 'fdsb_migrate_database' ),
				'migrationError' => __( 'The migration was interrupted. The CSV remains active and intact. You can restart the migration from this page.', 'bouzin-download-stats-manager' ),
				'migrationDone'  => __( 'Migration verified. The database is now active.', 'bouzin-download-stats-manager' ),
				'verifying'      => __( 'Verification in progress…', 'bouzin-download-stats-manager' ),
			)
		);
	}

	/**
	 * Enqueue the first-party click helper only when strict mode is active.
	 *
	 * The cached page contains no expiring proof: a fresh token is requested only after a
	 * tracked, trusted click.
	 *
	 * @return void
	 */
	public function enqueue_public_assets() {
		if ( 'strict' !== $this->get_bot_filter_mode() ) {
			return;
		}

		wp_enqueue_script(
			'fdsb-public',
			plugins_url( 'assets/fdsb-public.js', __FILE__ ),
			array(),
			FDSB_VERSION,
			false
		);

		wp_localize_script(
			'fdsb-public',
			'fdsbPublic',
			array(
				'tokenUrl' => esc_url_raw( rest_url( 'bouzin-download-stats-manager/v1/human-token' ) ),
			)
		);
	}

	/**
	 * Register the stateless public token endpoint used by strict mode.
	 *
	 * The route intentionally has public permission: it changes no data, exposes no private
	 * information, and returns only a short-lived proof bound to an allow-listed file path.
	 *
	 * @return void
	 */
	public function register_public_routes() {
		register_rest_route(
			'bouzin-download-stats-manager/v1',
			'/human-token',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'issue_human_token' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'file' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && strlen( $value ) <= 2048;
						},
					),
				),
			)
		);
	}

	/**
	 * Issue one short-lived path-bound proof for a strict-mode browser click.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue_human_token( $request ) {
		if ( 'strict' !== $this->get_bot_filter_mode() ) {
			return new WP_Error(
				'fdsb_strict_inactive',
				__( 'Strict mode is not active.', 'bouzin-download-stats-manager' ),
				array( 'status' => 403 )
			);
		}

		$file          = rawurldecode( (string) $request->get_param( 'file' ) );
		$relative_path = $this->validate_relative_path( $file );
		$folder        = $this->get_configured_folder();

		if (
			is_wp_error( $relative_path )
			|| $relative_path === $folder
			|| 0 !== strpos( $relative_path, trailingslashit( $folder ) )
		) {
			return new WP_Error(
				'fdsb_invalid_token_path',
				__( 'The download path is invalid.', 'bouzin-download-stats-manager' ),
				array( 'status' => 400 )
			);
		}

		$extension = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, $this->get_allowed_extensions(), true ) ) {
			return new WP_Error(
				'fdsb_invalid_token_extension',
				__( 'The requested file type is not allowed.', 'bouzin-download-stats-manager' ),
				array( 'status' => 400 )
			);
		}

		$response = rest_ensure_response(
			array(
				'token' => $this->create_human_token( $relative_path ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * Add suggested privacy-policy text.
	 *
	 * @return void
	 */
	public function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p>' . esc_html__( 'Bouzin Download Stats Manager locally records the date and time of a download and the relative path of the downloaded file. The optional country and device settings may add only a two-letter country code and the Computer, Mobile or Unknown category. The plugin does not send data to any external service and does not store IP addresses or complete user-agent strings. Filtering and classification may temporarily examine request headers without storing them. The strict-mode token contains no personal data.', 'bouzin-download-stats-manager' ) . '</p>';

		wp_add_privacy_policy_content(
			esc_html__( 'Bouzin Download Stats Manager', 'bouzin-download-stats-manager' ),
			wp_kses_post( $content )
		);
	}

	/**
	 * Render statistics page.
	 *
	 * @return void
	 */
	public function page_stats() {
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'bouzin-download-stats-manager' ) );
		}

		$period_labels   = $this->get_period_labels();
		$allowed_periods = array_keys( $period_labels );

		// These GET values only control the read-only statistics display; they do not change site data.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$period = isset( $_GET['fdsb_period'] ) && is_string( $_GET['fdsb_period'] )
			? sanitize_key( wp_unslash( $_GET['fdsb_period'] ) )
			: 'all';

		if ( ! in_array( $period, $allowed_periods, true ) ) {
			$period = 'all';
		}

		$search = isset( $_GET['fdsb_search'] ) && is_string( $_GET['fdsb_search'] )
			? sanitize_text_field( wp_unslash( $_GET['fdsb_search'] ) )
			: '';

		$country = isset( $_GET['fdsb_country'] ) && is_string( $_GET['fdsb_country'] )
			? $this->sanitize_country_code( sanitize_text_field( wp_unslash( $_GET['fdsb_country'] ) ) )
			: '';
		$device  = isset( $_GET['fdsb_device'] ) && is_string( $_GET['fdsb_device'] )
			? $this->sanitize_device_category( sanitize_key( wp_unslash( $_GET['fdsb_device'] ) ) )
			: '';
		if ( ! in_array( $device, array( 'desktop', 'mobile' ), true ) ) {
			$device = '';
		}

		$order_by = isset( $_GET['fdsb_order_by'] ) && is_string( $_GET['fdsb_order_by'] )
			? sanitize_key( wp_unslash( $_GET['fdsb_order_by'] ) )
			: 'count';
		$order    = isset( $_GET['fdsb_order'] ) && is_string( $_GET['fdsb_order'] )
			? sanitize_key( wp_unslash( $_GET['fdsb_order'] ) )
			: 'desc';

		if ( ! in_array( $order_by, array( 'file', 'count', 'last' ), true ) ) {
			$order_by = 'count';
		}

		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$order = 'desc';
		}

		$period_data        = $this->get_period_data( $period );
		$recent_downloads   = array();
		$country_counts     = array();
		$device_counts      = array();
		$timeline_counts    = array();
		$timeline_mode      = $this->get_timeline_mode( $period );
		$statistics_by_file = $this->read_statistics(
			$period_data['minimum_timestamp'],
			$search,
			$recent_downloads,
			$period_data['maximum_timestamp'],
			$country,
			$device,
			$country_counts,
			$device_counts,
			$timeline_counts,
			$timeline_mode
		);
		$datetime_format    = trim(
			(string) get_option( 'date_format', 'd/m/Y' ) . ' ' .
			(string) get_option( 'time_format', 'H:i' )
		);
		if ( '' === $datetime_format ) {
			$datetime_format = 'd/m/Y H:i';
		}
		$timezone = wp_timezone();

		$entries = array();
		foreach ( $statistics_by_file as $file => $statistics ) {
			$entries[] = array(
				'file'          => $file,
				'name'          => wp_basename( $file ),
				'count'         => (int) $statistics['count'],
				'last_ts'       => null === $statistics['last_download'] ? 0 : (int) $statistics['last_download'],
				'last_download' => null === $statistics['last_download']
					? ''
					: wp_date( $datetime_format, $statistics['last_download'], $timezone ),
				'country'       => $this->format_country_label( $statistics['last_country'] ),
				'device'        => $this->format_device_label( $statistics['last_device'] ),
			);
		}

		$recent_entries = array();
		foreach ( $recent_downloads as $recent_download ) {
			$recent_entries[] = array(
				'file'    => $recent_download['file'],
				'name'    => wp_basename( $recent_download['file'] ),
				'date'    => wp_date( $datetime_format, $recent_download['timestamp'], $timezone ),
				'country' => $this->format_country_label( $recent_download['country'] ),
				'device'  => $this->format_device_label( $recent_download['device'] ),
			);
		}

		$country_counts = array_filter( array_map( 'absint', $country_counts ) );
		$device_counts  = array_intersect_key(
			array_filter( array_map( 'absint', $device_counts ) ),
			array_flip( array( 'desktop', 'mobile' ) )
		);

		$country_options = array_keys( $country_counts );
		sort( $country_options, SORT_STRING );
		if ( '' !== $country && ! in_array( $country, $country_options, true ) ) {
			$country_options[] = $country;
			sort( $country_options, SORT_STRING );
		}

		$device_options = array_values(
			array_intersect( array( 'desktop', 'mobile' ), array_keys( $device_counts ) )
		);
		if ( '' !== $device && ! in_array( $device, $device_options, true ) ) {
			$device_options[] = $device;
		}

		$top_countries = $country_counts;
		arsort( $top_countries, SORT_NUMERIC );
		$top_countries = array_slice( $top_countries, 0, 3, true );

		$top_devices = $device_counts;
		arsort( $top_devices, SORT_NUMERIC );
		$top_devices = array_slice( $top_devices, 0, 3, true );

		$total_downloads = 0;
		foreach ( $entries as $entry ) {
			$total_downloads += $entry['count'];
		}
		$timeline_points = $total_downloads > 0
			? $this->get_timeline_points( $timeline_counts, $timeline_mode, $period_data )
			: array();

		$top_entries = $entries;
		usort(
			$top_entries,
			static function ( $left, $right ) {
				$count_comparison = $right['count'] <=> $left['count'];
				return 0 !== $count_comparison ? $count_comparison : strcasecmp( $left['name'], $right['name'] );
			}
		);
		$top_entries = array_slice( $top_entries, 0, 3 );

		usort(
			$entries,
			static function ( $left, $right ) use ( $order_by, $order ) {
				if ( 'file' === $order_by ) {
					$result = strcasecmp( $left['name'], $right['name'] );
				} elseif ( 'last' === $order_by ) {
					$result = $left['last_ts'] <=> $right['last_ts'];
					if ( 0 === $result ) {
						$result = $left['count'] <=> $right['count'];
					}
				} else {
					$result = $left['count'] <=> $right['count'];
				}

				return 'asc' === $order ? $result : -$result;
			}
		);

		$allowed_per_page = array( 10, 25, 50, 100, 200, 0 );
		$default_per_page = absint( get_option( $this->option_per_page, $this->default_per_page ) );
		if ( ! in_array( $default_per_page, $allowed_per_page, true ) ) {
			$default_per_page = $this->default_per_page;
		}

		$raw_per_page = isset( $_GET['fdsb_per_page'] ) && is_scalar( $_GET['fdsb_per_page'] )
			? absint( wp_unslash( $_GET['fdsb_per_page'] ) )
			: $default_per_page;
		if ( ! in_array( $raw_per_page, $allowed_per_page, true ) ) {
			$raw_per_page = $default_per_page;
		}

		$total_items  = count( $entries );
		$current_page = isset( $_GET['fdsb_paged'] ) && is_scalar( $_GET['fdsb_paged'] )
			? max( 1, absint( wp_unslash( $_GET['fdsb_paged'] ) ) )
			: 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 0 === $raw_per_page || $raw_per_page >= $total_items ) {
			$per_page     = max( 1, $total_items );
			$total_pages  = 1;
			$current_page = 1;
		} else {
			$per_page    = $raw_per_page;
			$total_pages = max( 1, (int) ceil( $total_items / $per_page ) );
			$current_page = min( $current_page, $total_pages );
		}

		$offset       = ( $current_page - 1 ) * $per_page;
		$entries_page = array_slice( $entries, $offset, $per_page );
		$base_url     = admin_url( 'admin.php?page=fdsb-stats' );

		$next_order_file  = ( 'file' === $order_by && 'asc' === $order ) ? 'desc' : 'asc';
		$next_order_count = ( 'count' === $order_by && 'asc' === $order ) ? 'desc' : 'asc';
		$next_order_last  = ( 'last' === $order_by && 'desc' === $order ) ? 'asc' : 'desc';

		$file_header_url = add_query_arg(
			array(
				'fdsb_order_by' => 'file',
				'fdsb_order'    => $next_order_file,
				'fdsb_per_page' => $raw_per_page,
				'fdsb_period'   => $period,
				'fdsb_search'   => $search,
				'fdsb_country'  => $country,
				'fdsb_device'   => $device,
			),
			$base_url
		);

		$count_header_url = add_query_arg(
			array(
				'fdsb_order_by' => 'count',
				'fdsb_order'    => $next_order_count,
				'fdsb_per_page' => $raw_per_page,
				'fdsb_period'   => $period,
				'fdsb_search'   => $search,
				'fdsb_country'  => $country,
				'fdsb_device'   => $device,
			),
			$base_url
		);

		$last_header_url = add_query_arg(
			array(
				'fdsb_order_by' => 'last',
				'fdsb_order'    => $next_order_last,
				'fdsb_per_page' => $raw_per_page,
				'fdsb_period'   => $period,
				'fdsb_search'   => $search,
				'fdsb_country'  => $country,
				'fdsb_device'   => $device,
			),
			$base_url
		);

		$last_arrow  = 'last' === $order_by ? ( 'asc' === $order ? ' ▲' : ' ▼' ) : '';
		$file_arrow  = 'file' === $order_by ? ( 'asc' === $order ? ' ▲' : ' ▼' ) : '';
		$count_arrow = 'count' === $order_by ? ( 'asc' === $order ? ' ▲' : ' ▼' ) : '';
		$instant     = '1' === (string) get_option( $this->option_instant, $this->default_instant );
		?>
		<div class="wrap fdsb-wrap">
			<h1><?php echo esc_html__( 'Download Statistics', 'bouzin-download-stats-manager' ); ?></h1>

			<?php $this->render_admin_notice(); ?>

			<div class="fdsb-summary">
				<div class="fdsb-summary-card fdsb-summary-card--downloads">
					<strong><?php echo esc_html__( 'Downloads', 'bouzin-download-stats-manager' ); ?></strong>
					<span class="fdsb-summary-value"><?php echo esc_html( number_format_i18n( $total_downloads ) ); ?></span>
					<span class="fdsb-summary-meta">
						<?php echo esc_html__( 'Period:', 'bouzin-download-stats-manager' ); ?>
						<?php echo esc_html( $period_data['label'] ); ?>
					</span>
				</div>

				<div class="fdsb-summary-card fdsb-summary-card--files">
					<strong><?php echo esc_html__( 'Downloaded files', 'bouzin-download-stats-manager' ); ?></strong>
					<span class="fdsb-summary-value"><?php echo esc_html( number_format_i18n( count( $entries ) ) ); ?></span>
					<span class="fdsb-summary-meta"><?php echo esc_html__( 'Different files in the current selection', 'bouzin-download-stats-manager' ); ?></span>
				</div>

				<?php if ( ! empty( $top_countries ) ) : ?>
					<div class="fdsb-summary-card fdsb-summary-card--country">
						<strong><?php echo esc_html__( 'Top 3 countries', 'bouzin-download-stats-manager' ); ?></strong>
						<ol class="fdsb-summary-list">
							<?php foreach ( $top_countries as $country_code => $country_count ) : ?>
								<li>
									<span><?php echo esc_html( $this->format_country_label( $country_code ) ); ?></span>
									<strong>(<?php echo esc_html( number_format_i18n( $country_count ) ); ?>)</strong>
								</li>
							<?php endforeach; ?>
						</ol>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $top_entries ) ) : ?>
					<div class="fdsb-summary-card fdsb-summary-card--top">
						<strong><?php echo esc_html__( 'Top 3 downloaded files', 'bouzin-download-stats-manager' ); ?></strong>
						<ol class="fdsb-summary-list">
							<?php foreach ( $top_entries as $top_entry ) : ?>
								<li>
									<span title="<?php echo esc_attr( $top_entry['file'] ); ?>"><?php echo esc_html( $top_entry['name'] ); ?></span>
									<strong>(<?php echo esc_html( number_format_i18n( $top_entry['count'] ) ); ?>)</strong>
								</li>
							<?php endforeach; ?>
						</ol>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $recent_entries ) ) : ?>
					<div class="fdsb-summary-card fdsb-summary-card--recent">
						<strong><?php echo esc_html__( '3 latest downloads', 'bouzin-download-stats-manager' ); ?></strong>
						<ol class="fdsb-summary-list">
							<?php foreach ( $recent_entries as $recent_entry ) : ?>
								<li>
									<span title="<?php echo esc_attr( $recent_entry['file'] ); ?>"><?php echo esc_html( $recent_entry['name'] ); ?></span>
									<time class="fdsb-summary-meta"><?php echo esc_html( $recent_entry['date'] ); ?></time>
									<?php if ( '' !== $recent_entry['country'] || '' !== $recent_entry['device'] ) : ?>
										<span class="fdsb-summary-meta">
											<?php echo esc_html( implode( ' · ', array_filter( array( $recent_entry['country'], $recent_entry['device'] ) ) ) ); ?>
										</span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ol>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $top_devices ) ) : ?>
					<div class="fdsb-summary-card fdsb-summary-card--device">
						<strong><?php echo esc_html__( 'Most used devices', 'bouzin-download-stats-manager' ); ?></strong>
						<ol class="fdsb-summary-list">
							<?php foreach ( $top_devices as $device_key => $device_count ) : ?>
								<li>
									<span><?php echo esc_html( $this->format_device_label( $device_key ) ); ?></span>
									<strong>(<?php echo esc_html( number_format_i18n( $device_count ) ); ?>)</strong>
								</li>
							<?php endforeach; ?>
						</ol>
					</div>
				<?php endif; ?>
			</div>

			<?php $this->render_download_timeline( $timeline_points, $timeline_mode ); ?>

			<form method="get" class="fdsb-filters">
				<input type="hidden" name="page" value="fdsb-stats">
				<input type="hidden" name="fdsb_order_by" value="<?php echo esc_attr( $order_by ); ?>">
				<input type="hidden" name="fdsb_order" value="<?php echo esc_attr( $order ); ?>">

				<label>
					<span><?php echo esc_html__( 'Search', 'bouzin-download-stats-manager' ); ?></span>
					<input type="search" name="fdsb_search" value="<?php echo esc_attr( $search ); ?>" size="30" data-fdsb-instant-search="<?php echo esc_attr( $instant ? '1' : '0' ); ?>">
				</label>

				<label>
					<span><?php echo esc_html__( 'Period', 'bouzin-download-stats-manager' ); ?></span>
					<select name="fdsb_period">
						<?php foreach ( $period_labels as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $period, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<?php if ( ! empty( $country_options ) ) : ?>
					<label>
						<span><?php echo esc_html__( 'Country', 'bouzin-download-stats-manager' ); ?></span>
						<select name="fdsb_country">
							<option value=""><?php echo esc_html__( 'All countries', 'bouzin-download-stats-manager' ); ?></option>
							<?php foreach ( $country_options as $country_code ) : ?>
								<option value="<?php echo esc_attr( $country_code ); ?>" <?php selected( $country, $country_code ); ?>><?php echo esc_html( $this->format_country_label( $country_code ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>

				<?php if ( ! empty( $device_options ) ) : ?>
					<label>
						<span><?php echo esc_html__( 'Device', 'bouzin-download-stats-manager' ); ?></span>
						<select name="fdsb_device">
							<option value=""><?php echo esc_html__( 'All devices', 'bouzin-download-stats-manager' ); ?></option>
							<?php foreach ( $device_options as $device_key ) : ?>
								<option value="<?php echo esc_attr( $device_key ); ?>" <?php selected( $device, $device_key ); ?>><?php echo esc_html( $this->format_device_label( $device_key ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>

				<label>
					<span><?php echo esc_html__( 'Rows per page', 'bouzin-download-stats-manager' ); ?></span>
					<select name="fdsb_per_page">
						<?php foreach ( $allowed_per_page as $option ) : ?>
							<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $raw_per_page, $option ); ?>>
								<?php echo esc_html( 0 === $option ? __( 'All', 'bouzin-download-stats-manager' ) : (string) $option ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>

				<?php submit_button( __( 'Apply', 'bouzin-download-stats-manager' ), 'secondary', '', false ); ?>
			</form>

			<?php if ( empty( $entries ) ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html__( 'No data matches the selected filters.', 'bouzin-download-stats-manager' ); ?></p></div>
			<?php else : ?>
				<p class="description">
					<?php
					printf(
						/* translators: 1: displayed file count, 2: total file count. */
						esc_html__( 'Showing %1$s file(s) out of %2$s.', 'bouzin-download-stats-manager' ),
						esc_html( number_format_i18n( count( $entries_page ) ) ),
						esc_html( number_format_i18n( $total_items ) )
					);
					?>
				</p>

				<div class="fdsb-table-shell">
				<table class="widefat striped fdsb-stats-table">
					<thead>
						<tr>
							<th scope="col"><a href="<?php echo esc_url( $file_header_url ); ?>"><?php echo esc_html__( 'File', 'bouzin-download-stats-manager' ) . esc_html( $file_arrow ); ?></a></th>
							<th scope="col"><a href="<?php echo esc_url( $count_header_url ); ?>"><?php echo esc_html__( 'Downloads', 'bouzin-download-stats-manager' ) . esc_html( $count_arrow ); ?></a></th>
							<th scope="col"><a href="<?php echo esc_url( $last_header_url ); ?>"><?php echo esc_html__( 'Last download', 'bouzin-download-stats-manager' ) . esc_html( $last_arrow ); ?></a></th>
							<th scope="col"><?php echo esc_html__( 'Link', 'bouzin-download-stats-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $entries_page as $entry ) : ?>
							<tr>
								<td><span title="<?php echo esc_attr( $entry['file'] ); ?>"><?php echo esc_html( $entry['name'] ); ?></span></td>
								<td><?php echo esc_html( number_format_i18n( $entry['count'] ) ); ?></td>
								<td>
									<span class="fdsb-last-download-date"><?php echo esc_html( '' === $entry['last_download'] ? '—' : $entry['last_download'] ); ?></span>
									<?php if ( '' !== $entry['country'] || '' !== $entry['device'] ) : ?>
										<span class="fdsb-last-download-meta"><?php echo esc_html( implode( ' · ', array_filter( array( $entry['country'], $entry['device'] ) ) ) ); ?></span>
									<?php endif; ?>
								</td>
								<td><a href="<?php echo esc_url( $this->get_tracking_url( $entry['file'] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open', 'bouzin-download-stats-manager' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>

				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav"><div class="tablenav-pages">
						<?php
						$pagination_base = add_query_arg(
							array(
								'fdsb_paged'    => 999999999,
								'fdsb_per_page' => $raw_per_page,
								'fdsb_order_by' => $order_by,
								'fdsb_order'    => $order,
								'fdsb_period'   => $period,
								'fdsb_search'   => $search,
								'fdsb_country'  => $country,
								'fdsb_device'   => $device,
							),
							$base_url
						);
						$pagination = paginate_links(
							array(
								'base'      => str_replace( '999999999', '%#%', $pagination_base ),
								'format'    => '',
								'current'   => $current_page,
								'total'     => $total_pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
								'type'      => 'plain',
							)
						);
						echo wp_kses_post( $pagination );
						?>
					</div></div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'bouzin-download-stats-manager' ) );
		}

		$folder          = $this->get_configured_folder();
		$ext             = (string) get_option( $this->option_ext, $this->default_ext );
		$clean           = '1' === (string) get_option( $this->option_clean, '0' );
		$instant         = '1' === (string) get_option( $this->option_instant, $this->default_instant );
		$bot_filter_mode = $this->get_bot_filter_mode();
		$collect_country = '1' === (string) get_option( $this->option_collect_country, '0' );
		$collect_device  = '1' === (string) get_option( $this->option_collect_device, '0' );
		$per_page        = absint( get_option( $this->option_per_page, $this->default_per_page ) );
		$log_path        = $this->get_log_path( false );
		$folder_path     = wp_normalize_path( trailingslashit( ABSPATH ) . $folder );
		$folder_exists   = is_dir( $folder_path );
		$media_folder    = $this->get_media_library_folder( false );
		$media_available = ! is_wp_error( $media_folder );
		$media_active    = $media_available && $folder === $media_folder;
		$storage_mode    = $this->get_storage_mode();
		$migration_state = $this->get_migration_state();
		$migration_phase = $migration_state['status'];
		$migration_value = $this->get_migration_progress( $migration_state );
		?>
		<div class="wrap fdsb-wrap">
			<h1><?php echo esc_html__( 'Download Settings', 'bouzin-download-stats-manager' ); ?></h1>

			<?php $this->render_admin_notice(); ?>

			<section class="fdsb-panel fdsb-storage-panel">
				<h2><?php echo esc_html__( 'Statistics storage', 'bouzin-download-stats-manager' ); ?></h2>
				<?php if ( 'database' === $storage_mode ) : ?>
					<div class="notice notice-success inline"><p><?php echo esc_html__( 'Database storage active. Statistics and exports use indexed tables.', 'bouzin-download-stats-manager' ); ?></p></div>
				<?php else : ?>
					<p>
						<?php echo esc_html__( 'The historical CSV is kept in the WordPress uploads directory. After a verified migration, new events and statistics use indexed WordPress tables, while the export button continues to produce a real CSV file.', 'bouzin-download-stats-manager' ); ?>
					</p>
					<?php if ( ! is_wp_error( $log_path ) ) : ?>
						<p><?php echo esc_html__( 'Historical CSV copy:', 'bouzin-download-stats-manager' ); ?> <code><?php echo esc_html( $this->relative_content_path( $log_path ) ); ?></code></p>
					<?php endif; ?>

					<?php if ( in_array( $migration_phase, array( 'importing', 'verifying' ), true ) ) : ?>
						<div class="notice notice-info inline fdsb-migration" data-fdsb-migration="1">
							<p class="fdsb-migration-message">
								<?php echo esc_html( 'verifying' === $migration_phase ? __( 'Import complete: verification in progress…', 'bouzin-download-stats-manager' ) : __( 'Incremental CSV import in progress…', 'bouzin-download-stats-manager' ) ); ?>
							</p>
							<progress max="100" value="<?php echo esc_attr( (string) $migration_value ); ?>"></progress>
							<strong class="fdsb-migration-percent"><?php echo esc_html( number_format_i18n( $migration_value ) . ' %' ); ?></strong>
							<p class="description"><?php echo esc_html__( 'You can leave this page: the CSV remains the active source until verification is complete. Return here to resume automatically.', 'bouzin-download-stats-manager' ); ?></p>
						</div>
					<?php elseif ( 'failed' === $migration_phase ) : ?>
						<div class="notice notice-error inline"><p><?php echo esc_html__( 'The migration attempt was not verified. The database was not activated and the CSV remains the active source.', 'bouzin-download-stats-manager' ); ?></p></div>
					<?php else : ?>
						<div class="notice notice-info inline"><p><?php echo esc_html__( 'CSV mode active. You can start a controlled database migration; the current file will not be moved or deleted.', 'bouzin-download-stats-manager' ); ?></p></div>
					<?php endif; ?>
				<?php endif; ?>

				<div class="fdsb-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fdsb_download_log">
					<?php wp_nonce_field( 'fdsb_download_log' ); ?>
					<?php submit_button( __( 'Download CSV statistics', 'bouzin-download-stats-manager' ), 'secondary', 'submit', false ); ?>
				</form>

				<form
					method="post"
					action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					data-fdsb-confirm-form="<?php echo esc_attr__( 'Reset all statistics? This action cannot be undone.', 'bouzin-download-stats-manager' ); ?>"
					data-fdsb-confirm-phrase="<?php echo esc_attr__( 'RESET ALL STATISTICS', 'bouzin-download-stats-manager' ); ?>"
					data-fdsb-confirm-prompt="<?php echo esc_attr__( 'To confirm, type exactly “RESET ALL STATISTICS”.', 'bouzin-download-stats-manager' ); ?>"
					data-fdsb-confirm-error="<?php echo esc_attr__( 'The phrase is incorrect. Statistics were not reset.', 'bouzin-download-stats-manager' ); ?>"
				>
					<input type="hidden" name="action" value="fdsb_reset_stats">
					<input type="hidden" name="fdsb_reset_confirmation" value="">
					<?php wp_nonce_field( 'fdsb_reset_stats' ); ?>
					<button type="submit" class="button button-secondary"><?php echo esc_html__( 'Reset statistics', 'bouzin-download-stats-manager' ); ?></button>
				</form>

				<?php if ( 'csv' === $storage_mode && ! in_array( $migration_phase, array( 'importing', 'verifying' ), true ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="fdsb_start_db_migration">
						<?php wp_nonce_field( 'fdsb_start_db_migration' ); ?>
						<button type="submit" class="button button-primary" data-fdsb-confirm="<?php echo esc_attr__( 'Start the controlled database migration? The CSV will be kept as a safety copy.', 'bouzin-download-stats-manager' ); ?>"><?php echo esc_html__( 'Migrate to the database', 'bouzin-download-stats-manager' ); ?></button>
					</form>
				<?php endif; ?>
				</div>
			</section>

			<section class="fdsb-panel fdsb-folder-panel">
				<h2><?php echo esc_html__( 'File location', 'bouzin-download-stats-manager' ); ?></h2>
				<div class="fdsb-folder-options">
					<article class="fdsb-folder-option<?php echo esc_attr( $media_active ? ' is-active' : '' ); ?>">
						<div class="fdsb-folder-option-heading">
							<div>
								<span class="fdsb-eyebrow"><?php echo esc_html__( 'Recommended', 'bouzin-download-stats-manager' ); ?></span>
								<h3><?php echo esc_html__( 'Simple mode — WordPress Media Library', 'bouzin-download-stats-manager' ); ?></h3>
							</div>
							<?php if ( $media_active ) : ?>
								<span class="fdsb-status-badge"><?php echo esc_html__( 'Active', 'bouzin-download-stats-manager' ); ?></span>
							<?php endif; ?>
						</div>
						<p><?php echo esc_html__( 'Use the native Media Library to upload and manage files. The plugin monitors the uploads folder and its year/month subfolders; no file is moved.', 'bouzin-download-stats-manager' ); ?></p>
						<?php if ( $media_available ) : ?>
							<p class="fdsb-folder-path"><code><?php echo esc_html( $media_folder ); ?></code></p>
							<div class="fdsb-actions">
								<?php if ( ! $media_active ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="fdsb_use_media_library">
										<?php wp_nonce_field( 'fdsb_use_media_library' ); ?>
										<?php submit_button( __( 'Use WordPress Media Library', 'bouzin-download-stats-manager' ), 'primary', 'submit', false ); ?>
									</form>
								<?php endif; ?>
								<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open Media Library', 'bouzin-download-stats-manager' ); ?></a>
							</div>
						<?php else : ?>
							<p class="fdsb-warning"><?php echo esc_html__( 'Media Library mode is unavailable because its uploads folder is outside the WordPress installation root or cannot be accessed.', 'bouzin-download-stats-manager' ); ?></p>
							<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open Media Library', 'bouzin-download-stats-manager' ); ?></a>
						<?php endif; ?>
					</article>

					<article class="fdsb-folder-option<?php echo esc_attr( $media_active ? '' : ' is-active' ); ?>">
						<div class="fdsb-folder-option-heading">
							<div>
								<span class="fdsb-eyebrow"><?php echo esc_html__( 'Advanced', 'bouzin-download-stats-manager' ); ?></span>
								<h3><?php echo esc_html__( 'Custom folder', 'bouzin-download-stats-manager' ); ?></h3>
							</div>
							<?php if ( ! $media_active ) : ?>
								<span class="fdsb-status-badge"><?php echo esc_html__( 'Active', 'bouzin-download-stats-manager' ); ?></span>
							<?php endif; ?>
						</div>
						<p><?php echo esc_html__( 'Keep using a folder relative to the WordPress installation root. If it does not exist, it will be created safely when the settings are saved.', 'bouzin-download-stats-manager' ); ?></p>
						<p class="fdsb-folder-path"><code><?php echo esc_html( $folder ); ?></code></p>
						<a class="button button-secondary" href="#fdsb_folder"><?php echo esc_html__( 'Configure custom folder', 'bouzin-download-stats-manager' ); ?></a>
					</article>
				</div>
			</section>

			<section class="fdsb-panel">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fdsb-settings-form">
				<input type="hidden" name="action" value="fdsb_save_settings">
				<?php wp_nonce_field( 'fdsb_save_settings' ); ?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="fdsb_folder"><?php echo esc_html__( 'Folder to monitor', 'bouzin-download-stats-manager' ); ?></label></th>
							<td>
								<input type="text" class="regular-text code" id="fdsb_folder" name="fdsb_folder" value="<?php echo esc_attr( $folder ); ?>" required>
								<p class="description">
									<?php echo esc_html__( 'Path relative to the WordPress installation root, without a leading slash. The “.” and “..” segments are rejected.', 'bouzin-download-stats-manager' ); ?>
								</p>
								<p><code><?php echo esc_html( $folder_path ); ?></code></p>
								<?php if ( ! $folder_exists ) : ?>
									<p class="description fdsb-warning"><?php echo esc_html__( 'This folder does not exist yet. WordPress will try to create it when you save the settings.', 'bouzin-download-stats-manager' ); ?></p>
								<?php else : ?>
									<p class="description fdsb-ready"><?php echo esc_html__( 'Folder ready.', 'bouzin-download-stats-manager' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="fdsb_extensions"><?php echo esc_html__( 'File extensions to monitor', 'bouzin-download-stats-manager' ); ?></label></th>
							<td>
								<input type="text" class="regular-text code" id="fdsb_extensions" name="fdsb_extensions" value="<?php echo esc_attr( $ext ); ?>" required>
								<p class="description"><?php echo esc_html__( 'Comma-separated list, for example: pdf, epub, mobi, zip.', 'bouzin-download-stats-manager' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="fdsb_per_page"><?php echo esc_html__( 'Default rows per page', 'bouzin-download-stats-manager' ); ?></label></th>
							<td>
								<select id="fdsb_per_page" name="fdsb_per_page">
									<?php foreach ( array( 10, 25, 50, 100, 200, 0 ) as $option ) : ?>
										<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $per_page, $option ); ?>><?php echo esc_html( 0 === $option ? __( 'All', 'bouzin-download-stats-manager' ) : (string) $option ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="fdsb_bot_filter_mode"><?php echo esc_html__( 'Bot filtering', 'bouzin-download-stats-manager' ); ?></label></th>
							<td>
								<select id="fdsb_bot_filter_mode" name="fdsb_bot_filter_mode">
									<?php foreach ( $this->get_bot_filter_modes() as $mode_key => $mode_label ) : ?>
										<option value="<?php echo esc_attr( $mode_key ); ?>" <?php selected( $bot_filter_mode, $mode_key ); ?>><?php echo esc_html( $mode_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php echo esc_html__( 'Enhanced mode is recommended. In strict mode, a temporary non-cached token is requested from the server after a trusted JavaScript click. Direct links and browsers without JavaScript still download the file, but are not counted. After enabling strict mode for the first time, purge the page or CDN cache once.', 'bouzin-download-stats-manager' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Options', 'bouzin-download-stats-manager' ); ?></th>
							<td>
								<label><input type="checkbox" name="fdsb_instant" value="1" <?php checked( $instant ); ?>> <?php echo esc_html__( 'Enable instant search on the statistics page', 'bouzin-download-stats-manager' ); ?></label>
								<br>
								<label><input type="checkbox" name="fdsb_collect_country" value="1" <?php checked( $collect_country ); ?>> <?php echo esc_html__( 'Store the country code provided locally by the server or CDN', 'bouzin-download-stats-manager' ); ?></label>
								<p class="description"><?php echo esc_html__( 'No external API is called. If the server does not provide a reliable country code, the value remains unknown.', 'bouzin-download-stats-manager' ); ?></p>
								<label><input type="checkbox" name="fdsb_collect_device" value="1" <?php checked( $collect_device ); ?>> <?php echo esc_html__( 'Store only the device category: Computer, Mobile or Unknown', 'bouzin-download-stats-manager' ); ?></label>
								<p class="description"><?php echo esc_html__( 'The complete user-agent string is examined temporarily when needed, but it is never stored.', 'bouzin-download-stats-manager' ); ?></p>
								<label><input type="checkbox" name="fdsb_clean" value="1" <?php checked( $clean ); ?>> <?php echo esc_html__( 'Remove options, tables and logs during uninstallation', 'bouzin-download-stats-manager' ); ?></label>
							</td>
						</tr>
					</tbody>
				</table>

				<?php submit_button( __( 'Save settings', 'bouzin-download-stats-manager' ) ); ?>
			</form>
			</section>

			<section class="fdsb-panel fdsb-credits-panel">
				<h2><?php echo esc_html__( 'Acknowledgements', 'bouzin-download-stats-manager' ); ?></h2>
				<ul class="fdsb-credits">
					<li>Denis PIERREHUMBERT</li>
					<li>Adrien Bouzin</li>
					<li>Aurélien Bouzin</li>
					<li>ChatGPT</li>
				</ul>
			</section>
		</div>
		<?php
	}

	/**
	 * Save settings action.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'bouzin-download-stats-manager' ) );
		}

		check_admin_referer( 'fdsb_save_settings' );

		$folder_input = isset( $_POST['fdsb_folder'] ) && is_string( $_POST['fdsb_folder'] )
			? sanitize_text_field( wp_unslash( $_POST['fdsb_folder'] ) )
			: '';
		$folder = $this->validate_relative_path( $folder_input );

		if ( is_wp_error( $folder ) ) {
			$this->redirect_to_settings( 'invalid_folder' );
		}

		$extensions_input = isset( $_POST['fdsb_extensions'] ) && is_string( $_POST['fdsb_extensions'] )
			? sanitize_text_field( wp_unslash( $_POST['fdsb_extensions'] ) )
			: '';
		$extensions = $this->sanitize_extensions( $extensions_input );

		if ( is_wp_error( $extensions ) ) {
			$this->redirect_to_settings( 'invalid_extensions' );
		}

		$per_page = isset( $_POST['fdsb_per_page'] ) && is_scalar( $_POST['fdsb_per_page'] )
			? absint( wp_unslash( $_POST['fdsb_per_page'] ) )
			: $this->default_per_page;
		if ( ! in_array( $per_page, array( 10, 25, 50, 100, 200, 0 ), true ) ) {
			$per_page = $this->default_per_page;
		}

		$folder_ready = $this->ensure_monitored_folder( $folder );
		if ( is_wp_error( $folder_ready ) ) {
			$this->redirect_to_settings( 'folder_create_error' );
		}

		update_option( $this->option_folder, $folder, false );
		update_option( $this->option_ext, $extensions, false );
		update_option( $this->option_per_page, $per_page, false );
		$instant = isset( $_POST['fdsb_instant'] ) && is_string( $_POST['fdsb_instant'] )
			? sanitize_key( wp_unslash( $_POST['fdsb_instant'] ) )
			: '0';
		$clean = isset( $_POST['fdsb_clean'] ) && is_string( $_POST['fdsb_clean'] )
			? sanitize_key( wp_unslash( $_POST['fdsb_clean'] ) )
			: '0';
		$collect_country = isset( $_POST['fdsb_collect_country'] ) && is_string( $_POST['fdsb_collect_country'] )
			? sanitize_key( wp_unslash( $_POST['fdsb_collect_country'] ) )
			: '0';
		$collect_device = isset( $_POST['fdsb_collect_device'] ) && is_string( $_POST['fdsb_collect_device'] )
			? sanitize_key( wp_unslash( $_POST['fdsb_collect_device'] ) )
			: '0';
		if ( isset( $_POST['fdsb_bot_filter_mode'] ) && is_string( $_POST['fdsb_bot_filter_mode'] ) ) {
			$bot_filter_mode = sanitize_key( wp_unslash( $_POST['fdsb_bot_filter_mode'] ) );
		} else {
			$legacy_filter = isset( $_POST['fdsb_filter_bots'] ) && is_string( $_POST['fdsb_filter_bots'] )
				? sanitize_key( wp_unslash( $_POST['fdsb_filter_bots'] ) )
				: '0';
			$bot_filter_mode = '1' === $legacy_filter ? $this->default_bot_filter_mode : 'off';
		}

		if ( ! array_key_exists( $bot_filter_mode, $this->get_bot_filter_modes() ) ) {
			$bot_filter_mode = $this->default_bot_filter_mode;
		}

		update_option( $this->option_instant, '1' === $instant ? '1' : '0', false );
		update_option( $this->option_clean, '1' === $clean ? '1' : '0', false );
		update_option( $this->option_bot_filter_mode, $bot_filter_mode, false );
		update_option( $this->option_filter_bots, 'off' === $bot_filter_mode ? '0' : '1', false );
		update_option( $this->option_collect_country, '1' === $collect_country ? '1' : '0', false );
		update_option( $this->option_collect_device, '1' === $collect_device ? '1' : '0', false );

		$this->redirect_to_settings( 'saved' );
	}

	/**
	 * Switch the monitored folder to the native WordPress uploads directory.
	 *
	 * @return void
	 */
	public function handle_use_media_library() {
		$this->verify_admin_action( 'fdsb_use_media_library' );

		$media_folder = $this->get_media_library_folder( true );
		if ( is_wp_error( $media_folder ) ) {
			$this->redirect_to_settings( 'media_library_error' );
		}

		update_option( $this->option_folder, $media_folder, false );
		$this->redirect_to_settings( 'media_library_enabled' );
	}

	/**
	 * Reset log action.
	 *
	 * @return void
	 */
	public function handle_reset_stats() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'bouzin-download-stats-manager' ) );
		}

		check_admin_referer( 'fdsb_reset_stats' );

		$confirmation = isset( $_POST['fdsb_reset_confirmation'] ) && is_string( $_POST['fdsb_reset_confirmation'] )
			? sanitize_text_field( wp_unslash( $_POST['fdsb_reset_confirmation'] ) )
			: '';
		$expected_confirmation = __( 'RESET ALL STATISTICS', 'bouzin-download-stats-manager' );

		if ( $expected_confirmation !== $confirmation ) {
			$this->redirect_to_settings( 'reset_confirmation' );
		}

		if ( 'database' === $this->get_storage_mode() ) {
			$reset = $this->reset_database_statistics();
			if ( is_wp_error( $reset ) ) {
				$this->redirect_to_settings( 'db_error' );
			}

			// The explicit reset also clears the retained CSV copy so old data cannot reappear.
			$csv_path = $this->get_log_path( false );
			if ( ! is_wp_error( $csv_path ) && is_file( $csv_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$csv_handle = fopen( $csv_path, 'wb' );
				if ( false !== $csv_handle ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $csv_handle );
				}
			}

			$this->redirect_to_settings( 'reset' );
		}

		$path = $this->get_log_path( true );
		if ( is_wp_error( $path ) ) {
			$this->redirect_to_settings( 'log_error' );
		}

		// Direct file access is required here for atomic truncation of a runtime log.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'wb' );
		if ( false === $handle ) {
			$this->redirect_to_settings( 'log_error' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		$this->redirect_to_settings( 'reset' );
	}

	/**
	 * Download log action.
	 *
	 * @return void
	 */
	public function handle_download_log() {
		$this->verify_admin_action( 'fdsb_download_log' );

		$database_export = 'database' === $this->get_storage_mode();
		$path            = $database_export ? '' : $this->get_log_path( false );
		if ( ! $database_export && ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) ) {
			wp_die(
				esc_html__( 'The log cannot be found or read.', 'bouzin-download-stats-manager' ),
				esc_html__( 'Log error', 'bouzin-download-stats-manager' ),
				array( 'response' => 404 )
			);
		}

		$this->clear_output_buffers();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="bouzin-download-stats.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		if ( $database_export ) {
			$this->stream_database_csv_export();
		} else {
			$this->stream_csv_export( $path );
		}
		exit;
	}

	/**
	 * Initialize a voluntary, resumable CSV-to-database migration.
	 *
	 * @return void
	 */
	public function handle_start_db_migration() {
		$this->verify_admin_action( 'fdsb_start_db_migration' );

		if ( 'database' === $this->get_storage_mode() ) {
			$this->redirect_to_settings( 'database_active' );
		}

		$started = $this->start_database_migration();
		if ( is_wp_error( $started ) ) {
			$this->redirect_to_settings( 'db_error' );
		}

		$this->redirect_to_settings( 'migration_started' );
	}

	/**
	 * Process one authenticated migration or verification batch.
	 *
	 * @return void
	 */
	public function handle_migrate_database_batch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to perform this action.', 'bouzin-download-stats-manager' ) ), 403 );
		}

		check_ajax_referer( 'fdsb_migrate_database', 'nonce' );
		if ( ! $this->acquire_migration_lock() ) {
			$state = $this->get_migration_state();
			wp_send_json_success(
				array(
					'status'   => $state['status'],
					'progress' => $this->get_migration_progress( $state ),
					'retryDelay' => 1000,
				)
			);
		}

		$result = $this->run_database_migration_batch( 5000 );
		$this->release_migration_lock();

		if ( is_wp_error( $result ) ) {
			$state           = $this->get_migration_state();
			$state['status'] = 'failed';
			$state['error']  = sanitize_key( $result->get_error_code() );
			$this->save_migration_state( $state );
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}

		wp_send_json_success(
			array(
				'status'   => $result['status'],
				'progress' => $this->get_migration_progress( $result ),
				'retryDelay' => 25,
			)
		);
	}

	/**
	 * Process a public tracked download.
	 *
	 * @return void
	 */
	public function process_download() {
		$request_value = null;
		$human_token   = '';

		// Public download links cannot use a user-session nonce without breaking shared and cached
		// links. This endpoint performs no privileged admin action: it validates the canonical file
		// path, serves that file, and may append a non-sensitive statistics row. The optional strict
		// token is public, signed, sanitized, and affects only whether that row is appended.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		foreach ( array( 'fdsb_dl', 'stdb_dl' ) as $query_key ) {
			if ( ! isset( $_GET[ $query_key ] ) ) {
				continue;
			}

			if ( ! is_string( $_GET[ $query_key ] ) ) {
				$this->download_error( 400 );
			}

			$request_value = sanitize_text_field( wp_unslash( $_GET[ $query_key ] ) );
			break;
		}
		if ( null === $request_value ) {
			return;
		}

		if ( isset( $_GET['fdsb_human'] ) ) {
			if ( ! is_string( $_GET['fdsb_human'] ) ) {
				$this->download_error( 400 );
			}

			$human_token = sanitize_text_field( wp_unslash( $_GET['fdsb_human'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';

		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			wp_die(
				esc_html__( 'Request method not allowed.', 'bouzin-download-stats-manager' ),
				esc_html__( 'Download denied', 'bouzin-download-stats-manager' ),
				array( 'response' => 405 )
			);
		}

		$requested_path = rawurldecode( $request_value );
		$relative_path  = $this->validate_relative_path( $requested_path );
		if ( is_wp_error( $relative_path ) ) {
			$this->download_error( 404 );
		}

		$folder = $this->get_configured_folder();
		if ( $relative_path === $folder || 0 !== strpos( $relative_path, trailingslashit( $folder ) ) ) {
			$this->download_error( 404 );
		}

		$extension = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, $this->get_allowed_extensions(), true ) ) {
			$this->download_error( 404 );
		}

		$folder_candidate = wp_normalize_path( trailingslashit( ABSPATH ) . $folder );
		$file_candidate   = wp_normalize_path( trailingslashit( ABSPATH ) . $relative_path );
		$folder_real      = realpath( $folder_candidate );
		$file_real        = realpath( $file_candidate );

		if ( false === $folder_real || false === $file_real ) {
			$this->download_error( 404 );
		}

		$root_real   = realpath( ABSPATH );
		$folder_real = trailingslashit( wp_normalize_path( $folder_real ) );
		$file_real   = wp_normalize_path( $file_real );
		$root_real   = false === $root_real ? '' : trailingslashit( wp_normalize_path( $root_real ) );

		if (
			'' === $root_real
			|| ! $this->path_is_within( untrailingslashit( $folder_real ), $root_real )
			|| ! $this->path_is_within( $file_real, $folder_real )
			|| $this->is_protected_statistics_path( $file_real )
			|| ! is_file( $file_real )
			|| ! is_readable( $file_real )
		) {
			$this->download_error( 404 );
		}

		if ( 'GET' === $method && ! $this->should_ignore_tracking_request( $relative_path, $human_token ) ) {
			$this->append_log(
				$relative_path,
				$this->detect_country_code( $relative_path ),
				$this->detect_device_category()
			);
		}

		$filetype = wp_check_filetype( $file_real );
		$mime     = ! empty( $filetype['type'] ) ? sanitize_mime_type( $filetype['type'] ) : 'application/octet-stream';
		$mime     = '' !== $mime ? $mime : 'application/octet-stream';
		$filename = str_replace( array( "\r", "\n", '"' ), '', wp_basename( $file_real ) );
		$fallback = sanitize_file_name( $filename );
		if ( '' === $fallback ) {
			$fallback = 'download';
		}

		$this->clear_output_buffers();
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode( $filename ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$size = wp_filesize( $file_real );
		if ( false !== $size ) {
			header( 'Content-Length: ' . (string) $size );
		}

		if ( 'HEAD' !== $method ) {
			$this->stream_file( $file_real );
		}

		exit;
	}

	/**
	 * Start front-end output buffering for link rewriting.
	 *
	 * @return void
	 */
	public function start_buffer() {
		if (
			is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| is_feed()
			|| is_robots()
			|| is_trackback()
		) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';
		if ( 'GET' !== $method ) {
			return;
		}

		if ( ob_start( array( $this, 'rewrite_links' ) ) ) {
			$this->buffer_level = ob_get_level();
			add_action( 'shutdown', array( $this, 'end_buffer' ), PHP_INT_MAX );
		}
	}

	/**
	 * Close the link-rewriting output buffer, including buffers nested inside it.
	 *
	 * @return void
	 */
	public function end_buffer() {
		if ( 0 === $this->buffer_level ) {
			return;
		}

		while ( ob_get_level() >= $this->buffer_level ) {
			if ( ! ob_end_flush() ) {
				break;
			}
		}

		$this->buffer_level = 0;
	}

	/**
	 * Rewrite matching anchor URLs to the tracking endpoint.
	 *
	 * @param string $html Complete HTML response.
	 * @return string
	 */
	public function rewrite_links( $html ) {
		if ( '' === $html || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		$strict    = 'strict' === $this->get_bot_filter_mode();
		while ( $processor->next_tag( 'a' ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}

			$relative_path = null;
			$new_url       = $this->maybe_get_tracking_url( $href, $relative_path );
			if ( null !== $new_url ) {
				$processor->set_attribute( 'href', $new_url );
				if ( $strict && is_string( $relative_path ) ) {
					$processor->set_attribute( 'data-fdsb-strict', '1' );
				}
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Convert a matching file URL into a tracking URL.
	 *
	 * @param string      $url                   Original URL.
	 * @param string|null $matched_relative_path Matching path populated for strict mode.
	 * @return string|null
	 */
	private function maybe_get_tracking_url( $url, &$matched_relative_path = null ) {
		$decoded_url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
		$lower_url   = strtolower( trim( $decoded_url ) );

		foreach ( array( '#', 'mailto:', 'tel:', 'javascript:', 'data:' ) as $ignored_prefix ) {
			if ( 0 === strpos( $lower_url, $ignored_prefix ) ) {
				return null;
			}
		}

		if ( false !== strpos( $lower_url, 'fdsb_dl=' ) || false !== strpos( $lower_url, 'stdb_dl=' ) ) {
			return null;
		}

		$parsed = wp_parse_url( $decoded_url );
		if ( false === $parsed ) {
			return null;
		}

		$site_parts = wp_parse_url( site_url( '/' ) );
		$site_host  = isset( $site_parts['host'] ) ? strtolower( $site_parts['host'] ) : '';
		$url_host   = isset( $parsed['host'] ) ? strtolower( $parsed['host'] ) : '';

		if ( '' !== $url_host && '' !== $site_host && $url_host !== $site_host ) {
			return null;
		}

		$path = isset( $parsed['path'] ) ? rawurldecode( $parsed['path'] ) : '';
		if ( '' === $path ) {
			return null;
		}

		$site_path = isset( $site_parts['path'] ) ? trim( rawurldecode( $site_parts['path'] ), '/' ) : '';
		$path      = ltrim( wp_normalize_path( $path ), '/' );

		if ( '' !== $site_path ) {
			$site_path = trim( wp_normalize_path( $site_path ), '/' );
			if ( $path === $site_path ) {
				return null;
			}
			if ( 0 === strpos( $path, trailingslashit( $site_path ) ) ) {
				$path = substr( $path, strlen( trailingslashit( $site_path ) ) );
			}
		}

		$relative_path = $this->validate_relative_path( $path );
		if ( is_wp_error( $relative_path ) ) {
			return null;
		}

		$folder = $this->get_configured_folder();
		if ( 0 !== strpos( $relative_path, trailingslashit( $folder ) ) ) {
			return null;
		}

		$extension = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, $this->get_allowed_extensions(), true ) ) {
			return null;
		}

		$matched_relative_path = $relative_path;
		return $this->get_tracking_url( $relative_path );
	}

	/**
	 * Create a tracking URL.
	 *
	 * @param string $relative_path Validated relative path.
	 * @return string
	 */
	private function get_tracking_url( $relative_path ) {
		return add_query_arg( 'fdsb_dl', $relative_path, home_url( '/' ) );
	}

	/**
	 * Append one download record.
	 *
	 * @param string $relative_path Validated relative path.
	 * @param string $country_code  Optional ISO country code.
	 * @param string $device        Optional device category.
	 * @return bool
	 */
	private function append_log( $relative_path, $country_code = '', $device = '' ) {
		$date         = current_time( 'mysql' );
		$country_code = $this->sanitize_country_code( $country_code );
		$device       = $this->sanitize_device_category( $device );

		if ( 'database' === $this->get_storage_mode() ) {
			return $this->insert_database_event( $date, $relative_path, $country_code, $device, null );
		}

		$path = $this->get_log_path( true );
		if ( is_wp_error( $path ) ) {
			return false;
		}

		// Direct access is required for append mode and an exclusive lock.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'ab' );
		if ( false === $handle ) {
			return false;
		}

		$written = false;
		if ( flock( $handle, LOCK_EX ) ) {
			// The mode may have changed while this request waited for the final migration lock.
			// In that case, avoid a late CSV-only row and write it to the newly active database.
			if ( 'database' === $this->get_storage_mode() ) {
				flock( $handle, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
				return $this->insert_database_event( $date, $relative_path, $country_code, $device, null );
			}

			// Re-read the migration phase only after taking the lock. This closes the race
			// between an administrator starting migration and a simultaneous download.
			$migration_state = $this->get_migration_state();
			$dual_write      = in_array( $migration_state['status'], array( 'importing', 'verifying' ), true );
			fseek( $handle, 0, SEEK_END );
			$source_offset = ftell( $handle );
			$record        = array( $date, $relative_path );
			if ( '' !== $country_code || '' !== $device ) {
				$record[] = $country_code;
				$record[] = $device;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
			$written = false !== fputcsv( $handle, $record, ',', '"', '' );
			fflush( $handle );

			if (
				$written
				&& $dual_write
				&& is_int( $source_offset )
				&& ! $this->insert_database_event( $date, $relative_path, $country_code, $device, $source_offset )
			) {
				update_option( $this->option_dual_write_fail, '1', false );
			}

			flock( $handle, LOCK_UN );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $written;
	}

	/**
	 * Read and aggregate statistics from the log.
	 *
	 * @param int|null   $minimum_timestamp Optional minimum timestamp.
	 * @param string     $search Search text.
	 * @param array|null $recent_downloads Three most recent matching download events.
	 * @param int|null   $maximum_timestamp Optional exclusive maximum timestamp.
	 * @param string     $country Optional two-letter country filter.
	 * @param string     $device Optional device-category filter.
	 * @param array|null $country_counts Detected country counts after the optional device filter.
	 * @param array|null $device_counts Detected device counts after the optional country filter.
	 * @param array|null $timeline_counts Download counts indexed by local timeline bucket.
	 * @param string     $timeline_mode Timeline grouping: day, week, month, or year.
	 * @return array<string,array{count:int,last_download:int|null,last_country:string,last_device:string}>
	 */
	private function read_statistics( $minimum_timestamp, $search, &$recent_downloads = null, $maximum_timestamp = null, $country = '', $device = '', &$country_counts = null, &$device_counts = null, &$timeline_counts = null, $timeline_mode = 'year' ) {
		$country_counts  = array();
		$device_counts   = array();
		$timeline_counts = array();
		if ( 'database' === $this->get_storage_mode() ) {
			return $this->read_database_statistics( $minimum_timestamp, $maximum_timestamp, $search, $country, $device, $recent_downloads, $country_counts, $device_counts, $timeline_counts, $timeline_mode );
		}

		$recent_downloads = array();
		$path = $this->get_log_path( false );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return array();
		}

		// Direct streaming avoids loading an unbounded log into memory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return array();
		}

		$statistics = array();
		while ( false !== ( $line = fgets( $handle ) ) ) {
			$record = $this->parse_log_line( $line );
			if ( null === $record ) {
				continue;
			}

			$timestamp = $this->parse_log_timestamp( $record['date'] );
			if ( null !== $minimum_timestamp && ( null === $timestamp || $timestamp < $minimum_timestamp ) ) {
				continue;
			}
			if ( null !== $maximum_timestamp && ( null === $timestamp || $timestamp >= $maximum_timestamp ) ) {
				continue;
			}

			if ( '' !== $search && false === stripos( $record['file'], $search ) ) {
				continue;
			}

			$record_country = $this->sanitize_country_code( $record['country'] );
			$record_device  = $this->sanitize_device_category( $record['device'] );
			if ( '' !== $record_country && ( '' === $device || $device === $record_device ) ) {
				$country_counts[ $record_country ] = isset( $country_counts[ $record_country ] )
					? $country_counts[ $record_country ] + 1
					: 1;
			}
			if ( in_array( $record_device, array( 'desktop', 'mobile' ), true ) && ( '' === $country || $country === $record_country ) ) {
				$device_counts[ $record_device ] = isset( $device_counts[ $record_device ] )
					? $device_counts[ $record_device ] + 1
					: 1;
			}

			if ( '' !== $country && $country !== $record_country ) {
				continue;
			}
			if ( '' !== $device && $device !== $record_device ) {
				continue;
			}

			if ( null !== $timestamp ) {
				$timeline_bucket = $this->get_timeline_bucket_key( $timestamp, $timeline_mode );
				if ( '' !== $timeline_bucket ) {
					$timeline_counts[ $timeline_bucket ] = isset( $timeline_counts[ $timeline_bucket ] )
						? $timeline_counts[ $timeline_bucket ] + 1
						: 1;
				}

				$recent_event    = array(
					'file'      => $record['file'],
					'timestamp' => $timestamp,
					'country'   => $record_country,
					'device'    => $record_device,
				);
				$recent_position = count( $recent_downloads );

				foreach ( $recent_downloads as $index => $existing_event ) {
					if ( $timestamp >= $existing_event['timestamp'] ) {
						$recent_position = $index;
						break;
					}
				}

				array_splice( $recent_downloads, $recent_position, 0, array( $recent_event ) );
				if ( count( $recent_downloads ) > 3 ) {
					array_pop( $recent_downloads );
				}
			}

			if ( ! isset( $statistics[ $record['file'] ] ) ) {
				$statistics[ $record['file'] ] = array(
					'count'         => 0,
					'last_download' => null,
					'last_country'  => '',
					'last_device'   => '',
				);
			}

			++$statistics[ $record['file'] ]['count'];
			if (
				null !== $timestamp
				&& (
					null === $statistics[ $record['file'] ]['last_download']
					|| $timestamp >= $statistics[ $record['file'] ]['last_download']
				)
			) {
				$statistics[ $record['file'] ]['last_download'] = $timestamp;
				$statistics[ $record['file'] ]['last_country']  = $record_country;
				$statistics[ $record['file'] ]['last_device']   = $record_device;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $statistics;
	}

	/**
	 * Parse current CSV and legacy tab-separated records.
	 *
	 * @param string $line Log line.
	 * @return array{date:string,file:string,country:string,device:string}|null
	 */
	private function parse_log_line( $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			return null;
		}

		$is_legacy_tab = false !== strpos( $line, "\t" );
		$parts         = $is_legacy_tab
			? str_getcsv( $line, "\t", '"', '' )
			: str_getcsv( $line, ',', '"', '' );
		if ( count( $parts ) < 2 ) {
			return null;
		}

		$date    = sanitize_text_field( (string) reset( $parts ) );
		$country = '';
		$device  = '';
		$file     = sanitize_text_field( (string) end( $parts ) );

		if ( ! $is_legacy_tab && count( $parts ) >= 4 ) {
			$raw_country = sanitize_text_field( (string) $parts[2] );
			$raw_device  = sanitize_key( (string) $parts[3] );
			$country     = $this->sanitize_country_code( $raw_country );
			$device      = $this->sanitize_device_category( $raw_device );

			$is_country_valid = '' === $raw_country || '' !== $country;
			$is_device_valid  = in_array( $raw_device, array( '', 'desktop', 'mobile', 'unknown' ), true );
			if ( $is_country_valid && $is_device_valid ) {
				$file = sanitize_text_field( (string) $parts[1] );
			} else {
				$country = '';
				$device  = '';
			}
		}

		$file = $this->validate_relative_path( $file );

		if ( '' === $date || is_wp_error( $file ) ) {
			return null;
		}

		return array(
			'date'    => $date,
			'file'    => $file,
			'country' => $country,
			'device'  => $device,
		);
	}

	/**
	 * Return the two per-site table names, including the configured WordPress prefix.
	 *
	 * @return array{files:string,events:string}
	 */
	private function get_database_table_names() {
		global $wpdb;

		return array(
			'files'  => $wpdb->prefix . 'fdsb_files',
			'events' => $wpdb->prefix . 'fdsb_download_events',
		);
	}

	/**
	 * Create or update the plugin tables with the WordPress schema helper.
	 *
	 * Empty tables are harmless: CSV remains active until an administrator completes and
	 * verifies the voluntary migration.
	 *
	 * @return true|WP_Error
	 */
	private function install_database_schema() {
		global $wpdb;

		$tables          = $this->get_database_table_names();
		$charset_collate = $wpdb->get_charset_collate();
		$files_sql       = "CREATE TABLE {$tables['files']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(64) NOT NULL,
			file_path text NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash)
		) {$charset_collate};";
		$events_sql      = "CREATE TABLE {$tables['events']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			file_id bigint(20) unsigned NOT NULL,
			downloaded_at datetime DEFAULT NULL,
			recorded_at varchar(32) NOT NULL DEFAULT '',
			country_code char(2) NOT NULL DEFAULT '',
			device_type varchar(10) NOT NULL DEFAULT '',
			source_offset bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_offset (source_offset),
			KEY downloaded_at (downloaded_at, id),
			KEY file_date (file_id, downloaded_at, id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $files_sql );
		dbDelta( $events_sql );

		$this->database_tables_available = null;
		if ( ! $this->database_tables_exist() ) {
			return new WP_Error( 'fdsb_db_schema', __( 'The statistics tables cannot be created.', 'bouzin-download-stats-manager' ) );
		}

		update_option( $this->option_db_schema, '1', false );
		return true;
	}

	/**
	 * Check that both required tables exist.
	 *
	 * @return bool
	 */
	private function database_tables_exist() {
		global $wpdb;

		if ( null !== $this->database_tables_available ) {
			return $this->database_tables_available;
		}

		$this->database_tables_available = true;
		foreach ( $this->get_database_table_names() as $table ) {
			// Custom-table existence is already cached for this request by $database_tables_available.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP APIs cannot inspect plugin-owned tables; persistent caching could hide a schema change.
			$found = $wpdb->get_var(
				$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
			);
			if ( $found !== $table ) {
				$this->database_tables_available = false;
				break;
			}
		}

		return $this->database_tables_available;
	}

	/**
	 * Resolve the active storage without abandoning CSV when the tables are unavailable.
	 *
	 * @return string Either csv or database.
	 */
	private function get_storage_mode() {
		$mode = sanitize_key( (string) get_option( $this->option_storage_mode, 'csv' ) );
		return 'database' === $mode && $this->database_tables_exist() ? 'database' : 'csv';
	}

	/**
	 * Default resumable migration state.
	 *
	 * @return array<string,int|string>
	 */
	private function get_default_migration_state() {
		return array(
			'status'        => 'idle',
			'offset'        => 0,
			'source_size'   => 0,
			'final_offset'  => 0,
			'valid'         => 0,
			'skipped'       => 0,
			'csv_checksum'  => str_repeat( '0', 64 ),
			'verify_after'  => -1,
			'verified'      => 0,
			'db_checksum'   => str_repeat( '0', 64 ),
			'error'         => '',
			'started_at'    => '',
			'completed_at'  => '',
		);
	}

	/**
	 * Read and strictly normalize the saved migration state.
	 *
	 * @return array<string,int|string>
	 */
	private function get_migration_state() {
		$defaults = $this->get_default_migration_state();
		$saved    = get_option( $this->option_db_migration, array() );
		$state    = is_array( $saved ) ? wp_parse_args( $saved, $defaults ) : $defaults;

		$state['status'] = sanitize_key( (string) $state['status'] );
		if ( ! in_array( $state['status'], array( 'idle', 'importing', 'verifying', 'complete', 'failed' ), true ) ) {
			$state['status'] = 'idle';
		}

		foreach ( array( 'offset', 'source_size', 'final_offset', 'valid', 'skipped', 'verified' ) as $key ) {
			$state[ $key ] = absint( $state[ $key ] );
		}
		$state['verify_after'] = max( -1, (int) $state['verify_after'] );

		foreach ( array( 'csv_checksum', 'db_checksum' ) as $key ) {
			$value         = strtolower( sanitize_text_field( (string) $state[ $key ] ) );
			$state[ $key ] = preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : str_repeat( '0', 64 );
		}

		$state['error']        = sanitize_key( (string) $state['error'] );
		$state['started_at']   = sanitize_text_field( (string) $state['started_at'] );
		$state['completed_at'] = sanitize_text_field( (string) $state['completed_at'] );
		return $state;
	}

	/**
	 * Save normalized migration state without autoloading a growing operational value.
	 *
	 * @param array<string,int|string> $state Migration state.
	 * @return void
	 */
	private function save_migration_state( $state ) {
		update_option( $this->option_db_migration, $state, false );
	}

	/**
	 * Acquire an atomic, short-lived option lock so two administration tabs cannot move the
	 * resumable offset backwards.
	 *
	 * @return bool
	 */
	private function acquire_migration_lock() {
		$now      = time();
		$existing = absint( get_option( $this->option_migration_lock, 0 ) );
		if ( $existing > 0 && $existing < $now - ( 2 * MINUTE_IN_SECONDS ) ) {
			delete_option( $this->option_migration_lock );
		}

		return add_option( $this->option_migration_lock, $now, '', false );
	}

	/**
	 * Release the current request's migration lock.
	 *
	 * @return void
	 */
	private function release_migration_lock() {
		delete_option( $this->option_migration_lock );
	}

	/**
	 * Calculate a display-only migration percentage.
	 *
	 * @param array<string,int|string> $state Migration state.
	 * @return int
	 */
	private function get_migration_progress( $state ) {
		if ( 'complete' === $state['status'] ) {
			return 100;
		}

		if ( 'verifying' === $state['status'] ) {
			$ratio = 0 === (int) $state['valid'] ? 1 : min( 1, (int) $state['verified'] / (int) $state['valid'] );
			return min( 99, 90 + (int) floor( $ratio * 10 ) );
		}

		if ( 'importing' === $state['status'] ) {
			$ratio = 0 === (int) $state['source_size'] ? 0 : min( 1, (int) $state['offset'] / (int) $state['source_size'] );
			return min( 90, (int) floor( $ratio * 90 ) );
		}

		return 0;
	}

	/**
	 * Start a fresh staging import while keeping the source CSV active.
	 *
	 * @return true|WP_Error
	 */
	private function start_database_migration() {
		$state = $this->get_migration_state();
		if ( in_array( $state['status'], array( 'importing', 'verifying' ), true ) ) {
			return new WP_Error( 'fdsb_migration_running', __( 'A migration is already in progress.', 'bouzin-download-stats-manager' ) );
		}

		$schema = $this->install_database_schema();
		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		$path = $this->get_log_path( true );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'fdsb_migration_log', __( 'The historical CSV cannot be found or read.', 'bouzin-download-stats-manager' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle || ! flock( $handle, LOCK_EX ) ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}
			return new WP_Error( 'fdsb_migration_lock', __( 'The historical CSV cannot be locked to start the migration.', 'bouzin-download-stats-manager' ) );
		}

		$reset = $this->reset_database_statistics();
		if ( is_wp_error( $reset ) ) {
			flock( $handle, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return $reset;
		}

		$file_data = fstat( $handle );
		$state     = $this->get_default_migration_state();
		$state['status']       = 'importing';
		$state['source_size']  = isset( $file_data['size'] ) ? absint( $file_data['size'] ) : 0;
		$state['started_at']   = current_time( 'mysql' );
		update_option( $this->option_storage_mode, 'csv', false );
		update_option( $this->option_dual_write_fail, '0', false );
		$this->save_migration_state( $state );

		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return true;
	}

	/**
	 * Delete all rows from the plugin tables.
	 *
	 * @return true|WP_Error
	 */
	private function reset_database_statistics() {
		global $wpdb;

		if ( ! $this->database_tables_exist() ) {
			return new WP_Error( 'fdsb_db_missing', __( 'The statistics tables are unavailable.', 'bouzin-download-stats-manager' ) );
		}

		$tables = $this->get_database_table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit reset of current rows in the plugin-owned event table.
		$events = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $tables['events'] ) );
		if ( false === $events ) {
			return new WP_Error( 'fdsb_db_reset', __( 'The download events cannot be reset.', 'bouzin-download-stats-manager' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit reset of current rows in the plugin-owned file table.
		$files = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $tables['files'] ) );
		if ( false === $files ) {
			return new WP_Error( 'fdsb_db_reset', __( 'The statistics files cannot be reset.', 'bouzin-download-stats-manager' ) );
		}

		return true;
	}

	/**
	 * Run one import or verification batch.
	 *
	 * @param int $batch_size Maximum records handled in this request.
	 * @return array<string,int|string>|WP_Error
	 */
	private function run_database_migration_batch( $batch_size ) {
		$state = $this->get_migration_state();
		if ( 'importing' === $state['status'] ) {
			return $this->import_database_batch( $state, $batch_size );
		}
		if ( 'verifying' === $state['status'] ) {
			return $this->verify_database_batch( $state, $batch_size );
		}
		if ( 'complete' === $state['status'] && 'database' === $this->get_storage_mode() ) {
			return $state;
		}

		return new WP_Error( 'fdsb_migration_inactive', __( 'No active migration can be resumed.', 'bouzin-download-stats-manager' ) );
	}

	/**
	 * Import a bounded number of CSV lines and persist the byte offset for resumption.
	 *
	 * @param array<string,int|string> $state Migration state.
	 * @param int                      $batch_size Batch size.
	 * @return array<string,int|string>|WP_Error
	 */
	private function import_database_batch( $state, $batch_size ) {
		$path = $this->get_log_path( false );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'fdsb_migration_log', __( 'The historical CSV cannot be found or read.', 'bouzin-download-stats-manager' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle || ! flock( $handle, LOCK_EX ) ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}
			return new WP_Error( 'fdsb_migration_lock', __( 'The historical CSV cannot be read during migration.', 'bouzin-download-stats-manager' ) );
		}

		if ( 0 !== fseek( $handle, (int) $state['offset'] ) ) {
			flock( $handle, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return new WP_Error( 'fdsb_migration_seek', __( 'The CSV resume position is invalid.', 'bouzin-download-stats-manager' ) );
		}

		$records  = array();
		$skipped  = 0;
		$checksum = (string) $state['csv_checksum'];
		$lines    = 0;
		while ( $lines < $batch_size ) {
			$source_offset = ftell( $handle );
			$line          = fgets( $handle );
			if ( false === $line ) {
				break;
			}

			++$lines;
			$record = $this->parse_log_line( $line );
			if ( null === $record || ! is_int( $source_offset ) ) {
				++$skipped;
				continue;
			}

			$record['source_offset'] = $source_offset;
			$records[]               = $record;
			$checksum                = $this->advance_migration_checksum( $checksum, $record );
		}

		$new_offset = ftell( $handle );
		$file_data  = fstat( $handle );
		$file_size  = isset( $file_data['size'] ) ? absint( $file_data['size'] ) : (int) $state['source_size'];
		$at_end     = is_int( $new_offset ) && $new_offset >= $file_size;
		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		$inserted = $this->insert_database_records( $records );
		if ( is_wp_error( $inserted ) ) {
			return $inserted;
		}

		$state['offset']       = is_int( $new_offset ) ? $new_offset : (int) $state['offset'];
		$state['source_size']  = max( (int) $state['source_size'], $file_size );
		$state['valid']        = (int) $state['valid'] + count( $records );
		$state['skipped']      = (int) $state['skipped'] + $skipped;
		$state['csv_checksum'] = $checksum;
		if ( $at_end ) {
			$state['status']       = 'verifying';
			$state['final_offset'] = (int) $state['offset'];
			$state['verify_after'] = -1;
			$state['verified']     = 0;
			$state['db_checksum']  = str_repeat( '0', 64 );
		}

		$this->save_migration_state( $state );
		return $state;
	}

	/**
	 * Verify imported rows in source-offset order, then atomically activate database mode.
	 *
	 * @param array<string,int|string> $state Migration state.
	 * @param int                      $batch_size Batch size.
	 * @return array<string,int|string>|WP_Error
	 */
	private function verify_database_batch( $state, $batch_size ) {
		global $wpdb;

		$tables = $this->get_database_table_names();
		$where  = 'e.source_offset IS NOT NULL AND e.source_offset < %d';
		$args   = array( $tables['events'], $tables['files'], (int) $state['final_offset'] );
		if ( (int) $state['verify_after'] >= 0 ) {
			$where .= ' AND e.source_offset > %d';
			$args[] = (int) $state['verify_after'];
		}
		$args[] = $batch_size;
		$query  = "SELECT e.source_offset, e.recorded_at, f.file_path, e.country_code, e.device_type
			FROM %i e INNER JOIN %i f ON f.id = e.file_id
			WHERE {$where}
			ORDER BY e.source_offset ASC LIMIT %d";
		// The query template and identifiers are internal; all identifiers and values are prepared above.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verified migration rows must be read directly from the plugin-owned tables without stale cache data.
		$rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'fdsb_db_verify_query', __( 'The imported rows cannot be read back for verification.', 'bouzin-download-stats-manager' ) );
		}

		$checksum = (string) $state['db_checksum'];
		foreach ( $rows as $row ) {
			$record = array(
				'date'    => sanitize_text_field( (string) $row['recorded_at'] ),
				'file'    => sanitize_text_field( (string) $row['file_path'] ),
				'country' => $this->sanitize_country_code( $row['country_code'] ),
				'device'  => $this->sanitize_device_category( $row['device_type'] ),
			);
			$checksum = $this->advance_migration_checksum( $checksum, $record );
			$state['verify_after'] = absint( $row['source_offset'] );
		}

		$state['verified']    = (int) $state['verified'] + count( $rows );
		$state['db_checksum'] = $checksum;
		if ( count( $rows ) >= $batch_size ) {
			$this->save_migration_state( $state );
			return $state;
		}

		if (
			(int) $state['verified'] !== (int) $state['valid']
			|| ! hash_equals( (string) $state['csv_checksum'], (string) $state['db_checksum'] )
		) {
			return new WP_Error( 'fdsb_migration_mismatch', __( 'The CSV and database verification failed.', 'bouzin-download-stats-manager' ) );
		}

		$path = $this->get_log_path( false );
		if ( is_wp_error( $path ) || ! is_file( $path ) ) {
			return new WP_Error( 'fdsb_migration_log', __( 'The historical CSV cannot be found at cutover time.', 'bouzin-download-stats-manager' ) );
		}

		// This exclusive lock waits for any dual write to finish and prevents another CSV-only
		// write from slipping between the final integrity check and the mode switch.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle || ! flock( $handle, LOCK_EX ) ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}
			return new WP_Error( 'fdsb_migration_lock', __( 'The CSV cannot be locked for the final cutover.', 'bouzin-download-stats-manager' ) );
		}

		if ( '1' === (string) get_option( $this->option_dual_write_fail, '0' ) ) {
			flock( $handle, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
			return new WP_Error( 'fdsb_migration_dual_write', __( 'A recent download could not be copied to the database. The CSV remains active to prevent data loss.', 'bouzin-download-stats-manager' ) );
		}

		$state['status']       = 'complete';
		$state['completed_at'] = current_time( 'mysql' );
		$state['error']        = '';
		update_option( $this->option_storage_mode, 'database', false );
		$this->save_migration_state( $state );
		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		return $state;
	}

	/**
	 * Extend the deterministic migration checksum with one normalized event.
	 *
	 * @param string              $checksum Current checksum.
	 * @param array<string,mixed> $record Event record.
	 * @return string
	 */
	private function advance_migration_checksum( $checksum, $record ) {
		$serialized = implode(
			"\0",
			array(
				(string) $record['date'],
				(string) $record['file'],
				(string) $record['country'],
				(string) $record['device'],
			)
		);

		return hash( 'sha256', $checksum . "\n" . $serialized );
	}

	/**
	 * Insert a parsed migration batch with idempotent source offsets.
	 *
	 * @param array<int,array<string,mixed>> $records Parsed records.
	 * @return true|WP_Error
	 */
	private function insert_database_records( $records ) {
		global $wpdb;

		if ( empty( $records ) ) {
			return true;
		}

		$tables = $this->get_database_table_names();
		$files  = array();
		foreach ( $records as $record ) {
			$hash           = hash( 'sha256', (string) $record['file'] );
			$files[ $hash ] = (string) $record['file'];
		}

		foreach ( array_chunk( $files, 250, true ) as $chunk ) {
			$values = array();
			$args   = array( $tables['files'] );
			foreach ( $chunk as $hash => $file ) {
				$values[] = '(%s, %s)';
				$args[]   = $hash;
				$args[]   = $file;
			}
			$query = 'INSERT IGNORE INTO %i (path_hash, file_path) VALUES ' . implode( ', ', $values );
			// The statement shape is built only from fixed placeholders and normalized records.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched migration write to a plugin-owned table; every identifier and value is prepared.
			$result = $wpdb->query( $wpdb->prepare( $query, $args ) );
			if ( false === $result ) {
				return new WP_Error( 'fdsb_db_files_insert', __( 'The batch files cannot be prepared in the database.', 'bouzin-download-stats-manager' ) );
			}
		}

		$file_ids = array();
		foreach ( array_chunk( array_keys( $files ), 250 ) as $hashes ) {
			$placeholders = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
			$args         = array_merge( array( $tables['files'] ), $hashes );
			$query        = "SELECT id, path_hash, file_path FROM %i WHERE path_hash IN ({$placeholders})";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed placeholder list for current migration data; every identifier and hash is prepared.
			$rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
			if ( ! is_array( $rows ) ) {
				return new WP_Error( 'fdsb_db_files_read', __( 'The file identifiers cannot be read back.', 'bouzin-download-stats-manager' ) );
			}
			foreach ( $rows as $row ) {
				$hash = sanitize_text_field( (string) $row['path_hash'] );
				if ( ! isset( $files[ $hash ] ) || $files[ $hash ] !== (string) $row['file_path'] ) {
					return new WP_Error( 'fdsb_db_hash_collision', __( 'An imported file path does not match its secure identifier.', 'bouzin-download-stats-manager' ) );
				}
				$file_ids[ $hash ] = absint( $row['id'] );
			}
		}

		foreach ( array_chunk( $records, 250 ) as $chunk ) {
			$values = array();
			$args   = array( $tables['events'] );
			foreach ( $chunk as $record ) {
				$hash    = hash( 'sha256', (string) $record['file'] );
				$file_id = isset( $file_ids[ $hash ] ) ? absint( $file_ids[ $hash ] ) : 0;
				if ( 0 === $file_id ) {
					return new WP_Error( 'fdsb_db_file_id', __( 'A file in the batch has no database identifier.', 'bouzin-download-stats-manager' ) );
				}

				$database_date = $this->normalize_database_datetime( (string) $record['date'] );
				if ( null === $database_date ) {
					$values[] = '(%d, NULL, %s, %s, %s, %d)';
				} else {
					$values[] = '(%d, %s, %s, %s, %s, %d)';
				}
				$args[] = $file_id;
				if ( null !== $database_date ) {
					$args[] = $database_date;
				}
				$args[] = substr( sanitize_text_field( (string) $record['date'] ), 0, 32 );
				$args[] = $this->sanitize_country_code( $record['country'] );
				$args[] = $this->sanitize_device_category( $record['device'] );
				$args[] = absint( $record['source_offset'] );
			}

			$query = 'INSERT IGNORE INTO %i (file_id, downloaded_at, recorded_at, country_code, device_type, source_offset) VALUES ' . implode( ', ', $values );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched migration write to a plugin-owned table; every identifier and value is prepared.
			$result = $wpdb->query( $wpdb->prepare( $query, $args ) );
			if ( false === $result ) {
				return new WP_Error( 'fdsb_db_events_insert', __( 'A batch of events cannot be stored in the database.', 'bouzin-download-stats-manager' ) );
			}
		}

		return true;
	}

	/**
	 * Insert one live or dual-written event.
	 *
	 * @param string   $date Date as stored by WordPress.
	 * @param string   $relative_path Validated relative file path.
	 * @param string   $country Country code.
	 * @param string   $device Device category.
	 * @param int|null $source_offset CSV byte offset during migration.
	 * @return bool
	 */
	private function insert_database_event( $date, $relative_path, $country, $device, $source_offset ) {
		global $wpdb;

		if ( ! $this->database_tables_exist() ) {
			return false;
		}

		$tables  = $this->get_database_table_names();
		$file_id = $this->get_database_file_id( $relative_path );
		if ( 0 === $file_id ) {
			return false;
		}

		$database_date = $this->normalize_database_datetime( $date );
		$date_sql      = null === $database_date ? 'NULL' : '%s';
		$offset_sql    = null === $source_offset ? 'NULL' : '%d';
		$insert_verb   = null === $source_offset ? 'INSERT INTO' : 'INSERT IGNORE INTO';
		$query         = "{$insert_verb} %i (file_id, downloaded_at, recorded_at, country_code, device_type, source_offset)
			VALUES (%d, {$date_sql}, %s, %s, %s, {$offset_sql})";
		$args          = array( $tables['events'], $file_id );
		if ( null !== $database_date ) {
			$args[] = $database_date;
		}
		$args[] = substr( sanitize_text_field( (string) $date ), 0, 32 );
		$args[] = $this->sanitize_country_code( $country );
		$args[] = $this->sanitize_device_category( $device );
		if ( null !== $source_offset ) {
			$args[] = absint( $source_offset );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One current download event is written to the plugin-owned table; all dynamic fragments are internal and every value is prepared.
		$result = $wpdb->query( $wpdb->prepare( $query, $args ) );
		return false !== $result;
	}

	/**
	 * Resolve or create one normalized file row.
	 *
	 * @param string $relative_path Relative file path.
	 * @return int
	 */
	private function get_database_file_id( $relative_path ) {
		global $wpdb;

		$tables = $this->get_database_table_names();
		$hash   = hash( 'sha256', $relative_path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current plugin-owned file identity is required before recording an event.
		$row    = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, file_path FROM %i WHERE path_hash = %s', $tables['files'], $hash ),
			ARRAY_A
		);
		if ( is_array( $row ) ) {
			return (string) $row['file_path'] === $relative_path ? absint( $row['id'] ) : 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert into the plugin-owned normalized file table.
		$inserted = $wpdb->query(
			$wpdb->prepare( 'INSERT IGNORE INTO %i (path_hash, file_path) VALUES (%s, %s)', $tables['files'], $hash, $relative_path )
		);
		if ( false === $inserted ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-read the current row after INSERT IGNORE to handle concurrent downloads safely.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, file_path FROM %i WHERE path_hash = %s', $tables['files'], $hash ),
			ARRAY_A
		);
		return is_array( $row ) && (string) $row['file_path'] === $relative_path ? absint( $row['id'] ) : 0;
	}

	/**
	 * Convert a valid WordPress-local journal date for a DATETIME column.
	 *
	 * Invalid legacy dates remain exportable through recorded_at but have a NULL sortable date.
	 *
	 * @param string $date Raw stored date.
	 * @return string|null
	 */
	private function normalize_database_datetime( $date ) {
		$timestamp = $this->parse_log_timestamp( $date );
		return null === $timestamp ? null : wp_date( 'Y-m-d H:i:s', $timestamp, wp_timezone() );
	}

	/**
	 * Read indexed database statistics while preserving the CSV-era result shape.
	 *
	 * @param int|null   $minimum_timestamp Inclusive lower date boundary.
	 * @param int|null   $maximum_timestamp Exclusive upper date boundary.
	 * @param string     $search File search.
	 * @param string     $country Optional two-letter country filter.
	 * @param string     $device Optional device-category filter.
	 * @param array|null $recent_downloads Three most recent matching events.
	 * @param array|null $country_counts Detected country counts after the optional device filter.
	 * @param array|null $device_counts Detected device counts after the optional country filter.
	 * @param array|null $timeline_counts Download counts indexed by local timeline bucket.
	 * @param string     $timeline_mode Timeline grouping: day, week, month, or year.
	 * @return array<string,array{count:int,last_download:int|null,last_country:string,last_device:string}>
	 */
	private function read_database_statistics( $minimum_timestamp, $maximum_timestamp, $search, $country = '', $device = '', &$recent_downloads = null, &$country_counts = null, &$device_counts = null, &$timeline_counts = null, $timeline_mode = 'year' ) {
		global $wpdb;

		$recent_downloads = array();
		$country_counts   = array();
		$device_counts    = array();
		$timeline_counts  = array();
		if ( ! $this->database_tables_exist() ) {
			return array();
		}

		$tables          = $this->get_database_table_names();
		$base_conditions = array();
		$base_values     = array();
		if ( null !== $minimum_timestamp ) {
			$base_conditions[] = 'e.downloaded_at >= %s';
			$base_values[]     = wp_date( 'Y-m-d H:i:s', $minimum_timestamp, wp_timezone() );
		}
		if ( null !== $maximum_timestamp ) {
			$base_conditions[] = 'e.downloaded_at < %s';
			$base_values[]     = wp_date( 'Y-m-d H:i:s', $maximum_timestamp, wp_timezone() );
		}
		if ( '' !== $search ) {
			$base_conditions[] = 'f.file_path LIKE %s';
			$base_values[]     = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$facet_where = empty( $base_conditions ) ? '' : ' WHERE ' . implode( ' AND ', $base_conditions );
		$facet_query = "SELECT e.country_code, e.device_type, COUNT(e.id) AS event_count
			FROM %i e INNER JOIN %i f ON f.id = e.file_id{$facet_where}
			GROUP BY e.country_code, e.device_type";
		$facet_args  = array_merge( array( $tables['events'], $tables['files'] ), $base_values );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live filter facets from plugin-owned tables; fixed conditions and all filter values are prepared.
		$facet_rows = $wpdb->get_results( $wpdb->prepare( $facet_query, $facet_args ), ARRAY_A );
		if ( is_array( $facet_rows ) ) {
			foreach ( $facet_rows as $facet_row ) {
				$count        = absint( $facet_row['event_count'] );
				$facet_country = $this->sanitize_country_code( $facet_row['country_code'] );
				$facet_device  = $this->sanitize_device_category( $facet_row['device_type'] );
				if ( '' !== $facet_country && $count > 0 && ( '' === $device || $device === $facet_device ) ) {
					$country_counts[ $facet_country ] = isset( $country_counts[ $facet_country ] )
						? $country_counts[ $facet_country ] + $count
						: $count;
				}
				if ( in_array( $facet_device, array( 'desktop', 'mobile' ), true ) && $count > 0 && ( '' === $country || $country === $facet_country ) ) {
					$device_counts[ $facet_device ] = isset( $device_counts[ $facet_device ] )
						? $device_counts[ $facet_device ] + $count
						: $count;
				}
			}
		}

		$conditions = $base_conditions;
		$values     = $base_values;
		if ( '' !== $country ) {
			$conditions[] = 'e.country_code = %s';
			$values[]     = $country;
		}
		if ( '' !== $device ) {
			$conditions[] = 'e.device_type = %s';
			$values[]     = $device;
		}
		$where = empty( $conditions ) ? '' : ' WHERE ' . implode( ' AND ', $conditions );

		$timeline_expression   = $this->get_database_timeline_expression( $timeline_mode );
		$timeline_conditions   = $conditions;
		$timeline_conditions[] = 'e.downloaded_at IS NOT NULL';
		$timeline_where        = ' WHERE ' . implode( ' AND ', $timeline_conditions );
		$timeline_query        = "SELECT {$timeline_expression} AS bucket_key, COUNT(e.id) AS event_count
			FROM %i e INNER JOIN %i f ON f.id = e.file_id{$timeline_where}
			GROUP BY bucket_key ORDER BY bucket_key ASC";
		$timeline_args         = array_merge( array( $tables['events'], $tables['files'] ), $values );
		// The grouping expression is selected only from the fixed allowlist in get_database_timeline_expression().
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live chart totals from plugin-owned tables; identifiers and all filter values are prepared.
		$timeline_rows = $wpdb->get_results( $wpdb->prepare( $timeline_query, $timeline_args ), ARRAY_A );
		if ( is_array( $timeline_rows ) ) {
			foreach ( $timeline_rows as $timeline_row ) {
				$bucket_key = sanitize_text_field( (string) $timeline_row['bucket_key'] );
				$count      = absint( $timeline_row['event_count'] );
				if ( preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $bucket_key ) && $count > 0 ) {
					$timeline_counts[ $bucket_key ] = $count;
				}
			}
		}

		$query = "SELECT f.id AS file_id, f.file_path, COUNT(e.id) AS download_count,
			MAX(e.downloaded_at) AS last_download,
			MAX(CONCAT(REPLACE(REPLACE(REPLACE(e.downloaded_at, '-', ''), ' ', ''), ':', ''), LPAD(e.id, 20, '0'))) AS latest_key
			FROM %i f INNER JOIN %i e ON e.file_id = f.id{$where}
			GROUP BY f.id, f.file_path";
		$args  = array_merge( array( $tables['files'], $tables['events'] ), $values );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live statistics from plugin-owned tables; fixed conditions and all filter values are prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$statistics = array();
		$latest_ids = array();
		foreach ( $rows as $row ) {
			$file = (string) $row['file_path'];
			$file = $this->validate_relative_path( $file );
			if ( is_wp_error( $file ) ) {
				continue;
			}

			$timestamp = '' === (string) $row['last_download'] ? null : $this->parse_log_timestamp( (string) $row['last_download'] );
			$statistics[ $file ] = array(
				'count'         => absint( $row['download_count'] ),
				'last_download' => $timestamp,
				'last_country'  => '',
				'last_device'   => '',
			);

			$latest_key = (string) $row['latest_key'];
			if ( strlen( $latest_key ) >= 20 ) {
				$latest_id = absint( substr( $latest_key, -20 ) );
				if ( $latest_id > 0 ) {
					$latest_ids[ $latest_id ] = $file;
				}
			}
		}

		foreach ( array_chunk( array_keys( $latest_ids ), 250 ) as $ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$args         = array_merge( array( $tables['events'] ), $ids );
			$query        = "SELECT id, country_code, device_type FROM %i WHERE id IN ({$placeholders})";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed ID placeholder list for current metadata; all identifiers and IDs are prepared.
			$metadata_rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
			if ( ! is_array( $metadata_rows ) ) {
				continue;
			}
			foreach ( $metadata_rows as $metadata ) {
				$id = absint( $metadata['id'] );
				if ( isset( $latest_ids[ $id ], $statistics[ $latest_ids[ $id ] ] ) ) {
					$file = $latest_ids[ $id ];
					$statistics[ $file ]['last_country'] = $this->sanitize_country_code( $metadata['country_code'] );
					$statistics[ $file ]['last_device']  = $this->sanitize_device_category( $metadata['device_type'] );
				}
			}
		}

		$recent_conditions   = $conditions;
		$recent_conditions[] = 'e.downloaded_at IS NOT NULL';
		$recent_where        = ' WHERE ' . implode( ' AND ', $recent_conditions );
		$recent_query        = "SELECT f.file_path, e.downloaded_at, e.country_code, e.device_type
			FROM %i e INNER JOIN %i f ON f.id = e.file_id{$recent_where}
			ORDER BY e.downloaded_at DESC, e.id DESC LIMIT 3";
		$recent_args         = array_merge( array( $tables['events'], $tables['files'] ), $values );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live recent-download data; fixed conditions and all filter values are prepared.
		$recent_rows = $wpdb->get_results( $wpdb->prepare( $recent_query, $recent_args ), ARRAY_A );
		if ( is_array( $recent_rows ) ) {
			foreach ( $recent_rows as $row ) {
				$file      = $this->validate_relative_path( (string) $row['file_path'] );
				$timestamp = $this->parse_log_timestamp( (string) $row['downloaded_at'] );
				if ( is_wp_error( $file ) || null === $timestamp ) {
					continue;
				}
				$recent_downloads[] = array(
					'file'      => $file,
					'timestamp' => $timestamp,
					'country'   => $this->sanitize_country_code( $row['country_code'] ),
					'device'    => $this->sanitize_device_category( $row['device_type'] ),
				);
			}
		}

		return $statistics;
	}

	/**
	 * Return years represented in the active database, newest first.
	 *
	 * @return array<int,int>
	 */
	private function get_database_years() {
		global $wpdb;

		if ( ! $this->database_tables_exist() ) {
			return array();
		}

		$tables = $this->get_database_table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Available years must reflect current rows in the plugin-owned event table.
		$years  = $wpdb->get_col(
			$wpdb->prepare( 'SELECT DISTINCT YEAR(downloaded_at) FROM %i WHERE downloaded_at IS NOT NULL ORDER BY YEAR(downloaded_at) DESC', $tables['events'] )
		);

		return array_values(
			array_filter(
				array_map( 'absint', is_array( $years ) ? $years : array() ),
				static function ( $year ) {
					return $year >= 1970 && $year <= 9999;
				}
			)
		);
	}

	/**
	 * Copy the plugin-owned journal from the 1.6.1 directory to the required directory.
	 *
	 * The legacy journal is deliberately retained as a safety copy. It is never moved or
	 * deleted during an upgrade.
	 *
	 * @return true|WP_Error
	 */
	private function migrate_log_storage() {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'fdsb_upload_dir', __( 'The WordPress uploads directory is unavailable.', 'bouzin-download-stats-manager' ) );
		}

		$new_directory    = trailingslashit( $upload['basedir'] ) . $this->log_directory;
		$legacy_directory = trailingslashit( $upload['basedir'] ) . $this->legacy_log_directory;
		$new_path         = trailingslashit( $new_directory ) . 'journal.csv';
		$temp_path        = $new_path . '.tmp';
		$legacy_path      = trailingslashit( $legacy_directory ) . 'journal.csv';

		if ( ! is_file( $legacy_path ) ) {
			return true;
		}

		if ( ! is_readable( $legacy_path ) ) {
			return new WP_Error( 'fdsb_legacy_log_unreadable', __( 'The historical log cannot be read.', 'bouzin-download-stats-manager' ) );
		}

		if ( is_file( $new_path ) ) {
			$new_size    = wp_filesize( $new_path );
			$legacy_size = wp_filesize( $legacy_path );

			if ( 0 !== $new_size || 0 === $legacy_size ) {
				return true;
			}

			wp_delete_file( $new_path );
		}

		if ( ! is_dir( $new_directory ) && ! wp_mkdir_p( $new_directory ) ) {
			return new WP_Error( 'fdsb_log_dir', __( 'The log directory cannot be created.', 'bouzin-download-stats-manager' ) );
		}

		// A byte-for-byte copy preserves the existing CSV journal without rewriting user data.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( ! copy( $legacy_path, $temp_path ) || ! is_file( $temp_path ) ) {
			wp_delete_file( $temp_path );
			return new WP_Error( 'fdsb_log_migration', __( 'The historical log cannot be copied to its new location.', 'bouzin-download-stats-manager' ) );
		}

		$legacy_size = wp_filesize( $legacy_path );
		$new_size    = wp_filesize( $temp_path );
		if ( false !== $legacy_size && false !== $new_size && $legacy_size !== $new_size ) {
			wp_delete_file( $temp_path );
			return new WP_Error( 'fdsb_log_migration', __( 'The historical log copy is incomplete.', 'bouzin-download-stats-manager' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $temp_path, $new_path ) ) {
			wp_delete_file( $temp_path );
			return new WP_Error( 'fdsb_log_migration', __( 'The historical log cannot be activated at its new location.', 'bouzin-download-stats-manager' ) );
		}

		return true;
	}

	/**
	 * Migrate legacy records, removing IP addresses and user agents.
	 *
	 * @return void
	 */
	private function migrate_legacy_log() {
		$path = $this->get_log_path( false );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return;
		}

		$temp_path   = $path . '.tmp';
		$backup_path = $path . '.bak';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$source = fopen( $path, 'rb' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$target = fopen( $temp_path, 'wb' );
		if ( false === $source || false === $target ) {
			if ( is_resource( $source ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $source );
			}
			if ( is_resource( $target ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $target );
			}
			wp_delete_file( $temp_path );
			return;
		}

		while ( false !== ( $line = fgets( $source ) ) ) {
			$record = $this->parse_log_line( $line );
			if ( null !== $record ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
				fputcsv( $target, array( $record['date'], $record['file'] ), ',', '"', '' );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $source );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $target );

		wp_delete_file( $backup_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! rename( $path, $backup_path ) ) {
			wp_delete_file( $temp_path );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( rename( $temp_path, $path ) ) {
			wp_delete_file( $backup_path );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		rename( $backup_path, $path );
		wp_delete_file( $temp_path );
	}

	/**
	 * Ensure private-ish log storage and web-server deny files exist.
	 *
	 * @return string|WP_Error Log path or error.
	 */
	private function ensure_log_storage() {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'fdsb_upload_dir', __( 'The WordPress uploads directory is unavailable.', 'bouzin-download-stats-manager' ) );
		}

		$migrated = $this->migrate_log_storage();
		if ( is_wp_error( $migrated ) ) {
			return $migrated;
		}

		$directory = trailingslashit( $upload['basedir'] ) . $this->log_directory;
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return new WP_Error( 'fdsb_log_dir', __( 'The log directory cannot be created.', 'bouzin-download-stats-manager' ) );
		}

		$protection_files = array(
			'index.html' => '',
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);

		foreach ( $protection_files as $filename => $contents ) {
			$file = trailingslashit( $directory ) . $filename;
			if ( ! file_exists( $file ) ) {
				// Runtime protection files must be written to the uploads directory.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $file, $contents, LOCK_EX );
			}
		}

		$log_path = trailingslashit( $directory ) . 'journal.csv';
		if ( ! file_exists( $log_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = fopen( $log_path, 'ab' );
			if ( false === $handle ) {
				return new WP_Error( 'fdsb_log_file', __( 'The log file cannot be created.', 'bouzin-download-stats-manager' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		return $log_path;
	}

	/**
	 * Get log path.
	 *
	 * @param bool $create Whether to create storage.
	 * @return string|WP_Error
	 */
	private function get_log_path( $create ) {
		if ( $create ) {
			return $this->ensure_log_storage();
		}

		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'fdsb_upload_dir', __( 'The WordPress uploads directory is unavailable.', 'bouzin-download-stats-manager' ) );
		}

		$current_path = trailingslashit( $upload['basedir'] ) . $this->log_directory . '/journal.csv';
		$legacy_path  = trailingslashit( $upload['basedir'] ) . $this->legacy_log_directory . '/journal.csv';

		if ( ! is_file( $current_path ) && is_file( $legacy_path ) ) {
			return $legacy_path;
		}

		return $current_path;
	}

	/**
	 * Check whether a current or legacy journal contains data that must be preserved.
	 *
	 * @return bool
	 */
	private function has_historical_csv_data() {
		$path = $this->get_log_path( false );
		if ( is_wp_error( $path ) || ! is_file( $path ) ) {
			return false;
		}

		$size = wp_filesize( $path );
		return false !== $size && $size > 0;
	}

	/**
	 * Keep current and legacy statistics storage unreachable through the public endpoint.
	 *
	 * This remains enforced even when the entire WordPress uploads directory is monitored
	 * and an administrator has allowed the CSV extension for unrelated public files.
	 *
	 * @param string $file_path Canonical requested file path.
	 * @return bool
	 */
	private function is_protected_statistics_path( $file_path ) {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) || ! is_string( $upload['basedir'] ) ) {
			return false;
		}

		foreach ( array( $this->log_directory, $this->legacy_log_directory ) as $directory_name ) {
			$directory_real = realpath( trailingslashit( $upload['basedir'] ) . $directory_name );
			if (
				false !== $directory_real
				&& $this->path_is_within( $file_path, trailingslashit( wp_normalize_path( $directory_real ) ) )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate a path relative to ABSPATH.
	 *
	 * @param string $path Raw path.
	 * @return string|WP_Error
	 */
	private function validate_relative_path( $path ) {
		if ( false !== strpos( $path, "\0" ) ) {
			return new WP_Error( 'fdsb_invalid_path' );
		}

		$path = sanitize_text_field( $path );
		$path = trim( wp_normalize_path( $path ), "/ \t\n\r\0\x0B" );

		if ( '' === $path || false !== strpos( $path, '://' ) || false !== strpos( $path, '?' ) || false !== strpos( $path, '#' ) ) {
			return new WP_Error( 'fdsb_invalid_path' );
		}

		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return new WP_Error( 'fdsb_invalid_path' );
			}
		}

		return implode( '/', $segments );
	}

	/**
	 * Create or validate a monitored directory below the WordPress installation root.
	 *
	 * Automatic creation is intentionally refused inside WordPress core, plugin, theme,
	 * and private statistics locations. Existing custom directories remain supported.
	 *
	 * @param string $folder Validated or raw relative folder path.
	 * @return string|WP_Error Canonical directory path or an error.
	 */
	private function ensure_monitored_folder( $folder ) {
		$folder = $this->validate_relative_path( $folder );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		$root_real = realpath( ABSPATH );
		if ( false === $root_real ) {
			return new WP_Error( 'fdsb_folder_root', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
		}

		$root_real = trailingslashit( wp_normalize_path( $root_real ) );
		$target    = wp_normalize_path( trailingslashit( ABSPATH ) . $folder );

		if ( is_dir( $target ) ) {
			$target_real = realpath( $target );
			if ( false === $target_real || ! $this->path_is_within_or_same( $target_real, $root_real ) ) {
				return new WP_Error( 'fdsb_folder_outside', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
			}

			return wp_normalize_path( $target_real );
		}

		if ( file_exists( $target ) || is_link( $target ) || $this->is_reserved_folder_for_creation( $folder ) ) {
			return new WP_Error( 'fdsb_folder_reserved', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
		}

		$existing_parent = $this->get_existing_parent_directory( $target );
		$parent_real     = realpath( $existing_parent );
		if ( false === $parent_real || ! $this->path_is_within_or_same( $parent_real, $root_real ) ) {
			return new WP_Error( 'fdsb_folder_parent', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
		}

		if ( ! wp_mkdir_p( $target ) ) {
			return new WP_Error( 'fdsb_folder_create', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
		}

		$target_real = realpath( $target );
		if ( false === $target_real || ! is_dir( $target_real ) || ! $this->path_is_within_or_same( $target_real, $root_real ) ) {
			return new WP_Error( 'fdsb_folder_verify', __( 'The monitored folder cannot be created safely. Check the path and server permissions.', 'bouzin-download-stats-manager' ) );
		}

		return wp_normalize_path( $target_real );
	}

	/**
	 * Resolve the WordPress Media Library uploads directory as a monitored relative path.
	 *
	 * @param bool $create Whether to create the uploads directory when it is missing.
	 * @return string|WP_Error Relative uploads path or an error.
	 */
	private function get_media_library_folder( $create ) {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) || ! is_string( $upload['basedir'] ) ) {
			return new WP_Error( 'fdsb_media_uploads', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
		}

		$root    = trailingslashit( wp_normalize_path( ABSPATH ) );
		$basedir = untrailingslashit( wp_normalize_path( $upload['basedir'] ) );
		if ( ! $this->path_is_within( $basedir, $root ) ) {
			return new WP_Error( 'fdsb_media_outside', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
		}

		$folder = $this->validate_relative_path( substr( $basedir, strlen( $root ) ) );
		if ( is_wp_error( $folder ) ) {
			return new WP_Error( 'fdsb_media_relative', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
		}

		if ( $create ) {
			$created = $this->ensure_monitored_folder( $folder );
			if ( is_wp_error( $created ) ) {
				return new WP_Error( 'fdsb_media_create', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
			}
		} elseif ( is_dir( $basedir ) ) {
			$root_real    = realpath( ABSPATH );
			$basedir_real = realpath( $basedir );
			if (
				false === $root_real
				|| false === $basedir_real
				|| ! $this->path_is_within_or_same( $basedir_real, trailingslashit( wp_normalize_path( $root_real ) ) )
			) {
				return new WP_Error( 'fdsb_media_canonical', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
			}
		} else {
			$root_real   = realpath( ABSPATH );
			$parent_real = realpath( $this->get_existing_parent_directory( $basedir ) );
			if (
				file_exists( $basedir )
				|| is_link( $basedir )
				|| $this->is_reserved_folder_for_creation( $folder )
				|| false === $root_real
				|| false === $parent_real
				|| ! $this->path_is_within_or_same( $parent_real, trailingslashit( wp_normalize_path( $root_real ) ) )
			) {
				return new WP_Error( 'fdsb_media_invalid', __( 'The WordPress Media Library uploads folder cannot be used by this plugin.', 'bouzin-download-stats-manager' ) );
			}
		}

		return $folder;
	}

	/**
	 * Find the closest existing parent of a path without creating anything.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private function get_existing_parent_directory( $path ) {
		$parent = wp_normalize_path( $path );
		while ( ! file_exists( $parent ) && ! is_link( $parent ) ) {
			$next = wp_normalize_path( dirname( $parent ) );
			if ( $next === $parent ) {
				break;
			}
			$parent = $next;
		}

		return $parent;
	}

	/**
	 * Refuse automatic directory creation in sensitive WordPress locations.
	 *
	 * @param string $folder Valid relative folder path.
	 * @return bool
	 */
	private function is_reserved_folder_for_creation( $folder ) {
		$folder   = strtolower( trim( wp_normalize_path( $folder ), '/' ) );
		$reserved = array(
			'wp-admin',
			'wp-includes',
			'wp-content/plugins',
			'wp-content/themes',
			'wp-content/mu-plugins',
		);

		$upload = wp_upload_dir( null, false );
		if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) && is_string( $upload['basedir'] ) ) {
			$root    = trailingslashit( wp_normalize_path( ABSPATH ) );
			$basedir = untrailingslashit( wp_normalize_path( $upload['basedir'] ) );
			if ( $this->path_is_within( $basedir, $root ) ) {
				$uploads_relative = strtolower( trim( substr( $basedir, strlen( $root ) ), '/' ) );
				$reserved[]       = trailingslashit( $uploads_relative ) . strtolower( $this->log_directory );
				$reserved[]       = trailingslashit( $uploads_relative ) . strtolower( $this->legacy_log_directory );
			}
		}

		foreach ( $reserved as $reserved_folder ) {
			if ( $folder === $reserved_folder || 0 === strpos( $folder, trailingslashit( $reserved_folder ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sanitize comma-separated extensions.
	 *
	 * @param string $extensions Raw extensions.
	 * @return string|WP_Error
	 */
	private function sanitize_extensions( $extensions ) {
		$items = preg_split( '/[\s,]+/', strtolower( sanitize_text_field( $extensions ) ) );
		$valid = array();

		$forbidden = $this->get_forbidden_extensions();

		foreach ( (array) $items as $item ) {
			$item = ltrim( trim( $item ), '.' );
			if ( '' === $item ) {
				continue;
			}
			if ( ! preg_match( '/^[a-z0-9]{1,16}$/', $item ) || in_array( $item, $forbidden, true ) ) {
				return new WP_Error( 'fdsb_invalid_extension' );
			}
			$valid[] = $item;
		}

		$valid = array_values( array_unique( $valid ) );
		if ( empty( $valid ) ) {
			return new WP_Error( 'fdsb_invalid_extension' );
		}

		return implode( ', ', $valid );
	}

	/**
	 * Get extensions that must never be exposed through the public endpoint.
	 *
	 * @return array<int,string>
	 */
	private function get_forbidden_extensions() {
		return array(
			'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'inc',
			'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh', 'fish', 'bat', 'cmd', 'com',
			'exe', 'dll', 'so', 'dylib', 'msi', 'env', 'ini', 'conf', 'config', 'htaccess',
			'key', 'pem', 'crt', 'sql',
		);
	}

	/**
	 * Get configured folder with a safe fallback.
	 *
	 * @return string
	 */
	private function get_configured_folder() {
		$folder = $this->validate_relative_path( (string) get_option( $this->option_folder, $this->default_folder ) );
		return is_wp_error( $folder ) ? $this->default_folder : $folder;
	}

	/**
	 * Get allowed extension list.
	 *
	 * @return array<int,string>
	 */
	private function get_allowed_extensions() {
		$extensions = $this->sanitize_extensions( (string) get_option( $this->option_ext, $this->default_ext ) );
		if ( is_wp_error( $extensions ) ) {
			$extensions = $this->default_ext;
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', $extensions ) ) ) );
	}

	/**
	 * Get period labels.
	 *
	 * @return array<string,string>
	 */
	private function get_period_labels() {
		$labels = array(
			'all' => __( 'All dates', 'bouzin-download-stats-manager' ),
			'1m'  => __( '1 month', 'bouzin-download-stats-manager' ),
			'3m'  => __( '3 months', 'bouzin-download-stats-manager' ),
			'6m'  => __( '6 months', 'bouzin-download-stats-manager' ),
			'1y'  => __( '1 year', 'bouzin-download-stats-manager' ),
		);

		if ( 'database' === $this->get_storage_mode() ) {
			foreach ( $this->get_database_years() as $year ) {
				$labels[ 'year-' . $year ] = sprintf(
					/* translators: %d: four-digit year. */
					__( 'Year %d', 'bouzin-download-stats-manager' ),
					$year
				);
			}
		}

		return $labels;
	}

	/**
	 * Resolve period minimum timestamp and label.
	 *
	 * @param string $period Period key.
	 * @return array{minimum_timestamp:int|null,maximum_timestamp:int|null,label:string}
	 */
	private function get_period_data( $period ) {
		$labels = $this->get_period_labels();
		$modify = array(
			'1m' => '-1 month',
			'3m' => '-3 months',
			'6m' => '-6 months',
			'1y' => '-1 year',
		);

		$minimum = null;
		$maximum = null;
		if ( isset( $modify[ $period ] ) ) {
			$minimum = current_datetime()->modify( $modify[ $period ] )->getTimestamp();
		} elseif ( preg_match( '/^year-([0-9]{4})$/', $period, $matches ) ) {
			$year = absint( $matches[1] );
			if ( $year >= 1970 && $year <= 9999 ) {
				$start   = new DateTimeImmutable( $year . '-01-01 00:00:00', wp_timezone() );
				$minimum = $start->getTimestamp();
				$maximum = $start->modify( '+1 year' )->getTimestamp();
			}
		}

		return array(
			'minimum_timestamp' => $minimum,
			'maximum_timestamp' => $maximum,
			'label'             => isset( $labels[ $period ] ) ? $labels[ $period ] : $labels['all'],
		);
	}

	/**
	 * Select a readable timeline scale for the current period.
	 *
	 * @param string $period Validated period key.
	 * @return string One of day, week, month, or year.
	 */
	private function get_timeline_mode( $period ) {
		if ( '1m' === $period ) {
			return 'day';
		}
		if ( in_array( $period, array( '3m', '6m' ), true ) ) {
			return 'week';
		}
		if ( '1y' === $period || preg_match( '/^year-[0-9]{4}$/', $period ) ) {
			return 'month';
		}
		return 'year';
	}

	/**
	 * Return an allowlisted SQL expression that uses WordPress-local DATETIME values.
	 *
	 * @param string $mode Timeline grouping.
	 * @return string Fixed SQL expression.
	 */
	private function get_database_timeline_expression( $mode ) {
		switch ( $mode ) {
			case 'day':
				return 'DATE(e.downloaded_at)';
			case 'week':
				return 'DATE_SUB(DATE(e.downloaded_at), INTERVAL WEEKDAY(e.downloaded_at) DAY)';
			case 'month':
				return "DATE_FORMAT(e.downloaded_at, '%%Y-%%m-01')";
			case 'year':
			default:
				return "DATE_FORMAT(e.downloaded_at, '%%Y-01-01')";
		}
	}

	/**
	 * Convert an event timestamp to the first local day of its chart bucket.
	 *
	 * @param int    $timestamp Event timestamp.
	 * @param string $mode Timeline grouping.
	 * @return string Bucket key in Y-m-d format, or an empty string.
	 */
	private function get_timeline_bucket_key( $timestamp, $mode ) {
		if ( ! in_array( $mode, array( 'day', 'week', 'month', 'year' ), true ) ) {
			return '';
		}

		$date = ( new DateTimeImmutable( '@' . absint( $timestamp ) ) )->setTimezone( wp_timezone() );
		$date = $date->setTime( 0, 0, 0 );
		if ( 'week' === $mode ) {
			$date = $date->modify( '-' . ( (int) $date->format( 'N' ) - 1 ) . ' days' );
		} elseif ( 'month' === $mode ) {
			$date = $date->modify( 'first day of this month' );
		} elseif ( 'year' === $mode ) {
			$date = $date->setDate( (int) $date->format( 'Y' ), 1, 1 );
		}

		return $date->format( 'Y-m-d' );
	}

	/**
	 * Build consecutive chart points, including empty buckets inside finite periods.
	 *
	 * @param array<string,int>   $counts Counts indexed by bucket key.
	 * @param string              $mode Timeline grouping.
	 * @param array<string,mixed> $period_data Resolved period boundaries.
	 * @return array<int,array{key:string,label:string,count:int}>
	 */
	private function get_timeline_points( $counts, $mode, $period_data ) {
		$normalized = array();
		foreach ( $counts as $key => $count ) {
			$key   = sanitize_text_field( (string) $key );
			$count = absint( $count );
			if ( preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $key ) && $count > 0 ) {
				$normalized[ $key ] = $count;
			}
		}
		if ( empty( $normalized ) ) {
			return array();
		}

		ksort( $normalized, SORT_STRING );
		$keys          = array_keys( $normalized );
		$timezone      = wp_timezone();
		$first_data    = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) reset( $keys ), $timezone );
		$last_data     = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) end( $keys ), $timezone );
		$minimum       = isset( $period_data['minimum_timestamp'] ) ? $period_data['minimum_timestamp'] : null;
		$maximum       = isset( $period_data['maximum_timestamp'] ) ? $period_data['maximum_timestamp'] : null;
		$start_key     = null !== $minimum ? $this->get_timeline_bucket_key( $minimum, $mode ) : (string) reset( $keys );
		$current       = current_datetime()->getTimestamp();
		$end_timestamp = null === $minimum && null === $maximum
			? ( false === $last_data ? $current : $last_data->getTimestamp() )
			: max( $current, false === $last_data ? 0 : $last_data->getTimestamp() );
		if ( null !== $maximum ) {
			$end_timestamp = min( $end_timestamp, max( 0, (int) $maximum - 1 ) );
		}
		$end_key = $this->get_timeline_bucket_key( $end_timestamp, $mode );
		$start   = DateTimeImmutable::createFromFormat( '!Y-m-d', $start_key, $timezone );
		$end     = DateTimeImmutable::createFromFormat( '!Y-m-d', $end_key, $timezone );
		if ( false === $first_data || false === $last_data || false === $start || false === $end || $start > $end ) {
			return array();
		}

		$increments = array(
			'day'   => '+1 day',
			'week'  => '+1 week',
			'month' => '+1 month',
			'year'  => '+1 year',
		);
		$points     = array();
		$cursor     = $start;
		$limit      = 'year' === $mode ? 200 : 400;
		while ( $cursor <= $end && count( $points ) < $limit ) {
			$key      = $cursor->format( 'Y-m-d' );
			$points[] = array(
				'key'   => $key,
				'label' => $this->get_timeline_point_label( $key, $mode ),
				'count' => isset( $normalized[ $key ] ) ? $normalized[ $key ] : 0,
			);
			$cursor = $cursor->modify( $increments[ $mode ] );
		}

		// Extremely sparse multi-century data remains readable without creating thousands of SVG nodes.
		if ( $cursor <= $end ) {
			$points = array();
			foreach ( $normalized as $key => $count ) {
				$points[] = array(
					'key'   => $key,
					'label' => $this->get_timeline_point_label( $key, $mode ),
					'count' => $count,
				);
			}
		}

		return $points;
	}

	/**
	 * Format one local bucket label.
	 *
	 * @param string $key Bucket key.
	 * @param string $mode Timeline grouping.
	 * @return string Localized label.
	 */
	private function get_timeline_point_label( $key, $mode ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $key, wp_timezone() );
		if ( false === $date ) {
			return '';
		}
		if ( 'day' === $mode ) {
			return wp_date( 'j M Y', $date->getTimestamp(), wp_timezone() );
		}
		if ( 'week' === $mode ) {
			return sprintf(
				/* translators: %s: first day of the displayed week. */
				__( 'Week of %s', 'bouzin-download-stats-manager' ),
				wp_date( 'j M Y', $date->getTimestamp(), wp_timezone() )
			);
		}
		if ( 'month' === $mode ) {
			return wp_date( 'M Y', $date->getTimestamp(), wp_timezone() );
		}
		return wp_date( 'Y', $date->getTimestamp(), wp_timezone() );
	}

	/**
	 * Get the short, localized grouping label displayed in the chart header.
	 *
	 * @param string $mode Timeline grouping.
	 * @return string Grouping label.
	 */
	private function get_timeline_grouping_label( $mode ) {
		$labels = array(
			'day'   => __( 'Daily', 'bouzin-download-stats-manager' ),
			'week'  => __( 'Weekly', 'bouzin-download-stats-manager' ),
			'month' => __( 'Monthly', 'bouzin-download-stats-manager' ),
			'year'  => __( 'Yearly', 'bouzin-download-stats-manager' ),
		);
		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : $labels['year'];
	}

	/**
	 * Render a local, dependency-free and screen-reader-friendly SVG timeline.
	 *
	 * @param array<int,array{key:string,label:string,count:int}> $points Chart points.
	 * @param string                                               $mode Timeline grouping.
	 * @return void
	 */
	private function render_download_timeline( $points, $mode ) {
		if ( empty( $points ) ) {
			return;
		}

		$maximum_count = max( array_column( $points, 'count' ) );
		if ( $maximum_count <= 0 ) {
			return;
		}

		$axis_step   = max( 1, (int) ceil( $maximum_count / 4 ) );
		$axis_max    = $axis_step * 4;
		$plot_left   = 76;
		$plot_right  = 976;
		$plot_top    = 24;
		$plot_bottom = 232;
		$plot_width  = $plot_right - $plot_left;
		$plot_height = $plot_bottom - $plot_top;
		$point_total = count( $points );
		$coordinates = array();
		foreach ( $points as $index => $point ) {
			$x = 1 === $point_total
				? $plot_left + ( $plot_width / 2 )
				: $plot_left + ( $index * $plot_width / ( $point_total - 1 ) );
			$y = $plot_bottom - ( absint( $point['count'] ) / $axis_max * $plot_height );
			$coordinates[] = array(
				'x'     => number_format( $x, 2, '.', '' ),
				'y'     => number_format( $y, 2, '.', '' ),
				'label' => sanitize_text_field( (string) $point['label'] ),
				'count' => absint( $point['count'] ),
			);
		}

		$line_path = '';
		foreach ( $coordinates as $index => $coordinate ) {
			$line_path .= ( 0 === $index ? 'M ' : ' L ' ) . $coordinate['x'] . ' ' . $coordinate['y'];
		}
		$first_coordinate = reset( $coordinates );
		$last_coordinate  = end( $coordinates );
		$area_path        = 'M ' . $first_coordinate['x'] . ' ' . $plot_bottom . ' L ';
		$area_path       .= implode(
			' L ',
			array_map(
				static function ( $coordinate ) {
					return $coordinate['x'] . ' ' . $coordinate['y'];
				},
				$coordinates
			)
		);
		$area_path  .= ' L ' . $last_coordinate['x'] . ' ' . $plot_bottom . ' Z';
		$grouping    = $this->get_timeline_grouping_label( $mode );
		$description = sprintf(
			/* translators: %s: timeline grouping, for example Daily or Monthly. */
			__( 'Downloads over time for the current selection. Grouping: %s.', 'bouzin-download-stats-manager' ),
			$grouping
		);
		$label_step = max( 1, (int) ceil( $point_total / 7 ) );
		?>
		<section class="fdsb-chart-panel" aria-labelledby="fdsb-timeline-heading">
			<div class="fdsb-chart-header">
				<div>
					<h2 id="fdsb-timeline-heading"><span aria-hidden="true">📊</span> <?php echo esc_html__( 'Download evolution', 'bouzin-download-stats-manager' ); ?></h2>
					<p><?php echo esc_html( $description ); ?></p>
				</div>
				<span class="fdsb-chart-badge"><?php echo esc_html( $grouping ); ?></span>
			</div>
			<div class="fdsb-chart-scroll">
				<svg class="fdsb-chart" viewBox="0 0 1000 285" role="img" aria-labelledby="fdsb-timeline-svg-title fdsb-timeline-svg-description">
					<title id="fdsb-timeline-svg-title"><?php echo esc_html__( 'Download evolution', 'bouzin-download-stats-manager' ); ?></title>
					<desc id="fdsb-timeline-svg-description"><?php echo esc_html( $description ); ?></desc>
					<defs>
						<linearGradient id="fdsb-chart-area-gradient" x1="0" x2="0" y1="0" y2="1">
							<stop offset="0%" stop-color="#2271b1" stop-opacity="0.28"></stop>
							<stop offset="100%" stop-color="#2271b1" stop-opacity="0.02"></stop>
						</linearGradient>
					</defs>
					<?php for ( $grid_index = 0; $grid_index <= 4; ++$grid_index ) : ?>
						<?php
						$grid_y     = $plot_top + ( $grid_index * $plot_height / 4 );
						$grid_value = $axis_max - ( $grid_index * $axis_step );
						?>
						<line class="fdsb-chart-grid" x1="<?php echo esc_attr( $plot_left ); ?>" x2="<?php echo esc_attr( $plot_right ); ?>" y1="<?php echo esc_attr( number_format( $grid_y, 2, '.', '' ) ); ?>" y2="<?php echo esc_attr( number_format( $grid_y, 2, '.', '' ) ); ?>"></line>
						<text class="fdsb-chart-y-label" x="<?php echo esc_attr( $plot_left - 12 ); ?>" y="<?php echo esc_attr( number_format( $grid_y + 4, 2, '.', '' ) ); ?>" text-anchor="end"><?php echo esc_html( number_format_i18n( $grid_value ) ); ?></text>
					<?php endfor; ?>
					<path class="fdsb-chart-area" d="<?php echo esc_attr( $area_path ); ?>"></path>
					<path class="fdsb-chart-line" d="<?php echo esc_attr( $line_path ); ?>"></path>
					<?php foreach ( $coordinates as $index => $coordinate ) : ?>
						<?php
						$point_description = sprintf(
							/* translators: 1: period label, 2: localized download count. */
							_n( '%1$s: %2$s download', '%1$s: %2$s downloads', $coordinate['count'], 'bouzin-download-stats-manager' ),
							$coordinate['label'],
							number_format_i18n( $coordinate['count'] )
						);
						?>
						<circle class="fdsb-chart-point" cx="<?php echo esc_attr( $coordinate['x'] ); ?>" cy="<?php echo esc_attr( $coordinate['y'] ); ?>" r="4">
							<title><?php echo esc_html( $point_description ); ?></title>
						</circle>
						<?php if ( 0 === $index % $label_step || $index === $point_total - 1 ) : ?>
							<text class="fdsb-chart-x-label" x="<?php echo esc_attr( $coordinate['x'] ); ?>" y="262" text-anchor="middle"><?php echo esc_html( $coordinate['label'] ); ?></text>
						<?php endif; ?>
					<?php endforeach; ?>
				</svg>
			</div>
			<ul class="screen-reader-text">
				<?php foreach ( $coordinates as $coordinate ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: period label, 2: localized download count. */
								_n( '%1$s: %2$s download', '%1$s: %2$s downloads', $coordinate['count'], 'bouzin-download-stats-manager' ),
								$coordinate['label'],
								number_format_i18n( $coordinate['count'] )
							)
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Parse a WordPress-local log date.
	 *
	 * @param string $date Date string.
	 * @return int|null
	 */
	private function parse_log_timestamp( $date ) {
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date, wp_timezone() );
		return false === $datetime ? null : $datetime->getTimestamp();
	}

	/**
	 * Detect an optional country code already supplied by the local server or CDN.
	 *
	 * No remote lookup is performed and the visitor IP address is never read or stored here.
	 * Hosting providers may supply another local source through the documented filter.
	 *
	 * @param string $relative_path Validated downloaded file path.
	 * @return string Two-letter country code or an empty string.
	 */
	private function detect_country_code( $relative_path ) {
		if ( '1' !== (string) get_option( $this->option_collect_country, '0' ) ) {
			return '';
		}

		$country = '';
		$sources = array(
			'HTTP_CF_IPCOUNTRY',
			'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
			'GEOIP_COUNTRY_CODE',
			'GEOIP_CITY_COUNTRY_CODE',
			'GEOIP2_COUNTRY_CODE',
			'HTTP_GEOIP_COUNTRY_CODE',
			'HTTP_X_VERCEL_IP_COUNTRY',
			'HTTP_CDN_REQUESTCOUNTRYCODE',
			'HTTP_CLIENT_GEO_COUNTRY',
		);

		foreach ( $sources as $source ) {
			$country = $this->sanitize_country_code( $this->get_request_header( $source ) );
			if ( '' !== $country ) {
				break;
			}
		}

		if ( '' === $country ) {
			$edgescape = $this->get_request_header( 'HTTP_X_AKAMAI_EDGESCAPE' );
			if ( preg_match( '/(?:^|,)\s*country_code=([a-z]{2})(?:,|$)/', $edgescape, $matches ) ) {
				$country = $this->sanitize_country_code( $matches[1] );
			}
		}

		if ( '' === $country ) {
			foreach ( array( 'HTTP_X_COUNTRY_CODE', 'HTTP_X_COUNTRY' ) as $source ) {
				$country = $this->sanitize_country_code( $this->get_request_header( $source ) );
				if ( '' !== $country ) {
					break;
				}
			}
		}

		/**
		 * Filter a server-provided country code without exposing the request IP.
		 *
		 * @param string $country       Valid two-letter code or an empty string.
		 * @param string $relative_path Validated downloaded file path.
		 */
		$country = apply_filters( 'fdsb_download_country_code', $country, $relative_path );
		return is_string( $country ) ? $this->sanitize_country_code( $country ) : '';
	}

	/**
	 * Reduce request hints to a deliberately broad device category.
	 *
	 * @return string Device category or an empty string when collection is disabled.
	 */
	private function detect_device_category() {
		if ( '1' !== (string) get_option( $this->option_collect_device, '0' ) ) {
			return '';
		}

		$device = '';
		if (
			'true' === $this->get_request_header( 'HTTP_CLOUDFRONT_IS_MOBILE_VIEWER' )
			|| 'true' === $this->get_request_header( 'HTTP_CLOUDFRONT_IS_TABLET_VIEWER' )
		) {
			$device = 'mobile';
		} elseif ( 'true' === $this->get_request_header( 'HTTP_CLOUDFRONT_IS_DESKTOP_VIEWER' ) ) {
			$device = 'desktop';
		} else {
			$mobile_hint = $this->get_request_header( 'HTTP_SEC_CH_UA_MOBILE' );
			if ( '?1' === $mobile_hint ) {
				$device = 'mobile';
			} elseif ( '?0' === $mobile_hint ) {
				$device = 'desktop';
			} else {
				$user_agent = $this->get_request_header( 'HTTP_USER_AGENT' );
				if ( '' === $user_agent ) {
					$device = 'unknown';
				} elseif ( preg_match( '/mobile|android|iphone|ipad|ipod|blackberry|opera mini|iemobile|kindle|silk\//i', $user_agent ) ) {
					$device = 'mobile';
				} else {
					$device = 'desktop';
				}
			}
		}

		/**
		 * Filter the broad device category after local detection.
		 *
		 * @param string $device One of desktop, mobile, or unknown.
		 */
		$device = apply_filters( 'fdsb_download_device_category', $device );
		return is_string( $device ) ? $this->sanitize_device_category( $device ) : 'unknown';
	}

	/**
	 * Validate a two-letter country code.
	 *
	 * @param string $country Country value.
	 * @return string
	 */
	private function sanitize_country_code( $country ) {
		$country = strtoupper( sanitize_text_field( (string) $country ) );
		return preg_match( '/^[A-Z]{2}$/', $country ) && 'XX' !== $country ? $country : '';
	}

	/**
	 * Validate a deliberately limited device category.
	 *
	 * @param string $device Device value.
	 * @return string
	 */
	private function sanitize_device_category( $device ) {
		$device = sanitize_key( (string) $device );
		return in_array( $device, array( 'desktop', 'mobile', 'unknown' ), true ) ? $device : '';
	}

	/**
	 * Format a country code as a local Unicode flag and code.
	 *
	 * @param string $country Country code.
	 * @return string
	 */
	private function format_country_label( $country ) {
		$country = $this->sanitize_country_code( $country );
		if ( '' === $country ) {
			return '';
		}

		$entities = sprintf(
			'&#%1$d;&#%2$d;',
			127397 + ord( $country[0] ),
			127397 + ord( $country[1] )
		);
		$flag = html_entity_decode( $entities, ENT_NOQUOTES, 'UTF-8' );
		return $flag . ' ' . $country;
	}

	/**
	 * Format a stored device category for the administration table.
	 *
	 * @param string $device Device category.
	 * @return string
	 */
	private function format_device_label( $device ) {
		switch ( $this->sanitize_device_category( $device ) ) {
			case 'desktop':
				return '💻 ' . __( 'Computer', 'bouzin-download-stats-manager' );
			case 'mobile':
				return '📱 ' . __( 'Mobile', 'bouzin-download-stats-manager' );
			case 'unknown':
				return '';
			default:
				return '';
		}
	}

	/**
	 * Get the available bot-filter levels.
	 *
	 * @return array<string,string>
	 */
	private function get_bot_filter_modes() {
		return array(
			'off'      => __( 'Disabled — except technical preloads', 'bouzin-download-stats-manager' ),
			'standard' => __( 'Standard — known bot signatures', 'bouzin-download-stats-manager' ),
			'enhanced' => __( 'Enhanced — recommended', 'bouzin-download-stats-manager' ),
			'strict'   => __( 'Strict — verified JavaScript click', 'bouzin-download-stats-manager' ),
		);
	}

	/**
	 * Get the validated bot-filter level with backward compatibility for 1.6.2.
	 *
	 * @return string
	 */
	private function get_bot_filter_mode() {
		$mode  = sanitize_key( (string) get_option( $this->option_bot_filter_mode, '' ) );
		$modes = $this->get_bot_filter_modes();

		if ( array_key_exists( $mode, $modes ) ) {
			return $mode;
		}

		$legacy_filter = '1' === (string) get_option( $this->option_filter_bots, $this->default_filter_bots );
		return $legacy_filter ? $this->default_bot_filter_mode : 'off';
	}

	/**
	 * Determine whether a GET request should download the file without updating statistics.
	 *
	 * @param string $relative_path Validated relative file path.
	 * @param string $human_token   Optional public strict-mode token.
	 * @return bool
	 */
	private function should_ignore_tracking_request( $relative_path = '', $human_token = '' ) {
		if ( $this->is_prefetch_request() ) {
			return true;
		}

		$mode = $this->get_bot_filter_mode();
		if ( 'off' === $mode ) {
			return false;
		}

		if ( $this->is_bot_request() ) {
			return true;
		}

		if ( 'standard' === $mode ) {
			return false;
		}

		if ( $this->is_suspicious_request() ) {
			return true;
		}

		return 'strict' === $mode && ! $this->validate_human_token( $relative_path, $human_token );
	}

	/**
	 * Detect obvious bots and crawlers without storing the user agent.
	 *
	 * @return bool
	 */
	private function is_bot_request() {
		$user_agent = $this->get_request_header( 'HTTP_USER_AGENT' );
		if ( '' === $user_agent ) {
			return false;
		}

		$signatures = array(
			'bot', 'crawler', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit',
			'facebot', 'twitterbot', 'linkedinbot', 'telegrambot', 'discordbot',
			'applebot', 'yandex', 'baiduspider', 'duckduckbot', 'petalbot',
			'semrush', 'ahrefs', 'mj12bot', 'dotbot', 'bytespider', 'gptbot',
			'chatgpt-user', 'claudebot', 'ccbot', 'ia_archiver', 'wget/', 'curl/',
		);

		foreach ( $signatures as $signature ) {
			if ( false !== strpos( $user_agent, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Detect automation clients and suspicious non-browser header combinations.
	 *
	 * @return bool
	 */
	private function is_suspicious_request() {
		$user_agent = $this->get_request_header( 'HTTP_USER_AGENT' );
		if ( '' === $user_agent ) {
			return true;
		}

		$automation_signatures = array(
			'headless', 'phantomjs', 'selenium', 'webdriver', 'playwright', 'puppeteer',
			'python-requests', 'python-urllib', 'aiohttp', 'scrapy', 'httpclient',
			'go-http-client', 'libwww-perl', 'okhttp', 'apache-httpclient',
			'postmanruntime', 'powershell', 'java/', 'node-fetch', 'axios/', 'undici',
			'monitoring', 'uptimerobot', 'pingdom', 'googleother', 'meta-externalagent',
			'meta-externalfetcher', 'anthropic-ai', 'claude-web', 'cohere-ai',
			'perplexity-user', 'facebookcatalog', 'imagesift', 'omgili',
		);

		foreach ( $automation_signatures as $signature ) {
			if ( false !== strpos( $user_agent, $signature ) ) {
				return true;
			}
		}

		$score  = 0;
		$accept = $this->get_request_header( 'HTTP_ACCEPT' );
		if ( '' === $accept ) {
			++$score;
		} elseif ( '*/*' === trim( $accept ) ) {
			$score += 2;
		}

		if ( '' === $this->get_request_header( 'HTTP_ACCEPT_LANGUAGE' ) ) {
			++$score;
		}

		$fetch_mode = $this->get_request_header( 'HTTP_SEC_FETCH_MODE' );
		if ( '' !== $fetch_mode && 'navigate' !== $fetch_mode ) {
			$score += 2;
		}

		$fetch_destination = $this->get_request_header( 'HTTP_SEC_FETCH_DEST' );
		if ( '' !== $fetch_destination && ! in_array( $fetch_destination, array( 'document', 'empty' ), true ) ) {
			++$score;
		}

		return $score >= 3;
	}

	/**
	 * Create a short-lived public proof used only to decide whether to count a download.
	 *
	 * @param string $relative_path Validated relative file path.
	 * @return string
	 */
	private function create_human_token( $relative_path ) {
		$expires   = time() + ( 5 * MINUTE_IN_SECONDS );
		$signature = hash_hmac( 'sha256', $expires . '|' . $relative_path, wp_salt( 'auth' ) );

		return $expires . '.' . $signature;
	}

	/**
	 * Validate a strict-mode proof without requiring a user session or changing download access.
	 *
	 * @param string $relative_path Validated relative file path.
	 * @param string $token         Public strict-mode token.
	 * @return bool
	 */
	private function validate_human_token( $relative_path, $token ) {
		$parts = explode( '.', $token, 2 );
		if (
			2 !== count( $parts )
			|| ! preg_match( '/^[0-9]{1,12}$/', $parts[0] )
			|| ! preg_match( '/^[a-f0-9]{64}$/i', $parts[1] )
		) {
			return false;
		}

		$expires = (int) $parts[0];
		$now     = time();
		if ( $expires < $now || $expires > $now + DAY_IN_SECONDS ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $expires . '|' . $relative_path, wp_salt( 'auth' ) );
		return hash_equals( $expected, strtolower( $parts[1] ) );
	}

	/**
	 * Read and sanitize one request header without persisting it.
	 *
	 * @param string $key Allow-listed server key chosen by plugin code.
	 * @return string
	 */
	private function get_request_header( $key ) {
		if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
			return strtolower( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
		}

		$environment_value = getenv( $key );
		return is_string( $environment_value )
			? strtolower( sanitize_text_field( $environment_value ) )
			: '';
	}

	/**
	 * Detect browser and proxy prefetch requests.
	 *
	 * @return bool
	 */
	private function is_prefetch_request() {
		$headers = array( 'HTTP_PURPOSE', 'HTTP_SEC_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' );
		foreach ( $headers as $header ) {
			$value = $this->get_request_header( $header );
			if ( false !== strpos( $value, 'prefetch' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stream all database events as a real CSV download without loading them into memory.
	 *
	 * @return void
	 */
	private function stream_database_csv_export() {
		global $wpdb;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$output = fopen( 'php://output', 'wb' );
		if ( false === $output || ! $this->database_tables_exist() ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		fputcsv(
			$output,
			array(
				__( 'Date and time', 'bouzin-download-stats-manager' ),
				__( 'File', 'bouzin-download-stats-manager' ),
				__( 'Country', 'bouzin-download-stats-manager' ),
				__( 'Device', 'bouzin-download-stats-manager' ),
			),
			',',
			'"',
			''
		);

		$tables    = $this->get_database_table_names();
		$last_id   = 0;
		$batch_size = 2000;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stream the current plugin-owned event rows in bounded batches for an administrator-requested CSV download.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.id, e.recorded_at, f.file_path, e.country_code, e.device_type
					FROM %i e INNER JOIN %i f ON f.id = e.file_id
					WHERE e.id > %d ORDER BY e.id ASC LIMIT %d",
					$tables['events'],
					$tables['files'],
					$last_id,
					$batch_size
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$file = $this->escape_spreadsheet_formula( (string) $row['file_path'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
				fputcsv(
					$output,
					array(
						sanitize_text_field( (string) $row['recorded_at'] ),
						$file,
						$this->sanitize_country_code( $row['country_code'] ),
						$this->sanitize_device_category( $row['device_type'] ),
					),
					',',
					'"',
					''
				);
				$last_id = absint( $row['id'] );
			}
		} while ( count( $rows ) === $batch_size );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $output );
	}

	/**
	 * Stream a sanitized CSV export and neutralize spreadsheet formulas.
	 *
	 * @param string $path Absolute journal path.
	 * @return void
	 */
	private function stream_csv_export( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$source = fopen( $path, 'rb' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$output = fopen( 'php://output', 'wb' );
		if ( false === $source || false === $output ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		fputcsv(
			$output,
			array(
				__( 'Date and time', 'bouzin-download-stats-manager' ),
				__( 'File', 'bouzin-download-stats-manager' ),
				__( 'Country', 'bouzin-download-stats-manager' ),
				__( 'Device', 'bouzin-download-stats-manager' ),
			),
			',',
			'"',
			''
		);

		while ( false !== ( $line = fgets( $source ) ) ) {
			$record = $this->parse_log_line( $line );
			if ( null === $record ) {
				continue;
			}

			$file = $this->escape_spreadsheet_formula( $record['file'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
			fputcsv( $output, array( $record['date'], $file, $record['country'], $record['device'] ), ',', '"', '' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $source );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $output );
	}

	/**
	 * Neutralize formula prefixes in spreadsheet exports.
	 *
	 * @param string $value CSV cell value.
	 * @return string
	 */
	private function escape_spreadsheet_formula( $value ) {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Stream a file in chunks.
	 *
	 * @param string $path Absolute file path.
	 * @return void
	 */
	private function stream_file( $path ) {
		// Direct streaming is required for large downloads without memory exhaustion.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return;
		}

		while ( ! feof( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $handle, 1024 * 1024 );
			if ( false === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw file download stream.
			flush();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
	}

	/**
	 * Check whether a canonical path is contained in a canonical directory.
	 *
	 * @param string $path      Canonical file or directory path.
	 * @param string $directory Canonical directory path with trailing slash.
	 * @return bool
	 */
	private function path_is_within( $path, $directory ) {
		$path      = wp_normalize_path( $path );
		$directory = trailingslashit( wp_normalize_path( $directory ) );
		$length    = strlen( $directory );

		if ( 0 === strcasecmp( PHP_OS_FAMILY, 'Windows' ) ) {
			return 0 === strncasecmp( $path, $directory, $length );
		}

		return 0 === strncmp( $path, $directory, $length );
	}

	/**
	 * Check whether a canonical path is equal to or contained in a directory.
	 *
	 * @param string $path      Canonical path.
	 * @param string $directory Canonical directory path.
	 * @return bool
	 */
	private function path_is_within_or_same( $path, $directory ) {
		$path      = untrailingslashit( wp_normalize_path( $path ) );
		$directory = untrailingslashit( wp_normalize_path( $directory ) );

		if ( 0 === strcasecmp( PHP_OS_FAMILY, 'Windows' ) ) {
			return 0 === strcasecmp( $path, $directory ) || $this->path_is_within( $path, $directory );
		}

		return $path === $directory || $this->path_is_within( $path, $directory );
	}

	/**
	 * Clear all active output buffers before file responses.
	 *
	 * @return void
	 */
	private function clear_output_buffers() {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$this->buffer_level = 0;
	}

	/**
	 * Send a generic public download error.
	 *
	 * @param int $status HTTP status code.
	 * @return void
	 */
	private function download_error( $status ) {
		wp_die(
			esc_html__( 'The requested file cannot be found or is not allowed.', 'bouzin-download-stats-manager' ),
			esc_html__( 'Download unavailable', 'bouzin-download-stats-manager' ),
			array( 'response' => absint( $status ) )
		);
	}

	/**
	 * Verify an administrative action.
	 *
	 * @param string $nonce_action Nonce action.
	 * @return void
	 */
	private function verify_admin_action( $nonce_action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'bouzin-download-stats-manager' ) );
		}

		check_admin_referer( $nonce_action );
	}

	/**
	 * Redirect to settings with a known notice code.
	 *
	 * @param string $notice Notice code.
	 * @return void
	 */
	private function redirect_to_settings( $notice ) {
		$url = add_query_arg(
			array(
				'page'        => 'fdsb-settings',
				'fdsb_notice' => sanitize_key( $notice ),
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render contextual admin notice.
	 *
	 * @return void
	 */
	private function render_admin_notice() {
		// This GET value selects a read-only, allow-listed admin notice after a safe redirect.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['fdsb_notice'] ) && is_string( $_GET['fdsb_notice'] )
			? sanitize_key( wp_unslash( $_GET['fdsb_notice'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'saved'                => array( 'success', __( 'Settings saved.', 'bouzin-download-stats-manager' ) ),
			'media_library_enabled' => array( 'success', __( 'WordPress Media Library mode enabled. Existing files were not moved.', 'bouzin-download-stats-manager' ) ),
			'reset'                => array( 'success', __( 'Statistics reset.', 'bouzin-download-stats-manager' ) ),
			'reset_confirmation'   => array( 'error', __( 'The phrase is incorrect. Statistics were not reset.', 'bouzin-download-stats-manager' ) ),
			'migration_started'    => array( 'success', __( 'Migration started. The incremental import will resume automatically on this page.', 'bouzin-download-stats-manager' ) ),
			'database_active'      => array( 'success', __( 'The database is already active.', 'bouzin-download-stats-manager' ) ),
			'invalid_folder'       => array( 'error', __( 'The folder path is invalid. Use only a relative path without “.” or “..”.', 'bouzin-download-stats-manager' ) ),
			'folder_create_error'  => array( 'error', __( 'The monitored folder could not be created safely. Check the path and server permissions; no setting was changed.', 'bouzin-download-stats-manager' ) ),
			'media_library_error'  => array( 'error', __( 'The WordPress Media Library uploads folder is unavailable or outside the WordPress installation root; no setting was changed.', 'bouzin-download-stats-manager' ) ),
			'invalid_extensions'   => array( 'error', __( 'The file extension list is invalid. Use comma-separated alphanumeric extensions.', 'bouzin-download-stats-manager' ) ),
			'log_error'            => array( 'error', __( 'The log cannot be modified. Check the uploads directory permissions.', 'bouzin-download-stats-manager' ) ),
			'db_error'             => array( 'error', __( 'The plugin database cannot be prepared or modified. The existing CSV storage remains active.', 'bouzin-download-stats-manager' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		$type = 'error' === $messages[ $notice ][0] ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $messages[ $notice ][1] )
		);
	}

	/**
	 * Convert an absolute content path into a non-sensitive relative path.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private function relative_content_path( $path ) {
		$normalized_path    = wp_normalize_path( $path );
		$normalized_content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );

		if ( 0 === strpos( $normalized_path, $normalized_content ) ) {
			return 'wp-content/' . ltrim( substr( $normalized_path, strlen( $normalized_content ) ), '/' );
		}

		return wp_basename( $normalized_path );
	}
}

FDSB_Download_Stats_Manager::instance();
register_activation_hook( __FILE__, array( 'FDSB_Download_Stats_Manager', 'activate' ) );
