<?php

namespace App\Services\Ai;

use App\Core\AppLogger;

class GeminiProvider
{
    private ?array $lastError = null;

    public function getLastError(): ?array
    {
        return $this->lastError;
    }

    public function generateText(string $systemPrompt, string $userPrompt): ?string
    {
        $this->lastError = null;
        $providers = \Config::AI_PROVIDERS ?? [];
        $gemini = is_array($providers['gemini'] ?? null) ? $providers['gemini'] : [];
        $apiKey = trim((string) ($gemini['api_key'] ?? ''));
        $apiUrl = trim((string) ($gemini['api_url'] ?? ''));

        if ($apiKey === '' || $apiUrl === '') {
            $this->lastError = [
                'code' => 'provider_prerequisites_missing',
                'http_code' => null,
            ];
            AppLogger::warning('Gemini unavailable due to local prerequisites', [
                'has_api_key' => $apiKey !== '',
                'has_api_url' => $apiUrl !== '',
                'has_curl' => function_exists('curl_init'),
                'allow_url_fopen' => (bool) ini_get('allow_url_fopen'),
            ]);
            return null;
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $systemPrompt . "\n\n" . $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'topP' => 0.8,
                'maxOutputTokens' => 500,
            ],
        ];

        $url = $apiUrl . (strpos($apiUrl, '?') !== false ? '&' : '?') . 'key=' . urlencode($apiKey);
        $parsedUrl = parse_url($apiUrl);
        AppLogger::debug('Gemini request start', [
            'api_host' => (string) ($parsedUrl['host'] ?? ''),
            'api_path' => (string) ($parsedUrl['path'] ?? ''),
            'system_prompt_length' => strlen($systemPrompt),
            'user_prompt_length' => strlen($userPrompt),
            'payload_bytes' => strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE)),
            'http_client' => function_exists('curl_init') ? 'curl' : ((bool) ini_get('allow_url_fopen') ? 'stream' : 'none'),
        ]);

        $raw = null;
        $httpCode = 0;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                $this->lastError = [
                    'code' => 'curl_init_failed',
                    'http_code' => null,
                ];
                AppLogger::error('Gemini curl_init failed');
                return null;
            }

            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

            $raw = curl_exec($ch);

            if (!is_string($raw) || $raw === '') {
                $curlError = curl_error($ch);
                $curlErrno = curl_errno($ch);
                @curl_close($ch);

                $this->lastError = [
                    'code' => 'request_failed_before_response',
                    'http_code' => null,
                ];
                AppLogger::error('Gemini request failed before response', [
                    'curl_errno' => $curlErrno,
                    'curl_error' => $curlError,
                ]);
                return null;
            }

            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
        } else {
            if (!(bool) ini_get('allow_url_fopen')) {
                $this->lastError = [
                    'code' => 'no_http_client_available',
                    'http_code' => null,
                ];
                AppLogger::warning('Gemini unavailable (no curl, allow_url_fopen disabled).');
                return null;
            }

            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\n",
                    'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'timeout' => 12,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);

            $errorDetail = null;
            set_error_handler(static function (int $severity, string $message) use (&$errorDetail): bool {
                $errorDetail = $message;
                return true;
            });
            try {
                $raw = file_get_contents($url, false, $context);
            } finally {
                restore_error_handler();
            }
            if (!is_string($raw) || $raw === '') {
                $this->lastError = [
                    'code' => 'request_failed_before_response',
                    'http_code' => null,
                ];
                AppLogger::error('Gemini request failed before response (stream).', [
                    'error' => $errorDetail,
                    'api_url' => $apiUrl,
                ]);
                return null;
            }

            $headers = $http_response_header ?? [];
            if (is_array($headers) && isset($headers[0]) && preg_match('/HTTP\\/[0-9.]+\\s+(\\d{3})/', (string) $headers[0], $m)) {
                $httpCode = (int) $m[1];
            }
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $this->lastError = [
                'code' => 'http_non_2xx',
                'http_code' => $httpCode,
            ];
            AppLogger::error('Gemini API returned non-2xx', [
                'http_code' => $httpCode,
                'response_snippet' => substr($raw, 0, 1000),
                'api_url' => $apiUrl,
            ]);
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->lastError = [
                'code' => 'invalid_json_response',
                'http_code' => $httpCode,
            ];
            AppLogger::error('Gemini response is not valid JSON', [
                'response_snippet' => substr($raw, 0, 1000),
            ]);
            return null;
        }

        $candidate = $decoded['candidates'][0] ?? null;
        $parts = null;
        if (is_array($candidate) && is_array($candidate['content'] ?? null)) {
            $parts = $candidate['content']['parts'] ?? null;
        }

        $text = '';
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $chunk = (string) ($part['text'] ?? '');
                if ($chunk === '') {
                    continue;
                }
                $text .= ($text === '' ? '' : "\n") . $chunk;
            }
        } else {
            $text = (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
        }
        $text = trim($text);
        if ($text === '') {
            $this->lastError = [
                'code' => 'empty_text_response',
                'http_code' => $httpCode,
            ];
            AppLogger::warning('Gemini returned empty text', [
                'response_snippet' => substr($raw, 0, 1000),
            ]);
            return null;
        }

        AppLogger::info('Gemini response generated', [
            'http_code' => $httpCode,
            'text_length' => strlen($text),
        ]);

        return $text;
    }
}
