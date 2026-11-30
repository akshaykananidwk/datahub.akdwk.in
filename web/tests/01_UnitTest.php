<?php
declare(strict_types=1);

use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Validator;
use App\Services\Markdown;
use App\Services\RecordNormalizer as N;
use App\Services\XlsxWriter;

T::suite('Unit: record processing rules');
T::test('names/cities are trimmed and Title Cased; CCTV kept upper case', function () {
    [$r] = N::normalize(['name' => "  secure   cctv   solutions ", 'city' => 'rajkot', 'state' => 'GUJARAT', 'source_ref' => 'x'], 'DEMO');
    eq('Secure CCTV Solutions', $r['name']);
    eq('Rajkot', $r['city']);
    eq('Gujarat', $r['state']);
});
T::test('phone normalisation to +91 XXXXX XXXXX', function () {
    eq('+91 55501 23456', N::phone('55501 23456'));
    eq('+91 98250 00012', N::phone('+91-98250-00012'));
    eq('+91 98250 00012', N::phone('098250 00012'));
    eq('12345', N::phone('12345'));
    eq(N::phone(N::phone('55501 23456')), N::phone('55501 23456'), 'idempotent');
});
T::test('website normalisation adds https and lowercases host; rejects javascript:', function () {
    eq('https://shop-1.example.com', N::website('Shop-1.EXAMPLE.com'));
    eq('http://a.example.com/x?y=1', N::website('http://A.example.com/x?y=1'));
    eq(null, N::website('javascript:alert(1)'));
});
T::test('rating clamped 0–5 (1 dp), reviews int ≥ 0, coordinates range-checked', function () {
    eq(5.0, N::rating('7.2'));
    eq(4.3, N::rating('4.26'));
    eq(null, N::rating('abc'));
    eq(0, N::reviews('-5'));
    eq(null, N::coord(200, 180));
    eq(22.5, N::coord('22.5', 90));
});
T::test('missing name fails; data_type is always the enforced value', function () {
    [$r, $err] = N::normalize(['name' => '   '], 'DEMO');
    eq(null, $r);
    eq('missing_name', $err);
    [$r] = N::normalize(['name' => 'X', 'data_type' => 'LIVE'], 'DEMO');
    eq('DEMO', $r['data_type']);
});
T::test('duplicate hash ignores case/punctuation and phone formatting', function () {
    $a = N::dedupeHash(['name' => 'Hotel Sea-View', 'phone' => '+91 55501 23456', 'city' => 'Dwarka']);
    $b = N::dedupeHash(['name' => 'hotel seaview', 'phone' => '5550123456', 'city' => 'DWARKA']);
    eq($a, $b);
});

T::suite('Unit: validation, crypto, output encoding');
T::test('validator rules', function () {
    $c = Validator::validate(['n' => ' 5 ', 'e' => 'a@b.co'], ['n' => 'required|int|between:1,10', 'e' => 'email']);
    eq(5, $c['n']);
    $e = throws(fn() => Validator::validate(['e' => 'nope'], ['e' => 'required|email']));
    ok($e instanceof HttpException && isset($e->extra['fields']['e']));
    throws(fn() => Validator::validate([], ['x' => 'required']));
    throws(fn() => Validator::validate(['u' => 'ftp://x'], ['u' => 'url']));
});
T::test('secret encryption round-trip, unique nonces, tamper detection', function () {
    $c1 = Crypto::encrypt('ghp_secretToken');
    $c2 = Crypto::encrypt('ghp_secretToken');
    ok($c1 !== $c2, 'nonce must differ');
    ok(!str_contains($c1, 'secretToken'));
    eq('ghp_secretToken', Crypto::decrypt($c1));
    $raw = base64_decode(substr($c1, 3));
    $raw[30] = chr(ord($raw[30]) ^ 1);
    throws(fn() => Crypto::decrypt('v1:' . base64_encode($raw)), 'Decryption failed');
    eq('••••••••abcd', Crypto::mask('xyzabcd'));
});
T::test('file encryption (backups) round-trip and truncation detection', function () {
    $src = tempnam(sys_get_temp_dir(), 'p');
    file_put_contents($src, random_bytes(200000));
    Crypto::encryptFile($src, $src . '.enc');
    Crypto::decryptFile($src . '.enc', $src . '.dec');
    eq(hash_file('sha256', $src), hash_file('sha256', $src . '.dec'));
    file_put_contents($src . '.enc', substr((string)file_get_contents($src . '.enc'), 0, 70000));
    throws(fn() => Crypto::decryptFile($src . '.enc', $src . '.dec2'));
});
T::test('e() escapes HTML; Markdown renderer escapes raw HTML and unsafe links', function () {
    eq('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', e('<script>alert("x")</script>'));
    $h = Markdown::render("# T\n<img src=x onerror=alert(1)>\n[x](javascript:alert(1))");
    ok(!str_contains($h, '<img') && !str_contains($h, 'javascript:'), $h);
});
T::test('XLSX writer creates a valid workbook and neutralises formula injection', function () {
    $p = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
    $x = new XlsxWriter($p);
    $x->addRow(['Name', 'Value'], true);
    $x->addRow(['=HYPERLINK("http://evil")', 4.5]);
    $x->close();
    $z = new ZipArchive();
    eq(true, $z->open($p));
    $sheet = (string)$z->getFromName('xl/worksheets/sheet1.xml');
    ok(str_contains($sheet, "'=HYPERLINK"), 'formula must be prefixed');
    ok(str_contains($sheet, '<v>4.5</v>'));
    ok(simplexml_load_string($sheet) !== false, 'sheet XML must parse');
    eq('AA', XlsxWriter::colName(26));
});

T::suite('Unit: PHP forward compatibility');
T::test('deprecation notices are logged, never thrown (PHP 8.5 curl_close incident)', function () {
    $before = (int)App\Core\DB::scalar('SELECT COUNT(*) FROM system_logs WHERE channel = "php"');
    $r = @trigger_error('simulated deprecation for test', E_USER_DEPRECATED);
    trigger_error('simulated deprecation for test', E_USER_DEPRECATED);
    ok(true, 'no exception thrown');
    ok((int)App\Core\DB::scalar('SELECT COUNT(*) FROM system_logs WHERE channel = "php" AND message LIKE "%simulated deprecation%"') >= 1, 'logged');
    trigger_error('simulated deprecation for test', E_USER_DEPRECATED); // same location again: logged only once
    throws(fn() => trigger_error('real warning', E_USER_WARNING), 'real warning', 'warnings still surface as exceptions');
});
T::test('no calls to functions deprecated in PHP 8.5 remain in the application', function () {
    $hits = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AKDH_ROOT, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php' || str_contains($f->getPathname(), '/storage/')) continue;
        foreach (['curl_close(', 'curl_share_close(', 'imagedestroy(', 'xml_parser_free(', 'finfo_close('] as $fn) {
            if (str_contains((string)file_get_contents($f->getPathname()), $fn) && !str_ends_with($f->getPathname(), '01_UnitTest.php')) {
                $hits[] = str_replace(AKDH_ROOT, '', $f->getPathname()) . " uses $fn";
            }
        }
    }
    eq([], $hits);
});
