<?php
declare(strict_types=1);

namespace App\Services;

/** GitHub Releases API source (supports private repositories via token). */
final class GitHubReleaseSource implements ReleaseSource
{
    private ?array $release = null;

    public function __construct(
        private string $owner,
        private string $repo,
        private ?string $token,
        private string $assetPattern = 'akdatahub-web-*.zip',
        private string $currentVersion = '',
        private string $apiBase = 'https://api.github.com',
    ) {
    }

    private function request(string $url, ?string $saveTo = null, string $accept = 'application/vnd.github+json'): array
    {
        $ch = curl_init($url);
        $headers = ['Accept: ' . $accept, 'User-Agent: AKDataHub-Updater', 'X-GitHub-Api-Version: 2022-11-28'];
        if ($this->token) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        $opts = [CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 120, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS];
        $fh = null;
        if ($saveTo) {
            $fh = fopen($saveTo, 'wb');
            $opts[CURLOPT_FILE] = $fh;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        if ($body === false) {
            throw new \RuntimeException('GitHub request failed: ' . $err);
        }
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException('GitHub denied access (HTTP ' . $status . '). Check the repository token.');
        }
        return [$status, $saveTo ? null : json_decode((string)$body, true)];
    }

    public function latest(): array
    {
        $base = "{$this->apiBase}/repos/{$this->owner}/{$this->repo}";
        // Pick the highest semantic version among published (non-draft, non-prerelease)
        // web releases. More reliable than /releases/latest, which can lag after publishing.
        [$st, $list] = $this->request("$base/releases?per_page=50");
        $rel = null;
        if ($st === 200 && is_array($list)) {
            foreach ($list as $r) {
                if (!empty($r['draft']) || !empty($r['prerelease']) || !preg_match('/^(web-)?v(\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?)$/', (string)($r['tag_name'] ?? ''), $m)) {
                    continue;
                }
                if ($rel === null || version_compare($m[2], (string)preg_replace('/^(web-)?v/i', '', $rel['tag_name']), '>')) {
                    $rel = $r;
                }
            }
        }
        if ($rel === null) {
            [$st2, $commit] = $this->request("$base/commits/HEAD");
            return [
                'version' => null, 'tag' => null, 'commit_sha' => $commit['sha'] ?? null,
                'commit_message' => $commit['commit']['message'] ?? null, 'commit_date' => $commit['commit']['committer']['date'] ?? null,
                'release_notes' => 'No published release found. Updates are installed only from signed releases.', 'changed_files' => [],
                'has_assets' => false, 'published_at' => null,
            ];
        }
        $this->release = $rel;
        $tag = (string)$rel['tag_name'];
        $version = preg_replace('/^(web-)?v/i', '', $tag);
        [, $commit] = $this->request("$base/commits/" . rawurlencode($tag));
        $changed = [];
        if ($this->currentVersion !== '') {
            foreach (['web-v', 'v'] as $prefix) {
                [$cs, $cmp] = $this->request("$base/compare/" . rawurlencode($prefix . $this->currentVersion) . '...' . rawurlencode($tag));
                if ($cs === 200 && isset($cmp['files'])) {
                    $changed = array_slice(array_map(fn($f) => ['file' => $f['filename'], 'status' => $f['status']], $cmp['files']), 0, 200);
                    break;
                }
            }
        }
        $names = array_column($rel['assets'] ?? [], 'name');
        $hasZip = (bool)array_filter($names, fn($n) => fnmatch($this->assetPattern, $n));
        return [
            'version' => $version, 'tag' => $tag, 'commit_sha' => $commit['sha'] ?? null, 'commit_message' => $commit['commit']['message'] ?? null,
            'commit_date' => $commit['commit']['committer']['date'] ?? null, 'release_notes' => $rel['body'] ?? '', 'changed_files' => $changed,
            'has_assets' => $hasZip && in_array('SHA256SUMS', $names, true) && in_array('SHA256SUMS.sig', $names, true),
            'published_at' => $rel['published_at'] ?? null,
        ];
    }

    public function download(string $dir): array
    {
        if ($this->release === null) {
            $this->latest();
        }
        $assets = [];
        foreach ($this->release['assets'] ?? [] as $a) {
            $assets[$a['name']] = $a;
        }
        $zipName = null;
        foreach (array_keys($assets) as $n) {
            if (fnmatch($this->assetPattern, $n)) {
                $zipName = $n;
            }
        }
        if (!$zipName || !isset($assets['SHA256SUMS'], $assets['SHA256SUMS.sig'])) {
            throw new \RuntimeException('Release is missing required signed assets (zip, SHA256SUMS, SHA256SUMS.sig).');
        }
        $out = [];
        foreach ([$zipName, 'SHA256SUMS', 'SHA256SUMS.sig'] as $n) {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $n)) {
                throw new \RuntimeException('Unsafe asset name');
            }
            $path = $dir . '/' . $n;
            [$st] = $this->request((string)$assets[$n]['url'], $path, 'application/octet-stream');
            if ($st !== 200) {
                throw new \RuntimeException("Download of $n failed (HTTP $st)");
            }
            $out[] = $path;
        }
        return $out;
    }
}
