<?php
// Recebe os dados do Comparador de Ativos enviados pelo GitHub Actions e publica em hubmaison.com/comparadordeativos/data.
//
// Quem envia: só o workflow "Atualizar dados e publicar" (atualizar.yml) do repositório gustavobailly-92/hubmaison-comparador-ativos,
// na branch main. A prova é o token OIDC que o próprio GitHub emite para cada execução: ele é assinado pelas chaves públicas do
// GitHub (token.actions.githubusercontent.com) e diz qual repositório, branch e workflow pediram. Não há senha nem token guardado
// aqui ou no repositório.
//
// O que faz: grava o pacote (um .zip com a pasta data inteira) numa pasta fora de public_html, confere o conteúdo (arquivos
// obrigatórios, só tipos de dado, nenhum caminho fora da pasta, quantidade parecida com a da versão no ar), abre numa pasta nova
// e troca de uma vez (data -> data_anterior_*, pasta nova -> data). Quem visita a página nunca vê metade dos dados novos.
// A versão anterior fica guardada até a próxima publicação, para voltar atrás se preciso (renomeando as pastas no gerenciador
// de arquivos da Hostinger).
//
// GET devolve o publicado.json da versão no ar (sem nada sigiloso), para acompanhar de fora.
declare(strict_types=1);
@set_time_limit(360);
@ignore_user_abort(true);

const EMISSOR = 'https://token.actions.githubusercontent.com';
const CHAVES_URL = 'https://token.actions.githubusercontent.com/.well-known/jwks';
const PUBLICO = 'https://hubmaison.com/comparadordeativos';
const REPOSITORIO = 'gustavobailly-92/hubmaison-comparador-ativos';
const WORKFLOW = 'gustavobailly-92/hubmaison-comparador-ativos/.github/workflows/atualizar.yml@refs/heads/main';
const EVENTOS = ['schedule', 'workflow_dispatch', 'push'];
const OBRIGATORIOS = ['meta.json', 'status.json', 'index.json', 'acoes.json'];
const TIPOS = ['json', 'png', 'jpg', 'jpeg', 'webp', 'svg', 'gif', 'ico', 'csv', 'txt'];
const MAX_BYTES = 1610612736;          // 1,5 GB por pacote
const MIN_PROPORCAO = 0.7;             // pacote com menos de 70% dos arquivos da versão no ar é recusado (rodada incompleta)

// endereços de trabalho; os testes locais trocam por variáveis de ambiente (no servidor elas não existem)
$EMISSOR = getenv('RD_EMISSOR') ?: EMISSOR;
$CHAVES = getenv('RD_CHAVES') ?: CHAVES_URL;
$PRIVADO = getenv('RD_PRIVADO') ?: dirname(__DIR__, 2) . '/comparador_privado';   // fora de public_html
$RAIZ = __DIR__;
$DADOS = $RAIZ . '/data';

