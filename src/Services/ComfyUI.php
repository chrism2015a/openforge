<?php
declare(strict_types=1);

class ComfyUI
{
    /**
     * Queue a workflow on ComfyUI and wait for the result.
     * @param array $workflow ComfyUI API-format prompt JSON
     * @return array ['images' => [urls...], 'error' => string|null]
     */
    public static function runWorkflow(array $workflow, int $timeoutSeconds = 600): array
    {
        $baseUrl = rtrim(Settings::get('comfyui_url', ''), '/');
        if ($baseUrl === '') {
            return ['images' => [], 'error' => 'ComfyUI URL is not configured. Ask an admin to set it in Settings.'];
        }
        $ch = curl_init($baseUrl . '/prompt');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['prompt' => $workflow]),
        ]);
        $response = curl_exec($ch);

        $json = json_decode((string)$response, true);
        if (!is_array($json) || empty($json['prompt_id'])) {
            return ['images' => [], 'error' => 'ComfyUI queue failed: ' . self::formatQueueError($json, (string)$response)];
        }
        $promptId = $json['prompt_id'];

        // Poll history until done or timeout
        $deadline = time() + $timeoutSeconds;
        while (time() < $deadline) {
            sleep(2);
            $ch = curl_init($baseUrl . "/history/$promptId");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
            $resp = curl_exec($ch);
            $history = json_decode((string)$resp, true);
            if (!is_array($history) || !isset($history[$promptId])) {
                continue;
            }
            $entry = $history[$promptId];
            if (!empty($entry['status']['status_str']) && $entry['status']['status_str'] === 'error') {
                return ['images' => [], 'error' => 'ComfyUI execution failed: ' . self::formatExecutionError($entry)];
            }
            $images = self::extractOutputs($entry, $baseUrl);
            if ($images) {
                return ['images' => $images, 'error' => null];
            }
        }
        return ['images' => [], 'error' => 'ComfyUI timed out'];
    }

    /** ComfyUI validation errors arrive as {error: {type, message, details: [node, field, value, ...]}}. */
    private static function formatQueueError($json, string $rawResponse): string
    {
        if (is_array($json) && isset($json['error'])) {
            $err = $json['error'];
            if (is_array($err) && isset($err['message'])) {
                $msg = $err['message'];
                if (!empty($err['details']) && is_array($err['details'])) {
                    $node = $err['details'][0] ?? '?';
                    $field = $err['details'][1] ?? null;
                    $msg .= " (node $node" . ($field !== null ? ", input '$field'" : '') . ")";
                }
                return $msg;
            }
            return json_encode($err);
        }
        $snippet = trim(substr($rawResponse, 0, 300));
        return $snippet !== '' ? $snippet : 'no prompt_id in response';
    }

    /** Execution errors live in history entry status.messages: [[kind, payload], ...]. */
    private static function formatExecutionError(array $entry): string
    {
        foreach ($entry['status']['messages'] ?? [] as $msg) {
            if (($msg[0] ?? '') !== 'execution_error' || !is_array($msg[1] ?? null)) {
                continue;
            }
            $payload = $msg[1];
            $parts = array_filter([
                $payload['node_type'] ?? null,
                isset($payload['node_id']) ? "node {$payload['node_id']}" : null,
                $payload['exception_message'] ?? $payload['exception_type'] ?? null,
            ]);
            if ($parts) {
                return implode(': ', $parts);
            }
        }
        return json_encode($entry['status'] ?? 'unknown error');
    }

    private static function extractOutputs(array $entry, string $baseUrl): array
    {
        $urls = [];
        foreach ($entry['outputs'] ?? [] as $nodeOut) {
            foreach (['images', 'gifs', 'videos', 'animated'] as $key) {
                foreach ($nodeOut[$key] ?? [] as $item) {
                    $urls[] = sprintf(
                        '%s/view?filename=%s&subfolder=%s&type=%s',
                        $baseUrl,
                        urlencode($item['filename'] ?? ''),
                        urlencode($item['subfolder'] ?? ''),
                        urlencode($item['type'] ?? 'output')
                    );
                }
            }
        }
        return $urls;
    }

    /** Download a ComfyUI output file locally so the frontend can display it. */
    public static function mirrorLocal(string $url): ?string
    {
        $ch = curl_init($url);
        $filename = 'comfy_' . bin2hex(random_bytes(6)) . '_' . basename(parse_url($url, PHP_URL_PATH) ?? 'file');
        $path = UPLOAD_DIR . '/' . $filename;
        $fp = fopen($path, 'wb');
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 120,
        ]);
        $ok = curl_exec($ch);
        fclose($fp);
        if (!$ok) {
            @unlink($path);
            return null;
        }
        return '/uploads/' . $filename;
    }

    /**
     * Placeholders recognised inside a saved workflow JSON:
     * {{prompt}}, {{negative}}, {{width}}, {{height}}, {{steps}}, {{seed}}
     */
    private const PLACEHOLDERS = [
        '{{prompt}}' => null,
        '{{negative}}' => 'blurry, low quality, watermark',
        '{{width}}' => 1024,
        '{{height}}' => 1024,
        '{{steps}}' => 25,
        '{{seed}}' => null,
    ];

    /** Load the admin-configured workflow template as a raw string, or null. */
    public static function configuredWorkflow(): ?string
    {
        $raw = trim(Settings::get('comfyui_workflow', ''));
        if ($raw === '') {
            return null;
        }
        // Tolerate a plain-text paste: strip markdown code fences
        $stripped = trim(preg_replace('/^```[a-zA-Z]*\s*|\s*```$/m', '', $raw));
        foreach ([$stripped, $raw] as $candidate) {
            if (self::isValidWorkflowTemplate($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Validate a workflow template. Placeholders like "width": {{width}} are
     * invalid JSON until filled, so validate a copy with substituted values:
     * text placeholders sit inside string contexts and become plain words,
     * numeric placeholders become real numbers.
     */
    private static function isValidWorkflowTemplate(string $json): bool
    {
        $substituted = strtr($json, [
            '{{prompt}}' => 'placeholder',
            '{{negative}}' => self::PLACEHOLDERS['{{negative}}'],
        ]);
        $substituted = strtr($substituted, [
            '{{width}}' => self::PLACEHOLDERS['{{width}}'],
            '{{height}}' => self::PLACEHOLDERS['{{height}}'],
            '{{steps}}' => self::PLACEHOLDERS['{{steps}}'],
            '{{seed}}' => 42,
        ]);
        return (bool)json_decode($substituted, true);
    }

    /**
     * Fill placeholders in the configured workflow and queue it.
     * @param array $args prompt, negative_prompt, width, height, steps, seed
     */
    public static function runConfiguredWorkflow(array $args = []): array
    {
        $template = self::configuredWorkflow();
        if ($template === null) {
            return ['images' => [], 'error' => 'No ComfyUI workflow is configured. Ask an admin to paste one in Settings.'];
        }
        $filled = self::fillWorkflow($template, $args);
        $workflow = json_decode($filled, true);
        if (!is_array($workflow) || !$workflow) {
            return ['images' => [], 'error' => 'Configured workflow is not valid JSON after filling placeholders.'];
        }
        return self::runWorkflow($workflow);
    }

    /**
     * Replace {{placeholder}} tokens in a workflow template string.
     * Numeric placeholders become real JSON numbers; text placeholders are
     * escaped so the result stays valid JSON inside the template's quotes.
     */
    public static function fillWorkflow(string $template, array $args): string
    {
        $negative = trim((string)($args['negative_prompt'] ?? ''));
        $values = [
            '{{prompt}}' => addslashes((string)($args['prompt'] ?? '')),
            '{{negative}}' => addslashes($negative !== '' ? $negative : (string)self::PLACEHOLDERS['{{negative}}']),
            '{{width}}' => (string)(int)($args['width'] ?? self::PLACEHOLDERS['{{width}}']),
            '{{height}}' => (string)(int)($args['height'] ?? self::PLACEHOLDERS['{{height}}']),
            '{{steps}}' => (string)(int)($args['steps'] ?? self::PLACEHOLDERS['{{steps}}']),
            '{{seed}}' => (string)(int)($args['seed'] ?? random_int(1, PHP_INT_MAX)),
        ];
        return str_replace(array_keys($values), array_values($values), $template);
    }
}