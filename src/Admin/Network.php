<?php
/**
 * Network Admin: the network kill switch and usage per site.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Admin;

use AryanX\Axle\AiGuard\KillSwitch;
use AryanX\Axle\AiGuard\NetworkBudget;
use AryanX\Axle\AiGuard\Prices;
use AryanX\Axle\AiGuard\Schema;
use AryanX\Axle\AiGuard\Service;
use AryanX\Axle\AiGuard\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Budgets stay per site. The network switch turns AI off on every site and
 * wins over each site's own switches.
 */
final class Network implements Service {

	public const SLUG = 'axle-ai-guard-network';

	/**
	 * Usage counters.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Sets up the network screen.
	 *
	 * @param Usage $usage Usage counters.
	 */
	public function __construct( Usage $usage ) {
		$this->usage = $usage;
	}

	/**
	 * Adds the menu and the form handler on multisite.
	 */
	public function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_axle_ai_guard_network_kill', array( $this, 'handle' ) );
		add_action( 'admin_post_axle_ai_guard_network_budget', array( $this, 'handle_budget' ) );
	}

	/**
	 * Adds Settings > AI Guard in Network Admin.
	 */
	public function add_page(): void {
		$hook = add_submenu_page( 'settings.php', __( 'Axle AI Guard', 'axle-ai-guard' ), __( 'AI Guard', 'axle-ai-guard' ), 'manage_network_options', self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( AxleUi::class, 'enqueue' ) );
		}
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage AI Guard.', 'axle-ai-guard' ) );
		}

		$on = KillSwitch::network();
		echo '<div class="wrap axle-ui aag-wrap"><h1 class="wp-heading-inline">' . esc_html__( 'AI Guard', 'axle-ai-guard' ) . '</h1>';
		echo ' <span class="axle-status axle-badge axle-badge--' . ( $on ? 'error' : 'good' ) . '">' . esc_html( $on ? __( 'AI is off', 'axle-ai-guard' ) : __( 'Guarding', 'axle-ai-guard' ) ) . '</span>';
		echo '<hr class="wp-header-end">';
		echo '<p class="axle-intro">' . esc_html__( 'Switch AI calls off on every site of the network at once, and see what each site used this month.', 'axle-ai-guard' ) . '</p>';
		echo '<section class="axle-card' . ( $on ? '' : ' axle-card--danger' ) . '"><h2 class="axle-card__title">' . esc_html__( 'Network kill switch', 'axle-ai-guard' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( network_admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="axle_ai_guard_network_kill">';
		wp_nonce_field( 'axle_ai_guard_network_kill' );
		if ( $on ) {
			echo '<p><span class="axle-badge axle-badge--error">' . esc_html__( 'Switched off', 'axle-ai-guard' ) . '</span> ' . esc_html__( 'AI calls are switched off on every site of the network.', 'axle-ai-guard' ) . '</p>';
			echo '<input type="hidden" name="on" value="0"><button type="submit" class="button button-primary">' . esc_html__( 'Turn AI back on for the network', 'axle-ai-guard' ) . '</button>';
		} else {
			echo '<p>' . esc_html__( 'This blocks every AI call on every site until you turn it back on. Nothing is deleted, and you can undo it here at any time.', 'axle-ai-guard' ) . '</p>';
			echo '<p><label for="aag-network-reason">' . esc_html__( 'Reason', 'axle-ai-guard' ) . '</label> <input type="text" id="aag-network-reason" name="reason" class="regular-text"></p>';
			echo '<input type="hidden" name="on" value="1"><button type="submit" class="button axle-button--danger">' . esc_html__( 'Switch AI off on every site', 'axle-ai-guard' ) . '</button>';
		}
		echo '</form></section>';

		$this->render_budget();

		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Usage this month per site', 'axle-ai-guard' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Site', 'axle-ai-guard' ) . '</th><th scope="col">' . esc_html__( 'Calls', 'axle-ai-guard' ) . '</th><th scope="col">' . esc_html__( 'Tokens', 'axle-ai-guard' ) . '</th><th scope="col">' . esc_html__( 'Cost', 'axle-ai-guard' ) . '</th><th scope="col">' . esc_html__( 'Blocked', 'axle-ai-guard' ) . '</th></tr></thead><tbody>';

		/**
		 * Filters how many sites the network usage table shows per page. Each row switches to the
		 * site, so keep it small.
		 *
		 * @param int $per_page Default 50, between 10 and 200.
		 */
		$per_page = max( 10, min( 200, (int) apply_filters( 'axle_ai_guard_network_sites_per_page', 50 ) ) );
		$total    = (int) get_sites(
			array(
				'count'  => true,
				'number' => 0,
			)
		);
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$paged    = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page number of a read-only list.
		$paged    = max( 1, min( $pages, $paged ) );

		foreach ( get_sites(
			array(
				'number'  => $per_page,
				'offset'  => ( $paged - 1 ) * $per_page,
				'orderby' => 'id',
				'order'   => 'ASC',
				'fields'  => 'ids',
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$row      = Schema::ready() ? $this->usage->get( Usage::periods()['month'], 'global' ) : null;
			$name     = (string) get_option( 'blogname' );
			$settings = get_option( 'axle_ai_guard_settings', array() );
			$currency = is_array( $settings ) && ! empty( $settings['currency'] ) ? (string) $settings['currency'] : 'USD';
			restore_current_blog();

			echo '<tr><th scope="row">' . esc_html( $name ) . '</th>';
			if ( $row ) {
				echo '<td>' . esc_html( number_format_i18n( $row['calls'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['tokens'] ) ) . '</td><td>' . esc_html( Prices::format( $row['cost'], $currency ) ) . '</td><td>' . esc_html( number_format_i18n( $row['blocked'] ) ) . '</td>';
			} else {
				echo '<td colspan="4">' . esc_html__( 'Not active on this site.', 'axle-ai-guard' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( $total > $per_page ) {
			echo '<p class="axle-muted">' . esc_html(
				sprintf(
					/* translators: 1: first site number, 2: last site number, 3: total sites. */
					__( 'Showing sites %1$s to %2$s of %3$s.', 'axle-ai-guard' ),
					number_format_i18n( ( $paged - 1 ) * $per_page + 1 ),
					number_format_i18n( min( $total, $paged * $per_page ) ),
					number_format_i18n( $total )
				)
			) . '</p>';
			echo '<nav class="aag-pages" aria-label="' . esc_attr__( 'Pages', 'axle-ai-guard' ) . '">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</nav>';
		}
		echo '</section>';
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The network budget form, with what is used and what is left.
	 */
	private function render_budget(): void {
		$budget   = NetworkBudget::get();
		$used     = ( new NetworkBudget( $this->usage ) )->used();
		$settings = get_option( 'axle_ai_guard_settings', array() );
		$currency = is_array( $settings ) && ! empty( $settings['currency'] ) ? (string) $settings['currency'] : 'USD';

		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Network budget', 'axle-ai-guard' ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: currency code. */
				__( 'One monthly budget for every site. Empty means no limit. Money is in %s, the currency of the main site. When the whole network passes it every site is stopped. A share stops one site that has used its part, and leaves the others running.', 'axle-ai-guard' ),
				$currency
			)
		) . '</p>';
		echo '<form method="post" action="' . esc_url( network_admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="axle_ai_guard_network_budget">';
		wp_nonce_field( 'axle_ai_guard_network_budget' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="aag-net-cost">%1$s</label></th><td><input type="text" inputmode="decimal" id="aag-net-cost" name="monthly_cost" value="%2$s" class="small-text"></td></tr>',
			esc_html__( 'Money per month', 'axle-ai-guard' ),
			esc_attr( $budget['monthly_cost'] ? (string) round( $budget['monthly_cost'] / 1000000, 2 ) : '' )
		);
		printf(
			'<tr><th scope="row"><label for="aag-net-tokens">%1$s</label></th><td><input type="number" min="0" id="aag-net-tokens" name="monthly_tokens" value="%2$s" class="small-text"></td></tr>',
			esc_html__( 'Tokens per month', 'axle-ai-guard' ),
			esc_attr( $budget['monthly_tokens'] ? (string) $budget['monthly_tokens'] : '' )
		);
		printf(
			'<tr><th scope="row"><label for="aag-net-share">%1$s</label></th><td><input type="number" min="0" max="100" id="aag-net-share" name="share_percent" value="%2$s" class="small-text"> %3$s</td></tr>',
			esc_html__( 'Most one site may use', 'axle-ai-guard' ),
			esc_attr( $budget['share_percent'] ? (string) $budget['share_percent'] : '' ),
			esc_html__( '% of the budget (empty: no cap per site)', 'axle-ai-guard' )
		);
		echo '</tbody></table>';
		if ( $budget['monthly_cost'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: used money, 2: budget, 3: left. */
					__( 'Used this month: %1$s of %2$s. Left: %3$s.', 'axle-ai-guard' ),
					Prices::format( $used['cost'], $currency ),
					Prices::format( $budget['monthly_cost'], $currency ),
					Prices::format( max( 0, $budget['monthly_cost'] - $used['cost'] ), $currency )
				)
			) . '</p>';
		}
		if ( $budget['monthly_tokens'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: used tokens, 2: budget, 3: left. */
					__( 'Tokens used this month: %1$s of %2$s. Left: %3$s.', 'axle-ai-guard' ),
					number_format_i18n( $used['tokens'] ),
					number_format_i18n( $budget['monthly_tokens'] ),
					number_format_i18n( max( 0, $budget['monthly_tokens'] - $used['tokens'] ) )
				)
			) . '</p>';
		}
		submit_button( __( 'Save the network budget', 'axle-ai-guard' ) );
		echo '</form></section>';
	}

	/**
	 * Saves the network budget.
	 */
	public function handle_budget(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage AI Guard.', 'axle-ai-guard' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'axle_ai_guard_network_budget' );

		$cost = isset( $_POST['monthly_cost'] ) ? Prices::to_micros( sanitize_text_field( wp_unslash( $_POST['monthly_cost'] ) ) ) : 0;
		NetworkBudget::save(
			array(
				'monthly_cost'   => $cost,
				'monthly_tokens' => isset( $_POST['monthly_tokens'] ) ? absint( wp_unslash( $_POST['monthly_tokens'] ) ) : 0,
				'share_percent'  => isset( $_POST['share_percent'] ) ? absint( wp_unslash( $_POST['share_percent'] ) ) : 0,
			)
		);
		/**
		 * Fires when the network budget is saved.
		 *
		 * @param array $budget monthly_tokens, monthly_cost, share_percent.
		 * @param int   $user_id Who saved it.
		 */
		do_action( 'axle_ai_guard_network_budget_saved', NetworkBudget::get(), get_current_user_id() );

		wp_safe_redirect( network_admin_url( 'settings.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Turns the network switch on or off.
	 */
	public function handle(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage AI Guard.', 'axle-ai-guard' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'axle_ai_guard_network_kill' );

		$on = isset( $_POST['on'] ) && '1' === sanitize_key( wp_unslash( $_POST['on'] ) );
		if ( $on ) {
			update_site_option(
				KillSwitch::NETWORK_OPTION,
				array(
					'on'     => true,
					'reason' => isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '',
					'by'     => get_current_user_id(),
					'at'     => time(),
				)
			);
			/** This action is documented in src/KillSwitch.php */
			do_action( 'axle_ai_guard_kill_switch_on', 'network', '', array( 'by' => get_current_user_id() ) );
		} else {
			delete_site_option( KillSwitch::NETWORK_OPTION );
			/** This action is documented in src/KillSwitch.php */
			do_action( 'axle_ai_guard_kill_switch_off', 'network', '', get_current_user_id() );
		}

		wp_safe_redirect( network_admin_url( 'settings.php?page=' . self::SLUG ) );
		exit;
	}
}