function responder(int $codigo, array $corpo): never {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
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

function conferir_token(string $jwt, string $emissor, string $fonte, string $privado): array {
    $p = explode('.', $jwt);
    if (count($p) !== 3) responder(401, ['ok' => false, 'erro' => 'token em formato inválido']);
    $cab = json_decode((string) b64url($p[0]), true);
    $cl = json_decode((string) b64url($p[1]), true);
    $sig = b64url($p[2]);
    if (!is_array($cab) || !is_array($cl) || $sig === false) responder(401, ['ok' => false, 'erro' => 'token ilegível']);
    if (($cab['alg'] ?? '') !== 'RS256' || empty($cab['kid'])) responder(401, ['ok' => false, 'erro' => 'algoritmo não aceito']);
    $pem = chave((string) $cab['kid'], $fonte, $privado);
    if (!$pem) responder(401, ['ok' => false, 'erro' => 'chave do token desconhecida']);
    if (openssl_verify($p[0] . '.' . $p[1], $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) responder(401, ['ok' => false, 'erro' => 'assinatura inválida']);
    $agora = time();
    $aud = $cl['aud'] ?? null;
    $auds = is_array($aud) ? $aud : [$aud];
    $falhas = [];
    if (($cl['iss'] ?? '') !== $emissor) $falhas[] = 'emissor';
    if (!in_array(PUBLICO, $auds, true)) $falhas[] = 'público';
    if (!isset($cl['exp']) || $cl['exp'] < $agora - 30) $falhas[] = 'expirado';
    if (isset($cl['nbf']) && $cl['nbf'] > $agora + 60) $falhas[] = 'ainda não vale';
    if (($cl['repository'] ?? '') !== REPOSITORIO) $falhas[] = 'repositório';
    if (($cl['ref'] ?? '') !== 'refs/heads/main') $falhas[] = 'branch';
    if (($cl['workflow_ref'] ?? '') !== WORKFLOW) $falhas[] = 'workflow';
    if (!in_array($cl['event_name'] ?? '', EVENTOS, true)) $falhas[] = 'evento';
    if ($falhas) responder(403, ['ok' => false, 'erro' => 'token não autorizado: ' . implode(', ', $falhas)]);
    // o mesmo token não serve duas vezes
    $arq = $privado . '/tokens-usados.json';
    $usados = @json_decode((string) @file_get_contents($arq), true) ?: [];
    $jti = (string) ($cl['jti'] ?? '');
    if ($jti === '' || isset($usados[$jti])) responder(403, ['ok' => false, 'erro' => 'token já usado']);
    $usados = array_filter($usados, fn($exp) => $exp > $agora - 3600);
    $usados[$jti] = (int) $cl['exp'];
    @file_put_contents($arq, json_encode($usados), LOCK_EX);
    return $cl;
}

function apagar(string $dir): void {
    if (!is_dir($dir) || is_link($dir)) { @unlink($dir); return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($dir);
}

function contar(string $dir): int {
    if (!is_dir($dir)) return 0;
    $n = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $n++;
    return $n;
}

// ---------------------------------------------------------------------------------------------------------------------------
if (!is_dir($PRIVADO) && !@mkdir($PRIVADO, 0700, true)) responder(500, ['ok' => false, 'erro' => 'sem pasta de trabalho']);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $pub = @json_decode((string) @file_get_contents($DADOS . '/publicado.json'), true);
    responder(200, ['ok' => true, 'publicado' => $pub ?: null]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: GET, POST'); responder(405, ['ok' => false, 'erro' => 'use POST']); }

$inicio = microtime(true);
// o token vem no Authorization; alguns servidores não repassam esse cabeçalho ao PHP, então também vale o X-Token-Github
$aut = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if ($aut === '' && !empty($_SERVER['HTTP_X_TOKEN_GITHUB'])) $aut = 'Bearer ' . $_SERVER['HTTP_X_TOKEN_GITHUB'];
if (!preg_match('/^Bearer\s+(\S+)$/i', $aut, $m)) responder(401, ['ok' => false, 'erro' => 'falta o token']);
$cl = conferir_token($m[1], $EMISSOR, $CHAVES, $PRIVADO);

// uma publicação por vez
$trava = fopen($PRIVADO . '/trava', 'c');
if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) responder(409, ['ok' => false, 'erro' => 'outra publicação em andamento']);

// pacote para fora de public_html
$tam = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($tam <= 0 || $tam > MAX_BYTES) responder(413, ['ok' => false, 'erro' => 'tamanho do pacote fora do limite']);
$zip = $PRIVADO . '/pacote-' . preg_replace('/\D/', '', (string) ($cl['run_id'] ?? '0')) . '.zip';
$in = fopen('php://input', 'rb');
$out = fopen($zip, 'wb');
$gravado = ($in && $out) ? stream_copy_to_stream($in, $out, MAX_BYTES + 1) : false;
if ($out) fclose($out);
if ($gravado === false || $gravado !== $tam) { @unlink($zip); responder(400, ['ok' => false, 'erro' => 'pacote incompleto']); }
$sha = strtolower((string) ($_SERVER['HTTP_X_SHA256'] ?? ''));
if ($sha !== '' && !hash_equals($sha, hash_file('sha256', $zip))) { @unlink($zip); responder(400, ['ok' => false, 'erro' => 'pacote corrompido (sha256 não confere)']); }

// conteúdo: só tipos de dado, nenhum caminho para fora, arquivos obrigatórios presentes
$z = new ZipArchive();
if ($z->open($zip, ZipArchive::RDONLY) !== true) { @unlink($zip); responder(400, ['ok' => false, 'erro' => 'pacote não é um zip válido']); }
$arquivos = 0; $bytes = 0; $tem = [];
for ($i = 0; $i < $z->numFiles; $i++) {
    $st = $z->statIndex($i);
    $nome = (string) $st['name'];
    if ($nome === '' || $nome[0] === '/' || str_contains($nome, '\\') || str_contains($nome, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $nome)) { $z->close(); @unlink($zip); responder(422, ['ok' => false, 'erro' => 'caminho não permitido no pacote: ' . substr($nome, 0, 120)]); }
    if (str_ends_with($nome, '/')) continue;
    $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
    if (!in_array($ext, TIPOS, true) || str_starts_with(basename($nome), '.')) { $z->close(); @unlink($zip); responder(422, ['ok' => false, 'erro' => 'tipo de arquivo não permitido no pacote: ' . substr($nome, 0, 120)]); }
    $arquivos++; $bytes += (int) $st['size'];
    $tem[$nome] = true;
}
$faltam = array_values(array_filter(OBRIGATORIOS, fn($f) => !isset($tem[$f])));
if ($faltam) { $z->close(); @unlink($zip); responder(422, ['ok' => false, 'erro' => 'faltam no pacote: ' . implode(', ', $faltam)]); }
$antes = @json_decode((string) @file_get_contents($DADOS . '/publicado.json'), true);
$noAr = is_array($antes) && isset($antes['arquivos']) ? (int) $antes['arquivos'] : contar($DADOS);
if ($noAr > 0 && $arquivos < MIN_PROPORCAO * $noAr) { $z->close(); @unlink($zip); responder(422, ['ok' => false, 'erro' => "pacote com {$arquivos} arquivos, contra {$noAr} no ar: parece uma rodada incompleta"]); }

// antes de abrir, sai a versão anterior guardada e qualquer sobra de troca interrompida: no máximo duas cópias dos dados
// existem ao mesmo tempo (a do ar e a nova), o que poupa espaço e o limite de arquivos da hospedagem
foreach (array_merge(glob($RAIZ . '/data_anterior_*') ?: [], glob($RAIZ . '/data_novo_*') ?: []) as $d) apagar($d);

// abre numa pasta nova ao lado de data e troca
$carimbo = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3));   // data e hora primeiro: a ordem alfabética é a do tempo
$novo = $RAIZ . '/data_novo_' . $carimbo;
apagar($novo);
if (!@mkdir($novo, 0755) || !$z->extractTo($novo)) { $z->close(); apagar($novo); @unlink($zip); responder(500, ['ok' => false, 'erro' => 'não foi possível abrir o pacote']); }
$z->close();
@unlink($zip);
foreach (OBRIGATORIOS as $f) if (!is_file($novo . '/' . $f) || filesize($novo . '/' . $f) === 0) { apagar($novo); responder(500, ['ok' => false, 'erro' => "arquivo {$f} vazio depois de abrir o pacote"]); }
$pub = ['publicado_em' => gmdate('Y-m-d\TH:i:s\Z'), 'run_id' => $cl['run_id'] ?? null, 'sha' => $cl['sha'] ?? null, 'evento' => $cl['event_name'] ?? null, 'arquivos' => $arquivos, 'bytes' => $bytes];
file_put_contents($novo . '/publicado.json', json_encode($pub, JSON_UNESCAPED_SLASHES));
$anterior = $RAIZ . '/data_anterior_' . $carimbo;
if (is_dir($DADOS) && !@rename($DADOS, $anterior)) { apagar($novo); responder(500, ['ok' => false, 'erro' => 'não foi possível guardar a versão anterior']); }
if (!@rename($novo, $DADOS)) { if (is_dir($anterior)) @rename($anterior, $DADOS); apagar($novo); responder(500, ['ok' => false, 'erro' => 'não foi possível trocar a pasta de dados; a versão anterior continua no ar']); }

responder(200, ['ok' => true] + $pub + ['segundos' => round(microtime(true) - $inicio, 1), 'versao_anterior' => is_dir($anterior) ? basename($anterior) : null]);
