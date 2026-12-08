<?php
declare(strict_types=1);

/**
 * Client for OpenAI API and OpenAI-compatible endpoints (Ollama, vLLM,
 * LM Studio, llama.cpp server, OpenRouter, etc.).
 */
class OpenAIClient
{
    private string $baseUrl;
    private ?string $apiKey;

    public function __construct(string $baseUrl = '', ?string $apiKey = '')
    {
        $this->baseUrl = rtrim($baseUrl ?: Settings::get('openai_base_url', 'https://api.openai.com/v1'), '/');
        $this->apiKey = $apiKey ?: Settings::get('openai_api_key', '');
    }

    /** Full text of the most recent streamed response (collected via deltas). */
    public ?string $lastStreamedContent = null;
    /** Usage object from the most recent streamed response, if the server reported one. */
    public ?array $lastUsage = null;
    /** Tool calls accumulated from streamed deltas, indexed by tool call index. */
    public array $lastStreamedToolCalls = [];

    /**
     * @param array $messages list of ['role'=>..,'content'=>..]
     * @param array|null $tools tool schemas
     * @param callable|null $onDelta receives content delta strings for streaming
     */
    public function chat(array $messages, string $model, ?array $tools = null, ?callable $onDelta = null, float $temperature = 0.7): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $temperature,
            'stream' => $onDelta !== null,
        ];
        if ($tools) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $ch = curl_init($this->baseUrl . '/chat/completions');
        $errorBody = '';
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => array_filter([
                'Content-Type: application/json',
                $this->apiKey ? 'Authorization: Bearer ' . $this->apiKey : null,
            ]),
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_WRITEFUNCTION => $onDelta !== null ? function ($ch, $chunk) use ($onDelta) {
                foreach (explode("\n", $chunk) as $line) {
                    $line = trim($line);
                    if ($line === '' || !str_starts_with($line, 'data:')) {
                        // Non-SSE endpoint (e.g. a mock or basic server): treat as plain JSON body.
                        if (!str_contains($line, '"choices"')) {
                            continue;
                        }
                        $json = json_decode($line, true);
                        $content = $json['choices'][0]['message']['content'] ?? null;
                        if ($content) {
                            $this->lastStreamedContent = ($this->lastStreamedContent ?? '') . $content;
                            $onDelta($content);
                        }
                        if (!empty($json['usage'])) {
                            $this->lastUsage = $json['usage'];
                        }
                        continue;
                    }
                    $data = substr($line, 5);
                    if (trim($data) === '[DONE]') {
                        continue;
                    }
                    $json = json_decode($data, true);
                    $delta = $json['choices'][0]['delta'] ?? null;
                    if ($delta !== null && !empty($delta['content'])) {
                        $this->lastStreamedContent = ($this->lastStreamedContent ?? '') . $delta['content'];
                        $onDelta($delta['content']);
                    }
                    foreach ($delta['tool_calls'] ?? [] as $tcDelta) {
                        $idx = (int)($tcDelta['index'] ?? 0);
                        $acc = $this->lastStreamedToolCalls[$idx] ?? ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                        if (!empty($tcDelta['id'])) {
                            $acc['id'] = $tcDelta['id'];
                        }
                        if (!empty($tcDelta['function']['name'])) {
                            $acc['function']['name'] = $tcDelta['function']['name'];
                        }
                        $acc['function']['arguments'] .= $tcDelta['function']['arguments'] ?? '';
                        $this->lastStreamedToolCalls[$idx] = $acc;
                    }
                    if (!empty($json['usage'])) {
                        $this->lastUsage = $json['usage'];
                    }
                }
                return strlen($chunk);
            } : function ($ch, $chunk) use (&$errorBody) {
                $errorBody .= $chunk;
                return strlen($chunk);
            },
        ]);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($onDelta === null) {
            $response = $errorBody;
        }
        $response = (string)$response;

        if ($response === '') {
            throw new RuntimeException("LLM request failed: $error");
        }
        if ($status >= 400) {
            throw new RuntimeException("LLM API error ($status): " . of_substr((string)$response, 0, 500));
        }
        if ($onDelta !== null) {
            $content = $this->lastStreamedContent;
            $usage = $this->lastUsage;
            $toolCalls = $this->lastStreamedToolCalls ?: null;
            $this->lastStreamedContent = null;
            $this->lastUsage = null;
            $this->lastStreamedToolCalls = [];
            return ['content' => $content, 'tool_calls' => $toolCalls, 'usage' => $usage];
        }

        $json = json_decode((string)$response, true);
        if (!is_array($json)) {
            throw new RuntimeException('Invalid LLM response');
        }
        $msg = $json['choices'][0]['message'] ?? [];
        return [
            'content' => $msg['content'] ?? '',
            'tool_calls' => $msg['tool_calls'] ?? null,
            'usage' => $json['usage'] ?? null,
        ];
    }

    public function listModels(): array
    {
        $ch = curl_init($this->baseUrl . '/models');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $this->apiKey ? ['Authorization: Bearer ' . $this->apiKey] : [],
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            return [];
        }
        $json = json_decode((string)$response, true);
        $models = $json['data'] ?? [];
        return array_map(fn($m) => is_array($m) ? ($m['id'] ?? '') : (string)$m, $models);
    }
}