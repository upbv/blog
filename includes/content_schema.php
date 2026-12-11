<?php
// =========================================
// includes/content_schema.php
// 兼容旧数据库：为 posts 表补齐 Markdown 相关字段
// - content_type: html | markdown
// - content_html: 编辑器保存时渲染好的最终 HTML（Markdown 模式必填）
// 每个请求只检查一次；表不存在或无 ALTER 权限时静默跳过。
// =========================================

function ensure_posts_content_columns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM posts')->fetchAll(PDO::FETCH_COLUMN, 0);
        $add  = [];
        if (!in_array('content_type', $cols, true)) {
            $add[] = "ADD COLUMN content_type VARCHAR(16) NOT NULL DEFAULT 'html' AFTER content";
        }
        if (!in_array('content_html', $cols, true)) {
            $add[] = "ADD COLUMN content_html LONGTEXT NULL AFTER content_type";
        }
        if ($add) {
            $pdo->exec('ALTER TABLE posts ' . implode(', ', $add));
        }
    } catch (Throwable $e) {
        // posts 表尚未创建或数据库账号无 ALTER 权限时忽略
    }
}
