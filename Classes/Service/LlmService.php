<?php

declare(strict_types=1);

namespace Hn\Agent\Service;

use GuzzleHttp\Exception\BadResponseException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;

class LlmService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Used when the `model` extension setting is missing or empty. Keep in
     * sync with the default in ext_conf_template.txt.
     */
    public const DEFAULT_MODEL = 'anthropic/claude-haiku-5.5';

    /**
     * Upper bound for one streamed LLM response, from the first byte read to
     * the end of the stream. The 60 s read timeout only catches a silent
     * connection; a provider or proxy that keeps a stalled response open
     * with keepalive comments would otherwise hold the task In Progress
     * (its lease is renewed on every chunk) until the worker dies.
     */
    protected int $maxStreamSeconds = 600;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * Send a chat completion request to the OpenAI-compatible LLM API.
     *
     * @param array $messages The messages array (OpenAI format)
     * @param array $tools    The tools array (OpenAI function calling format)
     * @return array The assistant message from choices[0].message
     * @throws \RuntimeException on HTTP or API errors
     */
    public function chatCompletion(array $messages, array $tools = [], ?string $modelOverride = null): array
    {
        $body = $this->buildRequestBody($messages, $tools, false, $modelOverride);
        $response = $this->executeRequest($body, false);

        $responseBody = (string)$response->getBody();
        $data = json_decode($responseBody, true);
        if (!is_array($data)) {
            throw new \RuntimeException('LLM API returned invalid JSON: ' . $responseBody);
        }

        $message = $data['choices'][0]['message'] ?? null;
        if (!is_array($message)) {
            throw new \RuntimeException('LLM API response missing choices[0].message: ' . $responseBody);
        }

        return $message;
    }

    /**
     * Streaming variant: sends the request with "stream": true and consumes
     * the SSE response chunk-by-chunk. For each delta, the optional $onDelta
     * callback is invoked. The fully aggregated assistant message is returned
     * with the same shape as chatCompletion().
     *
     * $onDelta signature: (string $deltaType, array $payload): void where
     * $deltaType is one of 'content', 'reasoning', 'tool_call', 'finish'.
     *
     * $onActivity is invoked for every chunk read from the stream, including
     * chunks that carry no delta (SSE keepalive comments, reasoning_details
     * only). It tells the caller that the connection is still alive.
     *
     * @param callable(string, array): void|null $onDelta
     * @param callable(): void|null $onActivity
     * @return array Aggregated assistant message (role + content + tool_calls)
     * @throws \RuntimeException on HTTP or API errors
     */
    public function chatCompletionStream(
        array $messages,
        array $tools = [],
        ?callable $onDelta = null,
        ?callable $onActivity = null,
    ): array {
        $body = $this->buildRequestBody($messages, $tools, true);
        $response = $this->executeRequest($body, true);

        return $this->parseSseStream(
            $response->getBody(),
            $onDelta ?? static function (string $deltaType, array $payload): void {},
            $onActivity,
        );
    }

    /**
     * Assemble the request body. The stream flag controls whether `stream: true`
     * is added; model/messages/tools/reasoning are shared between both modes.
     *
     * Visibility is protected so unit tests can assert the assembled body
     * (server tools, reasoning) via a test-only subclass without live HTTP.
     *
     * @return array<string, mixed>
     */
    protected function buildRequestBody(array $messages, array $tools, bool $stream, ?string $modelOverride = null): array
    {
        $config = $this->getConfig();
        $body = [
            'model' => $modelOverride ?? $config['model'],
            'messages' => $messages,
        ];
        if ($stream) {
            $body['stream'] = true;
        }
        if (!empty($tools)) {
            $body['tools'] = $tools;
        }
        $profile = ProviderProfile::forApiUrl($config['apiUrl']);
        $this->applyServerTools($body, $config, $profile);
        $this->applyReasoning($body, $config, $profile);
        return $body;
    }

    /**
     * Append the provider's server-side tools that are enabled in the config.
     *
     * Server tools are executed by the provider itself (e.g. OpenRouter's
     * `openrouter:web_fetch`, which retrieves and reads a URL): the model calls
     * them, the provider runs them and feeds the result straight back. The
     * client never receives a tool_call for them, so the agent loop needs no
     * handler. Which tools exist depends on the provider (see ProviderProfile);
     * an enabled setting is silently ignored for providers without the tool.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $config
     */
    private function applyServerTools(array &$body, array $config, ProviderProfile $profile): void
    {
        foreach ($profile->serverTools as $setting => $toolDefinition) {
            if (empty($config[$setting])) {
                continue;
            }
            $tools = $body['tools'] ?? [];
            $tools[] = $toolDefinition;
            $body['tools'] = $tools;
        }
    }

    /**
     * POST to the chat-completions endpoint and return the raw response.
     * Throws RuntimeException on non-2xx; logs full provider error detail.
     * In streaming mode, the response body is held open for the SSE parser.
     */
    private function executeRequest(array $body, bool $stream): ResponseInterface
    {
        $config = $this->getConfig();
        $apiUrl = rtrim($config['apiUrl'], '/') . '/chat/completions';

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $config['apiKey'],
                'Content-Type' => 'application/json',
            ],
            'json' => $body,
            'connect_timeout' => 10,
            'http_errors' => false,
        ];
        if ($stream) {
            $options['headers']['Accept'] = 'text/event-stream';
            $options['stream'] = true;
            $options['read_timeout'] = 60;
        } else {
            $options['timeout'] = 120;
        }

        try {
            $response = $this->requestFactory->request($apiUrl, 'POST', $options);
        } catch (BadResponseException $e) {
            $errResp = $e->getResponse();
            $errBody = (string)$errResp->getBody();
            $this->logApiFailure($apiUrl, $errResp->getStatusCode(), $errResp, $body, $errBody);
            throw new \RuntimeException(
                'LLM API returned HTTP ' . $errResp->getStatusCode() . ': ' . $errBody,
                0,
                $e,
            );
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            $errBody = (string)$response->getBody();
            $this->logApiFailure($apiUrl, $statusCode, $response, $body, $errBody);
            throw new \RuntimeException(
                'LLM API returned HTTP ' . $statusCode . ': ' . $errBody
            );
        }

        return $response;
    }

    /**
     * Parse an OpenAI-compatible SSE stream, invoke $onDelta for each delta,
     * and return the aggregated assistant message.
     *
     * Visibility is protected so unit tests can exercise the parser directly
     * via a test-only subclass, without needing live HTTP.
     *
     * @param StreamInterface $body
     * @param callable(string $deltaType, array $payload): void $onDelta
     * @param callable(): void|null $onActivity Invoked for every non-empty chunk read
     * @return array{role: string, content: string|null, tool_calls?: array}
     */
    protected function parseSseStream(StreamInterface $body, callable $onDelta, ?callable $onActivity = null): array
    {
        $buffer = '';
        $contentParts = [];
        $reasoningParts = [];
        /** @var array<int, array<string, mixed>> $reasoningDetails Keyed by index — merged block per index */
        $reasoningDetails = [];
        $nextReasoningIndex = 0;
        /** @var array<int, array{id?: string, type: string, function: array{name?: string, arguments: string}}> $toolCalls */
        $toolCalls = [];
        $finishReason = null;
        $done = false;
        $deadline = microtime(true) + $this->maxStreamSeconds;

        while (!$done && !$body->eof()) {
            $chunk = $body->read(8192);
            if (microtime(true) > $deadline) {
                throw new \RuntimeException(sprintf(
                    'The LLM response took longer than %d seconds and was aborted.',
                    $this->maxStreamSeconds,
                ));
            }
            if ($chunk === '') {
                // read() may return '' on a transient pause; loop again until eof()
                continue;
            }
            if ($onActivity !== null) {
                $onActivity();
            }
            $buffer .= $chunk;

            // SSE blocks are separated by blank lines. A block may contain
            // one or more "data: ..." lines (and optionally "event: ...").
            while (($sepPos = $this->findBlockSeparator($buffer)) !== null) {
                $block = substr($buffer, 0, $sepPos);
                $buffer = substr($buffer, $sepPos + ($buffer[$sepPos] === "\r" ? 4 : 2));

                $data = $this->extractDataFromBlock($block);
                if ($data === null) {
                    continue;
                }
                if ($data === '[DONE]') {
                    $done = true;
                    break;
                }

                $decoded = json_decode($data, true);
                if (!is_array($decoded)) {
                    continue;
                }

                $choice = $decoded['choices'][0] ?? null;
                if (!is_array($choice)) {
                    continue;
                }

                $delta = $choice['delta'] ?? [];

                if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
                    $contentParts[] = $delta['content'];
                    $onDelta('content', ['text' => $delta['content']]);
                }

                if (isset($delta['reasoning']) && is_string($delta['reasoning']) && $delta['reasoning'] !== '') {
                    $reasoningParts[] = $delta['reasoning'];
                    $onDelta('reasoning', ['text' => $delta['reasoning']]);
                }

                if (isset($delta['reasoning_details']) && is_array($delta['reasoning_details'])) {
                    foreach ($delta['reasoning_details'] as $detail) {
                        if (!is_array($detail)) {
                            continue;
                        }
                        // Identify the block: explicit `index` when provided, otherwise
                        // assume continuation of the current block (Anthropic typically
                        // streams a single thinking block per turn).
                        if (array_key_exists('index', $detail) && is_int($detail['index'])) {
                            $idx = $detail['index'];
                        } elseif ($reasoningDetails !== []) {
                            $idx = array_key_last($reasoningDetails);
                        } else {
                            $idx = $nextReasoningIndex;
                        }
                        if (!isset($reasoningDetails[$idx])) {
                            $reasoningDetails[$idx] = [];
                            $nextReasoningIndex = $idx + 1;
                        }
                        foreach ($detail as $key => $value) {
                            if ($key === 'index') {
                                continue;
                            }
                            // text/summary are streamed incrementally → concatenate.
                            // signature/id/type/format/data arrive complete → overwrite.
                            if (($key === 'text' || $key === 'summary') && is_string($value)) {
                                $reasoningDetails[$idx][$key] = ($reasoningDetails[$idx][$key] ?? '') . $value;
                            } else {
                                $reasoningDetails[$idx][$key] = $value;
                            }
                        }
                    }
                }

                if (isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                    foreach ($delta['tool_calls'] as $tcDelta) {
                        if (!is_array($tcDelta)) {
                            continue;
                        }
                        $index = (int)($tcDelta['index'] ?? 0);

                        if (!isset($toolCalls[$index])) {
                            $toolCalls[$index] = [
                                'type' => 'function',
                                'function' => ['name' => '', 'arguments' => ''],
                            ];
                        }

                        $payload = ['index' => $index];

                        if (isset($tcDelta['id']) && is_string($tcDelta['id']) && $tcDelta['id'] !== '') {
                            $toolCalls[$index]['id'] = $tcDelta['id'];
                            $payload['id'] = $tcDelta['id'];
                        }
                        if (isset($tcDelta['type']) && is_string($tcDelta['type'])) {
                            $toolCalls[$index]['type'] = $tcDelta['type'];
                        }

                        $fnDelta = $tcDelta['function'] ?? [];
                        if (isset($fnDelta['name']) && is_string($fnDelta['name']) && $fnDelta['name'] !== '') {
                            $toolCalls[$index]['function']['name'] = $fnDelta['name'];
                            $payload['name'] = $fnDelta['name'];
                        }
                        if (isset($fnDelta['arguments']) && is_string($fnDelta['arguments']) && $fnDelta['arguments'] !== '') {
                            $toolCalls[$index]['function']['arguments'] .= $fnDelta['arguments'];
                            $payload['arguments'] = $fnDelta['arguments'];
                        }

                        if (count($payload) > 1) {
                            $onDelta('tool_call', $payload);
                        }
                    }
                }

                if (isset($choice['finish_reason']) && is_string($choice['finish_reason']) && $choice['finish_reason'] !== '') {
                    $finishReason = $choice['finish_reason'];
                }
            }
        }

        if ($finishReason !== null) {
            $onDelta('finish', ['reason' => $finishReason]);
        }

        $message = [
            'role' => 'assistant',
            'content' => $contentParts === [] ? null : implode('', $contentParts),
        ];

        if ($reasoningParts !== []) {
            $message['reasoning'] = implode('', $reasoningParts);
        }
        if ($reasoningDetails !== []) {
            ksort($reasoningDetails);
            $message['reasoning_details'] = array_values($reasoningDetails);
        }

        if ($toolCalls !== []) {
            // Re-index numerically and ensure required shape
            ksort($toolCalls);
            $message['tool_calls'] = array_values($toolCalls);
        }

        return $message;
    }

    /**
     * Find the position of the next SSE block separator (\n\n or \r\n\r\n) in
     * $buffer. Returns the offset of the first newline of the separator, or null.
     */
    private function findBlockSeparator(string $buffer): ?int
    {
        $lf = strpos($buffer, "\n\n");
        $crlf = strpos($buffer, "\r\n\r\n");

        if ($lf === false && $crlf === false) {
            return null;
        }
        if ($lf === false) {
            return $crlf;
        }
        if ($crlf === false) {
            return $lf;
        }
        return min($lf, $crlf);
    }

    /**
     * Given an SSE block (one or more lines, no trailing blank line), return
     * the concatenated "data:" payload, or null if the block contains no data.
     *
     * Per SSE spec multiple data: lines in one event are joined with \n.
     */
    private function extractDataFromBlock(string $block): ?string
    {
        $dataLines = [];
        foreach (preg_split('/\r\n|\n|\r/', $block) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }
            if (str_starts_with($line, 'data:')) {
                // Per spec: strip a single leading space after the colon.
                $payload = substr($line, 5);
                if (str_starts_with($payload, ' ')) {
                    $payload = substr($payload, 1);
                }
                $dataLines[] = $payload;
            }
        }
        if ($dataLines === []) {
            return null;
        }
        return implode("\n", $dataLines);
    }

    /**
     * Request the configured reasoning effort in the provider's format:
     * OpenRouter takes `reasoning: {effort}`, OpenAI-style providers a
     * top-level `reasoning_effort`. Off / empty leaves the body unchanged so
     * provider defaults apply.
     *
     * @param array<string, mixed> $body
     * @param array{reasoningEffort: string} $config
     */
    private function applyReasoning(array &$body, array $config, ProviderProfile $profile): void
    {
        $effort = strtolower(trim($config['reasoningEffort'] ?? ''));
        if ($effort === '' || $effort === 'off') {
            return;
        }
        // `none` is sent as a value: it disables reasoning, which OpenAI
        // requires for tool calls through Chat Completions from GPT-5.4 on.
        // `off` instead leaves the parameter out (provider default).
        if (!in_array($effort, ['none', 'low', 'medium', 'high'], true)) {
            return;
        }
        if ($profile->reasoningStyle === ProviderProfile::REASONING_OBJECT) {
            $body['reasoning'] = ['effort' => $effort];
        } else {
            $body['reasoning_effort'] = $effort;
        }
    }

    /**
     * Resolve and validate extension configuration. Fills defaults.
     *
     * @return array{apiUrl: string, apiKey: string, model: string, reasoningEffort: string, webFetch: bool}
     */
    private function getConfig(): array
    {
        $config = $this->extensionConfiguration->get('agent');
        $apiKey = $config['apiKey'] ?? '';
        if ($apiKey === '') {
            throw new \RuntimeException('Agent extension: apiKey is not configured. Set it in Settings > Extension Configuration > agent.');
        }
        return [
            'apiUrl' => (string)($config['apiUrl'] ?? ''),
            'apiKey' => (string)$apiKey,
            'model' => trim((string)($config['model'] ?? '')) ?: self::DEFAULT_MODEL,
            'reasoningEffort' => (string)($config['reasoningEffort'] ?? 'off'),
            'webFetch' => (bool)($config['webFetch'] ?? true),
        ];
    }

    /**
     * Log full provider error detail next to a structured, base64-free
     * request summary. OpenRouter returns the provider's real message nested
     * in `error.metadata.raw` and is otherwise lost — the UI only sees the
     * exception message. The response body is capped so file logs stay sane.
     */
    private function logApiFailure(
        string $apiUrl,
        int $statusCode,
        ResponseInterface $response,
        array $requestBody,
        string $responseBody,
    ): void {
        if ($this->logger === null) {
            return;
        }
        $this->logger->error('LLM API request failed', [
            'url' => $apiUrl,
            'status' => $statusCode,
            'response_body' => substr($responseBody, 0, 8192),
            'response_headers' => $this->extractRelevantHeaders($response),
            'request' => $this->summarizeRequest($requestBody),
            'request_body' => $this->encodeRequestBody($requestBody),
        ]);
    }

    /**
     * Full JSON-encoded request body, capped at 4 MiB so the file log doesn't
     * blow up on 30 MiB PDFs (~40 MiB base64). Truncation is marked inline so
     * a downstream reader sees that bytes are missing.
     */
    private function encodeRequestBody(array $body): string
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return '<json_encode failed: ' . json_last_error_msg() . '>';
        }
        $cap = 4 * 1024 * 1024;
        if (strlen($json) > $cap) {
            return substr($json, 0, $cap) . '...[truncated at ' . $cap . ' bytes; full length ' . strlen($json) . ']';
        }
        return $json;
    }

    /**
     * @return array<string, list<string>>
     */
    private function extractRelevantHeaders(ResponseInterface $response): array
    {
        $out = [];
        foreach ($response->getHeaders() as $name => $values) {
            $lower = strtolower($name);
            $relevant = $lower === 'x-request-id'
                || str_starts_with($lower, 'x-or-')
                || str_starts_with($lower, 'x-ratelimit-')
                || $lower === 'openai-organization'
                || $lower === 'cf-ray';
            if ($relevant) {
                $out[$name] = $values;
            }
        }
        return $out;
    }

    /**
     * Reduce the outgoing request body to a base64-free shape suitable for
     * a file log: per message its role + a compact content descriptor
     * (text length, file/image mime + bytes), plus tool_calls names and
     * the tools array length.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function summarizeRequest(array $body): array
    {
        $messages = [];
        foreach (($body['messages'] ?? []) as $index => $message) {
            if (!is_array($message)) {
                continue;
            }
            $summary = [
                'index' => $index,
                'role' => $message['role'] ?? '',
                'content' => $this->summarizeContent($message['content'] ?? null),
            ];
            if (isset($message['tool_call_id'])) {
                $summary['tool_call_id'] = (string)$message['tool_call_id'];
            }
            if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                $summary['tool_calls'] = array_values(array_map(
                    static fn ($tc): array => [
                        'id' => (string)($tc['id'] ?? ''),
                        'name' => (string)($tc['function']['name'] ?? ''),
                        'arguments_len' => strlen((string)($tc['function']['arguments'] ?? '')),
                    ],
                    array_filter($message['tool_calls'], 'is_array'),
                ));
            }
            $messages[] = $summary;
        }

        return [
            'model' => $body['model'] ?? null,
            'stream' => (bool)($body['stream'] ?? false),
            'tools_count' => is_array($body['tools'] ?? null) ? count($body['tools']) : 0,
            'messages' => $messages,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summarizeContent(mixed $content): array
    {
        if ($content === null) {
            return ['kind' => 'null'];
        }
        if (is_string($content)) {
            return ['kind' => 'string', 'bytes' => strlen($content)];
        }
        if (!is_array($content)) {
            return ['kind' => 'other', 'php_type' => get_debug_type($content)];
        }
        $blocks = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                $blocks[] = ['type' => '?', 'php_type' => get_debug_type($block)];
                continue;
            }
            $type = (string)($block['type'] ?? '?');
            $entry = ['type' => $type];
            if ($type === 'text') {
                $entry['bytes'] = strlen((string)($block['text'] ?? ''));
            } elseif ($type === 'image_url') {
                $url = (string)($block['image_url']['url'] ?? '');
                $entry += $this->describeDataUri($url);
            } elseif ($type === 'file') {
                $entry['filename'] = (string)($block['file']['filename'] ?? '');
                $entry += $this->describeDataUri((string)($block['file']['file_data'] ?? ''));
            }
            $blocks[] = $entry;
        }
        return ['kind' => 'blocks', 'count' => count($blocks), 'blocks' => $blocks];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeDataUri(string $uri): array
    {
        if ($uri === '') {
            return ['data' => 'empty'];
        }
        if (!str_starts_with($uri, 'data:')) {
            return ['data' => 'url', 'bytes' => strlen($uri)];
        }
        $commaPos = strpos($uri, ',');
        if ($commaPos === false) {
            return ['data' => 'malformed_data_uri'];
        }
        $header = substr($uri, 5, $commaPos - 5);
        $mime = $header;
        $isBase64 = false;
        if (str_ends_with($header, ';base64')) {
            $mime = substr($header, 0, -7);
            $isBase64 = true;
        }
        $payloadLen = strlen($uri) - $commaPos - 1;
        $rawBytes = $isBase64 ? (int)floor($payloadLen * 3 / 4) : $payloadLen;
        return [
            'data' => $isBase64 ? 'base64' : 'inline',
            'mime' => $mime,
            'bytes' => $rawBytes,
        ];
    }
}
