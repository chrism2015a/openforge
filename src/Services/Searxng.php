<?php
declare(strict_types=1);

class Searxng
{
    /**
     * Search via SearXNG JSON API.
     * @return array list of ['title','url','content','engine']
     */
    public static function search(string $query, int $limit = 8): array
    {
        $baseUrl = rtrim(Settings::get('searxng_url', ''), '/');
        if ($baseUrl === '') {
            return [['title' => 'Error', 'url' => '', 'content' => 'SearXNG URL is not configured. Ask an admin to set it in Settings.']];
        }
        $ch = curl_init($baseUrl . '/search?format=json&q=' . urlencode($query));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($response === false) {
            return [['title' => 'Error', 'url' => '', 'content' => 'SearXNG request failed.']];
        }
        if ($status === 403) {
            return [['title' => 'Error', 'url' => '', 'content' => 'SearXNG rejected the request. Ensure "formats: json" is enabled in settings.yml.']];
        }
        $json = json_decode((string)$response, true);
        if (!is_array($json) || !isset($json['results'])) {
            return [['title' => 'Error', 'url' => '', 'content' => 'Unexpected SearXNG response.']];
        }
        $out = [];
        foreach (array_slice($json['results'], 0, $limit) as $r) {
            $out[] = [
                'title' => $r['title'] ?? '',
                'url' => $r['url'] ?? '',
                'content' => $r['content'] ?? '',
                'engine' => implode(',', (array)($r['engines'] ?? [])),
            ];
        }
        return $out;
    }

    /** Fetch readable text from a URL (for tool follow-up). */
    public static function fetchPage(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OpenForgeBot/1.0)',
        ]);
        $html = curl_exec($ch);
        if ($html === false) {
            return '';
        }
        $text = preg_replace('/<script.*?<\/script>/is', '', (string)$html);
        $text = preg_replace('/<style.*?<\/style>/is', '', $text);
        $text = strip_tags((string)$text);
        $text = preg_replace('/\s+/', ' ', (string)$text);
        return of_substr(trim((string)$text), 0, 8000);
    }
}