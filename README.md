# AI Provider for Mistral

An AI Provider for Mistral for the [PHP AI Client](https://github.com/WordPress/php-ai-client) SDK as a WordPress plugin.

## Requirements

- PHP 8.3 or higher
- When using with WordPress, requires WordPress 7.0 or higher
    - If using WordPress 6.9, ensure the PHP AI Client plugin is installed and activated

## Installation

### As a WordPress Plugin

1. Download the plugin files
2. Upload to `/wp-content/plugins/ai-provider-for-mistral/`
3. Ensure the PHP AI Client plugin is installed and activated
4. Activate the plugin through the WordPress admin

## Usage

### With WordPress

The provider automatically registers itself with the PHP AI Client on the `init` hook. Ensure both plugins are active and configure your API key:

```php
// Set your Mistral API key (or use the MISTRAL_API_KEY environment variable)
putenv('MISTRAL_API_KEY=your-api-key');

// Use the provider
$result = AiClient::prompt('Hello, world!')
    ->usingProvider('mistral')
    ->generateTextResult();
```

## Supported Models

Available text models are dynamically discovered from the Mistral API.

For image generation, the plugin also exposes synthetic image-generation model entries backed by supported Mistral conversation models (currently the `mistral-medium-*` and `mistral-large-*` families when available). These use Mistral's built-in `image_generation` tool through the Conversations API.

Current image-generation limitations:

- inline image output only
- `image/png` output only
- no direct aspect-ratio or orientation option mapping yet

## Configuration

The provider uses the `MISTRAL_API_KEY` environment variable for authentication.

```php
putenv('MISTRAL_API_KEY=your-api-key');
```

## License

GPL-2.0-or-later

