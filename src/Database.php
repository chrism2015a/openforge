<?php
declare(strict_types=1);

class Database
{
    private static ?PDO $pdo = null;

    public static function conn(): PDO
    {
        if (self::$pdo === null) {
            if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                http_response_code(500);
                header('Content-Type: text/plain');
                exit("OpenForge requires the PHP SQLite PDO driver.\n\nInstall it, then restart the server:\n  Debian/Ubuntu: apt install php-sqlite3\n  RHEL/AlmaLinux/Rocky: dnf install php-pdo\n  Then check: php -m | grep -i sqlite\n");
            }
            $path = DATA_DIR . '/app.db';
            $isNew = !file_exists($path);
            self::$pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA journal_mode=WAL');
            self::$pdo->exec('PRAGMA foreign_keys=ON');
            self::migrate($isNew);
        }
        return self::$pdo;
    }

    public static function migrate(bool $runCreate = true): void
    {
        $db = self::conn();
        if ($runCreate) {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'user',
    token_limit INTEGER NOT NULL DEFAULT 100000,
    token_used INTEGER NOT NULL DEFAULT 0,
    api_key TEXT UNIQUE,
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT
);

CREATE TABLE IF NOT EXISTS providers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    type TEXT NOT NULL DEFAULT 'openai',
    base_url TEXT NOT NULL,
    api_key TEXT,
    models TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS conversations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    title TEXT NOT NULL DEFAULT 'New Chat',
    model TEXT,
    system_prompt TEXT,
    tools TEXT NOT NULL DEFAULT '[]',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    role TEXT NOT NULL,
    content TEXT NOT NULL DEFAULT '',
    tool_calls TEXT,
    tool_name TEXT,
    prompt_tokens INTEGER NOT NULL DEFAULT 0,
    completion_tokens INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_messages_conv ON messages(conversation_id);
CREATE INDEX IF NOT EXISTS idx_conversations_user ON conversations(user_id);

CREATE TABLE IF NOT EXISTS token_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    model TEXT,
    prompt_tokens INTEGER NOT NULL DEFAULT 0,
    completion_tokens INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS mcp_servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    base_url TEXT NOT NULL,
    api_key TEXT,
    active INTEGER NOT NULL DEFAULT 1,
    enabled INTEGER NOT NULL DEFAULT 1,
    last_status TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_mcp_servers_user ON mcp_servers(user_id);
SQL
        );
        }
        // Additive migrations for pre-existing databases
        $providerCols = $db->query('PRAGMA table_info(providers)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('user_id', $providerCols, true)) {
            $db->exec('ALTER TABLE providers ADD COLUMN user_id INTEGER REFERENCES users(id) ON DELETE CASCADE');
        }
        self::seed($db);
    }

    private static function seed(PDO $db): void
    {
        $count = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count === 0) {
            $stmt = $db->prepare('INSERT INTO users (username, password_hash, role, token_limit) VALUES (?,?,?,?)');
            $stmt->execute(['admin', password_hash('admin', PASSWORD_DEFAULT), 'admin', 0]);
        }
        $defaults = [
            'app_name' => 'OpenForge',
            'default_model' => 'gpt-4o-mini',
            'thinking_icon' => '',
            'system_prompt' => 'You are a helpful assistant.',
        ];
        $stmt = $db->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?,?)');
        foreach ($defaults as $k => $v) {
            $stmt->execute([$k, $v]);
        }
    }
}