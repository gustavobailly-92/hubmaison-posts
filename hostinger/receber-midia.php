<?php
// Guarda por pouco tempo as imagens que o Instagram precisa buscar por endereço público (hubmaison.com/posts-midia/).
// Existe para o repositório hubmaison-posts poder ser privado: a Meta só aceita imagem de carrossel e capa de Reel por URL.
//
// Quem envia: só os workflows do repositório gustavobailly-92/hubmaison-posts. A prova é o token OIDC que o GitHub emite e
// assina para cada execução; não há senha nem token guardado aqui ou no repositório. O repositório é conferido pelo número
// (repository_id), que não muda nem é reaproveitado. Qualquer branch serve, porque os Reels saem de branches reel/*, e só
// quem tem escrita no repositório cria branch nele (execução vinda de pull request é recusada).
//
// POST (corpo: um .zip só com 01.jpg ... 20.jpg, capa.jpg ou video.mp4) -> {"ok":true,"base":"https://.../<pasta sorteada>/"}
// A pasta tem nome impossível de adivinhar e é apagada depois de 48 horas (a limpeza roda a cada envio).
declare(strict_types=1);
@set_time_limit(180);

const EMISSOR = 'https://token.actions.githubusercontent.com';
const CHAVES_URL = 'https://token.actions.githubusercontent.com/.well-known/jwks';
const PUBLICO = 'https://hubmaison.com/posts-midia';
const REPOSITORIO_ID = '1482375481';
const EVENTOS = ['schedule', 'workflow_dispatch', 'push'];
const MAX_BYTES = 419430400;           // 400 MB por pacote (um Reel com capa)
const MAX_IMAGEM = 8388608;            // 8 MB por imagem, o limite do Instagram
const VALIDADE = 48 * 3600;

// endereços de trabalho; os testes locais trocam por variáveis de ambiente (no servidor elas não existem)
$CHAVES = getenv('RM_CHAVES') ?: CHAVES_URL;
$PRIVADO = getenv('RM_PRIVADO') ?: dirname(__DIR__, 2) . '/posts_midia_privado';   // fora de public_html
$RAIZ = getenv('RM_RAIZ') ?: __DIR__;

function responder(int $codigo, array $corpo): never {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit;
}

function b64url(string $s): string|false {
    $s = strtr($s, '-_', '+/');
    $r = strlen($s) % 4;
    if ($r) $s .= str_repeat('=', 4 - $r);
    return base64_decode($s, true);
}

// chave pública RSA (n, e da JWK) em PEM, para o openssl_verify
function der_tam(int $n): string {
    if ($n < 0x80) return chr($n);
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}
function der_int(string $bytes): string {
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '' || ord($bytes[0]) & 0x80) $bytes = "\0" . $bytes;
    return "\x02" . der_tam(strlen($bytes)) . $bytes;
}
function jwk_pem(array $k): ?string {
    $n = b64url((string) ($k['n'] ?? ''));
    $e = b64url((string) ($k['e'] ?? ''));
    if ($n === false || $e === false || $n === '' || $e === '') return null;
    $seq = der_int($n) . der_int($e);
    $rsa = "\x30" . der_tam(strlen($seq)) . $seq;
    $alg = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";   // rsaEncryption, NULL
    $bits = "\x03" . der_tam(strlen($rsa) + 1) . "\x00" . $rsa;
    $spki = "\x30" . der_tam(strlen($alg) + strlen($bits)) . $alg . $bits;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function buscar(string $url): ?string {
    if (!preg_match('#^https?://#', $url)) { $t = @file_get_contents($url); return $t === false ? null : $t; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20, CURLOPT_FAILONERROR => true]);
    $t = curl_exec($ch);
    curl_close($ch);
    return is_string($t) ? $t : null;
}

// chaves do GitHub guardadas por 6 horas; chave desconhecida força uma nova leitura
function chave(string $kid, string $fonte, string $privado): ?string {
    $cache = $privado . '/chaves-github.json';
    $ler = function () use ($cache): array { $j = @json_decode((string) @file_get_contents($cache), true); return is_array($j) && isset($j['keys']) ? $j['keys'] : []; };
    $acha = function (array $ks) use ($kid): ?array { foreach ($ks as $k) if (($k['kid'] ?? '') === $kid && ($k['kty'] ?? '') === 'RSA') return $k; return null; };
    $k = is_file($cache) && time() - filemtime($cache) < 6 * 3600 ? $acha($ler()) : null;
    if (!$k) {
        $t = buscar($fonte);
        $j = $t ? json_decode($t, true) : null;
        if (is_array($j) && isset($j['keys'])) { @file_put_contents($cache, $t, LOCK_EX); $k = $acha($j['keys']); }
        elseif (is_file($cache)) $k = $acha($ler());
    }
    return $k ? jwk_pem($k) : null;
}

