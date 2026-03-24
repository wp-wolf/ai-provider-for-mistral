<?php

/**
 * Plugin Name: AI Provider for Mistral
 * Plugin URI: https://github.com/WordPress/ai-provider-for-mistral
 * Description: AI Provider for Mistral for the WordPress AI Client.
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Version: 0.1.0
 * Author: WP Wolf
 * Author URI: https://wp-wolf.com/
 * License: GPL-2.0-or-later
 * License URI: https://spdx.org/licenses/GPL-2.0-or-later.html
 * Text Domain: ai-provider-for-mistral
 *
 * @package WpWolf\MistralAiProvider
 */

declare(strict_types=1);

namespace WpWolf\MistralAiProvider;

use WordPress\AiClient\AiClient;
use WpWolf\MistralAiProvider\Provider\MistralProvider;

if (!defined('ABSPATH')) {
    return;
}

require_once __DIR__ . '/src/autoload.php';

/**
 * Registers the AI Provider for Mistral with the AI Client.
 *
 * @since 0.1.0
 *
 * @return void
 */
function register_provider(): void
{
    if (!class_exists(AiClient::class)) {
        return;
    }

    $registry = AiClient::defaultRegistry();

    if ($registry->hasProvider(MistralProvider::class)) {
        return;
    }

    $registry->registerProvider(MistralProvider::class);
}

add_action('init', __NAMESPACE__ . '\\register_provider', 5);

