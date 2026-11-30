<?php
declare(strict_types=1);

namespace App\Services;

interface ReleaseSource
{
    /**
     * @return array{version:?string, tag:?string, commit_sha:?string, commit_message:?string, commit_date:?string,
     *               release_notes:?string, changed_files:array, has_assets:bool, published_at:?string}
     */
    public function latest(): array;

    /** Download assets into $dir. @return array{0:string,1:string,2:string} [zip, SHA256SUMS, SHA256SUMS.sig] */
    public function download(string $dir): array;
}
