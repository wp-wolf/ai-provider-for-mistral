<?php

declare(strict_types=1);

namespace WpWolf\MistralAiProvider\Models;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WpWolf\MistralAiProvider\Provider\MistralProvider;

/**
 * Class for a Mistral text generation model using the chat completions API.
 *
 * @since 0.1.0
 *
 * @phpstan-type ChoiceData array{
 *     finish_reason?: string,
 *     message?: array{role?: string, content?: string|null}
 * }
 * @phpstan-type UsageData array{
 *     prompt_tokens?: int,
 *     completion_tokens?: int,
 *     total_tokens?: int
 * }
 * @phpstan-type ResponseData array{
 *     id?: string,
 *     choices?: list<ChoiceData>,
 *     usage?: UsageData
 * }
 */
class MistralTextGenerationModel extends AbstractApiBasedModel implements TextGenerationModelInterface
{
    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    final public function generateTextResult(array $prompt): GenerativeAiResult
    {
        $request = new Request(
            HttpMethodEnum::POST(),
            MistralProvider::url('chat/completions'),
            ['Content-Type' => 'application/json'],
            $this->prepareGenerateTextParams($prompt),
            $this->getRequestOptions()
        );

        $request = $this->getRequestAuthentication()->authenticateRequest($request);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseResponseToGenerativeAiResult($response);
    }

    /**
     * Prepares request parameters from prompt and model config.
     *
     * @since 0.1.0
     *
     * @param list<Message> $prompt Input prompt messages.
     * @return array<string, mixed> Chat completions request payload.
     */
    protected function prepareGenerateTextParams(array $prompt): array
    {
        $config = $this->getConfig();

        $params = [
            'model' => $this->metadata()->getId(),
            'messages' => $this->prepareMessagesParam($prompt, $config->getSystemInstruction()),
        ];

        $candidateCount = $config->getCandidateCount();
        if ($candidateCount !== null) {
            $params['n'] = $candidateCount;
        }

        $maxTokens = $config->getMaxTokens();
        if ($maxTokens !== null) {
            $params['max_tokens'] = $maxTokens;
        }

        $temperature = $config->getTemperature();
        if ($temperature !== null) {
            $params['temperature'] = $temperature;
        }

        $topP = $config->getTopP();
        if ($topP !== null) {
            $params['top_p'] = $topP;
        }

        $stopSequences = $config->getStopSequences();
        if ($stopSequences !== null && $stopSequences !== []) {
            $params['stop'] = $stopSequences;
        }

        if ($config->getOutputMimeType() === 'application/json') {
            $params['response_format'] = ['type' => 'json_object'];
        }

        foreach ($config->getCustomOptions() as $key => $value) {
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
     * Converts SDK messages to Mistral chat messages.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages Prompt messages.
     * @param string|null $systemInstruction Optional system instruction.
     * @return list<array{role: string, content: string}>
     */
    protected function prepareMessagesParam(array $messages, ?string $systemInstruction): array
    {
        $preparedMessages = [];

        if ($systemInstruction !== null && $systemInstruction !== '') {
            $preparedMessages[] = [
                'role' => 'system',
                'content' => $systemInstruction,
            ];
        }

        foreach ($messages as $message) {
            $preparedMessages[] = [
                'role' => $this->toApiRole($message->getRole()),
                'content' => $this->getMessageTextContent($message),
            ];
        }

        return $preparedMessages;
    }

    /**
     * Converts SDK role enum to chat completion role.
     *
     * @since 0.1.0
     *
     * @param MessageRoleEnum $role Message role enum.
     * @return string API role string.
     */
    protected function toApiRole(MessageRoleEnum $role): string
    {
        if ($role->isModel()) {
            return 'assistant';
        }

        return 'user';
    }

    /**
     * Extracts text content from a message.
     *
     * @since 0.1.0
     *
     * @param Message $message Message to convert.
     * @return string Concatenated text content.
     */
    protected function getMessageTextContent(Message $message): string
    {
        $textParts = [];

        foreach ($message->getParts() as $part) {
            if (!$part->getType()->isText()) {
                throw new InvalidArgumentException(
                    sprintf('Unsupported message part type "%s" for Mistral MVP.', $part->getType())
                );
            }

            $textParts[] = $part->getText();
        }

        return implode("\n", $textParts);
    }

    /**
     * Parses response payload to a standardized AI result object.
     *
     * @since 0.1.0
     *
     * @param Response $response API response.
     * @return GenerativeAiResult Parsed result.
     */
    protected function parseResponseToGenerativeAiResult(Response $response): GenerativeAiResult
    {
        /** @var ResponseData $responseData */
        $responseData = $response->getData();

        if (!isset($responseData['choices']) || !$responseData['choices']) {
            throw ResponseException::fromMissingData('Mistral', 'choices');
        }
        if (!is_array($responseData['choices']) || !array_is_list($responseData['choices'])) {
            throw ResponseException::fromInvalidData(
                'Mistral',
                'choices',
                'The value must be an indexed array.'
            );
        }

        $candidates = [];
        foreach ($responseData['choices'] as $index => $choice) {
            if (!is_array($choice) || array_is_list($choice)) {
                throw ResponseException::fromInvalidData(
                    'Mistral',
                    "choices[{$index}]",
                    'The value must be an associative array.'
                );
            }

            $content = '';
            if (isset($choice['message']) && is_array($choice['message'])) {
                $rawContent = $choice['message']['content'] ?? '';
                if (is_string($rawContent)) {
                    $content = $rawContent;
                }
            }

            $messageParts = $content !== '' ? [new MessagePart($content)] : [];
            $candidateMessage = new Message(MessageRoleEnum::model(), $messageParts);
            $candidates[] = new Candidate(
                $candidateMessage,
                $this->parseFinishReason($choice['finish_reason'] ?? 'stop')
            );
        }

        $id = isset($responseData['id']) && is_string($responseData['id']) ? $responseData['id'] : '';

        if (isset($responseData['usage']) && is_array($responseData['usage'])) {
            $usage = $responseData['usage'];
            $tokenUsage = new TokenUsage(
                $usage['prompt_tokens'] ?? 0,
                $usage['completion_tokens'] ?? 0,
                $usage['total_tokens'] ?? (($usage['prompt_tokens'] ?? 0) + ($usage['completion_tokens'] ?? 0))
            );
        } else {
            $tokenUsage = new TokenUsage(0, 0, 0);
        }

        $additionalData = $responseData;
        unset($additionalData['id'], $additionalData['choices'], $additionalData['usage']);

        return new GenerativeAiResult(
            $id,
            $candidates,
            $tokenUsage,
            $this->providerMetadata(),
            $this->metadata(),
            $additionalData
        );
    }

    /**
     * Maps API finish reason to SDK finish reason enum.
     *
     * @since 0.1.0
     *
     * @param string $finishReason Raw finish reason.
     * @return FinishReasonEnum Normalized finish reason.
     */
    protected function parseFinishReason(string $finishReason): FinishReasonEnum
    {
        switch ($finishReason) {
            case 'length':
                return FinishReasonEnum::length();
            case 'tool_calls':
                return FinishReasonEnum::toolCalls();
            case 'error':
                return FinishReasonEnum::error();
            case 'stop':
            default:
                return FinishReasonEnum::stop();
        }
    }
}

