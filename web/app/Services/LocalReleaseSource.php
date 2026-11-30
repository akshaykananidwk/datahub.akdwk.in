<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Release source backed by a local directory holding the three release assets.
 * Used for manual (offline) uploads in Update Manager and by automated tests.
 */
final class LocalReleaseSource implements ReleaseSource
{
    public function __construct(private string $dir)
    {
    }

    private function zip(): string
    {
        $z = glob($this->dir . '/akdatahub-web-*.zip') ?: [];
        if (!$z) {
            throw new \RuntimeException('No release archive found in uploaded package.');
        }
        return $z[0];
    }

    public function latest(): array
    {
        $zip = $this->zip();
        preg_match('/akdatahub-web-(.+)\.zip$/', basename($zip), $m);
        return [
            'version' => $m[1] ?? null, 'tag' => isset($m[1]) ? 'web-v' . $m[1] : null, 'commit_sha' => null, 'commit_message' => 'Manual package upload',
            'commit_date' => date('c', filemtime($zip)), 'release_notes' => is_file($this->dir . '/RELEASE_NOTES.md') ? file_get_contents($this->dir . '/RELEASE_NOTES.md') : null,
            'changed_files' => [], 'has_assets' => is_file($this->dir . '/SHA256SUMS') && is_file($this->dir . '/SHA256SUMS.sig'), 'published_at' => null,
        ];
    }

    public function download(string $dir): array
    {
        $out = [];
        foreach ([$this->zip(), $this->dir . '/SHA256SUMS', $this->dir . '/SHA256SUMS.sig'] as $f) {
            if (!is_file($f)) {
                throw new \RuntimeException('Missing release asset: ' . basename($f));
            }
            $dest = $dir . '/' . basename($f);
            copy($f, $dest);
            $out[] = $dest;
        }
        return $out;
    }
}
