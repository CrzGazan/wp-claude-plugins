<?php
/**
 * Icon set ported from the VECTO Cache admin (Menu::icon, VECTO Cache 1.11.3, GPL).
 * Only the icons this screen uses.
 *
 * @package WPSiteDoctor\Connector
 */

namespace WPSiteDoctor\Connector\Admin;

defined( 'ABSPATH' ) || exit;

class Icons {

	const SHIELD = '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>';

	/**
	 * Inner SVG paths by name.
	 *
	 * @return array<string, string>
	 */
	private static function paths(): array {
		return array(
			'gauge'     => '<path d="M12 4a9 9 0 0 0-9 9c0 3 1.5 5.6 3.8 7h10.4A8.9 8.9 0 0 0 21 13a9 9 0 0 0-9-9Z"/><path d="m12 13 4-5"/><path d="M8 13h.01M16 13h.01M12 9h.01"/>',
			'shield'    => self::SHIELD,
			'bolt'      => '<path d="m13 2-9 12h7l-1 8 9-12h-7l1-8Z"/>',
			'checklist' => '<path d="M9 11l2 2 4-4"/><path d="M9 17h6"/><rect x="4" y="3" width="16" height="18" rx="2"/>',
			'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6l4 2"/>',
			'lock'      => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
			'scan'      => '<path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3"/><path d="M8 12h8"/>',
			'user'      => '<path d="M20 21a8 8 0 0 0-16 0"/><circle cx="12" cy="7" r="4"/>',
			'server'    => '<rect x="3" y="4" width="18" height="6" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 7h.01M7 17h.01M12 10v4"/>',
			'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/>',
			'tools'     => '<path d="M14.7 6.3a4 4 0 0 0-5 5L3 18v3h3l6.7-6.7a4 4 0 0 0 5-5l-3 3-3-3 3-3Z"/>',
		);
	}

	/**
	 * One icon as SVG markup. Unknown names get the tools icon.
	 */
	public static function svg( string $name ): string {
		$paths = self::paths();
		$inner = $paths[ $name ] ?? $paths['tools'];
		$svg   = '<svg class="vecto-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $inner . '</svg>';
		return wp_kses( $svg, self::allowed_html() );
	}

	/**
	 * The menu icon: the shield as a data URI. White strokes show in the dark admin menu.
	 */
	public static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . self::SHIELD . '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Tags and attributes allowed in icon markup.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'svg'    => array(
				'class'           => true,
				'aria-hidden'     => true,
				'viewbox'         => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'xmlns'           => true,
			),
			'path'   => array( 'd' => true ),
			'circle' => array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
			'rect'   => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
			),
		);
	}
}
