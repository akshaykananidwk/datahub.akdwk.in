<?php
declare(strict_types=1);

namespace App\Services;

/** Small, safe Markdown renderer for bundled documentation (HTML is escaped first). */
final class Markdown
{
    public static function render(string $md): string
    {
        $lines = preg_split('/\R/', $md) ?: [];
        $out = [];
        $inCode = false;
        $code = [];
        $list = null;
        $table = [];
        $para = [];
        $flushPara = function () use (&$para, &$out) {
            if ($para) {
                $out[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
        };
        $flushList = function () use (&$list, &$out) {
            if ($list) {
                $out[] = '<' . $list['tag'] . '>' . implode('', array_map(fn($i) => '<li>' . self::inline($i) . '</li>', $list['items'])) . '</' . $list['tag'] . '>';
                $list = null;
            }
        };
        $flushTable = function () use (&$table, &$out) {
            if (count($table) >= 2) {
                $rows = array_map(fn($r) => array_map('trim', explode('|', trim($r, " |"))), $table);
                $h = array_shift($rows);
                array_shift($rows); // separator
                $html = '<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr>' . implode('', array_map(fn($c) => '<th>' . self::inline($c) . '</th>', $h)) . '</tr></thead><tbody>';
                foreach ($rows as $r) {
                    $html .= '<tr>' . implode('', array_map(fn($c) => '<td>' . self::inline($c) . '</td>', $r)) . '</tr>';
                }
                $out[] = $html . '</tbody></table></div>';
            } elseif ($table) {
                $out[] = '<p>' . self::inline(implode(' ', $table)) . '</p>';
            }
            $table = [];
        };
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '```')) {
                if ($inCode) {
                    $out[] = '<pre class="docs-code"><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>';
                    $code = [];
                    $inCode = false;
                } else {
                    $flushPara();
                    $flushList();
                    $flushTable();
                    $inCode = true;
                }
                continue;
            }
            if ($inCode) {
                $code[] = $line;
                continue;
            }
            $t = trim($line);
            if ($t === '') {
                $flushPara();
                $flushList();
                $flushTable();
                continue;
            }
            if (str_starts_with($t, '|')) {
                $flushPara();
                $flushList();
                $table[] = $t;
                continue;
            }
            $flushTable();
            if (preg_match('/^(#{1,4})\s+(.*)$/', $t, $m)) {
                $flushPara();
                $flushList();
                $lvl = strlen($m[1]);
                $id = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($m[2])) ?? '', '-');
                $out[] = "<h$lvl id=\"$id\">" . self::inline($m[2]) . "</h$lvl>";
            } elseif (preg_match('/^[-*]\s+(.*)$/', $t, $m) || preg_match('/^\d+\.\s+(.*)$/', $t, $m)) {
                $flushPara();
                $tag = ctype_digit($t[0]) ? 'ol' : 'ul';
                if (!$list || $list['tag'] !== $tag) {
                    $flushList();
                    $list = ['tag' => $tag, 'items' => []];
                }
                $list['items'][] = $m[1];
            } elseif (str_starts_with($t, '>')) {
                $flushPara();
                $out[] = '<blockquote class="docs-quote">' . self::inline(ltrim(substr($t, 1))) . '</blockquote>';
            } else {
                $flushList();
                $para[] = $t;
            }
        }
        $flushPara();
        $flushList();
        $flushTable();
        if ($inCode) {
            $out[] = '<pre class="docs-code"><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>';
        }
        return implode("\n", $out);
    }

    private static function inline(string $s): string
    {
        $s = htmlspecialchars($s, ENT_QUOTES);
        $s = preg_replace('/`([^`]+)`/', '<code>$1</code>', $s) ?? $s;
        $s = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s) ?? $s;
        $s = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $s) ?? $s;
        return preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
            $href = html_entity_decode($m[2], ENT_QUOTES);
            if (!preg_match('#^(https?://|/|\#)#', $href)) {
                $href = '#';
            }
            return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '"' . (str_starts_with($href, 'http') ? ' target="_blank" rel="noopener"' : '') . '>' . $m[1] . '</a>';
        }, $s) ?? $s;
    }
}
