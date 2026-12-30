<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

/**
 * Exact-price supplement to Registrar_TldPrices. No general URL or registrar action API.
 * The only POST authenticates. A token lives for one worker slice.
 */
final class Provider
{
    public const PAGE = 200;
    private const LIVE = 'https://api.openprovider.eu/v1';
    private const TEST = 'https://api.sandbox.openprovider.nl/v1';
    private ?string $bearer = null;
    private readonly \Closure $send;

    public function __construct(
        #[\SensitiveParameter] private readonly array $credentials,
        private readonly bool $sandbox,
        ?\Closure $transport = null,
        private readonly ?\Closure $wait = null,
    ) {
        foreach (['username', 'password'] as $key) {
            if (!is_string($credentials[$key] ?? null) || trim($credentials[$key]) === '') {
                throw new \RuntimeException('Registrar credentials are incomplete.');
            }
        }
        $this->send = $transport ?? self::https(...);
    }

    public function page(int $offset, ?int $expected = null): array
    {
        if ($offset < 0 || ($expected !== null && $offset >= $expected)) {
            throw new \InvalidArgumentException('Invalid catalogue cursor.');
        }
        $data = $this->request('/tlds', [
            'status' => 'ACT', 'with_price' => 'true', 'limit' => self::PAGE,
            'offset' => $offset, 'order_by' => 'name', 'order' => 'ASC',
        ]);
        $total = $data['total'] ?? null;
        $rows = $data['results'] ?? null;
        if (!is_int($total) || $total <= $offset || $total > 100000 || ($expected !== null && $total !== $expected)
            || !is_array($rows) || !array_is_list($rows) || count($rows) !== min(self::PAGE, $total - $offset)) {
            throw new \RuntimeException('Incomplete or changing catalogue.');
        }
        $items = [];
        foreach ($rows as $row) {
            $item = Catalogue::item($row);
            if (isset($items[$item['tld']])) {
                throw new \RuntimeException('Duplicate catalogue entry.');
            }
            $items[$item['tld']] = $item;
        }

        return ['items' => $items, 'total' => $total];
    }

    public function quote(string $tld, string $operation, int $years, #[\SensitiveParameter] ?string $existing = null): array
    {
        if (!in_array($operation, Catalogue::OPS, true) || $years < 1 || $years > 100) {
            throw new \InvalidArgumentException('Invalid operation or term.');
        }
        if ($existing !== null && ($operation !== 'renew' || !Renewals::validLabel($existing))) {
            throw new \InvalidArgumentException('Existing name checks are limited to eligible renewals.');
        }
        $data = $this->request('/domains/prices', [
            'domain.name' => $existing ?? 'cfprice' . bin2hex(random_bytes(7)),
            'domain.extension' => substr(Catalogue::name($tld), 1),
            'operation' => $operation === 'register' ? 'create' : $operation,
            'period' => $years,
        ]);
        $price = Catalogue::money($data['price']['reseller'] ?? null);
        $risk = match (true) {
            ($data['is_premium'] ?? null) !== false || !empty($data['premium']) => 'Premium or unknown name classification',
            ($data['is_promotion'] ?? null) !== false || !empty($data['promotion_data']) => 'Promotion or unknown promotion status',
            $price === null => 'Missing account quote',
            default => '',
        };

        return ['cost' => $price, 'years' => $years, 'reason' => $risk];
    }

    private function request(string $path, array $params): array
    {
        $login = $path === '/auth/login';
        $base = $this->sandbox ? self::TEST : self::LIVE;
        $refreshed = false;
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            if (!$login && $this->bearer === null) {
                $auth = $this->request('/auth/login', [
                    'username' => trim($this->credentials['username']),
                    'password' => $this->credentials['password'], 'ip' => '0.0.0.0',
                ]);
                if (!is_string($auth['token'] ?? null) || !preg_match('/^[\x21-\x7E]{1,8192}$/D', $auth['token'])) {
                    throw new \RuntimeException('Authentication failed.');
                }
                $this->bearer = $auth['token'];
            }
            try {
                [$status, $body, $delay] = ($this->send)($base . $path, $params, $login ? null : $this->bearer);
            } catch (\Throwable) {
                $status = 0;
                $delay = null;
            }
            if ($status === 0 || $status === 429 || $status >= 500) {
                $seconds = $delay ?? (1 << $attempt);
                if ($seconds > 2 || ($attempt === 2 && ($status === 429 || $delay !== null))) {
                    throw new RetryLater($delay ?? 60);
                }
                if ($attempt === 2) {
                    break;
                }
                ($this->wait ?? sleep(...))($seconds);
                continue;
            }
            if (!$login && in_array($status, [401, 403], true) && !$refreshed) {
                $this->bearer = null;
                $refreshed = true;
                continue;
            }
            if (!in_array($status, [200, 400], true) || !is_string($body) || !json_validate($body, 32)) {
                throw new \RuntimeException('Invalid provider response.');
            }
            // Preserve JSON decimal lexemes. Skip strings (including escapes) and reject exponent prices in Decimal.
            $body = preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|(-?\d+(?:\.\d+(?:[eE][+-]?\d+)?|[eE][+-]?\d+))~', '"$1"', $body);
            $response = json_decode($body ?? '', true, 32, JSON_THROW_ON_ERROR);
            if (!$login && ($response['code'] ?? null) === 196 && !$refreshed) {
                $this->bearer = null;
                $refreshed = true;
                continue;
            }
            if ($status !== 200 || ($response['code'] ?? null) !== 0 || !empty($response['maintenance'])
                || !empty($response['warnings']) || !is_array($response['data'] ?? null)) {
                throw new \RuntimeException('Provider rejected the price request.');
            }

            return $response['data'];
        }
        throw new \RuntimeException('Provider unavailable after bounded retries.');
    }

    private static function https(string $url, #[\SensitiveParameter] array $params, #[\SensitiveParameter] ?string $bearer): array
    {
        $login = $bearer === null;
        $handle = curl_init($url . ($login ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)));
        $body = '';
        $retry = null;
        $options = [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [$login ? 'Content-Type: application/json' : 'Authorization: Bearer ' . $bearer, 'Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retry): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, 12));
                    $retry = ctype_digit($value) ? (int) $value : max(0, (strtotime($value) ?: time() + 60) - time());
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
                if (strlen($body) + strlen($bytes) > 4194304) {
                    return 0;
                }
                $body .= $bytes;

                return strlen($bytes);
            },
        ];
        if ($login) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($params, JSON_THROW_ON_ERROR);
        }
        if (!curl_setopt_array($handle, $options) || !curl_exec($handle)) {
            return [0, '', null];
        }

        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body, $retry];
    }
}
