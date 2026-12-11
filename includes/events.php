<?php
// 异步事件发布：通过集群内的 kafka-bridge 写入 Kafka（topic: blog-events）。
// 失败不阻塞业务，超时时间很短。

function publish_event(array $event): void
{
    // 没有显式配置桥地址时视为未启用 Kafka
    $url = getenv('KAFKA_BRIDGE_URL');
    if (!$url) {
        return;
    }
    $payload = json_encode(
        ['topic' => 'blog-events', 'event' => $event],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($payload === false) {
        return;
    }

    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 800,
                CURLOPT_TIMEOUT_MS     => 1500,
            ]);
            @curl_exec($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'POST',
                    'header'  => "Content-Type: application/json\r\n",
                    'content' => $payload,
                    'timeout' => 1.5,
                ],
            ]);
            @file_get_contents($url, false, $ctx);
        }
    } catch (Throwable $e) {
        // 事件发布失败不影响主流程
    }
}
