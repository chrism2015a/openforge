<?php
declare(strict_types=1);

class AdminController
{
    public static function index(): void
    {
        $db = Database::conn();
        view('admin', [
            'users' => $db->query('SELECT * FROM users ORDER BY id')->fetchAll(),
            'providers' => $db->query('SELECT * FROM providers ORDER BY id')->fetchAll(),
            'usage' => $db->query('SELECT u.username, SUM(t.prompt_tokens + t.completion_tokens) AS total, t.model FROM token_usage t JOIN users u ON u.id = t.user_id GROUP BY t.user_id, t.model ORDER BY total DESC LIMIT 50')->fetchAll(),
        ]);
    }

    public static function userAction(int $id, string $action): void
    {
        $db = Database::conn();
        if ($action === 'toggle') {
            $db->prepare('UPDATE users SET active = 1 - active WHERE id != 1')->execute([$id]);
        } elseif ($action === 'delete') {
            $db->prepare('DELETE FROM users WHERE id != 1')->execute([$id]);
        }
        header('Location: /admin');
        exit;
    }

    public static function updateLimit(int $id): void
    {
        $limit = max(0, (int)($_POST['token_limit'] ?? 0));
        Database::conn()->prepare('UPDATE users SET token_limit = ? WHERE id = ?')->execute([$limit, $id]);
        header('Location: /admin');
        exit;
    }

    public static function saveSettings(): void
    {
        $keys = ['app_name', 'default_model', 'openai_base_url', 'openai_api_key', 'searxng_url', 'comfyui_url', 'comfyui_checkpoint', 'system_prompt', 'custom_css'];
        foreach ($keys as $key) {
            if (isset($_POST[$key])) {
                Settings::set($key, trim((string)$_POST[$key]));
            }
        }
        header('Location: /admin#settings');
        exit;
    }

    public static function saveProvider(): void
    {
        $body = json_body();
        $db = Database::conn();
        $name = trim($body['name'] ?? '');
        $baseUrl = trim($body['base_url'] ?? '');
        $type = $body['type'] ?? 'openai';
        if ($name === '' || $baseUrl === '') {
            json_response(['error' => 'Name and base URL required'], 400);
        }
        if (!empty($body['id'])) {
            $db->prepare('UPDATE providers SET name=?, type=?, base_url=?, api_key=?, models=?, active=1 WHERE id=? AND (user_id IS NULL OR user_id=?)')
               ->execute([$name, $type, $baseUrl, $body['api_key'] ?? '', $body['models'] ?? '', (int)$body['id'], Auth::user()['id']]);
        } else {
            $db->prepare('INSERT INTO providers (name, type, base_url, api_key, models, user_id) VALUES (?,?,?,?,?,?)')
               ->execute([$name, $type, $baseUrl, $body['api_key'] ?? '', $body['models'] ?? '', Auth::user()['id']]);
        }
        json_response(['ok' => true]);
    }

    public static function deleteProvider(int $id): void
    {
        Database::conn()->prepare('DELETE FROM providers WHERE id = ? AND (user_id IS NULL OR user_id = ?)')
                      ->execute([$id, Auth::user()['id']]);
        header('Location: /admin');
        exit;
    }

    /** Upload logo, thinking icon, favicon or background. */
    public static function uploadAsset(): void
    {
        $field = $_FILES['asset'] ?? null;
        $kind = preg_replace('/[^a-z_]/', '', $_POST['kind'] ?? 'logo');
        $allowed = ['logo', 'thinking_icon', 'favicon', 'background'];
        if (!$field || !in_array($kind, $allowed, true) || $field['error'] !== UPLOAD_ERR_OK) {
            json_response(['error' => 'Upload failed'], 400);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($field['tmp_name']);
        $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico'];
        if (!isset($extMap[$mime]) || $field['size'] > 5 * 1024 * 1024) {
            json_response(['error' => 'Invalid file type or too large (max 5MB, images only)'], 400);
        }
        $ext = $extMap[$mime];
        $filename = "{$kind}.{$ext}";
        if (move_uploaded_file($field['tmp_name'], UPLOAD_DIR . '/' . $filename)) {
            Settings::set($kind, "/uploads/{$filename}");
            json_response(['ok' => true, 'path' => "/uploads/{$filename}"]);
        }
        json_response(['error' => 'Could not save file'], 500);
    }
}