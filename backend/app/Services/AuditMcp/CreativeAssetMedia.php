<?php

namespace App\Services\AuditMcp;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\User;
use App\Services\AdLibraryAudit\SafePublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Process\Process;
use Throwable;

class CreativeAssetMedia
{
    public const MAX_VIDEO_BYTES = 50_000_000;
    public const MAX_VIDEO_SECONDS = 180;

    public function __construct(private readonly SafePublicUrl $safeUrl) {}

    public function asset(User $user, int $accountId, int $adId, int $mediaIndex): array
    {
        $account = AuditAccountAccess::authorize($user, $accountId);
        $ad = Ad::whereHas('adGroup.campaign', fn ($query) => $query->where('ad_account_id', $accountId))->findOrFail($adId);
        $asset = $ad->creative['media'][$mediaIndex] ?? null;
        abort_unless(is_array($asset), 404, 'The creative asset is unavailable.');

        return [$account, $ad, $asset];
    }

    public function evidence(User $user, array $input): array
    {
        $data = Validator::make($input, ['account_id' => 'required|integer|min:1', 'ad_id' => 'required|integer|min:1', 'media_indexes' => 'required|array|min:1|max:3', 'media_indexes.*' => 'integer|min:0|distinct'])->validate();
        $items = [];
        $content = [];
        foreach ($data['media_indexes'] as $index) {
            [$account, $ad, $asset] = $this->asset($user, (int) $data['account_id'], (int) $data['ad_id'], (int) $index);
            $item = ['media_index' => $index, 'type' => $asset['type'] ?? null, 'status' => 'unavailable'];
            if (($asset['type'] ?? '') === 'video') {
                $video = $this->video($account, $asset);
                if ($video) {
                    $frames = $this->frames($video['data']);
                    foreach ($frames['images'] as $frame) {
                        $content[] = ['type' => 'text', 'text' => "Asset {$index}, video frame at {$frame['seconds']}s"];
                        $content[] = $this->imageBlock($frame['data'], 'image/jpeg');
                    }
                    if ($frames['audio'] !== null) {
                        $content[] = ['type' => 'text', 'text' => "Asset {$index}, audio sample from the first 20 seconds."];
                        $content[] = ['type' => 'audio', 'mimeType' => 'audio/wav', 'data' => base64_encode($frames['audio'])];
                    }
                    $item = array_replace($item, ['status' => $frames['images'] ? 'video_frames' : 'unavailable', 'duration_seconds' => $frames['duration'], 'frame_timestamps_seconds' => array_column($frames['images'], 'seconds'), 'audio_sample' => $frames['audio'] !== null]);
                }
            }
            if ($item['status'] === 'unavailable') {
                $image = $this->download(($asset['type'] ?? '') === 'image' ? ($asset['source_url'] ?? $asset['preview_url'] ?? $asset['url'] ?? '') : ($asset['preview_url'] ?? $asset['url'] ?? ''), true);
                if ($image) {
                    $content[] = ['type' => 'text', 'text' => "Asset {$index}: ".(($asset['type'] ?? '') === 'image' ? 'static creative' : 'video preview thumbnail')];
                    $content[] = $this->imageBlock($image['data'], $image['mime']);
                    $item['status'] = ($asset['type'] ?? '') === 'image' ? 'actual_image' : 'thumbnail_only';
                }
            }
            if ($url = $this->youtubeUrl($asset)) $item['playback_url'] = $url;
            $items[] = $item;
        }
        AuditAccountAccess::authorize($user, (int) $data['account_id']);

        return ['payload' => ['account_id' => (int) $data['account_id'], 'ad_id' => (int) $data['ad_id'], 'assets' => $items, 'media_note' => 'Media reflects current provider availability; use timestamps and status to determine actual coverage.'], 'content' => $content];
    }

    public function youtubeUrl(array $asset): ?string
    {
        if (($asset['type'] ?? '') !== 'youtube_video') return null;
        $url = (string) ($asset['provider_url'] ?? '');
        if (preg_match('#^https://www\.youtube\.com/watch\?v=([A-Za-z0-9_-]{11})$#', $url, $matches)) return 'https://www.youtube.com/watch?v='.$matches[1];

        return null;
    }

