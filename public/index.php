<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Services/Settings.php';
require_once __DIR__ . '/../src/Services/Auth.php';
require_once __DIR__ . '/../src/Services/OpenAIClient.php';
require_once __DIR__ . '/../src/Services/Searxng.php';
require_once __DIR__ . '/../src/Services/ComfyUI.php';
require_once __DIR__ . '/../src/Services/McpClient.php';
require_once __DIR__ . '/../src/Services/Agent.php';
require_once __DIR__ . '/../src/Controllers/AuthController.php';
require_once __DIR__ . '/../src/Controllers/ChatController.php';
require_once __DIR__ . '/../src/Controllers/AdminController.php';

Database::migrate();

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

// Static uploads
if (str_starts_with($uri, '/uploads/')) {
    $file = UPLOAD_DIR . '/' . basename($uri);
    if (is_file($file)) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=86400');
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit;
}

// Static assets
if (preg_match('#^/assets/.+#', $uri)) {
    $file = BASE_PATH . '/public' . $uri;
    if (is_file($file)) {
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $mime = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon'][$ext] ?? 'text/plain';
        header('Content-Type: ' . $mime);
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit;
}

// Routes
match (true) {
    $uri === '/login' || $uri === '/login/' => $method === 'POST' ? AuthController::login() : AuthController::showLogin(),
    $uri === '/register' => $method === 'POST' ? AuthController::register() : AuthController::showRegister(),
    $uri === '/logout' => AuthController::logout(),

    $uri === '/' || $uri === '/chat' => requireAuth(fn() => ChatController::index()),

    // API
    $uri === '/api/chat' && $method === 'POST' => requireAuth(fn() => ChatController::apiChat()),
    $uri === '/api/stream' && $method === 'POST' => requireAuth(fn() => ChatController::apiStream()),
    $uri === '/api/conversations' && $method === 'GET' => requireAuth(fn() => ChatController::apiListConversations()),
    $uri === '/api/conversations' && $method === 'POST' => requireAuth(fn() => ChatController::apiCreateConversation()),
    preg_match('#^/api/conversations/(\d+)$#', $uri, $m) && $method === 'GET' => requireAuth(fn() => ChatController::apiGetConversation((int)$m[1])),
    preg_match('#^/api/conversations/(\d+)$#', $uri, $m) && $method === 'DELETE' => requireAuth(fn() => ChatController::apiDeleteConversation((int)$m[1])),
    $uri === '/api/models' => requireAuth(fn() => ChatController::apiModels()),
    $uri === '/api/mcp' && $method === 'GET' => requireAuth(fn() => ChatController::apiMcpServers()),
    $uri === '/api/mcp/tools' && $method === 'GET' => requireAuth(fn() => ChatController::apiMcpTools()),

    // Admin
    preg_match('#^/admin/users/(\d+)/(delete|toggle)$#', $uri, $m) && $method === 'POST' => requireAdmin(fn() => AdminController::userAction((int)$m[1], $m[2])),
    preg_match('#^/admin/users/(\d+)/limit$#', $uri, $m) && $method === 'POST' => requireAdmin(fn() => AdminController::updateLimit((int)$m[1])),
    $uri === '/admin/settings' && $method === 'POST' => requireAdmin(fn() => AdminController::saveSettings()),
    $uri === '/admin/providers' && $method === 'POST' => requireAdmin(fn() => AdminController::saveProvider()),
    preg_match('#^/admin/providers/(\d+)/delete$#', $uri, $m) && $method === 'POST' => requireAdmin(fn() => AdminController::deleteProvider((int)$m[1])),
    $uri === '/admin/mcp' && $method === 'POST' => requireAdmin(fn() => AdminController::saveMcpServer()),
    preg_match('#^/admin/mcp/(\d+)/(delete|toggle)$#', $uri, $m) && $method === 'POST' => requireAdmin(fn() => AdminController::mcpServerAction((int)$m[1], $m[2])),
    preg_match('#^/admin/mcp/(\d+)/test$#', $uri, $m) && $method === 'POST' => requireAdmin(fn() => AdminController::testMcpServer((int)$m[1])),
    $uri === '/admin/upload' && $method === 'POST' => requireAdmin(fn() => AdminController::uploadAsset()),
    $uri === '/admin' || $uri === '/admin/' => requireAdmin(fn() => AdminController::index()),

    default => fallback($uri),
};

function fallback(string $uri): void
{
    http_response_code(404);
    echo '404 Not Found';
}

function requireAuth(callable $fn): void
{
    if (!Auth::user()) {
        if (str_starts_with($_SERVER['REQUEST_URI'], '/api/')) {
            json_response(['error' => 'Unauthorized'], 401);
        }
        header('Location: /login');
        exit;
    }
    $fn();
}

function requireAdmin(callable $fn): void
{
    if (!Auth::isAdmin()) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }
    $fn();
}

function json_response(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_body(): array
{
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($ct, 'application/json')) {
        return json_decode(file_get_contents('php://input'), true) ?: [];
    }
    return $_POST;
}

function view(string $name, array $data = []): void
{
    extract($data, EXTR_SKIP);
    $appName = Settings::get('app_name', 'OpenForge');
    require BASE_PATH . "/src/Views/{$name}.php";
}