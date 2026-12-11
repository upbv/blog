<?php
// =========================================
// post.php  —  文章详情页
// =========================================
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/content_schema.php';

$id = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: index.php'); exit; }

$pdo = db();
ensure_posts_content_columns($pdo);

// 读取站点设置
function get_post_site_settings(PDO $pdo): array {
    try {
        $rows = $pdo->query("SELECT `key`,`value` FROM site_settings")->fetchAll();
        $map  = [];
        foreach ($rows as $r) $map[$r['key']] = $r['value'];
        return $map;
    } catch (Exception $e) { return []; }
}
$_psite = get_post_site_settings($pdo);
$_pss   = function(string $k, string $default = '') use ($_psite) { return $_psite[$k] ?? $default; };
$stmt = $pdo->prepare(
    'SELECT p.*, c.name AS category_name, col.title AS collection_title
     FROM posts p
     LEFT JOIN categories  c   ON c.id  = p.category_id
     LEFT JOIN collections col ON col.id = p.collection_id
     WHERE p.id = ? AND p.is_published = 1'
);
$stmt->execute([$id]);
$post = $stmt->fetch();
if (!$post) { http_response_code(404); echo '文章不存在'; exit; }

// 正文：优先使用保存时渲染好的 HTML（Markdown 模式），旧文章回退到 content
$post_content_html = (string)($post['content_html'] ?? '');
if ($post_content_html === '') $post_content_html = (string)($post['content'] ?? '');

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function fmt_date(string $d): string { return date('Y.m.d', strtotime($d)); }
?>
<!DOCTYPE html>
<html lang="zh-CN" class="overflow-x-hidden">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" id="themeColorMeta" content="#ffffff">
    <title><?= h($post['title']) ?> | <?= htmlspecialchars($_pss('site_theme_name', '昨夜书'), ENT_QUOTES, 'UTF-8') ?></title>
    <?php if (!empty($_psite['site_favicon_url'])): ?>
    <link rel="icon" href="<?= htmlspecialchars($_psite['site_favicon_url'], ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <script>
        // 必须在样式表之前应用主题，避免深色用户首屏白闪
        (function() {
            var saved = localStorage.getItem('theme');
            var dark = saved === 'dark' ||
                (!saved && window.matchMedia('(prefers-color-scheme: dark)').matches);
            if (dark) {
                document.documentElement.classList.add('dark');
            }
            document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
            var meta = document.getElementById('themeColorMeta');
            if (meta) {
                meta.setAttribute('content', dark ? '#0f0f0f' : '#ffffff');
            }
        })();
    </script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+SC:wght@200;400;700&family=Noto+Serif+SC:wght@500;700&display=swap" rel="stylesheet">
    <style>
        html { color-scheme: light; background-color: #fff; }
        body { font-family: 'Inter', 'Noto Sans SC', sans-serif; background-color: #fff; color: #1a1a1a; }
        html.dark body { background-color: #0f0f0f; color: #e5e5e5; }
        html.dark { color-scheme: dark; background-color: #0f0f0f; }
        /* 首屏图标状态由 CSS 决定，避免脚本执行前图标短暂错位 */
        html.dark #iconSun { display: inline-block; }
        html.dark #iconMoon { display: none; }
        html:not(.dark) #iconSun { display: none; }
        html:not(.dark) #iconMoon { display: inline-block; }
        /* 主题切换过渡：只在切换瞬间启用 */
        html.theme-transition,
        html.theme-transition body,
        html.theme-transition body * {
            transition:
                background-color .3s ease,
                color .3s ease,
                border-color .3s ease,
                fill .3s ease,
                stroke .3s ease,
                box-shadow .3s ease !important;
        }
        @media (prefers-reduced-motion: reduce) {
            html.theme-transition,
            html.theme-transition body,
            html.theme-transition body * { transition: none !important; }
        }
        html.theme-no-transition,
        html.theme-no-transition body,
        html.theme-no-transition body * { transition: none !important; }
        ::view-transition-old(root),
        ::view-transition-new(root) {
            animation-duration: .3s;
            animation-timing-function: cubic-bezier(.4, 0, .2, 1);
        }
        @media (prefers-reduced-motion: reduce) {
            ::view-transition-old(root),
            ::view-transition-new(root) { animation: none; }
        }
        .serif-cn { font-family: 'Noto Serif SC', serif; }
        .prose { line-height: 2; }
        .prose p { margin-bottom: 1.5rem; color: #444; font-weight: 300; }
        html.dark .prose p { color: #aaa; }
        .prose h2 { font-family: 'Noto Serif SC', serif; font-size: 1.5rem; margin: 2.5rem 0 1rem; }
        html.dark .prose h2 { color: #e5e5e5; }
        .prose blockquote { border-left: 2px solid #e4e4e7; padding-left: 1.5rem; color: #71717a; margin: 2rem 0; }
        html.dark .prose blockquote { border-color: #333; color: #888; }
        .prose code { font-family: 'JetBrains Mono', 'Fira Code', monospace; font-size: 0.82em; background: #f4f4f5; color: #e11d48; padding: 2px 6px; border-radius: 3px; }
        html.dark .prose code { background: #1e1e1e; color: #f472b6; }
        .prose pre { background: #18181b; color: #e4e4e7; padding: 1.5rem; border-radius: 4px; overflow-x: auto; margin: 2rem 0; line-height: 1.7; }
        .prose pre code { background: none; color: inherit; padding: 0; font-size: 0.85em; }
        html.dark .prose pre { background: #0a0a0a; border: 1px solid #2a2a2a; }
        .prose ul { list-style: none; padding: 0; margin: 1.5rem 0; }
        .prose ul li { padding-left: 1.2rem; position: relative; margin-bottom: 0.5rem; color: #444; font-weight: 300; }
        .prose ul li::before { content: '—'; position: absolute; left: 0; color: #d4d4d8; }
        html.dark .prose ul li { color: #aaa; }
        html.dark .prose ul li::before { color: #3f3f46; }
        .prose ol { padding-left: 1.5rem; margin: 1.5rem 0; }
        .prose ol li { margin-bottom: 0.5rem; color: #444; font-weight: 300; }
        html.dark .prose ol li { color: #aaa; }
        .prose hr { border: none; border-top: 1px solid #e4e4e7; margin: 3rem 0; }
        html.dark .prose hr { border-color: #2a2a2a; }
        .prose h3 { font-family: 'Noto Serif SC', serif; font-size: 1.15rem; margin: 2rem 0 0.75rem; }
        html.dark .prose h3 { color: #e5e5e5; }
        .prose h1 { font-family: 'Noto Serif SC', serif; font-size: 1.9rem; margin: 2.5rem 0 1rem; }
        .prose img { max-width: 100%; height: auto; margin: 2rem 0; }
        .prose a { text-decoration: underline; text-underline-offset: 3px; }
        .prose table { width: 100%; border-collapse: collapse; margin: 2rem 0; font-size: .9em; }
        .prose th, .prose td { border: 1px solid #e4e4e7; padding: 8px 12px; text-align: left; }
        html.dark .prose th, html.dark .prose td { border-color: #2a2a2a; }
        /* Nav dark */
        html.dark .post-nav { background-color: #0f0f0f; border-color: #1a1a1a; }
        html.dark .post-nav a { color: #e5e5e5; }
        html.dark .post-nav .back-link { color: #888; }
        html.dark .post-nav .back-link:hover { color: #e5e5e5; }
        /* Summary dark */
        html.dark .summary-block { border-color: #2a2a2a; color: #888; }
        /* Cover dark */
        html.dark .cover-bg { background-color: #1a1a1a; }
        /* Footer dark override */
        html.dark .post-footer { background-color: #050505; }
        /* Theme toggle */
        .theme-btn { transition: opacity 0.2s; }
        .theme-btn:hover { opacity: 0.5; }
    </style>
</head>
<body class="selection:bg-zinc-100">

    <!-- 导航 -->
    <nav class="post-nav fixed top-0 w-full flex justify-between items-center px-4 md:px-16 py-3 md:py-8 z-50 bg-white border-b border-zinc-50 transition-colors duration-400">
        <a href="index.php" class="text-xl md:text-3xl font-bold tracking-tighter serif-cn italic text-zinc-900"><?= htmlspecialchars($_pss('site_theme_name', '昨夜书'), ENT_QUOTES, 'UTF-8') ?></a>
        <div class="flex items-center space-x-4 md:space-x-6">
            <!-- 深色模式切换 -->
            <button id="themeToggle" class="theme-btn inline-flex items-center justify-center p-1.5 md:p-2 text-zinc-400" aria-label="切换主题">
                <svg id="iconSun" class="w-[18px] h-[18px] md:w-6 md:h-6 hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707M17.657 17.657l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z"/></svg>
                <svg id="iconMoon" class="w-[18px] h-[18px] md:w-6 md:h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M21 12.79A9 9 0 1111.21 3a7 7 0 009.79 9.79z"/></svg>
            </button>
            <a href="index.php" class="back-link text-[9px] md:text-[10px] tracking-widest uppercase text-zinc-400 hover:text-zinc-900 transition">返回首页</a>
        </div>
    </nav>

    <!-- 文章主体 -->
    <article class="pt-32 pb-32 px-6 md:px-16">
        <div class="max-w-2xl mx-auto">

            <!-- 元信息 -->
            <div class="flex items-center space-x-3 text-[10px] tracking-widest text-zinc-400 uppercase mb-8">
                <span><?= h(fmt_date($post['published_at'])) ?></span>
                <?php if ($post['category_name']): ?>
                <span class="w-4 h-[1px] bg-zinc-200"></span>
                <span><?= h($post['category_name']) ?></span>
                <?php endif; ?>
                <?php if ($post['collection_title']): ?>
                <span class="w-4 h-[1px] bg-zinc-200"></span>
                <span><?= h($post['collection_title']) ?></span>
                <?php endif; ?>
            </div>

            <!-- 标题 -->
            <h1 class="serif-cn text-4xl md:text-5xl leading-tight mb-10">
                <?= h($post['title']) ?>
            </h1>

            <!-- 摘要 -->
            <?php if ($post['summary']): ?>
            <p class="text-zinc-500 text-base font-light leading-relaxed border-l-2 border-zinc-100 pl-6 mb-12">
                <?= h($post['summary']) ?>
            </p>
            <?php endif; ?>

            <!-- 封面 -->
            <?php if ($post['cover_url']): ?>
            <div class="mb-12 aspect-[16/9] overflow-hidden bg-zinc-100">
                <img src="<?= h($post['cover_url']) ?>" alt="<?= h($post['title']) ?>"
                     class="w-full h-full object-cover">
            </div>
            <?php endif; ?>

            <!-- 正文 -->
            <div class="prose text-sm md:text-base">
                <?php if ($post_content_html !== ''): ?>
                    <?= $post_content_html ?>
                <?php else: ?>
                    <p class="text-zinc-400 italic">（文章正文暂未录入）</p>
                <?php endif; ?>
            </div>

        </div>
    </article>

    <!-- 底部
    <footer class="post-footer bg-zinc-950 text-white px-6 md:px-16 py-16 text-center transition-colors duration-400">
        <a href="index.php" class="serif-cn text-2xl italic text-zinc-400 hover:text-white transition">返回首页</a>
    </footer> -->

    <script>
        const html      = document.documentElement;
        const themeBtn  = document.getElementById('themeToggle');
        const iconSun   = document.getElementById('iconSun');
        const iconMoon  = document.getElementById('iconMoon');
        const themeColorMeta = document.getElementById('themeColorMeta');

        function applyTheme(dark) {
            if (dark) {
                html.classList.add('dark');
                document.body.style.backgroundColor = '#0f0f0f';
                document.body.style.color = '#e5e5e5';
                if (iconSun) iconSun.classList.remove('hidden');
                if (iconMoon) iconMoon.classList.add('hidden');
            } else {
                html.classList.remove('dark');
                document.body.style.backgroundColor = '#fff';
                document.body.style.color = '#1a1a1a';
                if (iconSun) iconSun.classList.add('hidden');
                if (iconMoon) iconMoon.classList.remove('hidden');
            }
            html.style.colorScheme = dark ? 'dark' : 'light';
            if (themeColorMeta) {
                themeColorMeta.setAttribute('content', dark ? '#0f0f0f' : '#ffffff');
            }
        }

        function setTheme(dark, persist = true, animate = true) {
            const apply = () => {
                applyTheme(dark);
                if (persist) localStorage.setItem('theme', dark ? 'dark' : 'light');
            };
            const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (animate && !reduceMotion && typeof document.startViewTransition === 'function') {
                html.classList.add('theme-no-transition');
                const done = () => html.classList.remove('theme-no-transition');
                try {
                    const vt = document.startViewTransition(apply);
                    if (vt && vt.finished && typeof vt.finished.then === 'function') {
                        vt.finished.then(done, done);
                    }
                    setTimeout(done, 800);
                    return;
                } catch (e) {
                    done();
                    // 回退到 CSS 过渡
                }
            }
            if (animate && !reduceMotion) {
                html.classList.add('theme-transition');
                apply();
                clearTimeout(window.__themeTransitionTimer);
                window.__themeTransitionTimer = setTimeout(
                    () => html.classList.remove('theme-transition'), 320
                );
            } else {
                apply();
            }
        }

        // 初始主题：不播放切换动画
        const savedTheme  = localStorage.getItem('theme');
        const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        applyTheme(savedTheme === 'dark' || (!savedTheme && prefersDark));

        themeBtn.addEventListener('click', () => {
            setTheme(!html.classList.contains('dark'));
        });

        // 未手动选择时跟随系统；多标签页同步
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
            if (!localStorage.getItem('theme')) setTheme(e.matches, false);
        });
        window.addEventListener('storage', e => {
            if (e.key === 'theme') setTheme(e.newValue === 'dark', false);
        });

    </script>
</body>
</html>
