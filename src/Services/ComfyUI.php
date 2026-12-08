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
            $err = is_array($json) ? json_encode($json['error'] ?? $json) : substr((string)$response, 0, 300);
            return ['images' => [], 'error' => "ComfyUI queue failed: $err"];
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
                return ['images' => [], 'error' => 'ComfyUI execution error'];
            }
            $images = self::extractOutputs($entry, $baseUrl);
            if ($images) {
                return ['images' => $images, 'error' => null];
            }
        }
        return ['images' => [], 'error' => 'ComfyUI timed out'];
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

    /** Build a text-to-image workflow (works with default SDXL/SD1.5 setups). */
    public static function textToImageWorkflow(string $prompt, string $negative = '', int $width = 1024, int $height = 1024, int $steps = 25): array
    {
        return [
            '3' => ['class_type' => 'KSampler', 'inputs' => [
                'seed' => random_int(1, PHP_INT_MAX), 'steps' => $steps, 'cfg' => 7.0,
                'sampler_name' => 'euler', 'scheduler' => 'normal', 'denoise' => 1.0,
                'model' => ['4', 0], 'positive' => ['6', 0], 'negative' => ['7', 0], 'latent_image' => ['5', 0],
            ]],
            '4' => ['class_type' => 'CheckpointLoaderSimple', 'inputs' => [
                'ckpt_name' => Settings::get('comfyui_checkpoint', 'sd_xl_base_1.0.safetensors'),
            ]],
            '5' => ['class_type' => 'EmptyLatentImage', 'inputs' => ['width' => $width, 'height' => $height, 'batch_size' => 1]],
            '6' => ['class_type' => 'CLIPTextEncode', 'inputs' => ['text' => $prompt, 'clip' => ['4', 1]]],
            '7' => ['class_type' => 'CLIPTextEncode', 'inputs' => ['text' => $negative ?: 'blurry, low quality, watermark', 'clip' => ['4', 1]]],
            '8' => ['class_type' => 'VAEDecode', 'inputs' => ['samples' => ['3', 0], 'vae' => ['4', 2]]],
            '9' => ['class_type' => 'SaveImage', 'inputs' => ['filename_prefix' => 'openforge', 'images' => ['8', 0]]],
        ];
    }
}