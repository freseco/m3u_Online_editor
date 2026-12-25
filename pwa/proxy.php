<?php
declare(strict_types=1);

if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
    @ini_set('memory_limit', '256M');
}
if (function_exists('set_time_limit')) {
    @set_time_limit(90);
}
error_reporting(0);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
header('Cache-Control: no-store, no-cache, must-revalidate');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'GET' && $method !== 'POST') {
    sendJsonError(405, 'Method not allowed', 'METHOD_NOT_ALLOWED');
}

$rawUrl = '';
$action = 'fetch';

if ($method === 'POST') {
    $rawInput = @file_get_contents('php://input', false, null, 0, 16384);
    $jsonBody = null;
    if (is_string($rawInput) && trim($rawInput) !== '') {
        $decoded = json_decode($rawInput, true);
        if (is_array($decoded)) {
            $jsonBody = $decoded;
        }
    }
    if ($jsonBody !== null) {
        if (isset($jsonBody['url']) && is_string($jsonBody['url'])) {
            $rawUrl = trim($jsonBody['url']);
        }
        if (isset($jsonBody['action']) && is_string($jsonBody['action'])) {
            $action = strtolower(trim($jsonBody['action']));
        }
    }
    if ($rawUrl === '' && isset($_POST['url']) && is_string($_POST['url'])) {
        $rawUrl = trim($_POST['url']);
    }
    if ($action === 'fetch' && isset($_POST['action']) && is_string($_POST['action'])) {
        $action = strtolower(trim($_POST['action']));
    }
}

if ($rawUrl === '' && isset($_GET['url']) && is_string($_GET['url'])) {
    $rawUrl = trim($_GET['url']);
}
if ($action === 'fetch' && isset($_GET['action']) && is_string($_GET['action'])) {
    $action = strtolower(trim($_GET['action']));
}

if ($rawUrl === '') {
    sendJsonError(400, 'Missing url parameter', 'MISSING_URL');
}

$maxBytes = 150 * 1024 * 1024;
$maxRedirects = 5;
$chromeUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$vlcUa = 'VLC/3.0.20 LibVLC/3.0.20';
$smartersUa = 'IPTVSmartersPlayer';

