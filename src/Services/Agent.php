<?php
declare(strict_types=1);

/**
 * Orchestrates a chat turn: model call -> tool calls -> model call loop.
 */
class Agent
{
    private const TOOL_DEFS = [
        [
            'type' => 'function',
            'function' => [
                'name' => 'web_search',
                'description' => 'Search the web using SearxNG. Returns titles, URLs and snippets.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'The search query'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'fetch_page',
                'description' => 'Fetch readable text content from a URL.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string', 'description' => 'The URL to fetch'],
                    ],
                    'required' => ['url'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'generate_image',
                'description' => 'Generate an image from a text prompt using ComfyUI. Returns local image paths.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'Image description prompt'],
                        'negative_prompt' => ['type' => 'string'],
                        'width' => ['type' => 'integer'],
                        'height' => ['type' => 'integer'],
                    ],
                    'required' => ['prompt'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'function' => [
                'name' => 'comfyui_workflow',
                'description' => 'Run a raw ComfyUI API workflow JSON (for advanced image/video editing workflows).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'workflow' => ['type' => 'object', 'description' => 'ComfyUI API-format workflow JSON'],
                    ],
                    'required' => ['workflow'],
                ],
            ],
        ],
    ];

    public static function toolDefs(array $enabledTools): array
    {
        return array_values(array_filter(self::TOOL_DEFS, fn($t) => in_array($t['function']['name'], $enabledTools, true)));
    }

    /**
     * Resolve MCP tool definitions for the given enabled tool list.
     * Entries in $enabledTools of the form "mcp:<serverId>" pull every tool
     * from that server; "mcp:<serverId>:<toolName>" pulls a single tool.
     *
     * @return array<int, array{def: array, client: McpClient, server_id: int, remote_name: string}>
     */
    public static function resolveMcpTools(array $enabledTools, ?array $user = null): array
    {
        $mcpSelections = array_values(array_filter($enabledTools, fn($t) => is_string($t) && str_starts_with($t, 'mcp:')));
        if (!$mcpSelections) {
            return [];
        }
        $userId = (int)($user['id'] ?? 0);
        $db = Database::conn();
        $resolved = [];
        $clients = [];
        foreach ($mcpSelections as $selection) {
            // mcp:<serverId> or mcp:<serverId>:<remoteToolName>
            $parts = explode(':', substr($selection, 4), 2);
            $serverId = (int)($parts[0] ?? 0);
            $onlyTool = $parts[1] ?? null;
            if ($serverId <= 0 || isset($clients[$serverId])) {
                continue;
            }
            $stmt = $db->prepare('SELECT * FROM mcp_servers WHERE id = ? AND active = 1 AND (user_id IS NULL OR user_id = ?)');
            $stmt->execute([$serverId, $userId]);
            $server = $stmt->fetch();
            if (!$server) {
                continue;
            }
            try {
                $client = new McpClient($server['base_url'], (string)($server['api_key'] ?? ''));
                $client->connect();
                $defs = $client->listTools();
                foreach ($defs as $def) {
                    if ($onlyTool !== null && $def['function']['name'] !== 'mcp__' . McpClient::sanitizeName($onlyTool)) {
                        continue;
                    }
                    $resolved[] = [
                        'def' => $def,
                        'client' => $client,
                        'server_id' => $serverId,
                        'remote_name' => substr($def['function']['name'], 5),
                    ];
                }
                $clients[$serverId] = $client;
            } catch (RuntimeException $e) {
                // Skip unreachable servers rather than failing the whole turn.
                continue;
            }
        }
        return $resolved;
    }

    /**
     * Run one full turn. Calls $onDelta for streamed content chunks.
     * Returns ['content' => string, 'images' => [paths], 'usage' => ['prompt_tokens','completion_tokens']]
     */
    public static function run(array $user, array $messages, string $model, array $enabledTools, ?callable $onDelta = null): array
    {
        $client = new OpenAIClient();
        $tools = self::toolDefs($enabledTools);
        $mcpTools = self::resolveMcpTools($enabledTools, $user);
        foreach ($mcpTools as $mt) {
            $tools[] = $mt['def'];
        }
        $images = [];
        $totalPrompt = 0;
        $totalCompletion = 0;

        for ($step = 0; $step < 6; $step++) {
            // Pass the delta callback on every step so the final answer streams.
            $result = $client->chat($messages, $model, $tools ?: null, $onDelta);

            $usage = $result['usage'] ?? null;
            $pt = (int)($usage['prompt_tokens'] ?? 0);
            $ct = (int)($usage['completion_tokens'] ?? 0);
            if ($pt === 0 && $result['content']) {
                $pt = intdiv(of_strlen($result['content']), 4);
            }
            $totalPrompt += $pt;
            $totalCompletion += $ct;

            $assistantMsg = ['role' => 'assistant', 'content' => $result['content'] ?? ''];
            if (!empty($result['tool_calls'])) {
                $assistantMsg['tool_calls'] = $result['tool_calls'];
            }
            $messages[] = $assistantMsg;

            if (empty($result['tool_calls'])) {
                $content = $result['content'] ?? '';
                Auth::recordUsage((int)$user['id'], $model, $totalPrompt, $totalCompletion);
                return ['content' => (string)$content, 'images' => $images, 'usage' => [$totalPrompt, $totalCompletion]];
            }

            foreach ($result['tool_calls'] as $tc) {
                $fn = $tc['function']['name'] ?? '';
                $args = json_decode($tc['function']['arguments'] ?? '{}', true) ?: [];
                $mcpHit = null;
                foreach ($mcpTools as $mt) {
                    if ($mt['def']['function']['name'] === $fn) {
                        $mcpHit = $mt;
                        break;
                    }
                }
                if ($mcpHit !== null) {
                    $toolResult = ['output' => $mcpHit['client']->callTool($mcpHit['remote_name'], $args)];
                } else {
                    $toolResult = self::executeTool($fn, $args, $images);
                }
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $tc['id'] ?? '',
                    'content' => json_encode($toolResult),
                ];
            }
        }
        Auth::recordUsage((int)$user['id'], $model, $totalPrompt, $totalCompletion);
        return ['content' => 'Stopped after too many tool iterations.', 'images' => $images, 'usage' => [$totalPrompt, $totalCompletion]];
    }

    private static function executeTool(string $name, array $args, array &$images): mixed
    {
        switch ($name) {
            case 'web_search':
                return Searxng::search((string)($args['query'] ?? ''));
            case 'fetch_page':
                return ['content' => Searxng::fetchPage((string)($args['url'] ?? ''))];
            case 'generate_image':
                $res = ComfyUI::runConfiguredWorkflow([
                    'prompt' => (string)($args['prompt'] ?? ''),
                    'negative_prompt' => (string)($args['negative_prompt'] ?? ''),
                    'width' => (int)($args['width'] ?? 1024),
                    'height' => (int)($args['height'] ?? 1024),
                ]);
                $local = [];
                foreach ($res['images'] as $url) {
                    $path = ComfyUI::mirrorLocal($url);
                    if ($path) {
                        $local[] = $path;
                        $images[] = $path;
                    }
                }
                return ['images' => $local, 'error' => $res['error'], 'note' => $local ? 'Images generated. Include the paths in your reply as markdown images.' : ''];
            case 'comfyui_workflow':
                $res = ComfyUI::runWorkflow($args['workflow'] ?? []);
                $local = [];
                foreach ($res['images'] as $url) {
                    $path = ComfyUI::mirrorLocal($url);
                    if ($path) {
                        $local[] = $path;
                        $images[] = $path;
                    }
                }
                return ['outputs' => $local, 'error' => $res['error']];
            default:
                return ['error' => "Unknown tool: $name"];
        }
    }
}