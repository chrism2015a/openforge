<?php
declare(strict_types=1);

class ChatController
{
    public static function index(): void
    {
        $user = Auth::user();
        $db = Database::conn();
        $conversations = $db->prepare('SELECT id, title, model, updated_at FROM conversations WHERE user_id = ? ORDER BY updated_at DESC LIMIT 100');
        $conversations->execute([$user['id']]);
        view('chat', [
            'user' => $user,
            'conversations' => $conversations->fetchAll(),
            'providers' => $db->query('SELECT * FROM providers WHERE active = 1')->fetchAll(),
        ]);
    }

    private static function buildMessages(int $convId, ?string $extraUserMsg, array $body): array
    {
        $db = Database::conn();
        $stmt = $db->prepare('SELECT role, content FROM messages WHERE conversation_id = ? ORDER BY id');
        $stmt->execute([$convId]);
        $messages = [];
        foreach ($stmt->fetchAll() as $m) {
            $messages[] = ['role' => $m['role'], 'content' => $m['content']];
        }
        $stmt = $db->prepare('SELECT system_prompt FROM conversations WHERE id = ?');
        $stmt->execute([$convId]);
        $sys = $stmt->fetchColumn();
        if ($sys) {
            array_unshift($messages, ['role' => 'system', 'content' => $sys]);
        }
        if ($extraUserMsg !== null) {
            $messages[] = ['role' => 'user', 'content' => $extraUserMsg];
        } elseif (!empty($body['messages']) && is_array($body['messages'])) {
            foreach ($body['messages'] as $m) {
                if (!empty($m['role']) && isset($m['content'])) {
                    $messages[] = ['role' => $m['role'], 'content' => (string)$m['content']];
                }
            }
        }
        return $messages;
    }

    public static function apiCreateConversation(): void
    {
        $user = Auth::user();
        $body = json_body();
        $stmt = Database::conn()->prepare(
            'INSERT INTO conversations (user_id, title, model, system_prompt, tools) VALUES (?,?,?,?,?)'
        );
        $stmt->execute([
            $user['id'],
            of_substr($body['title'] ?? 'New Chat', 0, 200),
            $body['model'] ?? Settings::get('default_model', 'gpt-4o-mini'),
            $body['system_prompt'] ?? Settings::get('system_prompt', 'You are a helpful assistant.'),
            json_encode($body['tools'] ?? ['web_search']),
        ]);
        json_response(['id' => (int)Database::conn()->lastInsertId()]);
    }

    public static function apiListConversations(): void
    {
        $user = Auth::user();
        $stmt = Database::conn()->prepare('SELECT id, title, model, updated_at FROM conversations WHERE user_id = ? ORDER BY updated_at DESC');
        $stmt->execute([$user['id']]);
        json_response(['conversations' => $stmt->fetchAll()]);
    }