if ($action === 'check') {
    $result = performRequestWithRedirects($rawUrl, $vlcUa, true, 5, 8, 512, $maxRedirects);
    closeTempStream($result);
    if (!$result['ok'] && isset($result['validation_error'])) {
        sendJsonError($result['status'], $result['error'], $result['code']);
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode(['http_code' => (int)($result['http_code'] ?? 0)]);
    exit;
}

$isXtreamOrIptvUrl = preg_match('/get\.php\b|player_api\.php\b|type=m3u|output=(?:mpegts|ts|hls|m3u8)/i', $rawUrl) === 1;
$uaList = $isXtreamOrIptvUrl
    ? [$vlcUa, $smartersUa, $chromeUa]
    : [$chromeUa, $vlcUa];

$result = null;
foreach ($uaList as $ua) {
    $attempt = performRequestWithRedirects($rawUrl, $ua, false, 10, 60, $maxBytes, $maxRedirects);

    if (!$attempt['ok'] && isset($attempt['validation_error'])) {
        closeTempStream($attempt);
        if (is_array($result)) {
            closeTempStream($result);
        }
        sendJsonError($attempt['status'], $attempt['error'], $attempt['code']);
    }

    if (!$attempt['ok'] && isset($attempt['abort_code'])) {
        closeTempStream($attempt);
        if (is_array($result)) {
            closeTempStream($result);
        }
        if ($attempt['abort_code'] === 'BINARY_STREAM') {
            sendJsonError(422, 'Binary stream detected instead of M3U playlist', 'BINARY_STREAM');
        }
        if ($attempt['abort_code'] === 'TOO_LARGE') {
            sendJsonError(413, 'Playlist exceeds maximum allowed size', 'TOO_LARGE');
        }
    }

    $attemptCode = (int)($attempt['http_code'] ?? 0);
    $attemptHead = $attempt['head'] ?? '';

    if ($attempt['ok'] && looksLikeM3u($attemptHead)) {
        if (is_array($result)) {
            closeTempStream($result);
        }
        $result = $attempt;
        break;
    }

    if ($result === null) {
        $result = $attempt;
    } else {
        $prevOk = !empty($result['ok']);
        $prevCode = (int)($result['http_code'] ?? 0);
        if (!$prevOk && ($attempt['ok'] || ($attemptCode > 0 && $prevCode === 0))) {
            closeTempStream($result);
            $result = $attempt;
        } else {
            closeTempStream($attempt);
        }
    }
}

$httpCode = (int)($result['http_code'] ?? 0);
$ok = !empty($result['ok']);
$errMsg = $result['error'] ?? 'Upstream server returned error';
$errCode = $result['code'] ?? 'UPSTREAM_HTTP';
$headSample = $result['head'] ?? '';
$stream = $result['stream'] ?? null;
$effectivePort = (int)($result['port'] ?? (@parse_url($rawUrl, PHP_URL_PORT) ?: 0));

if (!$ok || $httpCode < 200 || $httpCode >= 400 || !is_resource($stream)) {
    if (is_array($result)) {
        closeTempStream($result);
    }
    if ($httpCode === 0 && $effectivePort > 0 && $effectivePort !== 80 && $effectivePort !== 443) {
        sendJsonError(
            502,
            $errMsg,
            'PORT_UNREACHABLE',
            ['http_code' => 0, 'port' => $effectivePort]
        );
    }
    sendJsonError(
        502,
        $errMsg,
        $errCode,
        ['http_code' => $httpCode]
    );
}

header('Content-Type: text/plain; charset=utf-8');
header('X-Accel-Buffering: no');
http_response_code(200);

streamNormalizedUtf8($stream, $headSample);
exit;

function sendJsonError(int $status, string $message, string $code, array $extra = []): void
{
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo json_encode(array_merge([
        'error' => $message,
        'code' => $code,
    ], $extra));
    exit;
}

function closeTempStream(array &$resp): void
{
    if (isset($resp['stream']) && is_resource($resp['stream'])) {
        @fclose($resp['stream']);
    }
    $resp['stream'] = null;
}

function openTempStream()
{
    $fp = @fopen('php://temp/maxmemory:2097152', 'w+b');
    if ($fp === false) {
        $fp = @fopen('php://memory', 'w+b');
    }
    return $fp;
}

function endsWithIgnoreCase(string $haystack, string $needle): bool
{
    $len = strlen($needle);
    if ($len === 0) {
        return true;
    }
    if (strlen($haystack) < $len) {
        return false;
    }
    return strcasecmp(substr($haystack, -$len), $needle) === 0;
}

function validatePublicHttpUrl(string $url): array
{
    $parts = @parse_url($url);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        return [
            'ok' => false,
            'validation_error' => true,
            'status' => 400,
            'code' => 'INVALID_URL',
            'error' => 'Invalid URL',
        ];
    }

    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return [
            'ok' => false,
            'validation_error' => true,
            'status' => 400,
            'code' => 'INVALID_SCHEME',
            'error' => 'Only http and https URLs are allowed',
        ];
    }

    $rawHost = $parts['host'];
    $cleanHost = trim($rawHost, '[]');
    $lowerHost = strtolower($cleanHost);

    if (
        $lowerHost === 'localhost' ||
        endsWithIgnoreCase($lowerHost, '.localhost') ||
        endsWithIgnoreCase($lowerHost, '.local') ||
        endsWithIgnoreCase($lowerHost, '.internal')
    ) {
        return [
            'ok' => false,
            'validation_error' => true,
            'status' => 403,
            'code' => 'BLOCKED_HOST',
            'error' => 'Access to local or internal hosts is blocked',
        ];
    }

    $isIp = filter_var($cleanHost, FILTER_VALIDATE_IP) !== false;
    $ips = [];

    if ($isIp) {
        $ips[] = $cleanHost;
    } else {
        if (function_exists('gethostbynamel')) {
            $ipv4 = @gethostbynamel($cleanHost);
            if (is_array($ipv4)) {
                foreach ($ipv4 as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $ips[] = $ip;
                    }
                }
            }
        }
        if (empty($ips) && function_exists('gethostbyname')) {
            $ip = @gethostbyname($cleanHost);
            if (is_string($ip) && $ip !== '' && $ip !== $cleanHost) {
                $ips[] = $ip;
            }
        }
        if (empty($ips) && function_exists('dns_get_record') && defined('DNS_AAAA')) {
            $aaaa = @dns_get_record($cleanHost, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $record) {
                    if (!empty($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }
    }

    if (empty($ips)) {
        return [
            'ok' => false,
            'validation_error' => true,
            'status' => 502,
            'code' => 'DNS_ERROR',
            'error' => 'Could not resolve host',
        ];
    }

    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return [
                'ok' => false,
                'validation_error' => true,
                'status' => 403,
                'code' => 'BLOCKED_HOST',
                'error' => 'Access to private or reserved IP addresses is blocked',
            ];
        }
    }

    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);

    return [
        'ok' => true,
        'host' => $cleanHost,
        'ip' => $ips[0],
        'is_ip' => $isIp,
        'is_ipv4' => (strpos($ips[0], ':') === false),
        'scheme' => $scheme,
        'port' => $port,
    ];
}

