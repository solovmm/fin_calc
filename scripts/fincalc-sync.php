<?php
// Timeweb PHP 8.1. Only the main-branch deployment workflow may request a sync.
ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');
function failSync($status, $reason) {
    http_response_code($status);
    exit(json_encode(['error'=>$reason]));
}
function downloadSync($url) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>6,
        CURLOPT_TIMEOUT=>24, CURLOPT_USERAGENT=>'FinCalc-Sync/1', CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
    $body = curl_exec($c);
    if (curl_getinfo($c, CURLINFO_HTTP_CODE) !== 200 || !is_string($body)) {
        throw new RuntimeException('upstream '.parse_url($url, PHP_URL_HOST).' '.curl_errno($c));
    }
    return $body;
}
function decodePart($value) {
    return base64_decode(strtr($value, '-_', '+/'), true);
}
function derPart($tag, $s) {
    $n = strlen($s);
    return chr($tag).($n < 128 ? chr($n) : ($n < 256 ? "\x81".chr($n) : "\x82".pack('n',$n))).$s;
}
function validSignature($header, $input, $signature) {
    $keys = json_decode(downloadSync('https://token.actions.githubusercontent.com/.well-known/jwks'),true);
    foreach ($keys['keys'] as $key) {
        if ($key['kid'] !== $header['kid'] || $key['kty'] !== 'RSA') continue;
        $rsa = derPart(48,derPart(2,"\0".decodePart($key['n'])).derPart(2,decodePart($key['e'])));
        $der = derPart(48,hex2bin('300d06092a864886f70d0101010500').derPart(3,"\0".$rsa));
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der),64,"\n")."-----END PUBLIC KEY-----\n";
        return openssl_verify($input,decodePart($signature),$pem,OPENSSL_ALGO_SHA256) === 1;
    }
    return false;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') failSync(405,'POST required');
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 20000) failSync(413,'size');
$req = json_decode(file_get_contents('php://input'),true);
$parts = explode('.', (string)($req['token'] ?? ''));
if (count($parts) !== 3) failSync(403,'auth');
[$h,$p,$sig] = $parts;
$hdr = json_decode(decodePart($h),true);
$claims = json_decode(decodePart($p),true);
$repo = 'solovmm/fin_calc';
$ref = 'refs/heads/main';
if (($hdr['alg'] ?? '') !== 'RS256' || empty($hdr['kid']) ||
    ($claims['iss'] ?? '') !== 'https://token.actions.githubusercontent.com' ||
    ($claims['aud'] ?? '') !== 'https://notboringeconomy.ru/fincalc/fincalc-sync.php' ||
    ($claims['repository'] ?? '') !== $repo || ($claims['ref'] ?? '') !== $ref ||
    ($claims['workflow_ref'] ?? '') !== "$repo/.github/workflows/deploy_data_assets.yml@$ref" ||
    ($claims['exp'] ?? 0) <= time() || ($claims['nbf'] ?? PHP_INT_MAX) > time()+30 ||
    !preg_match('/^[a-f0-9]{40}$/D',$req['commit'] ?? '')) failSync(403,'claims');
$lock = fopen(__FILE__,'r');
if (!flock($lock, LOCK_EX|LOCK_NB)) failSync(409,'busy');
$pending = [];
try {
    if (!validSignature($hdr,"$h.$p",$sig)) failSync(403,'signature');
    foreach (['assets/fx_daily.json','assets/macro_monthly.json','inflation_ru_full_1991_2024.json'] as $rel) {
        $path = __DIR__.'/'.$rel;
        $expected = $req['files'][$rel] ?? '';
        if (!is_file($path) || is_link($path) || is_link(dirname($path))) throw new RuntimeException('path');
        if (hash_file('sha256',$path) === $expected) continue;
        $data = downloadSync("https://raw.githubusercontent.com/$repo/".$req['commit'].'/data/'.basename($rel));
        if (hash('sha256',$data) !== $expected) throw new RuntimeException('hash');
        $rows = json_decode($data,true)['series'] ?? [];
        $old = json_decode(file_get_contents($path),true)['series'] ?? [];
        if (!$rows || count($rows)<count($old)) throw new RuntimeException('rows');
        if (str_starts_with($rel,'assets/')) {
            $field = str_contains($rel,'fx_daily') ? 'date' : 'month';
            if (end($rows)[$field] < end($old)[$field]) throw new RuntimeException('older');
        }
        unset($old,$rows);
        $tmp = tempnam(dirname($path),'sync-');
        if (!$tmp) throw new RuntimeException('temp');
        $pending[$path]=$tmp;
        if (file_put_contents($tmp,$data)!==strlen($data) || !chmod($tmp,0644)) throw new RuntimeException('write');
    }
    foreach ($pending as $path=>$tmp) if (!rename($tmp,$path)) throw new RuntimeException('rename');
    echo json_encode(['ok'=>true,'updated'=>array_map('basename',array_keys($pending))]);
} catch (Throwable $e) {
    http_response_code(502);
    echo json_encode(['error'=>$e instanceof RuntimeException ? $e->getMessage() : 'server']);
} finally {
    foreach ($pending as $tmp) if (is_file($tmp)) unlink($tmp);
}
