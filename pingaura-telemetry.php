<?php
/**
 * Plugin Name:       PingAura AI: AI Visibility, AI Traffic and Fixes
 * Plugin URI:        https://www.pingaura.ai/docs/ai-traffic/wordpress-setup
 * Description:       See how AI assistants like ChatGPT, Gemini and Perplexity mention your brand, track the AI visits and crawlers you get, and apply suggested fixes.
 * Version:           1.5.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            PingAura AI
 * Author URI:        https://www.pingaura.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pingaura-telemetry
 *
 * @package PingAura_Telemetry
 */

defined( 'ABSPATH' ) || exit;

define( 'PINGAURA_TELEMETRY_VERSION', '1.5.0' );
define( 'PINGAURA_TELEMETRY_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-pingaura-telemetry-settings.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-client.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-tracker.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-indexnow.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-lead-mapper.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-leads.php';
require_once __DIR__ . '/includes/class-pingaura-telemetry-admin.php';
require_once __DIR__ . '/includes/class-pingaura-ai-api.php';
require_once __DIR__ . '/includes/class-pingaura-ai-connect.php';
require_once __DIR__ . '/includes/class-pingaura-ai-fixes.php';
require_once __DIR__ . '/includes/class-pingaura-ai-pages.php';
require_once __DIR__ . '/includes/class-pingaura-ai-lead-pages.php';
require_once __DIR__ . '/includes/class-pingaura-ai-admin.php';

PingAura_Telemetry_Tracker::init();
PingAura_Telemetry_IndexNow::init();
PingAura_Telemetry_Leads::init();
PingAura_AI_Connect::init();
PingAura_AI_Fixes::init();
PingAura_AI_Pages::init();
PingAura_AI_Lead_Pages::init();

register_deactivation_hook( __FILE__, array( 'PingAura_AI_Connect', 'on_deactivate' ) );

if ( is_admin() ) {
	PingAura_Telemetry_Admin::init();
	PingAura_AI_Admin::init();
}