function resolveRedirectUrl(string $baseUrl, string $location): string
{
    $location = trim($location);
    if ($location === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $location)) {
        return $location;
    }

    $base = @parse_url($baseUrl);
    if ($base === false || empty($base['scheme']) || empty($base['host'])) {
        return $location;
    }

    $scheme = strtolower($base['scheme']);
    if (strpos($location, '//') === 0) {
        return $scheme . ':' . $location;
    }

    $host = $base['host'];
    $port = isset($base['port']) ? ':' . $base['port'] : '';
    $origin = $scheme . '://' . $host . $port;

    $hashPos = strpos($location, '#');
    if ($hashPos !== false) {
        $location = substr($location, 0, $hashPos);
    }

    if (strpos($location, '/') === 0) {
        return $origin . $location;
    }

    $basePath = $base['path'] ?? '/';
    $baseDir = preg_replace('#/[^/]*$#', '/', $basePath);
    if ($baseDir === null || $baseDir === '') {
        $baseDir = '/';
    }

    $query = '';
    $qPos = strpos($location, '?');
    if ($qPos !== false) {
        $query = substr($location, $qPos);
        $location = substr($location, 0, $qPos);
    }

    $path = $baseDir . $location;
    $segments = explode('/', $path);
    $resolved = [];
    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($resolved);
            continue;
        }
        $resolved[] = $seg;
    }

    return $origin . '/' . implode('/', $resolved) . $query;
}

function performRequestWithRedirects(
    string $startUrl,
    string $userAgent,
    bool $isCheck,
    int $connectTimeout,
    int $totalTimeout,
    int $maxBytes,
    int $maxRedirects
): array {
    $currentUrl = $startUrl;
    $hasCurl = function_exists('curl_init');

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $validated = validatePublicHttpUrl($currentUrl);
        if (!$validated['ok']) {
            return $validated;
        }

        if ($hasCurl) {
            $resp = executeCurlRequest($currentUrl, $validated, $userAgent, $isCheck, $connectTimeout, $totalTimeout, $maxBytes);
        } else {
            $resp = executeStreamRequest($currentUrl, $validated, $userAgent, $isCheck, $totalTimeout, $maxBytes);
        }

        $resp['port'] = $validated['port'];
        $httpCode = (int)($resp['http_code'] ?? 0);
        $location = $resp['location'] ?? '';

        if (in_array($httpCode, [301, 302, 303, 307, 308], true) && $location !== '') {
            closeTempStream($resp);
            if ($hop === $maxRedirects) {
                return [
                    'ok' => false,
                    'http_code' => $httpCode,
                    'port' => $validated['port'],
                    'code' => 'TOO_MANY_REDIRECTS',
                    'error' => 'Too many redirects',
                ];
            }
            $nextUrl = resolveRedirectUrl($currentUrl, $location);
            if ($nextUrl === '') {
                return [
                    'ok' => false,
                    'http_code' => $httpCode,
                    'port' => $validated['port'],
                    'code' => 'INVALID_REDIRECT',
                    'error' => 'Invalid redirect URL',
                ];
            }
            $currentUrl = $nextUrl;
            continue;
        }

        return $resp;
    }

    return [
        'ok' => false,
        'http_code' => 0,
        'code' => 'TOO_MANY_REDIRECTS',
        'error' => 'Too many redirects',
    ];
}

