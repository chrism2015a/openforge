<?php
declare(strict_types=1);

class Auth
{
    public static function attempt(string $username, string $password): bool
    {
        $stmt = Database::conn()->prepare('SELECT * FROM users WHERE username = ? AND active = 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            return true;
        }
        return false;
    }

    public static function logout(): void
    {
        session_destroy();
    }

    public static function user(): ?array
    {
        if (!isset($_SESSION['user_id'])) {
            return null;
        }
        $stmt = Database::conn()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        return $user ?: null;
    }

    public static function isAdmin(): bool
    {
        $user = self::user();
        return $user !== null && $user['role'] === 'admin';
    }

    public static function register(string $username, string $password, string $email = ''): array
    {
        $username = trim($username);
        if (!preg_match('/^[a-zA-Z0-9_-]{3,32}$/', $username)) {
            return ['ok' => false, 'error' => 'Username must be 3-32 chars (letters, numbers, _ -)'];
        }
        if (strlen($password) < 6) {
            return ['ok' => false, 'error' => 'Password must be at least 6 characters'];
        }
        $db = Database::conn();
        // Role is never taken from user input: the very first account bootstraps
        // as admin, everyone else is a plain user.
        $role = ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) ? 'admin' : 'user';
        $tokenLimit = (int)Settings::get('default_token_limit', '100000');
        try {
            $stmt = $db->prepare('INSERT INTO users (username, email, password_hash, role, token_limit, api_key) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$username, $email ?: null, password_hash($password, PASSWORD_DEFAULT), $role, $tokenLimit, bin2hex(random_bytes(16))]);
            return ['ok' => true];
        } catch (PDOException $e) {
            error_log('REGISTER PDO ERROR: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Username already exists'];
        }
    }

    public static function checkTokenLimit(array $user, int $needed = 1): bool
    {
        $limit = (int)$user['token_limit'];
        if ($limit === 0) {
            return true; // unlimited
        }
        return ((int)$user['token_used'] + $needed) <= $limit;
    }

    public static function recordUsage(int $userId, string $model, int $promptTokens, int $completionTokens): void
    {
        $db = Database::conn();
        $total = $promptTokens + $completionTokens;
        $db->prepare('UPDATE users SET token_used = token_used + ? WHERE id = ?')->execute([$total, $userId]);
        $db->prepare('INSERT INTO token_usage (user_id, model, prompt_tokens, completion_tokens) VALUES (?,?,?,?)')
           ->execute([$userId, $model, $promptTokens, $completionTokens]);
    }
}