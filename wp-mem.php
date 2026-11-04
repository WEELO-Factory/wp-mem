<?php
/**
 * Plugin Name:       wp-mem
 * Plugin URI:        https://github.com/p3ob7o/wp-mem
 * Description:       Permanent, human-readable memory for one person's AI agents: Markdown memories with provenance, served through WordPress Abilities over WP-CLI, REST and MCP.
 * Version:           0.2.0
 * Requires at least: 7.1
 * Requires PHP:      8.2
 * Author:            Paolo Belcastro
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       wp-mem
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.2.0';
const PLUGIN_FILE = __FILE__;

// Release builds ship vendor/ (league/commonmark); a bare git checkout needs `composer install`.
if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>wp-mem is missing its vendor directory. Install a release build, or run <code>composer install --no-dev</code> in the plugin folder.</p></div>';
		}
	);
	return;
}
require __DIR__ . '/vendor/autoload.php';

register_activation_hook( __FILE__, array( Model::class, 'activate' ) );
Model::register();
Abilities::register();
Capture::register();
Dream\Runner::register();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	Cli::register();
}