function executeCurlRequest(
    string $url,
    array $validated,
    string $userAgent,
    bool $isCheck,
    int $connectTimeout,
    int $totalTimeout,
    int $maxBytes
): array {
    $ch = curl_init($url);
    if ($ch === false) {
        return [
            'ok' => false,
            'http_code' => 0,
            'code' => 'CURL_INIT_FAILED',
            'error' => 'Failed to initialize cURL',
            'head' => '',
            'stream' => null,
        ];
    }

    $tempFp = null;
    if (!$isCheck) {
        $tempFp = openTempStream();
        if ($tempFp === false) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return [
                'ok' => false,
                'http_code' => 0,
                'code' => 'TEMP_STREAM_ERROR',
                'error' => 'Failed to allocate temporary buffer',
                'head' => '',
                'stream' => null,
            ];
        }
    }

    $checkBody = '';
    $headSample = '';
    $totalBytes = 0;
    $location = '';
    $abortCode = null;
    $checkLimitReached = false;
    $binaryChecked = false;

    curl_setopt($ch, CURLOPT_HTTPGET, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_ENCODING, '');
    curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: */*']);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
    curl_setopt($ch, CURLOPT_TIMEOUT, $totalTimeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    if (!empty($validated['is_ipv4']) && defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }

    if (defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }

    if (!$validated['is_ip']) {
        $resolveIp = (strpos($validated['ip'], ':') !== false)
            ? '[' . $validated['ip'] . ']'
            : $validated['ip'];
        curl_setopt($ch, CURLOPT_RESOLVE, [
            $validated['host'] . ':' . $validated['port'] . ':' . $resolveIp,
        ]);
    }

    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $headerLine) use (&$location): int {
        if (stripos($headerLine, 'Location:') === 0) {
            $location = trim(substr($headerLine, 9));
        }
        return strlen($headerLine);
    });

    curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($curl, string $chunk) use (
        &$tempFp,
        &$checkBody,
        &$headSample,
        &$totalBytes,
        &$abortCode,
        &$checkLimitReached,
        &$binaryChecked,
        $isCheck,
        $maxBytes
    ): int {
        $chunkLen = strlen($chunk);

        if ($isCheck) {
            $statusNow = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $limit = in_array($statusNow, [301, 302, 303, 307, 308], true) ? 4096 : $maxBytes;
            if (strlen($checkBody) + $chunkLen > $limit) {
                $checkLimitReached = true;
                return 0;
            }
            $checkBody .= $chunk;
            if (strlen($checkBody) >= $limit) {
                $checkLimitReached = true;
                return 0;
            }
            return $chunkLen;
        }

        if ($totalBytes + $chunkLen > $maxBytes) {
            $abortCode = 'TOO_LARGE';
            return 0;
        }

        if (strlen($headSample) < 8192) {
            $headSample .= substr($chunk, 0, 8192 - strlen($headSample));
        }

        if (!$binaryChecked && strlen($headSample) >= 2) {
            $bom = substr($headSample, 0, 2);
            $isUtf16 = ($bom === "\xFF\xFE" || $bom === "\xFE\xFF");
            if ($isUtf16) {
                $binaryChecked = true;
            } else {
                $sample = substr($headSample, 0, 512);
                if (strpos($sample, "\x00") !== false) {
                    $abortCode = 'BINARY_STREAM';
                    return 0;
                }
                if (strlen($headSample) >= 512) {
                    $binaryChecked = true;
                }
            }
        }

        $written = @fwrite($tempFp, $chunk);
        if ($written === false || $written < $chunkLen) {
            $abortCode = 'WRITE_FAILED';
            return 0;
        }
        $totalBytes += $chunkLen;

        return $chunkLen;
    });

    $execOk = curl_exec($ch);
    $errno = curl_errno($ch);
    $errMsg = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }

    if ($isCheck && ($checkLimitReached || ($errno === 23 && $httpCode > 0))) {
        return [
            'ok' => true,
            'http_code' => $httpCode,
            'location' => $location,
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    if ($abortCode !== null) {
        if (is_resource($tempFp)) {
            @fclose($tempFp);
        }
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'location' => $location,
            'abort_code' => $abortCode,
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    if ($execOk === false || $errno !== 0) {
        if (is_resource($tempFp)) {
            @fclose($tempFp);
        }
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'location' => $location,
            'code' => 'CURL_ERROR',
            'error' => $errMsg !== '' ? $errMsg : 'Request failed',
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    return [
        'ok' => $httpCode >= 200 && $httpCode < 400,
        'http_code' => $httpCode,
        'location' => $location,
        'head' => $headSample,
        'stream' => $tempFp,
        'size' => $totalBytes,
    ];
}

function executeStreamRequest(
    string $url,
    array $validated,
    string $userAgent,
    bool $isCheck,
    int $totalTimeout,
    int $maxBytes
): array {
    if (!ini_get('allow_url_fopen')) {
        return [
            'ok' => false,
            'http_code' => 0,
            'code' => 'NO_TRANSPORT',
            'error' => 'Neither cURL nor allow_url_fopen is available on this PHP server',
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "User-Agent: {$userAgent}\r\nAccept: */*\r\n",
            'timeout' => $totalTimeout,
            'follow_location' => 0,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $stream = @fopen($url, 'rb', false, $context);
    $responseHeaders = [];
    if (is_resource($stream)) {
        $meta = stream_get_meta_data($stream);
        if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
            $responseHeaders = $meta['wrapper_data'];
        }
    }
    if (empty($responseHeaders) && function_exists('http_get_last_response_headers')) {
        $hdrs = http_get_last_response_headers();
        if (is_array($hdrs)) {
            $responseHeaders = $hdrs;
        }
    }

    $httpCode = 0;
    $location = '';
    foreach ($responseHeaders as $hLine) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $hLine, $m)) {
            $httpCode = (int)$m[1];
        } elseif (stripos($hLine, 'Location:') === 0) {
            $location = trim(substr($hLine, 9));
        }
    }

    if ($stream === false) {
        return [
            'ok' => $httpCode >= 200 && $httpCode < 400,
            'http_code' => $httpCode,
            'location' => $location,
            'code' => 'STREAM_ERROR',
            'error' => 'Failed to open remote URL',
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    if ($isCheck) {
        @fread($stream, 512);
        @fclose($stream);
        return [
            'ok' => true,
            'http_code' => $httpCode,
            'location' => $location,
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    $tempFp = openTempStream();
    if ($tempFp === false) {
        @fclose($stream);
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'location' => $location,
            'code' => 'TEMP_STREAM_ERROR',
            'error' => 'Failed to allocate temporary buffer',
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    $headSample = '';
    $totalBytes = 0;
    $abortCode = null;
    $binaryChecked = false;

    while (!feof($stream)) {
        $chunk = @fread($stream, 16384);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $chunkLen = strlen($chunk);

        if ($totalBytes + $chunkLen > $maxBytes) {
            $abortCode = 'TOO_LARGE';
            break;
        }

        if (strlen($headSample) < 8192) {
            $headSample .= substr($chunk, 0, 8192 - strlen($headSample));
        }

        if (!$binaryChecked && strlen($headSample) >= 2) {
            $bom = substr($headSample, 0, 2);
            $isUtf16 = ($bom === "\xFF\xFE" || $bom === "\xFE\xFF");
            if ($isUtf16) {
                $binaryChecked = true;
            } else {
                $sample = substr($headSample, 0, 512);
                if (strpos($sample, "\x00") !== false) {
                    $abortCode = 'BINARY_STREAM';
                    break;
                }
                if (strlen($headSample) >= 512) {
                    $binaryChecked = true;
                }
            }
        }

        $written = @fwrite($tempFp, $chunk);
        if ($written === false || $written < $chunkLen) {
            $abortCode = 'WRITE_FAILED';
            break;
        }
        $totalBytes += $chunkLen;
    }

    @fclose($stream);

    if ($abortCode !== null) {
        @fclose($tempFp);
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'location' => $location,
            'abort_code' => $abortCode,
            'head' => '',
            'stream' => null,
            'size' => 0,
        ];
    }

    return [
        'ok' => $httpCode >= 200 && $httpCode < 400,
        'http_code' => $httpCode,
        'location' => $location,
        'head' => $headSample,
        'stream' => $tempFp,
        'size' => $totalBytes,
    ];
}

function isHtmlDocument(string $body): bool
{
    $head = substr($body, 0, 1024);
    return preg_match('/^\s*(?:<!DOCTYPE\s+html|<html[\s>])/i', $head) === 1;
}

function looksLikeM3u(string $body): bool
{
    $sample = substr($body, 0, 8192);
    if (substr($sample, 0, 3) === "\xEF\xBB\xBF") {
        $sample = substr($sample, 3);
    }
    if (trim($sample) === '' || isHtmlDocument($sample)) {
        return false;
    }
    if (preg_match('/#EXTM3U|#EXTINF/i', $sample) === 1) {
        return true;
    }
    return preg_match('/^(?:https?|rtmps?|rtsp|mms|udp|rtp):\/\//im', $sample) === 1;
}

function isUtf8ChunkValid(string $text): bool
{
    if (function_exists('mb_check_encoding')) {
        return mb_check_encoding($text, 'UTF-8');
    }
    return preg_match('//u', $text) === 1;
}

function streamNormalizedUtf8($stream, string $headSample): void
{
    rewind($stream);
    $bom2 = substr($headSample, 0, 2);

    if ($bom2 === "\xFF\xFE" || $bom2 === "\xFE\xFF") {
        @fread($stream, 2);
        $fromEnc = ($bom2 === "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
        while (!feof($stream)) {
            $chunk = @fread($stream, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            if ((strlen($chunk) % 2) === 1 && !feof($stream)) {
                $extra = @fread($stream, 1);
                if (is_string($extra) && $extra !== '') {
                    $chunk .= $extra;
                }
            }
            $converted = convertEncoding($chunk, $fromEnc);
            echo $converted !== null ? $converted : $chunk;
        }
        @fclose($stream);
        return;
    }

    $carry = '';
    while (!feof($stream)) {
        $chunk = @fread($stream, 65536);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf = $carry . $chunk;
        $lastNl = strrpos($buf, "\n");
        if ($lastNl === false) {
            $carry = $buf;
            if (strlen($carry) >= 1048576) {
                echo isUtf8ChunkValid($carry) ? $carry : (convertEncoding($carry, 'Windows-1252') ?? $carry);
                $carry = '';
            }
            continue;
        }
        $block = substr($buf, 0, $lastNl + 1);
        $carry = substr($buf, $lastNl + 1);
        echo isUtf8ChunkValid($block) ? $block : (convertEncoding($block, 'Windows-1252') ?? $block);
    }

    if ($carry !== '') {
        echo isUtf8ChunkValid($carry) ? $carry : (convertEncoding($carry, 'Windows-1252') ?? $carry);
    }

    @fclose($stream);
}

function convertEncoding(string $text, string $fromEncoding): ?string
{
    if (function_exists('mb_convert_encoding')) {
        $res = @mb_convert_encoding($text, 'UTF-8', $fromEncoding);
        if (is_string($res)) {
            return $res;
        }
    }
    if (function_exists('iconv')) {
        $res = @iconv($fromEncoding, 'UTF-8//IGNORE', $text);
        if (is_string($res)) {
            return $res;
        }
    }
    return null;
}
