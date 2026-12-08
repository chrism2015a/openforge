<?php
declare(strict_types=1);

/**
 * Minimal MCP (Model Context Protocol) client.
 *
 * Speaks JSON-RPC 2.0 over HTTP using the Streamable HTTP transport
 * (single POST endpoint returning either a JSON-RPC response or an SSE
 * stream). Supports servers that expect the 2025-03-26 protocol revision.
 */
class McpClient
{
    private string $baseUrl;
    private string $apiKey;
    private int $idCounter = 0;
    private ?array $sessionHeader = null;

    public function __construct(string $baseUrl, string $apiKey = '')
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
    }

    /** MCP server name reported by the server (from initialize). */
    public ?string $serverInfo = null;

    /**
     * Handshake: initialize + notifications/initIALIZED. Returns server info.
     */
    public function connect(): array
    {
        $res = $this->rpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => ['tools' => (object)[]],
            'clientInfo' => ['name' => 'openforge', 'version' => APP_VERSION],
        ]);
        // Notifications get no response; best-effort fire and forget.
        $this->notify('notifications/initialized');
        $this->serverInfo = $res['result']['serverInfo']['name'] ?? null;
        return $res['result'] ?? [];
    }

    /**
     * Discover tools. Returns list of OpenAI-compatible tool definitions,
     * each augmented with an '_mcp' => server id key for dispatch.
     */
    public function listTools(): array
    {
        $res = $this->rpc('tools/list', []);
        $tools = $res['result']['tools'] ?? [];
        $defs = [];
        foreach ($tools as $t) {
            $name = (string)($t['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $defs[] = [
                'type' => 'function',
                'function' => [
                    'name' => 'mcp__' . $this->safeName($name),
                    'description' => (string)($t['description'] ?? '') ?: "MCP tool: $name",
                    'parameters' => $t['inputSchema'] ?? ['type' => 'object', 'properties' => (object)[]],
                ],
            ];
        }
        return $defs;
    }

    /**
     * Call a remote MCP tool by its *original* (pre-sanitized) name.
     * Returns the tool result content as a string.
     */
    public function callTool(string $name, array $args): string
    {
        $res = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object)$args]);
        if (isset($res['error'])) {
            return json_encode(['error' => $res['error']['message'] ?? 'MCP error']);
        }
        $result = $res['result'] ?? [];
        $parts = [];
        foreach ($result['content'] ?? [] as $c) {
            if (($c['type'] ?? '') === 'text') {
                $parts[] = (string)($c['text'] ?? '');
            } elseif (($c['type'] ?? '') === 'image' && !empty($c['data'])) {
                // Persist base64 image payloads like ComfyUI outputs.
                $path = self::saveBase64Image((string)$c['data'], (string)($c['mimeType'] ?? 'image/png'));
                $parts[] = $path ? "image saved: $path" : '(image, could not save)';
            } else {
                $parts[] = json_encode($c);
            }
        }
        if (!empty($result['isError'])) {
            $parts[] = '(tool reported an error)';
        }
        return implode("\n", $parts) ?: '(empty result)';
    }

    public static function sanitizeName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? $name;
    }

    private function safeName(string $name): string
    {
        return self::sanitizeName($name);
    }

    private static function saveBase64Image(string $b64, string $mime): ?string
    {
        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'png',
        };
        $data = base64_decode($b64, true);
        if ($data === false || $data === '') {
            return null;
        }
        $name = 'mcp_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (file_put_contents(UPLOAD_DIR . '/' . $name, $data) !== false) {
            return '/uploads/' . $name;
        }
        return null;
    }

    /**
     * Send a JSON-RPC request; handles both application/json and SSE
     * (text/event-stream) responses.
     */
    private function rpc(string $method, array $params): array
    {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => ++$this->idCounter,
            'method' => $method,
            'params' => (object)$params,
        ];

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'MCP-Protocol-Version: 2025-03-26',
        ];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($this->sessionHeader !== null) {
            $headers[] = $this->sessionHeader;
        }

        $body = $this->post($this->baseUrl, $headers, json_encode($payload));
        $decoded = self::parseResponse($body);
        if ($decoded === null) {
            throw new RuntimeException("MCP server returned an unparseable response for '$method'");
        }
        return $decoded;
    }

    private function notify(string $method): void
    {
        $payload = ['jsonrpc' => '2.0', 'method' => $method];
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'MCP-Protocol-Version: 2025-03-26',
        ];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        if ($this->sessionHeader !== null) {
            $headers[] = $this->sessionHeader;
        }
        try {
            $this->post($this->baseUrl, $headers, json_encode($payload));
        } catch (RuntimeException) {
            // Notifications are best-effort.
        }
    }

    /** POST and return raw body; capture Mcp-Session-Id header if present. */
    private function post(string $url, array $headers, string $body): string
    {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                if (stripos($line, 'mcp-session-id:') === 0) {
                    $this->sessionHeader = trim($line);
                }
                return strlen($line);
            },
        ]);
        $response = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new RuntimeException("MCP server unreachable ($err)");
        }
        if ($code >= 400) {
            throw new RuntimeException("MCP server HTTP $code: " . of_substr((string)$response, 0, 300));
        }
        return (string)$response;
    }

    /**
     * Parse either a plain JSON-RPC body or an SSE stream, returning the
     * first JSON-RPC response object whose id matches, or null.
     */
    public static function parseResponse(string $body): ?array
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }
        $json = json_decode($body, true);
        if (is_array($json) && (isset($json['result']) || isset($json['error']))) {
            return $json;
        }
        // SSE: scan data: lines for the response object.
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, 'data:')) {
                continue;
            }
            $json = json_decode(trim(substr($line, 5)), true);
            if (is_array($json) && (isset($json['result']) || isset($json['error']))) {
                return $json;
            }
        }
        return null;
    }
}