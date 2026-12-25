<?php
/**
 * Admin screen: Report, Claude access and Help tabs, in the VECTO Cache design.
 * The markup mirrors the VECTO Cache app shell (sidebar, hero, cards) so the ported CSS applies.
 *
 * Everything that comes from the scanner is untrusted and is escaped on output.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Admin;

use WPSiteDoctor\Connector\Codes;
use WPSiteDoctor\Connector\RestRoute;
use WPSiteDoctor\Connector\ScannerClient;

defined( 'ABSPATH' ) || exit;

class Page {

	const SLUG          = 'wp-site-doctor';
	const HOOK          = 'toplevel_page_wp-site-doctor';
	const REPORT_OPTION = 'wpsdc_last_report';
	const MAX_BYTES     = 204800;
	const PRIVACY_URL   = 'https://github.com/CrzGazan/wp-claude-plugins/blob/main/PRIVACY.md';
	const TERMS_URL     = 'https://github.com/CrzGazan/wp-claude-plugins/blob/main/TERMS.md';
	const WORDFENCE_URL = 'https://www.wordfence.com/threat-intel/';
	const DOMAIN        = 'diagnora-site-check';

	/**
	 * The text above the Run check button.
	 */
	public static function safety_note(): string {
		return __( 'Run check sends your site address and a one-time code to the WP Site Doctor scanner at plugins.vecto.digital. The scanner reads your public pages and the inside summary from this plugin. Nothing else is sent.', 'diagnora-site-check' );
	}

	/**
	 * Report areas in display order: key => array( label, icon ).
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function areas(): array {
		return array(
			'security'  => array( __( 'Security', 'diagnora-site-check' ), 'shield' ),
			'updates'   => array( __( 'Updates', 'diagnora-site-check' ), 'tools' ),
			'speed'     => array( __( 'Speed', 'diagnora-site-check' ), 'bolt' ),
			'stability' => array( __( 'Stability', 'diagnora-site-check' ), 'server' ),
			'seo'       => array( __( 'SEO', 'diagnora-site-check' ), 'scan' ),
		);
	}

	/**
	 * Tabs: key => array( label, icon ).
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function tabs(): array {
		return array(
			'report' => array( __( 'Report', 'diagnora-site-check' ), 'gauge' ),
			'access' => array( __( 'Claude access', 'diagnora-site-check' ), 'lock' ),
			'help'   => array( __( 'Help', 'diagnora-site-check' ), 'file' ),
		);
	}

	/**
	 * Top-level menu with the VECTO shield icon.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Diagnora Site Check', 'diagnora-site-check' ),
			__( 'Diagnora', 'diagnora-site-check' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' ),
			Icons::menu_icon(),
			80
		);
	}

	/**
	 * Styles and script, only on our own screen.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public static function assets( string $hook ): void {
		if ( self::HOOK !== $hook ) {
			return;
		}
		$base    = dirname( __DIR__, 2 ) . '/diagnora-site-check.php';
		$version = defined( 'WPSDC_VERSION' ) ? WPSDC_VERSION : '0.1.5';
		wp_enqueue_style( 'wpsdc-admin', plugins_url( 'assets/admin.css', $base ), array(), $version );
		wp_enqueue_script( 'wpsdc-admin', plugins_url( 'assets/admin.js', $base ), array(), $version, true );
	}

	/**
	 * Menu callback. The HTML is built from escaped parts and then filtered once more
	 * against an explicit allow list, so only known tags and attributes are printed.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to see this page.', 'diagnora-site-check' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab choice, checked against a fixed list.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'report';
		echo wp_kses( self::page_html( $tab ), self::allowed_html() );
	}

	/**
	 * Tags and attributes the screen may print.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$common = array(
			'class'     => true,
			'id'        => true,
			'role'      => true,
			'hidden'      => true,
			'aria-live'   => true,
			'aria-hidden' => true,
		);
		$tags   = array(
			'div'     => $common,
			'main'    => $common,
			'aside'   => $common,
			'nav'     => $common,
			'header'  => $common,
			'footer'  => $common,
			'section' => $common,
			'article' => $common,
			'span'    => $common + array( 'aria-live' => true ),
			'p'       => $common,
			'small'   => $common,
			'h1'      => $common,
			'h2'      => $common,
			'h3'      => $common,
			'ul'      => $common,
			'li'      => $common,
			'table'   => $common,
			'tbody'   => $common,
			'tr'      => $common,
			'th'      => $common,
			'td'      => $common,
			'code'    => $common,
			'strong'  => $common,
			'a'       => $common + array(
				'href'         => true,
				'target'       => true,
				'rel'          => true,
				'aria-current' => true,
			),
			'img'     => array(
				'class' => true,
				'src'   => true,
				'alt'   => true,
			),
			'form'    => array(
				'method' => true,
				'action' => true,
				'class'  => true,
			),
			'input'   => array(
				'type'  => true,
				'name'  => true,
				'value' => true,
			),
			'button'  => $common + array(
				'type'     => true,
				'disabled' => true,
				'data-*'   => true,
			),
		);
		return array_merge( $tags, Icons::allowed_html() );
	}

	/**
	 * The whole screen as HTML.
	 *
	 * @param string     $tab   Tab key.
	 * @param Codes|null $codes Code store (tests pass a fake).
	 */
	public static function page_html( string $tab, ?Codes $codes = null ): string {
		if ( ! isset( self::tabs()[ $tab ] ) ) {
			$tab = 'report';
		}
		$html  = '<div class="wrap vecto-sd-admin"><div class="vecto-app">';
		$html .= self::sidebar( $tab );
		$html .= '<main class="vecto-main">';
		$html .= self::hero( $tab );
		if ( 'access' === $tab ) {
			$html .= self::access_tab( $codes ? $codes : new Codes() );
		} elseif ( 'help' === $tab ) {
			$html .= self::help_tab();
		} else {
			$html .= self::report_tab();
		}
		$html .= self::footer();
		$html .= '</main></div></div>';
		return $html;
	}

	private static function tab_url( string $tab ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab );
	}

	private static function sidebar( string $active ): string {
		$main  = dirname( __DIR__, 2 ) . '/diagnora-site-check.php';
		$logo  = plugins_url( 'assets/vecto-mark.svg', $main );
		$arrow = plugins_url( 'assets/vecto-arrow.svg', $main );
		$html  = '<aside class="vecto-sidebar"><div class="vecto-sidebar-brand is-full-logo"><img class="vecto-sidebar-logo" src="' . esc_url( $logo ) . '" alt="VECTO"></div><nav class="vecto-nav">';
		foreach ( self::tabs() as $tab => $data ) {
			$is_active = $active === $tab;
			$html     .= '<a class="' . esc_attr( $is_active ? 'vecto-nav-item is-active' : 'vecto-nav-item' ) . '"'
				. ( $is_active ? ' aria-current="page"' : '' )
				. ' href="' . esc_url( self::tab_url( $tab ) ) . '">';
			$html     .= '<span class="vecto-nav-label">' . Icons::svg( $data[1] ) . '<span>' . esc_html( $data[0] ) . '</span></span></a>';
		}
		$html .= '</nav><div class="vecto-sidebar-footer"><img class="vecto-footer-logo" src="' . esc_url( $arrow ) . '" alt="VECTO"><span>' . esc_html__( 'Plain-English site checks', 'diagnora-site-check' ) . '</span></div></aside>';
		return $html;
	}

	private static function hero( string $tab ): string {
		$text = array(
			'report' => __( 'A read-only health check of your site, in plain English.', 'diagnora-site-check' ),
			'access' => __( 'Let Claude run a deep check of this site with a short-lived code.', 'diagnora-site-check' ),
			'help'   => __( 'What this plugin reads, and where to get help.', 'diagnora-site-check' ),
		);
		$html = '<header class="vecto-hero"><div class="vecto-hero-title"><div><h1>Diagnora <span>Site Check</span></h1><p>' . esc_html( $text[ $tab ] ) . '</p></div></div>';
		if ( 'report' === $tab ) {
			$html .= '<div class="vecto-actions">';
			$html .= '<span class="wpsdc-spinner" id="wpsdc-spinner" aria-hidden="true"></span>';
			$html .= '<button type="button" class="vecto-button vecto-button-primary" id="wpsdc-run"'
				. ' data-ajax-url="' . esc_attr( admin_url( 'admin-ajax.php' ) ) . '"'
				. ' data-nonce="' . esc_attr( wp_create_nonce( 'wpsdc_run' ) ) . '"'
				. ' data-running="' . esc_attr__( 'Checking your site. This can take up to a minute.', 'diagnora-site-check' ) . '"'
				. ' data-failed="' . esc_attr( ScannerClient::network_message() ) . '"'
				. ' data-bad-reply="' . esc_attr__( 'Your server stopped the check before it finished. Please try again.', 'diagnora-site-check' ) . '">'
				. Icons::svg( 'scan' ) . '<span>' . esc_html__( 'Run check', 'diagnora-site-check' ) . '</span></button>';
			$html .= '</div>';
		}
		$html .= '</header>';
		return $html;
	}

	private static function footer(): string {
		$html  = '<footer class="vecto-card wpsdc-footer">';
		$html .= '<p>' . esc_html__( 'Need help fixing this?', 'diagnora-site-check' ) . '</p>' . "\n";
		$html .= '<p>' . esc_html__( 'Ashot S. - WP Development Team Lead, VECTO Digital', 'diagnora-site-check' ) . '</p>' . "\n";
		$html .= '<p>' . esc_html__( 'LinkedIn:', 'diagnora-site-check' ) . ' <a href="' . esc_url( 'https://www.linkedin.com/in/ashot-sanamyan' ) . '" target="_blank" rel="noopener noreferrer">https://www.linkedin.com/in/ashot-sanamyan</a></p>' . "\n";
		$html .= '<p>' . esc_html__( 'Email:', 'diagnora-site-check' ) . ' <a href="' . esc_url( 'mailto:ashot@vecto.digital' ) . '">ashot@vecto.digital</a></p>' . "\n";
		$html .= '</footer>';
		return $html;
	}

	/* ---------------------------------------------------------------- Report tab */

	private static function report_tab(): string {
		$html  = '<div class="vecto-safety-note">' . Icons::svg( 'lock' ) . '<span>' . esc_html( self::safety_note() ) . '</span></div>';
		$html .= '<div class="vecto-notice is-error" id="wpsdc-message" role="alert" aria-live="polite" hidden></div>';
		$html .= '<div id="wpsdc-report">';
		$saved = get_option( self::REPORT_OPTION, false );
		$clean = is_array( $saved ) ? self::clean_report( $saved ) : null;
		if ( null === $clean ) {
			$html .= '<div class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'checklist' ) . esc_html__( 'No report yet', 'diagnora-site-check' ) . '</h2>'
				. '<p>' . esc_html__( 'Click Run check to see how healthy your site is. It is free and it only reads.', 'diagnora-site-check' ) . '</p></div></div>';
		} else {
			$html .= self::report_html( $clean );
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * The report part of the Report tab. Also the Run check answer.
	 *
	 * @param array $r A report that went through clean_report().
	 */
	public static function report_html( array $r ): string {
		$html  = self::score_html( $r );
		$html .= '<div class="vecto-grid wpsdc-areas">';
		foreach ( self::areas() as $key => $meta ) {
			$html .= self::area_card( $meta, $r['areas'][ $key ] ?? array() );
		}
		$html .= '</div>';

		if ( ! empty( $r['is_wordpress'] ) && isset( $r['vulns'] ) && 'checked' !== $r['vulns'] ) {
			$html .= '<div class="vecto-notice" role="status"><p>' . esc_html__( 'Known security problems could not be checked this time.', 'diagnora-site-check' ) . '</p></div>';
		}

		$findings = isset( $r['findings'] ) && is_array( $r['findings'] ) ? $r['findings'] : array();
		if ( empty( $findings ) ) {
			$html .= '<div class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'checklist' ) . esc_html__( 'Nothing to fix', 'diagnora-site-check' ) . '</h2>'
				. '<p>' . esc_html__( 'These checks found nothing that needs fixing.', 'diagnora-site-check' ) . '</p></div></div>';
		} else {
			// Red first, then yellow. The order from the scanner is kept inside each group.
			$sorted = array_merge(
				array_values( array_filter( $findings, array( self::class, 'is_red' ) ) ),
				array_values(
					array_filter(
						$findings,
						function ( $f ) {
							return ! self::is_red( $f );
						}
					)
				)
			);
			$html  .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'bolt' ) . esc_html__( 'Fix these first', 'diagnora-site-check' ) . '</h2></div><div class="vecto-audit-findings">';
			foreach ( array_slice( $sorted, 0, 3 ) as $f ) {
				$html .= self::finding_html( $f );
			}
			$html .= '</div></section>';

			foreach ( self::areas() as $key => $meta ) {
				$in_area = array_values(
					array_filter(
						$sorted,
						function ( $f ) use ( $key ) {
							return $key === $f['area'];
						}
					)
				);
				if ( empty( $in_area ) ) {
					continue;
				}
				$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( $meta[1] ) . esc_html( $meta[0] ) . '</h2></div><div class="vecto-audit-findings">';
				foreach ( $in_area as $f ) {
					$html .= self::finding_html( $f );
				}
				$html .= '</div></section>';
			}
		}

		if ( ! empty( $r['checked_at'] ) ) {
			/* translators: %s: date and time of the last check. */
			$html .= '<p class="wpsdc-last">' . esc_html( sprintf( __( 'Last checked: %s', 'diagnora-site-check' ), wp_date( 'F j, Y, g:i a', (int) $r['checked_at'] ) ) ) . '</p>';
		}
		return $html;
	}

	private static function is_red( array $f ): bool {
		return isset( $f['severity'] ) && 'red' === $f['severity'];
	}

	private static function score_html( array $r ): string {
		$basis = ! empty( $r['deep'] )
			? __( 'Based on public and inside checks.', 'diagnora-site-check' )
			: __( 'Based on public checks.', 'diagnora-site-check' );
		$html  = '<section class="vecto-card wpsdc-score">';
		if ( isset( $r['score'] ) && is_int( $r['score'] ) ) {
			$verdict = isset( $r['verdict'] ) && is_string( $r['verdict'] ) ? $r['verdict'] : '';
			$html   .= '<div class="wpsdc-score-num">' . esc_html( (string) $r['score'] ) . '<small>/100</small></div>';
			$html   .= '<div><h2>' . esc_html( $verdict ) . '</h2><p>' . esc_html( $basis ) . '</p></div>';
		} else {
			$reasons = array(
				'blocked'       => __( 'A firewall or security tool stopped the public check.', 'diagnora-site-check' ),
				'redirect_loop' => __( 'Your home page sends visitors in a loop, so it never loads.', 'diagnora-site-check' ),
				'unreachable'   => __( 'Your home page did not load.', 'diagnora-site-check' ),
				'ssl_expired'   => __( 'The secure connection failed: the certificate has run out.', 'diagnora-site-check' ),
				'ssl_invalid'   => __( 'The secure connection failed: the certificate is not valid.', 'diagnora-site-check' ),
			);
			if ( isset( $r['public_error'] ) && is_string( $r['public_error'] ) && isset( $reasons[ $r['public_error'] ] ) ) {
				$why = $reasons[ $r['public_error'] ];
			} elseif ( ! empty( $r['public_error'] ) ) {
				$why = __( 'The public part of the check could not be done.', 'diagnora-site-check' );
			} else {
				$why = __( 'There was not enough to score this time.', 'diagnora-site-check' );
			}
			$html .= '<div class="wpsdc-score-num"><small>--</small></div>';
			$html .= '<div><h2>' . esc_html__( 'Not scored this time', 'diagnora-site-check' ) . '</h2><p>' . esc_html( $why . ' ' . __( 'The findings below are still shown.', 'diagnora-site-check' ) ) . '</p></div>';
		}
		$html .= '</section>';
		return $html;
	}

	private static function area_card( array $meta, array $area ): string {
		$status = isset( $area['status'] ) ? $area['status'] : 'not_checked';
		$score  = isset( $area['score'] ) && is_int( $area['score'] ) ? $area['score'] : null;
		$badge  = '';
		if ( 'not_checked' === $status || null === $score ) {
			$main = __( 'Not checked', 'diagnora-site-check' );
		} else {
			$main = $score . '/100';
			if ( 'partial' === $status ) {
				$badge = '<span class="vecto-badge vecto-floating-badge">' . esc_html__( 'Partly checked', 'diagnora-site-check' ) . '</span>';
			}
		}
		return '<div class="vecto-summary-card"><span class="vecto-summary-icon">' . Icons::svg( $meta[1] ) . '</span>' . $badge
			. '<p>' . esc_html( $meta[0] ) . '</p><h2>' . esc_html( $main ) . '</h2></div>';
	}

	private static function finding_html( array $f ): string {
		$red   = self::is_red( $f );
		$class = $red ? 'vecto-audit-finding is-warn' : 'vecto-audit-finding is-yellow';
		$label = $red ? __( 'Fix soon', 'diagnora-site-check' ) : __( 'Worth fixing', 'diagnora-site-check' );
		$html  = '<article class="' . esc_attr( $class ) . '"><h3>' . Icons::svg( $red ? 'shield' : 'clock' )
			. '<span>' . esc_html( $f['title'] ) . '</span><span class="vecto-badge">' . esc_html( $label ) . '</span></h3>';
		$html .= '<p>' . esc_html( $f['meaning'] ) . '</p>';
		/* translators: %s: what to do to fix the problem. */
		$html .= '<small>' . esc_html( sprintf( __( 'How to fix: %s', 'diagnora-site-check' ), $f['fix'] ) ) . '</small>';
		if ( '' !== $f['evidence'] ) {
			/* translators: %s: what the check found on the site. */
			$html .= '<small>' . esc_html( sprintf( __( 'Found: %s', 'diagnora-site-check' ), $f['evidence'] ) ) . '</small>';
		}
		if ( ! empty( $f['source'] ) ) {
			$link = esc_url( $f['source']['link'] );
			$name = '' !== $f['source']['name'] ? $f['source']['name'] : 'Wordfence Intelligence';
			/* translators: %s: name of the data source, for example Wordfence Intelligence. */
			$text = sprintf( __( 'Source: %s', 'diagnora-site-check' ), $name );
			if ( '' !== $link ) {
				$html .= '<small><a href="' . $link . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a></small>';
			} else {
				$html .= '<small>' . esc_html( $text ) . '</small>';
			}
			if ( '' !== $f['source']['notice'] ) {
				$html .= '<small>' . esc_html( $f['source']['notice'] ) . '</small>';
			}
		}
		$html .= '</article>';
		return $html;
	}

	/* ---------------------------------------------------------------- Report storage */

	/**
	 * Check a scanner answer and keep only what we show. Returns null if it does not look
	 * like a report. Every string is cut to a safe length. The total is capped. Anything
	 * else in the answer (including any code) is dropped.
	 *
	 * @param mixed $raw Value from the scanner or the options table.
	 */
	public static function clean_report( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		foreach ( array( 'score', 'areas', 'findings', 'checked_at' ) as $key ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				return null;
			}
		}
		$checked_at = self::timestamp( $raw['checked_at'] );
		if ( ! is_array( $raw['areas'] ) || ! is_array( $raw['findings'] ) || null === $checked_at ) {
			return null;
		}
		if ( null !== $raw['score'] && ! is_int( $raw['score'] ) ) {
			return null;
		}

		$str = function ( $v, int $max ): string {
			return is_string( $v ) ? mb_substr( $v, 0, $max ) : '';
		};

		$area_keys = self::areas();
		$areas     = array();
		foreach ( array_keys( $area_keys ) as $key ) {
			$a = isset( $raw['areas'][ $key ] ) && is_array( $raw['areas'][ $key ] ) ? $raw['areas'][ $key ] : array();
			$s = isset( $a['status'] ) && is_string( $a['status'] ) ? $a['status'] : 'not_checked';
			if ( ! in_array( $s, array( 'checked', 'partial', 'not_checked' ), true ) ) {
				$s = 'not_checked';
			}
			$areas[ $key ] = array(
				'score'  => isset( $a['score'] ) && is_int( $a['score'] ) ? max( 0, min( 100, $a['score'] ) ) : null,
				'status' => $s,
			);
		}

		$findings = array();
		foreach ( $raw['findings'] as $f ) {
			if ( count( $findings ) >= 100 ) {
				break;
			}
			if ( ! is_array( $f ) || ! isset( $f['area'] ) || ! is_string( $f['area'] ) || ! isset( $area_keys[ $f['area'] ] ) ) {
				continue;
			}
			$row = array(
				'id'       => $str( $f['id'] ?? '', 80 ),
				'area'     => $f['area'],
				'severity' => isset( $f['severity'] ) && 'red' === $f['severity'] ? 'red' : 'yellow',
				'title'    => $str( $f['title'] ?? '', 200 ),
				'meaning'  => $str( $f['meaning'] ?? '', 1000 ),
				'fix'      => $str( $f['fix'] ?? '', 1000 ),
				'evidence' => $str( $f['evidence'] ?? '', 300 ),
			);
			if ( isset( $f['source'] ) && is_array( $f['source'] ) ) {
				$link = $str( $f['source']['link'] ?? '', 500 );
				if ( 0 === strpos( $link, 'https://' ) ) {
					$row['source'] = array(
						'name'   => $str( $f['source']['name'] ?? '', 60 ),
						'link'   => $link,
						'notice' => $str( $f['source']['notice'] ?? '', 600 ),
					);
				}
			}
			$findings[] = $row;
		}

		$error = isset( $raw['public_error'] ) && is_string( $raw['public_error'] ) && 1 === preg_match( '/\A[a-z_]{1,40}\z/', $raw['public_error'] ) ? $raw['public_error'] : null;
		$vulns = isset( $raw['vulns'] ) && 'checked' === $raw['vulns'] ? 'checked' : 'not_checked';
		$clean = array(
			'url'          => $str( $raw['url'] ?? '', 300 ),
			'deep'         => ! empty( $raw['deep'] ),
			'vulns'        => $vulns,
			'checked_at'   => $checked_at,
			'is_wordpress' => ! empty( $raw['is_wordpress'] ),
			'score'        => null === $raw['score'] ? null : max( 0, min( 100, $raw['score'] ) ),
			'verdict'      => null === $raw['score'] ? null : $str( $raw['verdict'] ?? '', 40 ),
			'public_error' => $error,
			'areas'        => $areas,
			'findings'     => $findings,
		);

		while ( ! empty( $clean['findings'] ) && strlen( (string) wp_json_encode( $clean ) ) > self::MAX_BYTES ) {
			array_pop( $clean['findings'] );
		}
		return $clean;
	}

	/**
	 * The time of a check as a Unix time. The scanner sends an ISO 8601 string such as
	 * 2026-12-16T10:00:00Z. A saved report already has a number. Anything else is null.
	 *
	 * @param mixed $value checked_at from the scanner or the options table.
	 */
	private static function timestamp( $value ): ?int {
		if ( is_int( $value ) ) {
			$time = $value;
		} elseif ( is_string( $value ) && '' !== $value && strlen( $value ) <= 40 ) {
			$time = ctype_digit( $value ) ? (int) $value : strtotime( $value );
		} else {
			return null;
		}
		return is_int( $time ) && $time > 0 ? $time : null;
	}

	/* ---------------------------------------------------------------- Ajax and form handlers */

	/**
	 * Check the signed-in user and the nonce for an ajax call. Sends the error and returns false on failure.
	 *
	 * @param string $action Nonce action.
	 */
	private static function ajax_allowed( string $action ): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'diagnora-site-check' ) ), 403 );
			return false;
		}
		if ( ! check_ajax_referer( $action, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page is out of date. Please reload it and try again.', 'diagnora-site-check' ) ), 403 );
			return false;
		}
		return true;
	}

	/**
	 * Admin-ajax wpsdc_run. WordPress calls this with no argument, or with one empty
	 * string, so it takes no typed parameters. The logic is in run_handler().
	 */
	public static function ajax_run(): void {
		self::run_handler( null, null );
	}

	/**
	 * Logic of wpsdc_run. Needs manage_options and the wpsdc_run nonce.
	 *
	 * @param ScannerClient|null $client Scanner client (tests pass a fake).
	 * @param Codes|null         $codes  Code store (tests pass a fake).
	 */
	public static function run_handler( ?ScannerClient $client, ?Codes $codes ): void {
		if ( ! self::ajax_allowed( 'wpsdc_run' ) ) {
			return;
		}
		$codes  = $codes ? $codes : new Codes();
		$client = $client ? $client : new ScannerClient();

		RestRoute::clear_cached_copy();
		$code = $codes->create( 'run' );
		$out  = $client->run( home_url( '/' ), $code );
		unset( $code );

		if ( empty( $out['ok'] ) || ! is_array( $out['report'] ) ) {
			wp_send_json_error( array( 'message' => (string) $out['message'] ) );
			return;
		}
		$clean = self::clean_report( $out['report'] );
		if ( null === $clean ) {
			wp_send_json_error( array( 'message' => ScannerClient::generic_message() ) );
			return;
		}
		update_option( self::REPORT_OPTION, $clean, false );
		wp_send_json_success( array( 'html' => self::report_html( $clean ) ) );
	}

	/**
	 * Admin-ajax wpsdc_create_code. WordPress may pass one empty string, so no typed
	 * parameters here. The logic is in create_code_handler().
	 */
	public static function ajax_create_code(): void {
		self::create_code_handler( null );
	}

	/**
	 * Logic of wpsdc_create_code. The plain code goes back in this reply only. It is not
	 * stored anywhere (only its hash is, by Codes), and it is never put in a URL.
	 *
	 * @param Codes|null $codes Code store (tests pass a fake).
	 */
	public static function create_code_handler( ?Codes $codes ): void {
		if ( ! self::ajax_allowed( 'wpsdc_code' ) ) {
			return;
		}
		$codes = $codes ? $codes : new Codes();
		RestRoute::clear_cached_copy();
		wp_send_json_success( array( 'code' => $codes->create( 'claude' ) ) );
	}

	/**
	 * Admin-post wpsdc_cancel_codes. WordPress may pass one empty string, so no typed
	 * parameters here. The logic is in cancel_codes_handler().
	 */
	public static function handle_cancel_codes(): void {
		self::cancel_codes_handler( null );
	}

	/**
	 * Logic of wpsdc_cancel_codes.
	 *
	 * @param Codes|null $codes Code store (tests pass a fake).
	 */
	public static function cancel_codes_handler( ?Codes $codes ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'diagnora-site-check' ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( 'wpsdc_cancel' );
		$codes = $codes ? $codes : new Codes();
		$codes->cancelAll();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::SLUG,
					'tab'    => 'access',
					'notice' => 'cancelled',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/* ---------------------------------------------------------------- Claude access */

	private static function access_tab( Codes $codes ): string {
		$html = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, compared with one fixed value.
		if ( isset( $_GET['notice'] ) && 'cancelled' === $_GET['notice'] ) {
			$html .= '<div class="vecto-notice" role="status"><p>' . esc_html__( 'All access codes are cancelled.', 'diagnora-site-check' ) . '</p></div>';
		}

		// The code box is filled by the script from the ajax reply. The code is never stored by us.
		$html .= '<section class="vecto-card wpsdc-section" id="wpsdc-code-box" hidden><div class="vecto-card-head"><h2>' . Icons::svg( 'lock' ) . esc_html__( 'Your access code', 'diagnora-site-check' ) . '</h2>'
			. '<p>' . esc_html__( 'This code is valid for 1 hour. It is shown only once, so copy it now.', 'diagnora-site-check' ) . '</p></div>'
			. '<code class="vecto-code-snippet wpsdc-code" id="wpsdc-code"></code>'
			. '<button type="button" class="vecto-button vecto-button-secondary" id="wpsdc-copy"'
			. ' data-copied="' . esc_attr__( 'Copied', 'diagnora-site-check' ) . '"'
			. ' data-copy-failed="' . esc_attr__( 'Copy failed. Select the code and copy it by hand.', 'diagnora-site-check' ) . '">'
			. Icons::svg( 'file' ) . '<span aria-live="polite">' . esc_html__( 'Copy', 'diagnora-site-check' ) . '</span></button></section>';

		$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'user' ) . esc_html__( 'Claude access', 'diagnora-site-check' ) . '</h2>'
			. '<p>' . esc_html__( 'Make a code, paste it into Claude, and Claude can run a deep check of this site. The code works for 1 hour. Treat it like a short-lived password.', 'diagnora-site-check' ) . '</p></div>'
			. '<div class="wpsdc-message-slot vecto-notice is-error" id="wpsdc-create-message" role="alert" hidden></div>'
			. '<button type="button" class="vecto-button vecto-button-primary" id="wpsdc-create"'
			. ' data-ajax-url="' . esc_attr( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( 'wpsdc_code' ) ) . '"'
			. ' data-failed="' . esc_attr__( 'Could not make a code. Please reload this page and try again.', 'diagnora-site-check' ) . '">'
			. Icons::svg( 'lock' ) . '<span>' . esc_html__( 'Create access code', 'diagnora-site-check' ) . '</span></button></section>';

		// Active codes (Run check codes live 2 minutes and are not listed).
		$active = array();
		foreach ( $codes->active() as $row ) {
			if ( 'claude' === $row['kind'] ) {
				$active[] = $row;
			}
		}
		$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'clock' ) . esc_html__( 'Active codes', 'diagnora-site-check' ) . '</h2></div>';
		if ( empty( $active ) ) {
			$html .= '<p>' . esc_html__( 'No active codes.', 'diagnora-site-check' ) . '</p>';
		} else {
			$html .= '<table class="vecto-kv"><tbody>';
			foreach ( $active as $row ) {
				$mins = max( 1, (int) ceil( ( $row['expires'] - time() ) / 60 ) );
				/* translators: %s: clock time, for example 3:45 pm. */
				$label = sprintf( __( 'Code that runs out at %s', 'diagnora-site-check' ), wp_date( 'g:i a', $row['expires'] ) );
				/* translators: %d: minutes left. */
				$left  = sprintf( __( 'Runs out in about %d min', 'diagnora-site-check' ), $mins );
				$html .= '<tr class="wpsdc-active-code"><th>' . esc_html( $label ) . '</th><td>' . esc_html( $left ) . '</td></tr>';
			}
			$html .= '</tbody></table>';
			$html .= '<div class="wpsdc-row"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="wpsdc_cancel_codes">'
				. wp_nonce_field( 'wpsdc_cancel', '_wpnonce', true, false )
				. '<button type="submit" class="vecto-button vecto-button-danger">' . Icons::svg( 'lock' ) . '<span>' . esc_html__( 'Cancel all codes', 'diagnora-site-check' ) . '</span></button></form></div>';
		}
		$failed = $codes->failuresLastHour();
		if ( $failed >= Codes::MAX_FAILURES ) {
			/* translators: %d: the highest number of failed tries that is counted, for example 100. */
			$failed_text = sprintf( __( 'Failed tries in the last hour: %d or more', 'diagnora-site-check' ), Codes::MAX_FAILURES );
		} else {
			/* translators: %d: number of failed code tries. */
			$failed_text = sprintf( __( 'Failed tries in the last hour: %d', 'diagnora-site-check' ), $failed );
		}
		$html .= '<p>' . esc_html( $failed_text ) . '</p></section>';

		// Host plus folder (WordPress may live in one, like example.com/blog).
		$home = home_url( '/' );
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$path = wp_parse_url( $home, PHP_URL_PATH );
		$host = is_string( $host ) && '' !== $host ? $host . rtrim( is_string( $path ) ? $path : '', '/' ) : $home;
		/* translators: %s: this site's address without https, for example example.com or example.com/blog. */
		$ask   = sprintf( __( 'Ask: Run a deep check of %s', 'diagnora-site-check' ), $host );
		$steps = array(
			array( __( 'Open Claude', 'diagnora-site-check' ), __( 'Open Claude with the WP Site Doctor plugin installed.', 'diagnora-site-check' ) ),
			array( $ask, __( 'Type that sentence in the chat.', 'diagnora-site-check' ) ),
			array( __( 'Paste this code when asked', 'diagnora-site-check' ), __( 'Use the code from this page. Never put it in a web address.', 'diagnora-site-check' ) ),
			array( __( 'Read your report', 'diagnora-site-check' ), __( 'Claude explains the results in plain English.', 'diagnora-site-check' ) ),
		);
		$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'checklist' ) . esc_html__( 'How to use it', 'diagnora-site-check' ) . '</h2></div><div class="vecto-wizard-flow">';
		foreach ( $steps as $i => $step ) {
			$html .= '<div class="vecto-wizard-card"><span class="vecto-step-number">' . (int) ( $i + 1 ) . '</span><div><h3>' . esc_html( $step[0] ) . '</h3><p>' . esc_html( $step[1] ) . '</p></div></div>';
		}
		$html .= '</div></section>';
		return $html;
	}

	/* ---------------------------------------------------------------- Help */

	private static function help_tab(): string {
		$reads = array(
			__( 'WordPress version, and the newer version if an update is waiting.', 'diagnora-site-check' ),
			__( 'PHP version, memory limit, time limit and upload size.', 'diagnora-site-check' ),
			__( 'Plugins and themes: name, slug, version, active or not, and the newer version if an update is waiting. Inactive themes: slug and version only. If the active theme is a child theme, its parent theme is listed the same way as the active one.', 'diagnora-site-check' ),
			__( 'The number of administrators, and a yes or no for a user named "admin".', 'diagnora-site-check' ),
			__( 'Setting flags: file editing, debug options, "discourage search engines", plain permalinks and core auto-updates.', 'diagnora-site-check' ),
			__( 'Results of the fast Site Health tests (test id and status, such as good or critical).', 'diagnora-site-check' ),
			__( 'Database size, size of auto-loaded options and the number of late scheduled tasks, all as numbers.', 'diagnora-site-check' ),
			__( 'Whether a persistent object cache is on, and whether WooCommerce is active (yes or no).', 'diagnora-site-check' ),
			__( 'The version of this plugin.', 'diagnora-site-check' ),
			__( 'Counts of error lines in the debug log, if one exists. Never the lines.', 'diagnora-site-check' ),
			__( 'A yes or no for known backup plugins.', 'diagnora-site-check' ),
			__( 'Free disk space, if PHP can read it.', 'diagnora-site-check' ),
		);
		$html  = '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'file' ) . esc_html__( 'What this plugin reads', 'diagnora-site-check' ) . '</h2>'
			. '<p>' . esc_html__( 'The plugin only reads. When the scanner calls it with a valid code, it returns only this:', 'diagnora-site-check' ) . '</p></div><ul class="wpsdc-list">';
		foreach ( $reads as $line ) {
			$html .= '<li>' . esc_html( $line ) . '</li>';
		}
		$html .= '</ul><p>' . esc_html__( 'It never shares user names or emails, passwords, salts, keys, file contents, database content or plugin settings.', 'diagnora-site-check' ) . '</p>'
			. '<p>' . esc_html__( 'The plugin makes no outside call, except when you click Run check. That call goes to the WP Site Doctor scanner at plugins.vecto.digital.', 'diagnora-site-check' ) . '</p></section>';

		$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'shield' ) . esc_html__( 'Privacy and terms', 'diagnora-site-check' ) . '</h2></div><ul class="wpsdc-list">'
			. '<li><a href="' . esc_url( self::PRIVACY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy policy', 'diagnora-site-check' ) . '</a></li>'
			. '<li><a href="' . esc_url( self::TERMS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of use', 'diagnora-site-check' ) . '</a></li></ul></section>';

		$html .= '<section class="vecto-card wpsdc-section"><div class="vecto-card-head"><h2>' . Icons::svg( 'bolt' ) . esc_html__( 'Known security problems', 'diagnora-site-check' ) . '</h2></div>'
			. '<p>' . esc_html__( 'The scanner checks your plugin and theme versions against the list of known problems from', 'diagnora-site-check' ) . ' <a href="' . esc_url( self::WORDFENCE_URL ) . '" target="_blank" rel="noopener noreferrer">Wordfence Intelligence</a>. '
			. esc_html__( 'Nothing about you or your site is sent to Wordfence.', 'diagnora-site-check' ) . '</p></section>';
		return $html;
	}
}