function conferir_token(string $jwt, string $fonte, string $privado): array {
    $p = explode('.', $jwt);
    if (count($p) !== 3) responder(401, ['ok' => false, 'erro' => 'token em formato inválido']);
    $cab = json_decode((string) b64url($p[0]), true);
    $cl = json_decode((string) b64url($p[1]), true);
    $sig = b64url($p[2]);
    if (!is_array($cab) || !is_array($cl) || $sig === false) responder(401, ['ok' => false, 'erro' => 'token ilegível']);
    if (($cab['alg'] ?? '') !== 'RS256' || !is_string($cab['kid'] ?? null)) responder(401, ['ok' => false, 'erro' => 'algoritmo não aceito']);
    $pem = chave($cab['kid'], $fonte, $privado);
    if (!$pem) responder(401, ['ok' => false, 'erro' => 'chave do token desconhecida']);
    if (openssl_verify($p[0] . '.' . $p[1], $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) responder(401, ['ok' => false, 'erro' => 'assinatura inválida']);
    $agora = time();
    $falhas = [];
    if (($cl['iss'] ?? '') !== EMISSOR) $falhas[] = 'emissor';
    if (($cl['aud'] ?? '') !== PUBLICO) $falhas[] = 'público';
    if (!is_int($cl['exp'] ?? null) || $cl['exp'] < $agora - 30) $falhas[] = 'expirado';
    if (is_int($cl['nbf'] ?? null) && $cl['nbf'] > $agora + 60) $falhas[] = 'ainda não vale';
    if ((string) ($cl['repository_id'] ?? '') !== REPOSITORIO_ID) $falhas[] = 'repositório';
    if (!in_array($cl['event_name'] ?? '', EVENTOS, true)) $falhas[] = 'evento';
    if ($falhas) responder(403, ['ok' => false, 'erro' => 'token não autorizado: ' . implode(', ', $falhas)]);
    return $cl;
}

function apagar_pasta(string $dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

// ---------------------------------------------------------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); responder(405, ['ok' => false, 'erro' => 'use POST']); }
if (!is_dir($PRIVADO) && !@mkdir($PRIVADO, 0700, true)) responder(500, ['ok' => false, 'erro' => 'sem pasta de trabalho']);

// alguns servidores não repassam o Authorization ao PHP; por isso também vale o X-Token-Github
$aut = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if ($aut === '' && !empty($_SERVER['HTTP_X_TOKEN_GITHUB'])) $aut = 'Bearer ' . $_SERVER['HTTP_X_TOKEN_GITHUB'];
if (!preg_match('/^Bearer\s+(\S+)$/i', $aut, $m)) responder(401, ['ok' => false, 'erro' => 'falta o token']);
$cl = conferir_token($m[1], $CHAVES, $PRIVADO);

// um envio por vez; dentro da trava, o mesmo token não serve duas vezes
$trava = fopen($PRIVADO . '/trava', 'c');
if (!$trava || !flock($trava, LOCK_EX)) responder(503, ['ok' => false, 'erro' => 'trava indisponível']);
$arq = $PRIVADO . '/tokens-usados.json';
$usados = json_decode((string) @file_get_contents($arq), true) ?: [];
$jti = (string) ($cl['jti'] ?? '');
if ($jti === '' || isset($usados[$jti])) responder(403, ['ok' => false, 'erro' => 'token já usado']);
$usados = array_filter($usados, fn($exp) => $exp > time() - 3600);
$usados[$jti] = $cl['exp'];
if (@file_put_contents($arq, json_encode($usados)) === false) responder(500, ['ok' => false, 'erro' => 'não foi possível registrar o token']);

// limpeza: só pastas criadas aqui (32 caracteres hexadecimais) e vencidas, e sobras de pacote
foreach (glob($RAIZ . '/*', GLOB_ONLYDIR) ?: [] as $d)
    if (preg_match('/^[0-9a-f]{32}$/', basename($d)) && filemtime($d) < time() - VALIDADE) apagar_pasta($d);
foreach (glob($PRIVADO . '/pacote-*.zip') ?: [] as $f) @unlink($f);

$tam = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($tam <= 0 || $tam > MAX_BYTES) responder(413, ['ok' => false, 'erro' => 'tamanho do pacote fora do limite']);
$zip = $PRIVADO . '/pacote-' . bin2hex(random_bytes(8)) . '.zip';
$recusar = function (int $c, string $e) use ($zip): never { @unlink($zip); responder($c, ['ok' => false, 'erro' => $e]); };
$in = fopen('php://input', 'rb');
$out = fopen($zip, 'wb');
$gravado = ($in && $out) ? stream_copy_to_stream($in, $out, MAX_BYTES + 1) : false;
if ($out) fclose($out);
if ($gravado !== $tam) $recusar(400, 'pacote incompleto');

$z = new ZipArchive();
if ($z->open($zip, ZipArchive::RDONLY) !== true) $recusar(400, 'pacote não é um zip válido');
$nomes = []; $total = 0;
for ($i = 0; $i < $z->numFiles; $i++) {
    $st = $z->statIndex($i);
    $nome = (string) $st['name'];
    if (!preg_match('/^((0[1-9]|1[0-9]|20|capa)\.jpg|video\.mp4)$/D', $nome) || in_array($nome, $nomes, true)) $recusar(422, 'arquivo não permitido no pacote');
    if (str_ends_with($nome, '.jpg') && $st['size'] > MAX_IMAGEM) $recusar(422, "{$nome} passa de 8 MB");
    $total += (int) $st['size'];
    $nomes[] = $nome;
}
if (!$nomes || $total > MAX_BYTES) $recusar(422, 'pacote vazio ou grande demais');

$id = bin2hex(random_bytes(16));
$pasta = $RAIZ . '/' . $id;
if (!@mkdir($pasta, 0755)) $recusar(500, 'não foi possível criar a pasta');
$ok = $z->extractTo($pasta, $nomes);
$z->close();
// o conteúdo tem de ser mesmo o que o nome diz
foreach ($nomes as $n) {
    $ini = $ok ? (string) @file_get_contents($pasta . '/' . $n, false, null, 0, 12) : '';
    $ok = $ok && (str_ends_with($n, '.jpg') ? str_starts_with($ini, "\xFF\xD8\xFF") : substr($ini, 4, 4) === 'ftyp');
    @chmod($pasta . '/' . $n, 0644);
}
if (!$ok) { apagar_pasta($pasta); $recusar(422, 'conteúdo não é JPEG ou MP4'); }
@unlink($zip);
responder(200, ['ok' => true, 'base' => PUBLICO . '/' . $id . '/', 'arquivos' => count($nomes)]);
