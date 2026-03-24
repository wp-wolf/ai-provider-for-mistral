<?php

declare(strict_types=1);

namespace WpWolf\MistralAiProvider\Models;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WpWolf\MistralAiProvider\Provider\MistralProvider;

/**
 * Class for a Mistral image generation model.
 *
 * Mistral exposes image generation through the Conversations/Agents APIs via the built-in
 * `image_generation` tool. This model uses a synthetic model metadata entry whose ID encodes
 * the backing Mistral chat model.
 *
 * @since 0.1.0
 *
 * @phpstan-type ConversationOutputContentData array{
 *     type?: string,
 *     tool?: string,
 *     file_id?: string,
 *     file_type?: string
 * }
 * @phpstan-type ConversationOutputData array{
 *     type?: string,
 *     content?: list<ConversationOutputContentData>
 * }
 * @phpstan-type UsageData array{
 *     prompt_tokens?: int,
 *     completion_tokens?: int,
 *     total_tokens?: int
 * }
 * @phpstan-type ConversationResponseData array{
 *     conversation_id?: string,
 *     outputs?: list<ConversationOutputData>,
 *     usage?: UsageData
 * }
 */
class MistralImageGenerationModel extends AbstractApiBasedModel implements ImageGenerationModelInterface
{
    public const MODEL_ID_PREFIX = 'mistral-image-generation::';

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    public function generateImageResult(array $prompt): GenerativeAiResult
    {
        $request = new Request(
            HttpMethodEnum::POST(),
            MistralProvider::url('conversations'),
            ['Content-Type' => 'application/json'],
            $this->prepareGenerateImageParams($prompt),
            $this->getRequestOptions()
        );
        $request = $this->getRequestAuthentication()->authenticateRequest($request);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseConversationResponseToGenerativeAiResult($response);
    }

    /**
     * Prepares the image generation request parameters.
     *
     * @since 0.1.0
     *
     * @param list<Message> $prompt Prompt messages.
     * @return array<string, mixed> Request payload.
     */
    protected function prepareGenerateImageParams(array $prompt): array
    {
        $config = $this->getConfig();

        if ($config->getOutputFileType() !== null && $config->getOutputFileType()->isRemote()) {
            throw new InvalidArgumentException(
                'Unsupported output file type: Only inline is supported for Mistral image generation.'
            );
        }

        $outputMimeType = $config->getOutputMimeType();
        if ($outputMimeType !== null && $outputMimeType !== 'image/png') {
            throw new InvalidArgumentException(
                'Unsupported output MIME type: Only image/png is currently supported for Mistral image generation.'
            );
        }

        $params = [
            'model' => $this->getBaseModelId(),
            'inputs' => $this->preparePromptParam($prompt),
            'stream' => false,
            'tools' => [
                ['type' => 'image_generation'],
            ],
        ];

        $completionArgs = [];

        $temperature = $config->getTemperature();
        if ($temperature !== null) {
            $completionArgs['temperature'] = $temperature;
        }

        $topP = $config->getTopP();
        if ($topP !== null) {
            $completionArgs['top_p'] = $topP;
        }

        $maxTokens = $config->getMaxTokens();
        if ($maxTokens !== null) {
            $completionArgs['max_tokens'] = $maxTokens;
        }

        if ($completionArgs !== []) {
            $params['completion_args'] = $completionArgs;
        }

        foreach ($config->getCustomOptions() as $key => $value) {
            if (str_starts_with($key, 'completion_args.')) {
                $completionArgKey = substr($key, strlen('completion_args.'));
                if ($completionArgKey === '') {
                    throw new InvalidArgumentException('The custom option "completion_args." is invalid.');
                }
                if (!isset($params['completion_args']) || !is_array($params['completion_args'])) {
                    $params['completion_args'] = [];
                }
                if (isset($params['completion_args'][$completionArgKey])) {
                    throw new InvalidArgumentException(
                        sprintf(
                            'The custom completion argument "%s" conflicts with an existing parameter.',
                            $completionArgKey
                        )
                    );
                }
                $params['completion_args'][$completionArgKey] = $value;
                continue;
            }

            if (isset($params[$key])) {
                throw new InvalidArgumentException(
                    sprintf(
                        'The custom option "%s" conflicts with an existing parameter.',
                        $key
                    )
                );
            }
            $params[$key] = $value;
        }

        return $params;
    }

    /**
     * Extracts the plain text prompt from the AI Client message list.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The prompt messages.
     * @return string Plain-text prompt.
     */
    protected function preparePromptParam(array $messages): string
    {
        if (count($messages) !== 1) {
            throw new InvalidArgumentException('The API requires a single user message as prompt.');
        }

        $message = $messages[0];
        if (!$message->getRole()->isUser()) {
            throw new InvalidArgumentException('The API requires a user message as prompt.');
        }

        $textParts = [];
        foreach ($message->getParts() as $part) {
            $text = $part->getText();
            if ($text !== null) {
                $textParts[] = $text;
                continue;
            }

            throw new InvalidArgumentException(
                'The API requires a prompt consisting only of text message parts.'
            );
        }

        if ($textParts === []) {
            throw new InvalidArgumentException('The API requires at least one text message part as prompt.');
        }

        return implode("\n", $textParts);
    }

