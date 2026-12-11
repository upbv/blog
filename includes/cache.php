<?php
// Redis 缓存助手（Predis）。Redis 不可用时自动降级，不影响页面访问。

function redis_client(): ?Predis\Client
{
    static $client = false;
    if ($client !== false) {
        return $client;
    }

    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) {
        $client = null;
        return null;
    }

    // 没有显式配置 REDIS_HOST 时视为未启用缓存
    $host = getenv('REDIS_HOST');
    if (!$host) {
        $client = null;
        return null;
    }

    require_once $autoload;

    $params = [
        'scheme' => 'tcp',
        'host'   => $host,
        'port'   => (int)(getenv('REDIS_PORT') ?: 6379),
        'timeout' => 0.5,
        'read_write_timeout' => 0.5,
    ];
    $pass = getenv('REDIS_PASSWORD') ?: '';
    if ($pass !== '') {
        $params['password'] = $pass;
    }

    try {
        $c = new Predis\Client($params);
        $c->ping();
        $client = $c;
    } catch (Throwable $e) {
        $client = null;
    }
    return $client;
}

function cache_get_raw(string $key): ?string
{
    $c = redis_client();
    if (!$c) {
        return null;
    }
    try {
        $v = $c->get($key);
        return $v === null ? null : (string)$v;
    } catch (Throwable $e) {
        return null;
    }
}

function cache_set_raw(string $key, string $value, int $ttl = 30): bool
{
    $c = redis_client();
    if (!$c) {
        return false;
    }
    try {
        $c->setex($key, $ttl, $value);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function cache_del_prefix(string $prefix): void
{
    $c = redis_client();
    if (!$c) {
        return;
    }
    try {
        $keys = $c->keys($prefix . '*');
        if (!empty($keys)) {
            $c->del($keys);
        }
    } catch (Throwable $e) {
        // 忽略缓存失效失败，靠 TTL 兜底
    }
}