    public function video(AdAccount $account, array $asset): ?array
    {
        if (($asset['type'] ?? '') !== 'video') return null;
        $video = $this->download($asset['source_url'] ?? '', false);
        if ($video || $account->platform->value !== 'meta' || ! preg_match('/^[0-9]+$/', (string) ($asset['asset_id'] ?? ''))) return $video;
        // Refresh an expired signed source using the account's own provider credentials.
        try {
            $response = Http::withToken($account->connection->credentials['access_token'])->connectTimeout(5)->timeout(12)->get('https://graph.facebook.com/v24.0/'.$asset['asset_id'], ['fields' => 'source'])->throw();
            return $this->download((string) $response->json('source'), false);
        } catch (Throwable) {
            return null;
        }
    }

    public function download(string $url, bool $image): ?array
    {
        $limit = $image ? 2_000_000 : self::MAX_VIDEO_BYTES;
        try {
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! preg_match('/(^|\.)(fbcdn\.net|fbsbx\.com|facebook\.com|googleusercontent\.com|gstatic\.com|ytimg\.com)$/', $host)) return null;
                if (parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_PASS)) return null;
                $this->safeUrl->assert($url);
                $response = Http::withOptions(['allow_redirects' => false, 'progress' => function ($total, $downloaded) use ($limit) {
                    if ($total > $limit || $downloaded > $limit) throw new \RuntimeException('Media limit exceeded.');
                }])->connectTimeout(5)->timeout(25)->get($url);
                if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                    $url = (string) $response->header('Location');
                    continue;
                }
                if (! $response->successful() || strlen($response->body()) > $limit) return null;
                $bytes = $response->body();
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                if ($image && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && @getimagesizefromstring($bytes)) return ['mime' => $mime, 'data' => $bytes];
                if (! $image && in_array($mime, ['video/mp4', 'video/webm', 'video/quicktime'], true)) return ['mime' => $mime, 'data' => $bytes];

                return null;
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    public function duration(string $bytes): ?float
    {
        $file = tempnam(sys_get_temp_dir(), 'audit-video-');
        try {
            file_put_contents($file, $bytes);
            return $this->probe($file);
        } finally {
            @unlink($file);
        }
    }

    private function probe(string $file): ?float
    {
        $process = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $file]);
        $process->setTimeout(10);
        try {
            $process->run();
            $duration = trim($process->getOutput());
            return $process->isSuccessful() && is_numeric($duration) && (float) $duration > 0 ? (float) $duration : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function frames(string $bytes): array
    {
        $file = tempnam(sys_get_temp_dir(), 'audit-video-');
        $output = tempnam(sys_get_temp_dir(), 'audit-frame-');
        $images = [];
        $audio = null;
        try {
            file_put_contents($file, $bytes);
            $duration = $this->probe($file);
            if ($duration === null || $duration > self::MAX_VIDEO_SECONDS) return ['images' => [], 'duration' => $duration, 'audio' => null];
            foreach ([0, 0.1, 0.25, 0.5, 0.75, 0.95] as $fraction) {
                $timestamp = round($duration * $fraction, 2);
                $process = new Process(['ffmpeg', '-v', 'error', '-y', '-ss', (string) $timestamp, '-i', $file, '-frames:v', '1', '-vf', 'scale=960:-2', '-f', 'mjpeg', $output]);
                $process->setTimeout(8);
                $process->run();
                clearstatcache(true, $output);
                if ($process->isSuccessful() && filesize($output) > 0 && filesize($output) < 500000) $images[] = ['seconds' => $timestamp, 'data' => file_get_contents($output)];
            }
            $process = new Process(['ffmpeg', '-v', 'error', '-y', '-i', $file, '-t', '20', '-vn', '-ac', '1', '-ar', '16000', '-f', 'wav', $output]);
            $process->setTimeout(10);
            $process->run();
            clearstatcache(true, $output);
            if ($process->isSuccessful() && filesize($output) > 44 && filesize($output) < 700000) $audio = file_get_contents($output);
            return ['images' => $images, 'duration' => $duration, 'audio' => $audio];
        } catch (Throwable) {
            return ['images' => $images, 'duration' => $duration ?? null, 'audio' => null];
        } finally {
            @unlink($file);
            @unlink($output);
        }
    }

    private function imageBlock(string $data, string $mime): array
    {
        return ['type' => 'image', 'mimeType' => $mime, 'data' => base64_encode($data)];
    }
}
