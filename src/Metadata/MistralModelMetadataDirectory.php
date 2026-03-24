<?php

declare(strict_types=1);

namespace WpWolf\MistralAiProvider\Metadata;

use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;
use WpWolf\MistralAiProvider\Models\MistralImageGenerationModel;
use WpWolf\MistralAiProvider\Provider\MistralProvider;

/**
 * Class for the Mistral model metadata directory.
 *
 * @since 0.1.0
 *
 * @phpstan-type ModelsResponseData array{
 *     data: list<array{id?: string}>
 * }
 */
class MistralModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory
{
    /**
     * Prefix for synthetic image generation model identifiers.
     *
     * Mistral exposes image generation as an Agents/Conversations tool rather than a first-class
     * `/models` image model, so we synthesize dedicated image-generation model entries.
     *
     * @since 0.1.0
     */
    private const IMAGE_GENERATION_MODEL_ID_PREFIX = MistralImageGenerationModel::MODEL_ID_PREFIX;

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
    {
        return new Request(
            $method,
            MistralProvider::url($path),
            $headers,
            $data
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected function parseResponseToModelMetadataList(Response $response): array
    {
        /** @var ModelsResponseData $responseData */
        $responseData = $response->getData();
        if (!isset($responseData['data']) || !$responseData['data']) {
            throw ResponseException::fromMissingData('Mistral', 'data');
        }

        $textCapabilities = [
            CapabilityEnum::textGeneration(),
            CapabilityEnum::chatHistory(),
        ];
        $textOptions = [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::candidateCount()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::stopSequences()),
            new SupportedOption(OptionEnum::outputMimeType(), ['text/plain', 'application/json']),
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        $imageCapabilities = [
            CapabilityEnum::imageGeneration(),
        ];
        $imageOptions = [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::image()]]),
            new SupportedOption(OptionEnum::outputMimeType(), ['image/png']),
            new SupportedOption(OptionEnum::outputFileType(), [FileTypeEnum::inline()]),
            new SupportedOption(OptionEnum::customOptions()),
        ];

        $models = [];
        $availableModelIds = [];
        foreach ((array) $responseData['data'] as $index => $modelData) {
            if (!is_array($modelData) || array_is_list($modelData)) {
                throw ResponseException::fromInvalidData(
                    'Mistral',
                    "data[{$index}]",
                    'The value must be an associative array.'
                );
            }
            if (!isset($modelData['id']) || !is_string($modelData['id']) || $modelData['id'] === '') {
                throw ResponseException::fromMissingData('Mistral', "data[{$index}].id");
            }

            $modelId = $modelData['id'];

            $availableModelIds[] = $modelId;

            if ($this->isTextGenerationModelId($modelId)) {
                $models[] = new ModelMetadata(
                    $modelId,
                    $modelId,
                    $textCapabilities,
                    $textOptions
                );
            }
        }

        foreach ($this->getImageGenerationBaseModelIds($availableModelIds) as $baseModelId) {
            $models[] = new ModelMetadata(
                self::IMAGE_GENERATION_MODEL_ID_PREFIX . $baseModelId,
                sprintf('%s (Image Generation)', $baseModelId),
                $imageCapabilities,
                $imageOptions
            );
        }

        usort($models, [$this, 'modelSortCallback']);

        return $models;
    }

    /**
     * Returns the Mistral base model IDs that can back image generation.
     *
     * Mistral image generation currently runs through the Conversations/Agents APIs with the
     * built-in `image_generation` tool, using select chat models as backends.
     *
     * @since 0.1.0
     *
     * @param list<string> $availableModelIds Model IDs returned by `/v1/models`.
     * @return list<string> Supported base model IDs.
     */
    protected function getImageGenerationBaseModelIds(array $availableModelIds): array
    {
        $candidateBaseModelIds = [
            'mistral-medium-latest',
            'mistral-large-latest',
        ];

        $selectedModelIds = [];

        foreach ($candidateBaseModelIds as $candidateBaseModelId) {
            if (in_array($candidateBaseModelId, $availableModelIds, true)) {
                $selectedModelIds[] = $candidateBaseModelId;
            }
        }

        if (!in_array('mistral-medium-latest', $selectedModelIds, true)) {
            $fallbackMediumModelId = $this->findLatestModelIdByPrefix($availableModelIds, 'mistral-medium-');
            if ($fallbackMediumModelId !== null) {
                $selectedModelIds[] = $fallbackMediumModelId;
            }
        }

        if (!in_array('mistral-large-latest', $selectedModelIds, true)) {
            $fallbackLargeModelId = $this->findLatestModelIdByPrefix($availableModelIds, 'mistral-large-');
            if ($fallbackLargeModelId !== null) {
                $selectedModelIds[] = $fallbackLargeModelId;
            }
        }

        return array_values(array_unique($selectedModelIds));
    }

    /**
     * Finds the most preferred model ID for a given family prefix.
     *
     * @since 0.1.0
     *
     * @param list<string> $modelIds Model IDs to inspect.
     * @param string $prefix Required model prefix.
     * @return string|null Best-matching model ID, or null if none matched.
     */
    protected function findLatestModelIdByPrefix(array $modelIds, string $prefix): ?string
    {
        $matchingModelIds = array_values(
            array_filter(
                $modelIds,
                static function (string $modelId) use ($prefix): bool {
                    return str_starts_with($modelId, $prefix);
                }
            )
        );

        if (!$matchingModelIds) {
            return null;
        }

        usort(
            $matchingModelIds,
            static function (string $a, string $b): int {
                if (str_contains($a, 'latest') && !str_contains($b, 'latest')) {
                    return -1;
                }
                if (str_contains($b, 'latest') && !str_contains($a, 'latest')) {
                    return 1;
                }

                return strcmp($a, $b);
            }
        );

        return $matchingModelIds[0];
    }

    /**
     * Determines whether a model ID is a text generation model.
     *
     * @since 0.1.0
     *
     * @param string $modelId The model identifier.
     * @return bool True when the model is expected to support text generation.
     */
    protected function isTextGenerationModelId(string $modelId): bool
    {
        $excludedPrefixes = [
            'mistral-embed',
            'codestral-embed',
            'mistral-moderation',
            self::IMAGE_GENERATION_MODEL_ID_PREFIX,
        ];

        foreach ($excludedPrefixes as $excludedPrefix) {
            if (str_starts_with($modelId, $excludedPrefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Callback function for sorting models by preference and then alphabetically.
     *
     * @since 0.1.0
     *
     * @param ModelMetadata $a First model.
     * @param ModelMetadata $b Second model.
     * @return int Comparison result.
     */
    protected function modelSortCallback(ModelMetadata $a, ModelMetadata $b): int
    {
        $aId = $a->getId();
        $bId = $b->getId();

        if (str_contains($aId, 'latest') && !str_contains($bId, 'latest')) {
            return -1;
        }
        if (str_contains($bId, 'latest') && !str_contains($aId, 'latest')) {
            return 1;
        }

        if (str_starts_with($aId, self::IMAGE_GENERATION_MODEL_ID_PREFIX) && !str_starts_with($bId, self::IMAGE_GENERATION_MODEL_ID_PREFIX)) {
            return -1;
        }
        if (str_starts_with($bId, self::IMAGE_GENERATION_MODEL_ID_PREFIX) && !str_starts_with($aId, self::IMAGE_GENERATION_MODEL_ID_PREFIX)) {
            return 1;
        }

        return strcmp($aId, $bId);
    }
}

