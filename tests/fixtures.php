<?php

declare(strict_types=1);

use ClientFence\Mod\Oppricing\Provider;

final class Checks
{
    public int $count = 0;

    public function same(mixed $want, mixed $actual, string $label): void
    {
        if ($want !== $actual) {
            throw new RuntimeException($label . ' failed, expected ' . json_encode($want) . ', got ' . json_encode($actual));
        }
        ++$this->count;
    }

    public function rejects(callable $call, string $label, string $class = Throwable::class): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                throw new RuntimeException($label . ' unexpected exception ' . $e::class);
            }
            ++$this->count;

            return;
        }
        throw new RuntimeException($label . ' was accepted');
    }
}

function fixtureRow(string $name = 'example', string $currency = 'GBP', int $min = 1): array
{
    $price = static fn (int $value) => ['reseller' => ['currency' => $currency, 'price' => $value],
        'product' => ['currency' => 'EUR', 'price' => 995]];
    $terms = ['min_period' => $min, 'max_period' => 10];

    return $terms + [
        'name' => $name, 'status' => 'ACT', 'renew_available' => true, 'transfer_available' => true,
        'prices' => $terms + ['create_price' => $price(10 + 12 * ($min - 1)), 'renew_price' => $price(12 * $min),
            'transfer_price' => $price(7), 'setup_price' => $price(0)],
    ];
}

function response(array $data): array
{
    return [200, json_encode(['code' => 0, 'data' => $data], JSON_THROW_ON_ERROR), null];
}

function fakeProvider(Closure $transport): Provider
{
    return new Provider(['username' => 'synthetic', 'password' => bin2hex(random_bytes(12))], true, $transport, static fn () => null);
}

function fixtureTransport(array $catalogue, ?Closure $custom = null): Closure
{
    return static function (string $url, array $params, ?string $bearer) use ($catalogue, $custom): array {
        $path = parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_HOST) !== 'api.sandbox.openprovider.nl' || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new LogicException('Wrong environment.');
        }
        if ($path === '/v1/auth/login') {
            return response(['token' => 'synthetic']);
        }
        if ($bearer !== 'synthetic') {
            throw new LogicException('Invalid test bearer.');
        }
        if ($path === '/v1/tlds') {
            return response(['results' => array_slice($catalogue, $params['offset'], $params['limit']), 'total' => count($catalogue)]);
        }
        if ($path !== '/v1/domains/prices') {
            throw new LogicException('Unexpected request.');
        }
        $period = $params['period'];
        $raw = match ($params['operation']) {
            'create' => 10 + 12 * ($period - 1), 'renew' => 12 * $period, 'transfer' => 7,
        };
        $data = ['is_premium' => false, 'is_promotion' => false,
            'price' => ['reseller' => ['currency' => $catalogue[0]['prices']['create_price']['reseller']['currency'], 'price' => $raw]]];

        return response($custom ? $custom($data, $params) : $data);
    };
}
