<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SpamAnvil_Admin {

	// Review-request gating: only ask once the plugin has clearly delivered value
	// (>= this many comments checked) AND has been installed long enough.
	private const REVIEW_MIN_CHECKED     = 50;
	private const REVIEW_MIN_AGE_SECONDS = 604800;  // 7 days.
	private const REVIEW_SNOOZE_SECONDS  = 1209600; // 14 days ("Maybe later").

	// How many alternative models the setup wizard may try when the configured one
	// cannot answer. Each probe is a real API round-trip, and the user is waiting.
	private const SETUP_MODEL_PROBES = 3;

	private $encryptor;
	private $provider_factory;
	private $stats;
	private $ip_manager;
	private $queue;
	private $heuristics;

	public function __construct(
		SpamAnvil_Encryptor $encryptor,
		SpamAnvil_Provider_Factory $provider_factory,
		SpamAnvil_Stats $stats,
		SpamAnvil_IP_Manager $ip_manager,
		SpamAnvil_Queue $queue,
		SpamAnvil_Heuristics $heuristics
	) {
		$this->encryptor        = $encryptor;
		$this->provider_factory = $provider_factory;
		$this->stats            = $stats;
		$this->ip_manager       = $ip_manager;
		$this->queue            = $queue;
		$this->heuristics       = $heuristics;
	}

	public function maybe_redirect_after_activation() {
		if ( ! get_transient( 'spamanvil_activation_redirect' ) ) {
			return;
		}

		delete_transient( 'spamanvil_activation_redirect' );

		// Skip redirect on bulk activation, AJAX, or network admin.
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect guard.
			return;
		}

		// Unconfigured installs go to the wizard, which asks for exactly one thing.
		// Reactivations of a working install go to the settings page as before.
		$target = '' === (string) get_option( 'spamanvil_primary_provider', '' )
			? 'options-general.php?page=spamanvil&tab=setup'
			: 'options-general.php?page=spamanvil&welcome=1';

		wp_safe_redirect( admin_url( $target ) );
		exit;
	}

	/**
	 * Whether the current request is the first-run wizard, which is kept free of the
	 * plugin's own admin notices.
	 *
	 * @return bool
	 */
	private static function is_setup_screen() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		return isset( $_GET['page'], $_GET['tab'] )
			&& 'spamanvil' === $_GET['page']
			&& 'setup' === $_GET['tab'];
		// phpcs:enable
	}

	/**
	 * Show an admin warning when SpamAnvil is silently failing — no provider configured,
	 * or a backlog of comments stuck in failed/max_retries (broken key, unparseable model).
	 * The result is cached for 5 minutes so this doesn't query on every admin page load.
	 */
	public function maybe_show_health_notice() {
		if ( ! current_user_can( 'manage_options' ) || '1' !== get_option( 'spamanvil_enabled', '1' ) ) {
			return;
		}

		// On the wizard the notice would tell them to do exactly what the screen in
		// front of them is for.
		if ( self::is_setup_screen() ) {
			return;
		}

		$health = get_transient( 'spamanvil_health_check' );
		if ( false === $health ) {
			$status = $this->queue->get_queue_status();

			// Comments waiting but WP-Cron not firing (typically DISABLE_WP_CRON without
			// a system cron hitting wp-cron.php) starves the whole async pipeline.
			$last_run  = (int) get_option( 'spamanvil_last_cron_run', 0 );
			$cron_dead = ( (int) $status['queued'] > 0
				&& 'async' === get_option( 'spamanvil_mode', 'async' )
				&& ( time() - $last_run ) > 30 * MINUTE_IN_SECONDS ) ? 1 : 0;

			$health = array(
				'stuck'     => (int) $status['failed'] + (int) $status['max_retries'],
				'no_prov'   => ( '' === get_option( 'spamanvil_primary_provider', '' ) ) ? 1 : 0,
				'bad_key'   => $this->provider_factory->has_undecryptable_key() ? 1 : 0,
				'paused'    => $this->queue->is_paused() ? 1 : 0,
				'cron_dead' => $cron_dead,
			);
			set_transient( 'spamanvil_health_check', $health, 5 * MINUTE_IN_SECONDS );
		}

		$health = array_merge( array( 'paused' => 0, 'cron_dead' => 0 ), (array) $health );

		// A timed pause (rate limit) ends on its own, possibly inside the 5 minutes
		// the check is cached — ask the queue itself before announcing it.
		if ( ! empty( $health['paused'] ) && ! $this->queue->is_paused() ) {
			$health['paused'] = 0;
		}

		if ( $health['stuck'] < 5 && empty( $health['no_prov'] ) && empty( $health['bad_key'] )
			&& empty( $health['paused'] ) && empty( $health['cron_dead'] ) ) {
			return; // Healthy enough — stay quiet.
		}

		$providers_url = admin_url( 'options-general.php?page=spamanvil&tab=providers' );
		$logs_url      = admin_url( 'options-general.php?page=spamanvil&tab=logs' );

		// A paused queue is the most severe state: nothing is being classified at all.
		if ( ! empty( $health['paused'] ) ) {
			$info   = $this->queue->get_pause_info();
			$reason = $info && ! empty( $info['message'] ) ? $info['message'] : '';

			// Rate limit (1.21.0): the provider is fine and so is the plugin — the
			// account's quota ran out. Say exactly that, or the plugin gets the blame.
			if ( $info && 'spamanvil_rate_limited' === $info['code'] ) {
				$until = ! empty( $info['until'] ) ? (int) $info['until'] : 0;
				// The combined message lists every model tried; the first one says it all.
				$first = trim( (string) strtok( $reason, '|' ) );
				if ( strlen( $first ) > 300 ) {
					$first = substr( $first, 0, 300 ) . '…';
				}
				echo '<div class="notice notice-warning"><p><strong>SpamAnvil:</strong> ';
				esc_html_e( 'comment classification is waiting. The AI provider rejected the last requests because your account\'s request limit was reached (HTTP 429). This is a limit of the provider account, not a SpamAnvil error. New comments are held as pending and nothing is sent to the provider until the limit resets; processing then resumes by itself.', 'spamanvil' );
				if ( $until > 0 ) {
					echo ' ';
					printf(
						/* translators: %s: date and time */
						esc_html__( 'Next attempt: %s.', 'spamanvil' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until ) )
					);
				}
				$hint = SpamAnvil_Provider_Factory::rate_limit_hint( $reason );
				if ( '' !== $hint ) {
					echo '<br>' . esc_html( $hint );
				}
				if ( '' !== $first ) {
					echo '<br><em>' . esc_html( $first ) . '</em>';
				}
				printf( ' <a href="%s">%s</a></p></div>', esc_url( $providers_url ), esc_html__( 'Open the Providers tab', 'spamanvil' ) );
				return;
			}

			echo '<div class="notice notice-error"><p><strong>SpamAnvil:</strong> ';
			esc_html_e( 'comment classification is paused because of a configuration error. Fix the provider settings and processing resumes automatically.', 'spamanvil' );
			if ( '' !== $reason ) {
				echo '<br><em>' . esc_html( $reason ) . '</em>';
			}
			printf( ' <a href="%s">%s</a></p></div>', esc_url( $providers_url ), esc_html__( 'Open the Providers tab', 'spamanvil' ) );
			return;
		}

		// A stored key that no longer decrypts is the most actionable — surface it first.
		if ( ! empty( $health['bad_key'] ) ) {
			echo '<div class="notice notice-error"><p><strong>SpamAnvil:</strong> ';
			esc_html_e( 'a saved API key can no longer be decrypted — your site security keys (AUTH_SALT) likely changed. Re-enter the API key so classification can resume.', 'spamanvil' );
			printf( ' <a href="%s">%s</a></p></div>', esc_url( $providers_url ), esc_html__( 'Open the Providers tab', 'spamanvil' ) );
			return;
		}

		// Comments queued but the cron never runs — the site owner must fix WP-Cron.
		if ( ! empty( $health['cron_dead'] ) ) {
			echo '<div class="notice notice-warning"><p><strong>SpamAnvil:</strong> ';
			esc_html_e( 'comments are waiting in the queue but WP-Cron has not run recently.', 'spamanvil' );
			echo ' ';
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				esc_html_e( 'DISABLE_WP_CRON is enabled on this site — make sure a real (system) cron job calls wp-cron.php regularly, or comments will never be classified.', 'spamanvil' );
			} else {
				esc_html_e( 'Low-traffic sites may need a real (system) cron job calling wp-cron.php, or use the "Process Queue Now" button on the Logs tab.', 'spamanvil' );
			}
			echo '</p></div>';
			return;
		}

		echo '<div class="notice notice-error"><p><strong>SpamAnvil:</strong> ';
		if ( ! empty( $health['no_prov'] ) ) {
			// Send them to the wizard, not the six-provider tab: this notice reaches
			// people who never finished setup, and one field beats one decision.
			esc_html_e( 'no AI provider is configured, so comments are not being classified.', 'spamanvil' );
			printf(
				' <a href="%s">%s</a></p></div>',
				esc_url( admin_url( 'options-general.php?page=spamanvil&tab=setup' ) ),
				esc_html__( 'Finish setup — it takes a minute', 'spamanvil' )
			);
			return;
		}

		printf(
			/* translators: %d: number of comments stuck in failed/max-retries */
			esc_html__( '%d comment(s) could not be classified (failed or max retries) — check the provider configuration and API key.', 'spamanvil' ),
			(int) $health['stuck']
		);
		printf( ' <a href="%s">%s</a></p></div>', esc_url( $logs_url ), esc_html__( 'View SpamAnvil logs', 'spamanvil' ) );
	}

	/**
	 * Pure decision: is the review request due? Side-effect-free so it can be
	 * unit-tested without a WordPress bootstrap.
	 *
	 * @param bool $dismissed        Whether the user permanently dismissed the ask.
	 * @param int  $snooze_until     Unix time until which the ask is snoozed.
	 * @param int  $comments_checked Total comments the plugin has classified.
	 * @param int  $activated_at     Unix time the plugin was activated (0 if unknown).
	 * @param int  $now              Current Unix time.
	 * @param int  $min_checked      Min comments checked before asking (filterable; default 50).
	 * @param int  $min_age_seconds  Min seconds installed before asking (filterable; default 7 days).
	 * @return bool
	 */
	public static function review_notice_due( $dismissed, $snooze_until, $comments_checked, $activated_at, $now, $min_checked = self::REVIEW_MIN_CHECKED, $min_age_seconds = self::REVIEW_MIN_AGE_SECONDS ) {
		if ( $dismissed ) {
			return false;
		}
		if ( (int) $snooze_until > (int) $now ) {
			return false;
		}
		if ( (int) $comments_checked < (int) $min_checked ) {
			return false;
		}
		// Give the plugin time to prove itself first (avoids day-one asks on high-traffic sites).
		if ( (int) $activated_at > 0 && ( (int) $now - (int) $activated_at ) < (int) $min_age_seconds ) {
			return false;
		}
		return true;
	}

	private function should_show_review_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		/**
		 * Filters the minimum number of comments SpamAnvil must have classified
		 * before it asks for a review. Lower it on low-traffic sites; raise it to
		 * ask later.
		 *
		 * @param int $min_checked Default 50.
		 */
		$min_checked = (int) apply_filters( 'spamanvil_review_min_checked', self::REVIEW_MIN_CHECKED );

		/**
		 * Filters the minimum time (in seconds) the plugin must have been installed
		 * before it asks for a review.
		 *
		 * @param int $min_age_seconds Default 604800 (7 days).
		 */
		$min_age = (int) apply_filters( 'spamanvil_review_min_age_seconds', self::REVIEW_MIN_AGE_SECONDS );

		return self::review_notice_due(
			(bool) get_option( 'spamanvil_dismiss_review' ),
			(int) get_option( 'spamanvil_review_snooze_until', 0 ),
			(int) $this->stats->get_total( 'comments_checked' ),
			(int) get_option( 'spamanvil_activated_at', 0 ),
			time(),
			$min_checked,
			$min_age
		);
	}

	/**
	 * Global admin notice asking for a review once the plugin has earned it.
	 * Uses nonce'd links (handled in maybe_handle_review_action) so it works on
	 * any admin screen without depending on the plugin's JS being enqueued there.
	 */
	public function maybe_show_review_notice() {
		if ( self::is_setup_screen() || ! $this->should_show_review_notice() ) {
			return;
		}

		$checked    = number_format_i18n( (int) $this->stats->get_total( 'comments_checked' ) );
		$snooze_url  = wp_nonce_url( add_query_arg( 'spamanvil_review', 'snooze' ), 'spamanvil_review_action' );
		$dismiss_url = wp_nonce_url( add_query_arg( 'spamanvil_review', 'dismiss' ), 'spamanvil_review_action' );
		$review_url  = wp_nonce_url( add_query_arg( 'spamanvil_review', 'review' ), 'spamanvil_review_action' );
		?>
		<div class="notice notice-info">
			<p>
				<?php
				printf(
					/* translators: %s: number of comments checked */
					esc_html__( 'SpamAnvil has checked %s comments on your site. If it has been useful, an honest review helps other people find it — and keeps the plugin free.', 'spamanvil' ),
					'<strong>' . esc_html( $checked ) . '</strong>'
				);
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( $review_url ); ?>" class="button button-primary"><?php esc_html_e( 'Leave a review ★★★★★', 'spamanvil' ); ?></a>
				<a href="<?php echo esc_url( $snooze_url ); ?>" class="button"><?php esc_html_e( 'Maybe later', 'spamanvil' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button-link"><?php esc_html_e( 'I already did / don\'t ask again', 'spamanvil' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle the review-notice buttons (snooze / dismiss / review) on admin_init.
	 */
	public function maybe_handle_review_action() {
		if ( empty( $_GET['spamanvil_review'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'spamanvil_review_action' );

		$action = sanitize_key( wp_unslash( $_GET['spamanvil_review'] ) );

		if ( 'snooze' === $action ) {
			update_option( 'spamanvil_review_snooze_until', time() + self::REVIEW_SNOOZE_SECONDS );
		} elseif ( 'dismiss' === $action ) {
			update_option( 'spamanvil_dismiss_review', '1' );
		} elseif ( 'review' === $action ) {
			// Assume they're about to review — stop asking, then send them to WordPress.org.
			update_option( 'spamanvil_dismiss_review', '1' );
			// wp_safe_redirect() only permits the site's own host, so allow this one
			// hardcoded destination for this request instead of using wp_redirect().
			add_filter( 'allowed_redirect_hosts', array( $this, 'allow_wporg_redirect_host' ) );
			wp_safe_redirect( 'https://wordpress.org/support/plugin/spamanvil/reviews/#new-post' );
			exit;
		}

		wp_safe_redirect( remove_query_arg( array( 'spamanvil_review', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Allow the single external destination the plugin ever redirects to (the
	 * WordPress.org review form) through wp_safe_redirect()'s host allowlist.
	 *
	 * @param array $hosts Allowed redirect hosts.
	 * @return array
	 */
	public function allow_wporg_redirect_host( $hosts ) {
		$hosts[] = 'wordpress.org';
		return $hosts;
	}

	public function add_menu_page() {
		add_options_page(
			__( 'SpamAnvil', 'spamanvil' ),
			__( 'SpamAnvil', 'spamanvil' ),
			'manage_options',
			'spamanvil',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		// Handle form submissions.
		if ( isset( $_POST['spamanvil_save_settings'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified per-tab inside handle_save_settings().
			$this->handle_save_settings();
		}
	}

	public function enqueue_assets( $hook ) {
		// Load CSS on plugin settings page and main dashboard (for widget).
		if ( 'index.php' === $hook ) {
			wp_enqueue_style(
				'spamanvil-admin',
				SPAMANVIL_PLUGIN_URL . 'admin/css/admin.css',
				array(),
				SPAMANVIL_VERSION
			);
			return;
		}

		if ( 'settings_page_spamanvil' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'spamanvil-admin',
			SPAMANVIL_PLUGIN_URL . 'admin/css/admin.css',
			array(),
			SPAMANVIL_VERSION
		);

		wp_enqueue_script(
			'spamanvil-admin',
			SPAMANVIL_PLUGIN_URL . 'admin/js/admin.js',
			array( 'jquery' ),
			SPAMANVIL_VERSION,
			true
		);

		wp_localize_script( 'spamanvil-admin', 'spamAnvil', array(
			'ajax_url'     => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'spamanvil_ajax' ),
			'has_provider' => ( '' !== get_option( 'spamanvil_primary_provider', '' ) ),
			'providers_url' => admin_url( 'options-general.php?page=spamanvil&tab=providers' ),
			// "Reset to Default" reads the defaults from PHP. A copy kept in admin.js went
			// stale in 1.16.0 and kept restoring the prompt that auto-spammed real readers.
			'default_prompts' => array(
				'system' => SpamAnvil_Activator::get_default_system_prompt(),
				'user'   => SpamAnvil_Activator::get_default_user_prompt(),
			),
			'strings'  => array(
				'setup_testing'   => __( 'Checking your key…', 'spamanvil' ),
				'setup_paste_key' => __( 'Paste your API key first.', 'spamanvil' ),
				'setup_network'   => __( 'Could not reach your site to run the test. Please try again.', 'spamanvil' ),
				'testing'      => __( 'Testing...', 'spamanvil' ),
			'add_to_chain' => __( 'Add to model chain', 'spamanvil' ),
				'success'    => __( 'Connection successful!', 'spamanvil' ),
				'error'      => __( 'Connection failed:', 'spamanvil' ),
				'unblocking' => __( 'Unblocking...', 'spamanvil' ),
				'unblocked'  => __( 'IP unblocked successfully', 'spamanvil' ),
				'confirm'    => __( 'Are you sure?', 'spamanvil' ),
				'applied'    => __( 'Applied! Save to confirm.', 'spamanvil' ),
				'scanning'      => __( 'Scanning...', 'spamanvil' ),
				'scan_done'     => __( 'Scan complete!', 'spamanvil' ),
				'processing'    => __( 'Processing...', 'spamanvil' ),
				'process_done'  => __( 'Done!', 'spamanvil' ),
				'process_batch'     => __( 'Processing batch...', 'spamanvil' ),
				'process_stop'      => __( 'Stop', 'spamanvil' ),
				'process_stopping'  => __( 'Stopping...', 'spamanvil' ),
				'process_stopped'   => __( 'Stopped.', 'spamanvil' ),
				'process_retrying'  => __( 'Connection error, retrying...', 'spamanvil' ),
				'process_failed'    => __( 'Failed after multiple retries.', 'spamanvil' ),
				'items_min'         => __( 'items/min', 'spamanvil' ),
				'spam'              => __( 'Spam', 'spamanvil' ),
				'ham'               => __( 'Ham', 'spamanvil' ),
				'confirm_clear_key' => __( 'Are you sure you want to delete this API key?', 'spamanvil' ),
				'enter_key'         => __( 'Enter API key', 'spamanvil' ),
				'confirm_load_words' => __( 'This will merge an extended spam word list into your current list. Continue?', 'spamanvil' ),
				'words_added'       => __( 'new words added. Save to confirm.', 'spamanvil' ),
				'words_loaded'      => __( 'Extended list loaded. Save to confirm.', 'spamanvil' ),
				'no_provider'       => __( 'No provider configured.', 'spamanvil' ),
				'configure_provider' => __( 'Configure a Provider', 'spamanvil' ),
				'batch_all_failed'  => __( 'Batch failed — check Logs tab for details.', 'spamanvil' ),
				'loading_models'    => __( 'Loading models…', 'spamanvil' ),
				'models_error'      => __( 'Could not load models:', 'spamanvil' ),
				'no_models_match'   => __( 'No models match your search.', 'spamanvil' ),
			),
		) );
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab navigation.

		// The wizard is a full-screen view on this same page, not a tab: it deliberately
		// hides the six-tab surface until the one thing that matters is done.
		if ( 'setup' === $active_tab ) {
			$this->render_setup_wizard();
			return;
		}

		if ( 'recovery' === $active_tab ) {
			$this->render_recovery_screen();
			return;
		}

		$tabs       = array(
			'general'    => __( 'General', 'spamanvil' ),
			'providers'  => __( 'Providers', 'spamanvil' ),
			'prompt'     => __( 'Prompt', 'spamanvil' ),
			'ip'         => __( 'IP Management', 'spamanvil' ),
			'stats'      => __( 'Statistics', 'spamanvil' ),
			'logs'       => __( 'Logs', 'spamanvil' ),
		);

		// Whitelist the tab: $active_tab is used to build the view include path below,
		// so never let an unknown value through even though file_exists() already gates it.
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'general';
		}

		$is_welcome    = isset( $_GET['welcome'] ) && '1' === $_GET['welcome']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag.
		$show_welcome  = $is_welcome && ! get_option( 'spamanvil_dismiss_welcome' );
		$show_setup    = get_option( 'spamanvil_enabled', '1' ) === '1'
			&& empty( get_option( 'spamanvil_primary_provider', '' ) )
			&& ! get_option( 'spamanvil_dismiss_setup' );
		// The review request is now a global admin notice (maybe_show_review_notice),
		// so it reaches users on any admin screen — not only this settings page.

		?>
		<div class="wrap spamanvil-wrap">
			<h1><?php esc_html_e( 'SpamAnvil Settings', 'spamanvil' ); ?></h1>

			<?php if ( $show_welcome ) : ?>
				<div class="notice notice-info is-dismissible spamanvil-dismissible" data-notice="spamanvil_dismiss_welcome">
					<p>
						<strong><?php esc_html_e( 'Welcome to SpamAnvil!', 'spamanvil' ); ?></strong>
						<?php esc_html_e( 'Thank you for installing SpamAnvil. To get started, configure an AI provider below.', 'spamanvil' ); ?>
					</p>
					<p>
						<a href="<?php echo esc_url( admin_url( 'options-general.php?page=spamanvil&tab=setup' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Set up in a minute', 'spamanvil' ); ?></a>
						<a href="https://software.amato.com.br/spamanvil-antispam-plugin-for-wordpress/" target="_blank" rel="noopener noreferrer" class="button"><?php esc_html_e( 'Read the Docs', 'spamanvil' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $show_setup ) : ?>
				<div class="notice notice-warning is-dismissible spamanvil-dismissible" data-notice="spamanvil_dismiss_setup">
					<p>
						<strong><?php esc_html_e( 'SpamAnvil is enabled but no provider is configured.', 'spamanvil' ); ?></strong>
						<?php esc_html_e( 'Comments cannot be analyzed until you configure at least one AI provider.', 'spamanvil' ); ?>
					</p>
					<p>
						<a href="<?php echo esc_url( admin_url( 'options-general.php?page=spamanvil&tab=setup' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Set up in a minute', 'spamanvil' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'options-general.php?page=spamanvil&tab=' . $slug ) ); ?>"
					   class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="spamanvil-content">
				<?php
				$view_file = SPAMANVIL_PLUGIN_DIR . 'admin/views/settings-' . $active_tab . '.php';
				if ( file_exists( $view_file ) ) {
					include $view_file;
				}
				?>
			</div>

			<div class="spamanvil-footer-card">
				<?php
				printf(
					/* translators: %s: sponsor link */
					esc_html__( "What's the next WordPress problem I'll solve and make free? I'm tired of expensive solutions for simple problems. %s", 'spamanvil' ),
					'<a href="https://github.com/sponsors/alexandreamato" target="_blank" rel="noopener noreferrer" class="spamanvil-sponsor-link">' . esc_html__( 'Buy me a beer ☕', 'spamanvil' ) . '</a>'
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * First-run wizard: one screen, one field.
	 *
	 * SpamAnvil is inert until an API key exists, and the Providers tab asks people to
	 * choose among six providers before they know what any of them is — which is where
	 * most fresh installs stopped. This asks for a free OpenRouter key, verifies it with
	 * a real classification, and only then writes anything to the database.
	 */
	public function render_setup_wizard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$configured   = '' !== (string) get_option( 'spamanvil_primary_provider', '' );
		$settings_url = admin_url( 'options-general.php?page=spamanvil' );

		include SPAMANVIL_PLUGIN_DIR . 'admin/views/setup-wizard.php';
	}

	/**
	 * Wizard submit: test the pasted key, and save the configuration only if it works.
	 *
	 * Testing before writing matters — a typo'd key stored as the site's provider is
	 * exactly the silent-failure state the health notice exists to clean up after.
	 */
	public function ajax_setup_finish() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$slug   = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : 'openrouter';
		$config = SpamAnvil_Provider_Factory::get_provider_config( $slug );

		if ( empty( $config ) ) {
			wp_send_json_error( __( 'Unknown provider.', 'spamanvil' ) );
		}

		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		if ( '' === $api_key ) {
			wp_send_json_error( __( 'Paste your API key first.', 'spamanvil' ) );
		}

		$probe = $this->probe_working_model( $slug, $api_key );

		if ( is_wp_error( $probe ) ) {
			wp_send_json_error( $probe->get_error_message() );
		}

		// A model discovered by probing replaces the configured chain, with the original
		// chain kept behind it so the install still recovers when that model goes stale.
		if ( ! empty( $probe['chain'] ) ) {
			update_option( $config['model_option'], $probe['chain'] );
		}

		update_option( $config['option_key'], $this->encryptor->encrypt( $api_key ) );
		update_option( 'spamanvil_primary_provider', $slug );
		update_option( 'spamanvil_enabled', '1' );
		// A green test proves the AI is reachable, which also releases items parked
		// after a provider outage (1.14.0).
		update_option( 'spamanvil_last_llm_success', time(), false );
		update_option( 'spamanvil_dismiss_setup', '1' );
		delete_transient( 'spamanvil_health_check' );

		wp_send_json_success(
			array(
				'message'      => __( 'Connection verified. SpamAnvil is protecting your comments.', 'spamanvil' ),
				'settings_url' => admin_url( 'options-general.php?page=spamanvil' ),
			)
		);
	}

	/**
	 * Tell the admin, once, that comments may be sitting in spam because of the
	 * pre-1.16.0 prompt — and that WordPress will delete them on its own.
	 *
	 * The candidate count is cached for 12 hours: this runs on every admin screen and
	 * the query joins the comments table.
	 */
	public function maybe_show_recovery_notice() {
		if ( ! current_user_can( 'manage_options' ) || get_option( 'spamanvil_dismiss_recovery' ) ) {
			return;
		}

		if ( self::is_setup_screen() || self::is_recovery_screen() ) {
			return;
		}

		$count = get_transient( 'spamanvil_recovery_count' );

		if ( false === $count ) {
			$count = count( $this->stats->find_probable_false_positives( 100 ) );
			set_transient( 'spamanvil_recovery_count', $count, 12 * HOUR_IN_SECONDS );
		}

		if ( (int) $count < 1 ) {
			return;
		}

		$review_url  = admin_url( 'options-general.php?page=spamanvil&tab=recovery' );
		$dismiss_url = wp_nonce_url( add_query_arg( 'spamanvil_recovery', 'dismiss' ), 'spamanvil_recovery_action' );

		echo '<div class="notice notice-warning"><p><strong>SpamAnvil:</strong> ';
		printf(
			/* translators: %d: number of comments that may have been wrongly flagged */
			esc_html( _n(
				'%d comment in your spam folder may have been flagged by mistake, by a prompt rule this plugin has since removed.',
				'%d comments in your spam folder may have been flagged by mistake, by a prompt rule this plugin has since removed.',
				(int) $count,
				'spamanvil'
			) ),
			(int) $count
		);
		echo ' ';
		esc_html_e( 'WordPress deletes spam older than 30 days on its own.', 'spamanvil' );
		printf(
			' <a href="%s">%s</a> | <a href="%s">%s</a></p></div>',
			esc_url( $review_url ),
			esc_html__( 'Review them', 'spamanvil' ),
			esc_url( $dismiss_url ),
			esc_html__( 'Dismiss', 'spamanvil' )
		);
	}

	/**
	 * Whether the current request is the recovery screen.
	 *
	 * @return bool
	 */
	private static function is_recovery_screen() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		return isset( $_GET['page'], $_GET['tab'] )
			&& 'spamanvil' === $_GET['page']
			&& 'recovery' === $_GET['tab'];
		// phpcs:enable
	}

	/**
	 * Screen listing comments the pre-1.16.0 prompt may have flagged by mistake.
	 *
	 * Deliberately a full-screen view rather than a seventh tab: it is a one-off
	 * cleanup, not a permanent part of the settings.
	 */
	public function render_recovery_screen() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$candidates = $this->stats->find_probable_false_positives( 100 );
		$restored   = isset( $_GET['restored'] ) ? absint( $_GET['restored'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for the confirmation message.
		$logs_url   = admin_url( 'options-general.php?page=spamanvil&tab=logs' );

		include SPAMANVIL_PLUGIN_DIR . 'admin/views/recovery.php';
	}

	/**
	 * Restore the comments selected on the recovery screen.
	 *
	 * Approves them outright rather than calling wp_unspam_comment(): the admin has
	 * just read them and said they are legitimate, and their pre-spam status was
	 * "pending" for most of them anyway.
	 */
	public function maybe_handle_recovery_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Dismissing the notice is a nonce'd link, not JS: the notice is global and the
		// plugin's script is only enqueued on its own screens.
		if ( isset( $_GET['spamanvil_recovery'] ) && 'dismiss' === $_GET['spamanvil_recovery'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked immediately below.
			check_admin_referer( 'spamanvil_recovery_action' );
			update_option( 'spamanvil_dismiss_recovery', '1' );
			wp_safe_redirect( remove_query_arg( array( 'spamanvil_recovery', '_wpnonce' ) ) );
			exit;
		}

		if ( ! isset( $_POST['spamanvil_restore_comments'] ) ) {
			return;
		}

		check_admin_referer( 'spamanvil_recovery' );

		$ids = isset( $_POST['spamanvil_restore'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['spamanvil_restore'] ) ) : array();

		$restored = 0;
		foreach ( $ids as $id ) {
			if ( $id > 0 && wp_set_comment_status( $id, 'approve' ) ) {
				++$restored;
			}
		}

		// The notice's cached count is now wrong.
		delete_transient( 'spamanvil_recovery_count' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'spamanvil',
					'tab'      => 'recovery',
					'restored' => $restored,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Find a model that can actually answer, and say which chain to store.
	 *
	 * The configured default for OpenRouter is `openrouter/free`, which is a *router*,
	 * not a model: it picks a different free model per call, and part of that pool
	 * cannot do this job at all (a real run was routed to a content-safety classifier
	 * whose entire reply is "User Safety: safe"). Roughly 4 in 10 observed calls came
	 * back unusable, and (until 1.19.0) the chain then fell through to the paid `openrouter/auto`.
	 *
	 * So the wizard does not just check the key: it finds a model that answers, and
	 * puts it in front of the chain. The router stays behind it as the fallback that
	 * never goes stale.
	 *
	 * @param string $slug    Provider slug.
	 * @param string $api_key Key as typed in the wizard.
	 * @return array|WP_Error array( 'model' => id, 'chain' => string|'' ), or the error
	 *                        to show the user.
	 */
	private function probe_working_model( $slug, $api_key ) {
		$configured = $this->provider_factory->get_model_chain( $slug );
		$first      = ! empty( $configured ) ? $configured[0] : '';

		// 1. Try what is configured. If it answers, change nothing.
		$provider = $this->provider_factory->create( $slug, array( 'api_key' => $api_key ) );

		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$result = $provider->test_connection();

		if ( ! is_wp_error( $result ) ) {
			return array( 'model' => $first, 'chain' => '' );
		}

		// 2. A rejected key can never work — do not spend probes on it.
		if ( SpamAnvil_Provider_Factory::is_auth_error( $result ) ) {
			return $result;
		}

		// 3. Otherwise the model, not the key, is the problem. Ask the provider what
		//    else is free and try the plausible candidates in order.
		if ( ! method_exists( $provider, 'list_models' ) ) {
			return $result;
		}

		$models = $provider->list_models();

		if ( is_wp_error( $models ) || empty( $models ) ) {
			return $result;
		}

		$tried = 0;
		foreach ( $models as $model ) {
			if ( empty( $model['free'] ) || empty( $model['id'] ) || $model['id'] === $first ) {
				continue;
			}
			if ( ! SpamAnvil_Provider_Factory::is_plausible_chat_model( $model['id'] ) ) {
				continue;
			}
			if ( $tried >= self::SETUP_MODEL_PROBES ) {
				break; // Bounded: the wizard must answer while the user is still looking at it.
			}
			++$tried;

			$candidate = $this->provider_factory->create(
				$slug,
				array( 'api_key' => $api_key, 'model' => $model['id'] )
			);

			if ( is_wp_error( $candidate ) ) {
				continue;
			}

			$attempt = $candidate->test_connection();

			if ( is_wp_error( $attempt ) ) {
				if ( SpamAnvil_Provider_Factory::is_auth_error( $attempt ) ) {
					return $attempt;
				}
				continue;
			}

			$chain = array_values( array_unique( array_merge( array( $model['id'] ), $configured ) ) );

			return array(
				'model' => $model['id'],
				'chain' => implode( ', ', $chain ),
			);
		}

		// Nothing answered: report the original failure, which is the more useful one.
		return $result;
	}

	private function handle_save_settings() {
		$tab = isset( $_POST['spamanvil_tab'] ) ? sanitize_text_field( wp_unslash( $_POST['spamanvil_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified per-tab inside each save method.

		if ( ! in_array( $tab, array( 'general', 'providers', 'prompt', 'ip' ), true ) ) {
			return;
		}

		switch ( $tab ) {
			case 'general':
				$this->save_general_settings();
				break;

			case 'providers':
				$this->save_provider_settings();
				break;

			case 'prompt':
				$this->save_prompt_settings();
				break;

			case 'ip':
				$this->save_ip_settings();
				break;
		}

		// Only report success to a user who could actually save. The per-tab save methods
		// no-op (return early) when the capability check fails, so showing an unconditional
		// "Settings saved." would be misleading for a user lacking manage_options.
		if ( current_user_can( 'manage_options' ) ) {
			add_settings_error( 'spamanvil', 'settings_saved', __( 'Settings saved.', 'spamanvil' ), 'success' );
		}
	}

	private function save_general_settings() {
		check_admin_referer( 'spamanvil_general' );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		update_option( 'spamanvil_enabled', isset( $_POST['spamanvil_enabled'] ) ? '1' : '0' );
		update_option( 'spamanvil_mode', sanitize_text_field( wp_unslash( $_POST['spamanvil_mode'] ?? 'async' ) ) );
		update_option( 'spamanvil_open_mode', isset( $_POST['spamanvil_open_mode'] ) ? '1' : '0' );

		$email_mode = sanitize_text_field( wp_unslash( $_POST['spamanvil_email_mode'] ?? 'smart' ) );
		update_option( 'spamanvil_email_mode', in_array( $email_mode, array( 'off', 'smart', 'digest' ), true ) ? $email_mode : 'smart' );
		update_option( 'spamanvil_anvil_mode', isset( $_POST['spamanvil_anvil_mode'] ) ? '1' : '0' );
		update_option( 'spamanvil_threshold', absint( $_POST['spamanvil_threshold'] ?? 70 ) );
		update_option( 'spamanvil_heuristic_auto_spam', absint( $_POST['spamanvil_heuristic_auto_spam'] ?? 95 ) );
		update_option( 'spamanvil_batch_size', absint( $_POST['spamanvil_batch_size'] ?? 5 ) );
		update_option( 'spamanvil_log_retention', absint( $_POST['spamanvil_log_retention'] ?? 30 ) );
		update_option( 'spamanvil_skip_moderators', isset( $_POST['spamanvil_skip_moderators'] ) ? '1' : '0' );
		update_option( 'spamanvil_honeypot_enabled', isset( $_POST['spamanvil_honeypot_enabled'] ) ? '1' : '0' );
		update_option( 'spamanvil_timetrap_enabled', isset( $_POST['spamanvil_timetrap_enabled'] ) ? '1' : '0' );
		update_option( 'spamanvil_timetrap_seconds', max( 1, min( 60, absint( $_POST['spamanvil_timetrap_seconds'] ?? 3 ) ) ) );
		update_option( 'spamanvil_delete_data', isset( $_POST['spamanvil_delete_data'] ) ? '1' : '0' );
		update_option( 'spamanvil_privacy_notice', isset( $_POST['spamanvil_privacy_notice'] ) ? '1' : '0' );
	}

	private function save_provider_settings() {
		check_admin_referer( 'spamanvil_providers' );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		update_option( 'spamanvil_primary_provider', sanitize_text_field( wp_unslash( $_POST['spamanvil_primary_provider'] ?? '' ) ) );
		update_option( 'spamanvil_fallback_provider', sanitize_text_field( wp_unslash( $_POST['spamanvil_fallback_provider'] ?? '' ) ) );
		update_option( 'spamanvil_fallback2_provider', sanitize_text_field( wp_unslash( $_POST['spamanvil_fallback2_provider'] ?? '' ) ) );
		update_option( 'spamanvil_auto_free_fallback', isset( $_POST['spamanvil_auto_free_fallback'] ) ? '1' : '0' );

		$providers = array( 'openai', 'openrouter', 'featherless', 'anthropic', 'gemini', 'generic' );

		foreach ( $providers as $slug ) {
			// Save model.
			$model_key = 'spamanvil_' . $slug . '_model';
			if ( isset( $_POST[ $model_key ] ) ) {
				update_option( $model_key, sanitize_text_field( wp_unslash( $_POST[ $model_key ] ) ) );
			}

			// Save API key (only if changed - not masked value).
			$key_field = 'spamanvil_' . $slug . '_api_key';
			if ( isset( $_POST[ $key_field ] ) ) {
				$raw_key = sanitize_text_field( wp_unslash( $_POST[ $key_field ] ) );
				// Only update if not a masked value (contains asterisks means unchanged).
				if ( ! empty( $raw_key ) && strpos( $raw_key, '****' ) === false ) {
					update_option( $key_field, $this->encryptor->encrypt( $raw_key ) );
				}
			}

			// Generic provider URL.
			if ( 'generic' === $slug && isset( $_POST['spamanvil_generic_api_url'] ) ) {
				update_option( 'spamanvil_generic_api_url', esc_url_raw( wp_unslash( $_POST['spamanvil_generic_api_url'] ) ) );
			}
		}

		// Re-run the health check on the next admin page load so a fixed key
		// (or provider change) clears the sitewide notice immediately.
		delete_transient( 'spamanvil_health_check' );
	}

	private function save_prompt_settings() {
		check_admin_referer( 'spamanvil_prompt' );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Prompts are plain-text templates sent to the LLM API, not rendered as HTML.
		// They intentionally contain angle-bracket tags like <comment_data> and <number 0-100>.
		// wp_kses_post() would strip those, so we use wp_unslash() only.
		// Field is admin-only (manage_options) and output via esc_textarea().
		// Line endings are LF-normalized on save: browsers submit textareas with CRLF,
		// which made an unmodified default hash differently from the source string and
		// silently blocked default-prompt migrations (field audit N1, 1.14.1).
		if ( isset( $_POST['spamanvil_system_prompt'] ) ) {
			update_option( 'spamanvil_system_prompt', SpamAnvil_Activator::normalize_prompt( wp_unslash( $_POST['spamanvil_system_prompt'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- intentional: plain-text LLM prompt template, not HTML. Contains <comment_data> tags that wp_kses would strip.
		}
		if ( isset( $_POST['spamanvil_user_prompt'] ) ) {
			update_option( 'spamanvil_user_prompt', SpamAnvil_Activator::normalize_prompt( wp_unslash( $_POST['spamanvil_user_prompt'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- intentional: plain-text LLM prompt template, not HTML. Contains <comment_data> tags that wp_kses would strip.
		}
		if ( isset( $_POST['spamanvil_spam_words'] ) ) {
			update_option( 'spamanvil_spam_words', sanitize_textarea_field( wp_unslash( $_POST['spamanvil_spam_words'] ) ) );
		}
	}

	private function save_ip_settings() {
		check_admin_referer( 'spamanvil_ip' );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		update_option( 'spamanvil_ip_blocking_enabled', isset( $_POST['spamanvil_ip_blocking_enabled'] ) ? '1' : '0' );
		update_option( 'spamanvil_ip_block_threshold', absint( $_POST['spamanvil_ip_block_threshold'] ?? 3 ) );

		$ip_header_choices = array( 'remote_addr', 'cf', 'x_real_ip', 'xff_last', 'auto' );
		$ip_header         = isset( $_POST['spamanvil_trusted_ip_header'] ) ? sanitize_text_field( wp_unslash( $_POST['spamanvil_trusted_ip_header'] ) ) : 'remote_addr';
		update_option( 'spamanvil_trusted_ip_header', in_array( $ip_header, $ip_header_choices, true ) ? $ip_header : 'remote_addr' );
		update_option( 'spamanvil_ratelimit_enabled', isset( $_POST['spamanvil_ratelimit_enabled'] ) ? '1' : '0' );
		update_option( 'spamanvil_ratelimit_max', max( 1, min( 100, absint( $_POST['spamanvil_ratelimit_max'] ?? 5 ) ) ) );
		update_option( 'spamanvil_ratelimit_window', max( 5, min( 3600, absint( $_POST['spamanvil_ratelimit_window'] ?? 60 ) ) ) );
	}

	public function ajax_test_connection() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$provider_slug = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';

		if ( empty( $provider_slug ) ) {
			wp_send_json_error( __( 'No provider specified.', 'spamanvil' ) );
		}

		// Accept inline key/model/url from form fields so test works without saving first.
		$inline_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$inline_model = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '';
		$inline_url = isset( $_POST['api_url'] ) ? esc_url_raw( wp_unslash( $_POST['api_url'] ) ) : '';

		$overrides = array();
		// Ignore a masked key (the "****" placeholder for an unchanged field) so the
		// test uses the real stored key instead of testing the mask.
		if ( ! empty( $inline_key ) && false === strpos( $inline_key, '****' ) ) {
			$overrides['api_key'] = $inline_key;
		}
		if ( ! empty( $inline_model ) ) {
			$overrides['model'] = $inline_model;
		}
		if ( ! empty( $inline_url ) ) {
			$overrides['api_url'] = $inline_url;
		}

		$provider = $this->provider_factory->create( $provider_slug, $overrides );

		if ( is_wp_error( $provider ) ) {
			wp_send_json_error( $provider->get_error_message() );
		}

		$result = $provider->test_connection();

		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			// A rate limit means the key works and the plugin works — the account is
			// out of quota. Say so, with the remedy (1.21.0).
			if ( SpamAnvil_Provider_Factory::is_rate_limit_error( $result ) ) {
				$message = __( 'The provider accepted the key but refused the request: the account\'s request limit was reached (HTTP 429). This is not a configuration error.', 'spamanvil' )
					. ' ' . SpamAnvil_Provider_Factory::rate_limit_hint( $message )
					. ' — ' . $message;
			}
			wp_send_json_error( $message );
		}

		// A green Test Connection proves the AI is reachable again — record it so the
		// queue gives parked max_retries items an early retry cycle (1.14.0).
		update_option( 'spamanvil_last_llm_success', time(), false );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: list a provider's available models for the settings-page picker.
	 */
	public function ajax_list_models() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$provider_slug = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
		if ( empty( $provider_slug ) ) {
			wp_send_json_error( __( 'No provider specified.', 'spamanvil' ) );
		}

		$inline_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$inline_url = isset( $_POST['api_url'] ) ? esc_url_raw( wp_unslash( $_POST['api_url'] ) ) : '';

		// No model is chosen yet — pass a placeholder so create() doesn't reject an empty
		// model. Ignore a masked key so the stored key is resolved instead.
		$overrides = array( 'model' => 'model-listing' );
		if ( ! empty( $inline_key ) && false === strpos( $inline_key, '****' ) ) {
			$overrides['api_key'] = $inline_key;
		}
		if ( ! empty( $inline_url ) ) {
			$overrides['api_url'] = $inline_url;
		}

		$provider = $this->provider_factory->create( $provider_slug, $overrides );
		if ( is_wp_error( $provider ) ) {
			wp_send_json_error( $provider->get_error_message() );
		}

		if ( ! method_exists( $provider, 'list_models' ) ) {
			wp_send_json_error( __( 'This provider does not support listing models.', 'spamanvil' ) );
		}

		$models = $provider->list_models();
		if ( is_wp_error( $models ) ) {
			wp_send_json_error( $models->get_error_message() );
		}

		wp_send_json_success( array( 'models' => $models ) );
	}

	public function ajax_scan_pending() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		if ( ! SpamAnvil::is_enabled() ) {
			wp_send_json_error( __( 'SpamAnvil is turned off. Turn it on in the General tab to analyze comments.', 'spamanvil' ) );
		}

		// Count pending comments before scanning for the already_queued stat.
		$pending_count = (int) wp_count_comments()->moderated;

		// Capture stats before to compute auto_spam count.
		$heuristic_before = $this->stats->get_total( 'heuristic_blocked' );

		$enqueued = $this->queue->auto_enqueue_pending( 0, true ); // 0 = scan all; manual = re-analyze moderated too.

		$heuristic_after = $this->stats->get_total( 'heuristic_blocked' );
		$auto_spam       = $heuristic_after - $heuristic_before;
		$already_queued  = max( 0, $pending_count - $enqueued - $auto_spam );

		// Trigger immediate cron run so the queue starts processing without waiting.
		if ( $enqueued > 0 ) {
			spawn_cron();
		}

		wp_send_json_success( array(
			'enqueued'       => $enqueued,
			'auto_spam'      => $auto_spam,
			'already_queued' => $already_queued,
		) );
	}

	public function ajax_process_queue() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		if ( ! SpamAnvil::is_enabled() ) {
			wp_send_json_error( __( 'SpamAnvil is turned off. Turn it on in the General tab to analyze comments.', 'spamanvil' ) );
		}

		if ( '' === get_option( 'spamanvil_primary_provider', '' ) ) {
			wp_send_json_error( __( 'No provider configured. Go to the Providers tab to set one up.', 'spamanvil' ) );
		}

		// Extend PHP execution time — 45s is safe for most hosting environments.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 45 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- required for long-running LLM API calls.
		}

		$before       = $this->queue->get_queue_status();
		$stats_before = $this->stats->get_summary( 1 );

		// Time guard: stop processing after 25s to finish well within server timeouts.
		$attempted = $this->queue->process_batch( true, 25 );

		$after       = $this->queue->get_queue_status();
		$stats_after = $this->stats->get_summary( 1 );

		$completed = max( 0, $after['completed'] - $before['completed'] );
		$remaining = $after['queued'] + $after['failed'] + $after['max_retries'];

		wp_send_json_success( array(
			'processed'  => $completed,
			'attempted'  => $attempted,
			'remaining'  => $remaining,
			'queue'      => $after,
			'batch_spam' => max( 0, $stats_after['spam_detected'] - $stats_before['spam_detected'] ),
			'batch_ham'  => max( 0, $stats_after['ham_approved'] - $stats_before['ham_approved'] ),
			'alltime'    => array(
				'ai'        => $this->stats->get_total( 'spam_detected' ),
				'heuristic' => $this->stats->get_total( 'heuristic_blocked' ),
				'ip'        => $this->stats->get_total( 'ip_blocked' ),
			),
		) );
	}

	public function ajax_unblock_ip() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

		if ( ! $id ) {
			wp_send_json_error( __( 'Invalid IP ID.', 'spamanvil' ) );
		}

		$this->ip_manager->unblock_ip( $id );

		wp_send_json_success( __( 'IP unblocked.', 'spamanvil' ) );
	}

	public function ajax_clear_api_key() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$provider_slug = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
		$config        = SpamAnvil_Provider_Factory::get_provider_config( $provider_slug );

		if ( ! $config ) {
			wp_send_json_error( __( 'Invalid provider.', 'spamanvil' ) );
		}

		if ( defined( $config['constant_key'] ) ) {
			wp_send_json_error( __( 'Key is defined in wp-config.php and cannot be cleared from here.', 'spamanvil' ) );
		}

		delete_option( $config['option_key'] );
		delete_transient( 'spamanvil_health_check' );

		wp_send_json_success( __( 'API key cleared.', 'spamanvil' ) );
	}

	public function ajax_dismiss_notice() {
		check_ajax_referer( 'spamanvil_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'spamanvil' ) );
		}

		$notice = isset( $_POST['notice'] ) ? sanitize_text_field( wp_unslash( $_POST['notice'] ) ) : '';

		$allowed = array( 'spamanvil_dismiss_welcome', 'spamanvil_dismiss_review', 'spamanvil_dismiss_setup' );

		if ( ! in_array( $notice, $allowed, true ) ) {
			wp_send_json_error( __( 'Invalid notice.', 'spamanvil' ) );
		}

		update_option( $notice, '1' );

		wp_send_json_success();
	}

	/**
	 * Get masked API key for display.
	 */
	public function get_masked_key( $provider_slug ) {
		$config = SpamAnvil_Provider_Factory::get_provider_config( $provider_slug );

		if ( ! $config ) {
			return '';
		}

		// Check constant first.
		if ( defined( $config['constant_key'] ) ) {
			return $this->encryptor->mask( constant( $config['constant_key'] ) );
		}

		$encrypted = get_option( $config['option_key'], '' );
		if ( ! empty( $encrypted ) ) {
			$decrypted = $this->encryptor->decrypt( $encrypted );
			return $this->encryptor->mask( $decrypted );
		}

		return '';
	}

	public function has_constant_key( $provider_slug ) {
		$config = SpamAnvil_Provider_Factory::get_provider_config( $provider_slug );
		return $config && defined( $config['constant_key'] );
	}

	public function register_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'spamanvil_dashboard_widget',
			__( 'SpamAnvil', 'spamanvil' ),
			array( $this, 'render_dashboard_widget' )
		);
	}

	public function render_dashboard_widget() {
		$alltime_spam      = $this->stats->get_total( 'spam_detected' );
		$alltime_heuristic = $this->stats->get_total( 'heuristic_blocked' );
		$alltime_ip        = $this->stats->get_total( 'ip_blocked' );
		$alltime_blocked   = $alltime_spam + $alltime_heuristic + $alltime_ip;

		?>
		<div class="spamanvil-widget">
			<div class="spamanvil-widget-number"><?php echo esc_html( number_format_i18n( $alltime_blocked ) ); ?></div>
			<div class="spamanvil-widget-label"><?php esc_html_e( 'Spam Comments Blocked', 'spamanvil' ); ?></div>
			<div class="spamanvil-widget-breakdown">
				<?php
				printf(
					/* translators: 1: LLM spam count, 2: heuristic count, 3: IP blocked count */
					esc_html__( '%1$s by AI  |  %2$s by Heuristics  |  %3$s by IP Blocking', 'spamanvil' ),
					'<strong>' . esc_html( number_format_i18n( $alltime_spam ) ) . '</strong>',
					'<strong>' . esc_html( number_format_i18n( $alltime_heuristic ) ) . '</strong>',
					'<strong>' . esc_html( number_format_i18n( $alltime_ip ) ) . '</strong>'
				);
				?>
			</div>
			<div class="spamanvil-widget-links">
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=spamanvil' ) ); ?>"><?php esc_html_e( 'Settings', 'spamanvil' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=spamanvil&tab=stats' ) ); ?>"><?php esc_html_e( 'Statistics', 'spamanvil' ); ?></a>
				<?php if ( $alltime_blocked >= 20 && ! get_option( 'spamanvil_dismiss_review' ) ) : ?>
					<a href="https://wordpress.org/support/plugin/spamanvil/reviews/#new-post" target="_blank" rel="noopener noreferrer" class="spamanvil-widget-rate"><?php esc_html_e( 'Rate ★★★★★', 'spamanvil' ); ?></a>
				<?php endif; ?>
				<a href="https://github.com/sponsors/alexandreamato" target="_blank" rel="noopener noreferrer" class="spamanvil-widget-rate"><?php esc_html_e( 'Sponsor ☕', 'spamanvil' ); ?></a>
			</div>
		</div>
		<?php
	}
}
