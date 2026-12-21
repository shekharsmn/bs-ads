<?php

namespace App\Services\AdLibraryAudit;

use App\Services\AdLibraryAudit\Concerns\ParsesProviderResponses;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GeminiAuditProvider implements AdLibraryAuditAiProvider, UrlContextAuditProvider
{
    use ParsesProviderResponses;

    public function generateJson(string $model, string $system, string $prompt, array $schema, array $media = []): AiResponse
    {
        $parts = [['text' => $prompt]];
        foreach ($media as $item) {
            $parts[] = ['inlineData' => ['mimeType' => $item['mime'], 'data' => base64_encode($item['data'])]];
        }

        return $this->generate($model, $system, $parts, $schema);
    }

    public function generateJsonFromUrl(string $model, string $system, string $prompt, string $url, array $schema): AiResponse
    {
        return $this->generate(
            $model,
            $system,
            [['text' => $prompt."\n\nWebsite URL: ".$url]],
            $schema,
            [['url_context' => new \stdClass]],
        );
    }

    public function generateImageJson(string $model, string $system, string $prompt, array $schema, array $image, int $maxOutputTokens): AiResponse
    {
        return $this->generateImagesJson($model, $system, $prompt, $schema, [$image], $maxOutputTokens);
    }

    public function generateImagesJson(string $model, string $system, string $prompt, array $schema, array $images, int $maxOutputTokens): AiResponse
    {
        $parts = [['text' => $prompt]];
        foreach ($images as $image) $parts[] = ['inlineData' => ['mimeType' => $image['mime'], 'data' => base64_encode($image['data'])]];
        return $this->generate($model, $system, $parts, $schema, [], $maxOutputTokens);
    }

    public function generateVideoJson(string $model, string $system, string $prompt, array $schema, ?array $video, ?string $youtubeUrl, int $maxSeconds, int $maxOutputTokens): AiResponse
    {
        $fileName = null;
        try {
            if ($youtubeUrl !== null) {
                $part = ['fileData' => ['fileUri' => $youtubeUrl], 'videoMetadata' => ['startOffset' => '0s', 'endOffset' => $maxSeconds.'s']];
            } elseif ($video && strlen($video['data']) <= 12_000_000) {
                $part = ['inlineData' => ['mimeType' => $video['mime'], 'data' => base64_encode($video['data'])]];
            } elseif ($video) {
                $base = rtrim(config('ad_library_audit.providers.gemini.base_url'), '/');
                $key = config('ad_library_audit.providers.gemini.api_key');
                $uploadBase = preg_replace('#/v1(?:beta)?$#', '/upload/v1beta', $base);
                $start = Http::withHeaders(['x-goog-api-key' => $key, 'X-Goog-Upload-Protocol' => 'resumable', 'X-Goog-Upload-Command' => 'start', 'X-Goog-Upload-Header-Content-Length' => (string) strlen($video['data']), 'X-Goog-Upload-Header-Content-Type' => $video['mime']])->timeout(20)->post($uploadBase.'/files', ['file' => ['display_name' => 'MCP creative analysis']])->throw();
                $uploadUrl = $start->header('X-Goog-Upload-URL');
                if (! is_string($uploadUrl) || parse_url($uploadUrl, PHP_URL_SCHEME) !== 'https' || parse_url($uploadUrl, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST)) throw new TerminalAiException('Video upload could not be initialized.');
                $uploaded = Http::withHeaders(['X-Goog-Upload-Command' => 'upload, finalize', 'X-Goog-Upload-Offset' => '0'])->timeout(60)->withBody($video['data'], $video['mime'])->post($uploadUrl)->throw()->json('file');
                $fileName = $uploaded['name'] ?? null;
                if (! is_string($fileName) || ! preg_match('#^files/[A-Za-z0-9_-]+$#', $fileName)) throw new TerminalAiException('Video upload returned an invalid file.');
                \Illuminate\Support\Facades\DB::table('mcp_gemini_file_cleanup')->insertOrIgnore(['name' => $fileName, 'created_at' => now()]);
                $file = $uploaded;
                for ($i = 0; $i < 12 && ($file['state'] ?? '') === 'PROCESSING'; $i++) {
                    sleep(2);
                    $file = Http::withHeaders(['x-goog-api-key' => $key])->timeout(10)->get($base.'/'.$fileName)->throw()->json();
                }
                if (($file['state'] ?? '') !== 'ACTIVE' || empty($file['uri'])) throw new TerminalAiException('Video processing did not complete.');
                $part = ['fileData' => ['fileUri' => $file['uri'], 'mimeType' => $video['mime']]];
            } else {
                throw new TerminalAiException('Video source is unavailable.');
            }

            return $this->generate($model, $system, [['text' => $prompt], $part], $schema, [], $maxOutputTokens);
        } finally {
            if ($fileName && preg_match('#^files/[A-Za-z0-9_-]+$#', $fileName)) {
                try {
                    $base = rtrim(config('ad_library_audit.providers.gemini.base_url'), '/');
                    $response = Http::withHeaders(['x-goog-api-key' => config('ad_library_audit.providers.gemini.api_key')])->timeout(10)->retry(2, 250, null, false)->delete($base.'/'.$fileName);
                    if ($response->status() !== 404) $response->throw();
                    \Illuminate\Support\Facades\DB::table('mcp_gemini_file_cleanup')->where('name', $fileName)->delete();
                } catch (\Throwable) {
                    \Illuminate\Support\Facades\Log::warning('MCP Gemini temporary file cleanup unsuccessful. Provider retention applies.');
                }
            }
        }
    }

    private function generate(string $model, string $system, array $parts, array $schema, array $tools = [], ?int $maxOutputTokens = null): AiResponse
    {
        $base = rtrim(config('ad_library_audit.providers.gemini.base_url'), '/');
        $key = rawurlencode((string) config('ad_library_audit.providers.gemini.api_key'));
        $payload = [
            'system_instruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => $this->geminiSchema($schema), 'temperature' => 0.2],
        ];
        if ($tools !== []) {
            $payload['tools'] = $tools;
        }
        if ($maxOutputTokens !== null) $payload['generationConfig']['maxOutputTokens'] = $maxOutputTokens;
        try {
            $response = Http::timeout(180)->post("{$base}/models/{$model}:generateContent?key={$key}", $payload);
        } catch (ConnectionException $e) {
            throw new RetryableAiException('The AI provider could not be reached.', 0, $e);
        }
        $this->assertSuccessful($response);
        $body = $response->json();
        if ($tools !== []) {
            $retrievals = data_get($body, 'candidates.0.urlContextMetadata.urlMetadata', []);
            $retrieved = collect(is_array($retrievals) ? $retrievals : [])->contains(
                fn ($item) => data_get($item, 'urlRetrievalStatus') === 'URL_RETRIEVAL_STATUS_SUCCESS'
            );
            if (! $retrieved) {
                throw new TerminalAiException('The AI provider could not retrieve the website URL.');
            }
        }
        $text = data_get($body, 'candidates.0.content.parts.0.text', '');

        return new AiResponse($this->decodeJson($text), (int) data_get($body, 'usageMetadata.promptTokenCount', 0), (int) data_get($body, 'usageMetadata.candidatesTokenCount', 0) + (int) data_get($body, 'usageMetadata.thoughtsTokenCount', 0), isset($body['modelVersion']) ? (string) $body['modelVersion'] : null);
    }

    private function geminiSchema(array $schema): array
    {
        unset($schema['additionalProperties']);

        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $schema[$key] = $this->geminiSchema($value);
            }
        }

        return $schema;
    }
}
