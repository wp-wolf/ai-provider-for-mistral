=== AI Provider for Mistral ===
Contributors: wordpressdotorg
Tags: ai, mistral, llm, artificial-intelligence, connector
Requires at least: 6.9
Tested up to: 7.0
Stable tag: 0.1.0
Requires PHP: 8.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI Provider for Mistral for the PHP AI Client SDK.

== Description ==

This plugin provides Mistral integration for the PHP AI Client SDK.

**Features:**

* Text generation with Mistral chat models
* Image generation via Mistral Conversations `image_generation` tool
* Automatic provider registration
* Dynamic model discovery from the Mistral API

**Requirements:**

* PHP 8.3 or higher
* For WordPress 6.9, the PHP AI Client plugin must be installed and activated
* For WordPress 7.0 and above, no additional changes are required
* Mistral API key

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/ai-provider-for-mistral/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Configure your Mistral API key via the `MISTRAL_API_KEY` environment variable

== Frequently Asked Questions ==

= How do I get a Mistral API key? =

Visit [Mistral Console](https://console.mistral.ai/) to create an account and generate an API key.

= Does this plugin work without the PHP AI Client? =

No, this plugin requires the PHP AI Client plugin to be installed and activated.

== Changelog ==

= 0.1.0 =

* Initial MVP release
* Support for Mistral text generation models
* Add image generation support via synthetic image models backed by supported Mistral conversation models

