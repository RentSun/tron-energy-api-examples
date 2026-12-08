<?php

declare(strict_types=1);

$apiKey = getenv('RENTSUN_API_KEY') ?: '';
$sender = getenv('TRON_SENDER_ADDRESS') ?: '';
$recipientsEnv = getenv('TRON_RECIPIENTS') ?: '';
$recipients = array_values(array_filter(array_map('trim', explode(',', $recipientsEnv)), static fn (string $v): bool => $v !== ''));

if ($apiKey === '' || $sender === '') {
    fwrite(STDERR, "Set RENTSUN_API_KEY and TRON_SENDER_ADDRESS\n");
    exit(1);
}

/**
 * @param  array<string, mixed>|null  $payload
 * @param  array<int, string>  $extraHeaders
 * @return array{status: int, headers: array<string, string>, json: array<string, mixed>}
 */
function rentsunRequest(string $method, string $path, string $apiKey, ?array $payload = null, array $extraHeaders = []): array
{
    $url = 'https://api.rentsun.org/api/v1'.$path;
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Failed to initialize curl');
    }

    $respHeaders = [];
    $headers = array_merge([
        'Authorization: Bearer '.$apiKey,
        'Accept: application/json',
    ], $extraHeaders);

    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $name = strtolower(trim(substr($line, 0, $pos)));
                $respHeaders[$name] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ];
    if ($payload !== null) {
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $errno !== 0) {
        throw new RuntimeException("Transport error ({$errno}): {$err}");
    }
    if ($status >= 300 && $status < 400) {
        throw new RuntimeException("Unexpected redirect HTTP {$status}");
    }

    $ct = strtolower(trim(explode(';', $respHeaders['content-type'] ?? '', 2)[0]));
    $subtype = str_contains($ct, '/') ? explode('/', $ct, 2)[1] : '';
    if ($subtype !== 'json' && ! str_ends_with($subtype, '+json')) {
        throw new RuntimeException("Non-JSON HTTP {$status} ({$ct}): ".substr((string) $body, 0, 200));
    }

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);

    return ['status' => $status, 'headers' => $respHeaders, 'json' => $decoded];
}

function generateUuidV4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

$chunks = $recipients !== []
    ? (function () use ($sender, $recipients, $apiKey): array {
        $res = rentsunRequest('POST', '/estimate/batch', $apiKey, ['sender' => $sender, 'recipients' => $recipients]);
        if ($res['status'] !== 200) {
            throw new RuntimeException('Batch estimate failed: '.json_encode($res['json']));
        }
        echo 'Batch summary: '.json_encode($res['json']['data'])."\n";
        return $res['json']['data']['recommended_energy_chunks'];
    })()
    : [(int) (getenv('ENERGY_AMOUNT') ?: 65000)];

if ($chunks === []) {
    echo "Sender already holds enough Energy; no rental needed.\n";
    exit(0);
}

foreach ($chunks as $energy) {
    $quote = rentsunRequest('GET', '/price?'.http_build_query([
        'energy' => $energy,
        'period' => '1H',
        'address' => $sender,
    ]), $apiKey);
    if ($quote['status'] !== 200) {
        throw new RuntimeException('Quote failed: '.json_encode($quote['json']));
    }

    $totalSun = (int) $quote['json']['data']['total_price'];
    $maxPriceTrx = sprintf('%d.%06d', intdiv($totalSun, 1_000_000), $totalSun % 1_000_000);

    // Persist idempotencyKey and exact savedPayload durably BEFORE sending POST /orders
    $idempotencyKey = 'rentsun-'.generateUuidV4();
    $savedPayload = [
        'address' => $sender,
        'energy' => (int) $energy,
        'period' => '1H',
        'max_price_trx' => $maxPriceTrx,
    ];

    $order = null;
    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $resp = rentsunRequest('POST', '/orders', $apiKey, $savedPayload, ['Idempotency-Key: '.$idempotencyKey]);
            if (in_array($resp['status'], [200, 202], true)) {
                $order = $resp['json']['data'];
                break;
            }
            $code = $resp['json']['error']['code'] ?? null;
            $retryable = $resp['status'] === 429 || $resp['status'] >= 500 || ($resp['status'] === 409 && $code === 'request_in_progress');
            if (! $retryable || $attempt === 4) {
                throw new RuntimeException("Order rejected HTTP {$resp['status']}: ".json_encode($resp['json']));
            }
            $ra = trim($resp['headers']['retry-after'] ?? '');
            $wait = ctype_digit($ra) ? min(30, max(1, (int) $ra)) : min(16, 1 << $attempt);
            sleep($wait);
        } catch (RuntimeException $e) {
            if ($attempt === 4 || str_starts_with($e->getMessage(), 'Order rejected')) {
                throw $e;
            }
            sleep(min(16, 1 << $attempt));
        }
    }

    $terminal = null;
    for ($poll = 0; $poll < 25; $poll++) {
        $check = rentsunRequest('GET', '/orders/'.rawurlencode((string) $order['id']), $apiKey);
        if ($check['status'] === 200) {
            $status = $check['json']['data']['status'];
            if (in_array($status, ['delivered', 'released', 'rejected'], true)) {
                $terminal = $check['json']['data'];
                break;
            }
        }
        sleep(4);
    }
    if ($terminal === null) {
        throw new RuntimeException("Order {$order['id']} still pending; keep polling same ID.");
    }
    echo 'Terminal order: '.json_encode($terminal)."\n";
}