    public static function apiGetConversation(int $id): void
    {
        $user = Auth::user();
        $db = Database::conn();
        $stmt = $db->prepare('SELECT * FROM conversations WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user['id']]);
        $conv = $stmt->fetch();
        if (!$conv) {
            json_response(['error' => 'Not found'], 404);
        }
        $stmt = $db->prepare('SELECT * FROM messages WHERE conversation_id = ? ORDER BY id');
        $stmt->execute([$id]);
        json_response(['conversation' => $conv, 'messages' => $stmt->fetchAll()]);
    }

    public static function apiDeleteConversation(int $id): void
    {
        $user = Auth::user();
        Database::conn()->prepare('DELETE FROM conversations WHERE id = ? AND user_id = ?')->execute([$id, $user['id']]);
        json_response(['ok' => true]);
    }

    public static function apiModels(): void
    {
        $client = new OpenAIClient();
        json_response(['models' => $client->listModels(), 'default' => Settings::get('default_model')]);
    }

    /** Active MCP servers visible to the current user (for tool toggles). */
    public static function apiMcpServers(): void
    {
        $user = Auth::user();
        $stmt = Database::conn()->prepare(
            'SELECT id, name FROM mcp_servers WHERE active = 1 AND enabled = 1 AND (user_id IS NULL OR user_id = ?) ORDER BY name'
        );
        $stmt->execute([$user['id']]);
        json_response(['servers' => $stmt->fetchAll()]);
    }

    /** Tool inventory of one MCP server (admin-facing diagnostics). */
    public static function apiMcpTools(): void
    {
        $serverId = (int)($_GET['server'] ?? 0);
        if ($serverId <= 0) {
            json_response(['error' => 'server parameter required'], 400);
        }
        $user = Auth::user();
        $stmt = Database::conn()->prepare('SELECT * FROM mcp_servers WHERE id = ? AND (user_id IS NULL OR user_id = ?)');
        $stmt->execute([$serverId, $user['id']]);
        $server = $stmt->fetch();
        if (!$server) {
            json_response(['error' => 'Not found'], 404);
        }
        try {
            $client = new McpClient($server['base_url'], (string)($server['api_key'] ?? ''));
            $client->connect();
            json_response([
                'server' => $server['name'],
                'serverInfo' => $client->serverInfo,
                'tools' => array_map(fn($t) => [
                    'name' => substr($t['function']['name'], 5),
                    'description' => $t['function']['description'],
                ], $client->listTools()),
            ]);
        } catch (RuntimeException $e) {
            json_response(['error' => $e->getMessage()], 502);
        }
    }

    /** Non-streaming chat completion. */
    public static function apiChat(): void
    {
        $user = Auth::user();
        $body = json_body();
        $convId = (int)($body['conversation_id'] ?? 0);
        $model = $body['model'] ?? Settings::get('default_model', 'gpt-4o-mini');
        $tools = $body['tools'] ?? ['web_search'];
        $messages = self::buildMessages($convId, $body['message'] ?? null, $body);

        if (!Auth::checkTokenLimit($user)) {
            json_response(['error' => 'Token limit reached. Contact an administrator.'], 429);
        }

        try {
            $result = Agent::run($user, $messages, $model, $tools);
        } catch (RuntimeException $e) {
            json_response(['error' => $e->getMessage()], 502);
            return;
        }

        self::persist($convId, $body['message'] ?? null, $result);
        json_response(['content' => $result['content'], 'images' => $result['images'], 'usage' => $result['usage']]);
    }

    /** Streaming chat completion (SSE). */
    public static function apiStream(): void
    {
        $user = Auth::user();
        $body = json_body();
        $convId = (int)($body['conversation_id'] ?? 0);
        $model = $body['model'] ?? Settings::get('default_model', 'gpt-4o-mini');
        $tools = $body['tools'] ?? ['web_search'];
        $messages = self::buildMessages($convId, $body['message'] ?? null, $body);

        if (!Auth::checkTokenLimit($user)) {
            json_response(['error' => 'Token limit reached. Contact an administrator.'], 429);
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        $lastUserMsg = $body['message'] ?? null;

        try {
            $result = Agent::run(
                $user,
                $messages,
                $model,
                $tools,
                function (string $delta) {
                    self::sse('delta', $delta);
                }
            );
        } catch (RuntimeException $e) {
            self::sse('error', $e->getMessage());
            self::sseDone();
            exit;
        }

        self::persist($convId, $lastUserMsg, $result);
        echo "data: " . json_encode(['done' => true, 'images' => $result['images'], 'usage' => $result['usage']]) . "\n\n";
        self::sseDone();
        exit;
    }

    private static function sse(string $key, mixed $value): void
    {
        if ($key === 'delta') {
            echo "data: " . json_encode(['delta' => $value]) . "\n\n";
        } elseif ($key === 'error') {
            echo "data: " . json_encode(['error' => $value]) . "\n\n";
        }
        flush();
    }

    private static function sseDone(): void
    {
        echo "data: [DONE]\n\n";
        flush();
    }

    private static function persist(int $convId, ?string $userMsg, array $result): void
    {
        if ($convId <= 0) {
            return;
        }
        $db = Database::conn();
        if ($userMsg !== null && $userMsg !== '') {
            $db->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?,?,?)')
               ->execute([$convId, 'user', $userMsg]);
        }
        $db->prepare('INSERT INTO messages (conversation_id, role, content, prompt_tokens, completion_tokens) VALUES (?,?,?,?,?)')
           ->execute([$convId, 'assistant', $result['content'], $result['usage'][0] ?? 0, $result['usage'][1] ?? 0]);
        $db->prepare("UPDATE conversations SET updated_at = datetime('now') WHERE id = ?")->execute([$convId]);
    }
}