    /**
     * Parses the conversations response into a generic AI result.
     *
     * @since 0.1.0
     *
     * @param Response $response Conversation response.
     * @return GenerativeAiResult Parsed image generation result.
     */
    protected function parseConversationResponseToGenerativeAiResult(Response $response): GenerativeAiResult
    {
        /** @var ConversationResponseData|null $responseData */
        $responseData = $response->getData();
        if (!is_array($responseData)) {
            throw ResponseException::fromInvalidData(
                $this->providerMetadata()->getName(),
                'response',
                'The response body must be valid JSON.'
            );
        }
        if (!isset($responseData['outputs']) || !is_array($responseData['outputs']) || !$responseData['outputs']) {
            throw ResponseException::fromMissingData($this->providerMetadata()->getName(), 'outputs');
        }

        $candidates = [];
        foreach ($responseData['outputs'] as $outputIndex => $outputData) {
            if (!is_array($outputData) || array_is_list($outputData)) {
                throw ResponseException::fromInvalidData(
                    $this->providerMetadata()->getName(),
                    "outputs[{$outputIndex}]",
                    'The value must be an associative array.'
                );
            }
            if (($outputData['type'] ?? '') !== 'message.output') {
                continue;
            }
            if (!isset($outputData['content']) || !is_array($outputData['content'])) {
                continue;
            }

            foreach ($outputData['content'] as $contentIndex => $contentData) {
                if (!is_array($contentData) || array_is_list($contentData)) {
                    throw ResponseException::fromInvalidData(
                        $this->providerMetadata()->getName(),
                        "outputs[{$outputIndex}].content[{$contentIndex}]",
                        'The value must be an associative array.'
                    );
                }
                if (($contentData['type'] ?? '') !== 'tool_file' || ($contentData['tool'] ?? '') !== 'image_generation') {
                    continue;
                }
                if (!isset($contentData['file_id']) || !is_string($contentData['file_id']) || $contentData['file_id'] === '') {
                    throw ResponseException::fromMissingData(
                        $this->providerMetadata()->getName(),
                        "outputs[{$outputIndex}].content[{$contentIndex}].file_id"
                    );
                }

                $candidates[] = $this->downloadImageCandidate(
                    $contentData['file_id'],
                    $this->resolveMimeType($contentData['file_type'] ?? null)
                );
            }
        }

        if ($candidates === []) {
            throw ResponseException::fromMissingData(
                $this->providerMetadata()->getName(),
                'outputs[*].content[*].file_id'
            );
        }

        $usage = is_array($responseData['usage'] ?? null) ? $responseData['usage'] : [];
        $tokenUsage = new TokenUsage(
            $usage['prompt_tokens'] ?? 0,
            $usage['completion_tokens'] ?? 0,
            $usage['total_tokens'] ?? (($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0))
        );

        $resultId = isset($responseData['conversation_id']) && is_string($responseData['conversation_id'])
            ? $responseData['conversation_id']
            : '';

        $additionalData = $responseData;
        unset($additionalData['conversation_id'], $additionalData['outputs'], $additionalData['usage']);

        return new GenerativeAiResult(
            $resultId,
            $candidates,
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata(),
            $additionalData
        );
    }

    /**
     * Downloads a generated image file and converts it into a candidate.
     *
     * @since 0.1.0
     *
     * @param string $fileId The Mistral file identifier.
     * @param string $mimeType The MIME type for the generated image.
     * @return Candidate Image candidate.
     */
    protected function downloadImageCandidate(string $fileId, string $mimeType): Candidate
    {
        $request = new Request(
            HttpMethodEnum::GET(),
            MistralProvider::url("files/{$fileId}/content"),
            ['Accept' => 'application/octet-stream'],
            null,
            $this->getRequestOptions()
        );
        $request = $this->getRequestAuthentication()->authenticateRequest($request);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        $body = $response->getBody();
        if ($body === null || $body === '') {
            throw ResponseException::fromMissingData(
                $this->providerMetadata()->getName(),
                "files/{$fileId}/content.body"
            );
        }

        $message = new Message(
            MessageRoleEnum::model(),
            [new MessagePart(new File(base64_encode($body), $mimeType))]
        );

        return new Candidate($message, FinishReasonEnum::stop());
    }

    /**
     * Resolves the effective MIME type from Mistral's tool file metadata.
     *
     * @since 0.1.0
     *
     * @param string|null $fileType File type extension-like value from Mistral.
     * @return string MIME type.
     */
    protected function resolveMimeType(?string $fileType): string
    {
        switch ($fileType) {
            case 'jpg':
            case 'jpeg':
                return 'image/jpeg';
            case 'webp':
                return 'image/webp';
            case 'png':
            default:
                return 'image/png';
        }
    }

    /**
     * Returns the backing Mistral base model ID encoded in the synthetic model metadata ID.
     *
     * @since 0.1.0
     *
     * @return string Base model ID.
     */
    protected function getBaseModelId(): string
    {
        $modelId = $this->metadata()->getId();
        if (!str_starts_with($modelId, self::MODEL_ID_PREFIX)) {
            return $modelId;
        }

        return substr($modelId, strlen(self::MODEL_ID_PREFIX));
    }
}

