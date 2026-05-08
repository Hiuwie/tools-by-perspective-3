<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function jsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function normalizeSummaryLength(string $value): string
{
    return in_array($value, ['short', 'medium', 'long'], true) ? $value : 'medium';
}

function clampAiInput(string $text, int $maxChars = 12000): array
{
    $clean = trim($text);
    if ($clean === '') {
        return ['text' => '', 'warning' => ''];
    }

    if (mb_strlen($clean) <= $maxChars) {
        return ['text' => $clean, 'warning' => ''];
    }

    return [
        'text' => mb_substr($clean, 0, $maxChars),
        'warning' => 'Input was trimmed to the first ' . number_format($maxChars) . ' characters to keep the request fast.',
    ];
}

function languageLabel(string $code): string
{
    $map = [
        'en' => 'English',
        'af' => 'Afrikaans',
        'de' => 'German',
        'fr' => 'French',
        'es' => 'Spanish',
        'pt' => 'Portuguese',
        'it' => 'Italian',
        'ru' => 'Russian',
        'ja' => 'Japanese',
        'zh' => 'Chinese (Simplified)',
        'ar' => 'Arabic',
    ];

    return $map[$code] ?? $code;
}

function openAiRequest(string $task, string $text, string $summaryLength, string $srcLang, string $tgtLang): array
{
    $apiKey = getenv('OPENAI_API_KEY') ?: '';
    if ($apiKey === '') {
        return ['error' => 'OPENAI_API_KEY is not configured on the server.'];
    }

    $baseUrl = rtrim(getenv('OPENAI_BASE_URL') ?: 'https://api.openai.com/v1', '/');
    $model = getenv('OPENAI_AI_TOOLS_MODEL') ?: (getenv('OPENAI_MODEL') ?: 'gpt-4.1-mini');
    $normalized = clampAiInput($text);

    $summaryInstructions = [
        'short' => 'Write a short plain-text summary in 3 to 5 sentences.',
        'medium' => 'Write a concise plain-text summary in 1 to 2 short paragraphs.',
        'long' => 'Write a fuller plain-text summary in 2 to 4 short paragraphs with the key points.',
    ];

    if ($task === 'translate') {
        $systemPrompt = implode("\n", [
            'You translate extracted PDF text.',
            'Translate faithfully from ' . languageLabel($srcLang) . ' to ' . languageLabel($tgtLang) . '.',
            'Preserve paragraph breaks, headings, and simple list structure where possible.',
            'Return only the translated text with no introduction or commentary.',
        ]);
    } else {
        $length = normalizeSummaryLength($summaryLength);
        $systemPrompt = implode("\n", [
            'You summarize extracted PDF text.',
            $summaryInstructions[$length],
            'Ignore repeated headers, footers, and page number noise when possible.',
            'Return only the summary text with no introduction or commentary.',
        ]);
    }

    $payload = [
        'model' => $model,
        'store' => false,
        'temperature' => 0.2,
        'max_tokens' => $task === 'translate' ? 2200 : 700,
        'messages' => [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $normalized['text']],
        ],
    ];

    $ch = curl_init($baseUrl . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => 90,
    ]);

    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch) ?: 'OpenAI request failed.';
        curl_close($ch);
        return ['error' => $error];
    }

    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = json_decode($raw, true);
    if ($status < 200 || $status >= 300) {
        $message = is_array($data) ? (string)($data['error']['message'] ?? 'OpenAI request failed.') : 'OpenAI request failed.';
        return ['error' => $message];
    }

    $output = trim((string)($data['choices'][0]['message']['content'] ?? ''));
    if ($output === '') {
        return ['error' => 'AI returned an empty response.'];
    }

    return [
        'output' => $output,
        'model' => $model,
        'warning' => (string)$normalized['warning'],
    ];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    jsonResponse(405, ['error' => 'Method not allowed']);
}

$body = readJsonBody();
$task = trim((string)($body['task'] ?? ''));
$text = trim((string)($body['text'] ?? ''));
$summaryLength = trim((string)($body['length'] ?? 'medium'));
$srcLang = trim((string)($body['srcLang'] ?? ''));
$tgtLang = trim((string)($body['tgtLang'] ?? ''));

if (!in_array($task, ['summary', 'translate'], true)) {
    jsonResponse(400, ['error' => 'task must be "summary" or "translate".']);
}

if ($text === '') {
    jsonResponse(400, ['error' => 'text is required.']);
}

if ($task === 'translate' && ($srcLang === '' || $tgtLang === '')) {
    jsonResponse(400, ['error' => 'srcLang and tgtLang are required for translation.']);
}

$result = openAiRequest($task, $text, $summaryLength, $srcLang, $tgtLang);
if (isset($result['error'])) {
    jsonResponse(502, ['error' => (string)$result['error']]);
}

jsonResponse(200, $result);
