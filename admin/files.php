<?php
// =========================================
// admin/files.php — 文件管理
// =========================================
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cache.php';
auth_check();
cache_del_prefix('blog:page:');

// 提升上传限制（在 php.ini 允许的范围内动态设置）
@ini_set('upload_max_filesize', '512M');
@ini_set('post_max_size',       '520M');
@ini_set('max_execution_time',  '600');
@ini_set('memory_limit',        '512M');

// ---- 修复：确保 uploads 目录存在，防止 realpath() 返回 false 导致 base_dir = "/" ----
$uploads_path = __DIR__ . '/../uploads';
if (!is_dir($uploads_path)) {
    mkdir($uploads_path, 0755, true);
}
$base_dir = realpath($uploads_path);
if (!$base_dir || $base_dir === DIRECTORY_SEPARATOR) {
    die('uploads 目录配置错误，请检查服务器路径设置。');
}
$base_dir .= DIRECTORY_SEPARATOR;

// POST 表单也允许携带当前路径，避免表单提交时丢失 ?path=
$rel       = trim($_GET['path'] ?? $_POST['path'] ?? '', '/\\');
// 安全：防止路径穿越
$target    = realpath($base_dir . $rel);
if (!$target || strpos($target . DIRECTORY_SEPARATOR, $base_dir) !== 0) {
    $target = $base_dir;
    $rel    = '';
}
$target .= is_dir($target) ? '' : '';

// 上一级目录（用于「..」拖拽目标）
$parent_rel = '';
if ($rel !== '') {
    $parts = explode('/', $rel);
    array_pop($parts);
    $parent_rel = implode('/', $parts);
}

// ---- 操作处理 ----
$msg = $err = '';

// 删除音乐文件（来自 settings.php 的 AJAX 请求）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_music') {
    header('Content-Type: application/json; charset=utf-8');
    $filename = basename(trim($_POST['filename'] ?? ''));
    if (!$filename) { echo json_encode(['error' => '文件名不能为空']); exit; }
    $path = realpath($base_dir . 'music' . DIRECTORY_SEPARATOR . $filename);
    if (!$path || strpos($path, $base_dir) !== 0 || !is_file($path)) {
        echo json_encode(['error' => '文件不存在']); exit;
    }
    if (unlink($path)) {
        echo json_encode(['ok' => true]);
    } else {
        echo json_encode(['error' => '删除失败']);
    }
    exit;
}

// 上传文件（AJAX）：成功静默返回 200，失败返回 400 + 错误详情
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['upload'])) {
    $dir    = is_dir($target) ? $target : $base_dir;
    $errors = [];
    foreach ($_FILES['upload']['name'] as $i => $name) {
        $code = $_FILES['upload']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($code !== UPLOAD_ERR_OK) {
            $errors[] = basename($name) . '：' . upload_err_msg($code);
            continue;
        }
        // 允许中文等 Unicode 字母/数字，避免中文文件名被替换成下划线
        $safe = preg_replace('/[^\p{L}\p{N}._\-]/u', '_', basename($name));
        if ($safe === null || $safe === '' || $safe === '.' || $safe === '..') {
            $safe = 'file_' . time();
        }
        $dest = $dir . DIRECTORY_SEPARATOR . $safe;
        // 避免覆盖
        if (file_exists($dest)) {
            $info = pathinfo($safe);
            $safe = $info['filename'] . '_' . time() . '.' . ($info['extension'] ?? 'bin');
            $dest = $dir . DIRECTORY_SEPARATOR . $safe;
        }
        if (!move_uploaded_file($_FILES['upload']['tmp_name'][$i], $dest)) {
            $errors[] = basename($name) . '：保存失败，请检查服务器 uploads 目录写权限';
        }
    }
    if ($errors) {
        http_response_code(400);
        echo implode("\n", $errors);
    } else {
        echo 'OK';
    }
    exit;
}

// =========================================
// 分片上传 API（大文件断点续传）
//   动作：upload_init / upload_chunk / upload_status / upload_finish / upload_cancel
//   分片和会话数据保存在项目根的 .upload_tmp/（nginx 已拒绝访问点开头路径）
// =========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && is_string($_POST['action'])
    && strpos($_POST['action'], 'upload_') === 0) {
    ob_start(); // 防止杂散输出污染 JSON

    $json_out = function (array $data, int $code = 200) {
        if (ob_get_level()) ob_end_clean();
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };

    $action  = (string)$_POST['action'];
    $sess_id = isset($_POST['id']) ? (string)$_POST['id'] : '';
    if (!preg_match('/^[a-f0-9]{16,80}$/', $sess_id)) {
        $json_out(['error' => '上传会话 ID 不合法'], 400);
    }

    // 临时目录优先放项目根的隐藏目录；若项目根不可写，退回 uploads/.upload_tmp。
    // 两处都是点开头路径，nginx 的 `location ~ /\.` 规则会拒绝外部访问。
    $tmp_root = null;
    foreach ([__DIR__ . '/../.upload_tmp', __DIR__ . '/../uploads/.upload_tmp'] as $cand) {
        if (!is_dir($cand)) @mkdir($cand, 0755, true);
        if (is_dir($cand) && is_writable($cand)) { $tmp_root = $cand; break; }
    }
    if ($tmp_root === null) {
        $json_out(['error' => '无法创建临时上传目录'], 500);
    }
    $sess_dir  = $tmp_root . '/' . $sess_id;
    $meta_file = $sess_dir . '/meta.json';

    $read_meta = function () use ($meta_file): ?array {
        if (!is_file($meta_file)) return null;
        $raw = @file_get_contents($meta_file);
        if ($raw === false) return null;
        $m = json_decode($raw, true);
        return is_array($m) ? $m : null;
    };

    $chunk_count = function (array $meta): int {
        return (int)ceil((int)$meta['size'] / (int)$meta['chunk_size']);
    };
    $expected_len = function (array $meta, int $i): int {
        return min((int)$meta['chunk_size'], (int)$meta['size'] - $i * (int)$meta['chunk_size']);
    };
    $received_bytes = function (array $meta) use ($sess_dir): int {
        $total = 0;
        foreach (glob($sess_dir . '/chunk_*') ?: [] as $f) {
            if (is_file($f)) $total += (int)filesize($f);
        }
        return $total;
    };
    $missing_chunks = function (array $meta) use ($sess_dir, $chunk_count, $expected_len): array {
        $missing = [];
        $count = $chunk_count($meta);
        for ($i = 0; $i < $count; $i++) {
            $f = sprintf('%s/chunk_%06d', $sess_dir, $i);
            if (!is_file($f) || (int)filesize($f) !== $expected_len($meta, $i)) {
                $missing[] = $i;
            }
        }
        return $missing;
    };
    $rm_tree = function (string $dir): void {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    };

    // ---- 初始化（可重复调用；返回服务器已有的分片，实现续传） ----
    if ($action === 'upload_init') {
        // 顺手清理超过 24 小时的残留会话
        foreach (glob($tmp_root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (basename($d) === $sess_id) continue;
            if (!preg_match('/^[a-f0-9]{16,80}$/', basename($d))) continue;
            $t = @filemtime($d);
            if ($t !== false && $t < time() - 86400) $rm_tree($d);
        }

        $name       = trim((string)($_POST['name'] ?? ''));
        $size       = (int)($_POST['size'] ?? 0);
        $chunk_size = (int)($_POST['chunk_size'] ?? 0);
        if ($name === '' || strlen($name) > 255) { // 255 字节，ext4 文件名上限
            $json_out(['error' => '文件名不合法或过长'], 400);
        }
        if ($size < 0 || $size > 2 * 1024 * 1024 * 1024) {
            $json_out(['error' => '文件大小不合法（上限 2GB）'], 400);
        }
        if ($chunk_size < 64 * 1024 || $chunk_size > 64 * 1024 * 1024) {
            $json_out(['error' => '分片大小不合法'], 400);
        }
        // 开始上传时所在的目录（已在上方校验过，$rel 越界时会回退为 ''）
        $dir_full = realpath($base_dir . $rel);
        if (!$dir_full || strpos($dir_full . DIRECTORY_SEPARATOR, $base_dir) !== 0 || !is_dir($dir_full)) {
            $json_out(['error' => '目标目录不存在或越界'], 400);
        }

        $meta = $read_meta();
        if ($meta) {
            if ((string)($meta['name'] ?? '') !== $name
                || (int)($meta['size'] ?? 0) !== $size
                || (int)($meta['chunk_size'] ?? 0) !== $chunk_size) {
                $json_out(['error' => '上传会话与文件信息不一致', 'conflict' => true], 409);
            }
        } else {
            if (!is_dir($sess_dir) && !@mkdir($sess_dir, 0755, true) && !is_dir($sess_dir)) {
                $json_out(['error' => '无法创建上传会话'], 500);
            }
            $meta = [
                'name'       => $name,
                'size'       => $size,
                'chunk_size' => $chunk_size,
                'dir_rel'    => $rel,
                'created'    => time(),
            ];
            if (@file_put_contents($meta_file, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false) {
                $json_out(['error' => '无法写入上传会话'], 500);
            }
        }
        @touch($sess_dir);
        $json_out([
            'ok'             => true,
            'missing'        => $missing_chunks($meta),
            'received_bytes' => $received_bytes($meta),
            'chunk_size'     => (int)$meta['chunk_size'],
        ]);
    }

    // ---- 查询进度 ----
    if ($action === 'upload_status') {
        $meta = $read_meta();
        if (!$meta) $json_out(['ok' => true, 'exists' => false]);
        $json_out([
            'ok'             => true,
            'exists'         => true,
            'missing'        => $missing_chunks($meta),
            'received_bytes' => $received_bytes($meta),
        ]);
    }

    // ---- 上传一个分片（重复上传同一分片会覆盖，天然幂等） ----
    if ($action === 'upload_chunk') {
        $meta = $read_meta();
        if (!$meta) $json_out(['error' => '上传会话不存在或已过期，请重新选择文件'], 404);

        $index = (int)($_POST['index'] ?? -1);
        $count = $chunk_count($meta);
        if ($index < 0 || $index >= $count) {
            $json_out(['error' => '分片序号不合法'], 400);
        }
        if (empty($_FILES['chunk']) || !isset($_FILES['chunk']['error'])) {
            $json_out(['error' => '未收到分片数据'], 400);
        }
        $code = (int)$_FILES['chunk']['error'];
        if ($code !== UPLOAD_ERR_OK) {
            $json_out(['error' => '分片上传中断：' . upload_err_msg($code)], 400);
        }
        $fsize    = (int)$_FILES['chunk']['size'];
        $expected = $expected_len($meta, $index);
        if ($fsize !== $expected) {
            $json_out(['error' => '分片大小不符（期望 ' . $expected . '，实际 ' . $fsize . '）'], 400);
        }
        $dest = sprintf('%s/chunk_%06d', $sess_dir, $index);
        if (!@move_uploaded_file($_FILES['chunk']['tmp_name'], $dest)) {
            $json_out(['error' => '分片保存失败'], 500);
        }
        @touch($sess_dir);
        $json_out(['ok' => true, 'received_bytes' => $received_bytes($meta)]);
    }

    // ---- 合并分片，落成正式文件 ----
    if ($action === 'upload_finish') {
        $lock_fp = @fopen($sess_dir . '/lock', 'c');
        if (!$lock_fp || !flock($lock_fp, LOCK_EX)) {
            $json_out(['error' => '服务器繁忙，请稍后重试'], 500);
        }
        // 拿到锁后重新读取，避免并发 finish
        $meta = $read_meta();
        if (!$meta) {
            $json_out(['error' => '上传会话不存在或已过期'], 404);
        }
        $missing = $missing_chunks($meta);
        if ($missing) {
            $json_out([
                'error'          => '仍有 ' . count($missing) . ' 个分片未上传',
                'missing'        => $missing,
                'received_bytes' => $received_bytes($meta),
            ], 409);
        }
        $dir_full = realpath($base_dir . (string)($meta['dir_rel'] ?? ''));
        if (!$dir_full || strpos($dir_full . DIRECTORY_SEPARATOR, $base_dir) !== 0 || !is_dir($dir_full)) {
            $json_out(['error' => '目标目录不存在或越界'], 400);
        }

        $safe = preg_replace('/[^\p{L}\p{N}._\-]/u', '_', basename((string)$meta['name']));
        if ($safe === null || $safe === '' || $safe === '.' || $safe === '..') {
            $safe = 'file_' . time();
        }
        $dest = $dir_full . DIRECTORY_SEPARATOR . $safe;
        if (file_exists($dest)) {
            $info = pathinfo($safe);
            $safe = $info['filename'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2)) . '.' . ($info['extension'] ?? 'bin');
            $dest = $dir_full . DIRECTORY_SEPARATOR . $safe;
        }

        $tmp_out = $sess_dir . '/assembled.tmp';
        $out     = @fopen($tmp_out, 'wb');
        if (!$out) {
            $json_out(['error' => '无法创建合并临时文件'], 500);
        }
        $ok    = true;
        $count = $chunk_count($meta);
        for ($i = 0; $i < $count; $i++) {
            $in = @fopen(sprintf('%s/chunk_%06d', $sess_dir, $i), 'rb');
            if (!$in || stream_copy_to_stream($in, $out) === false) {
                $ok = false;
                if ($in) fclose($in);
                break;
            }
            fclose($in);
        }
        fflush($out);
        fclose($out);
        if (!$ok || (int)filesize($tmp_out) !== (int)$meta['size']) {
            @unlink($tmp_out);
            $json_out(['error' => '合并分片失败，请继续上传后重试'], 500);
        }
        if (!@rename($tmp_out, $dest)) {
            // 跨文件系统兜底
            if (!@copy($tmp_out, $dest)) {
                @unlink($tmp_out);
                $json_out(['error' => '文件保存失败'], 500);
            }
            @unlink($tmp_out);
        }
        @chmod($dest, 0644);
        $rm_tree($sess_dir);
        cache_del_prefix('blog:page:');
        $json_out(['ok' => true, 'filename' => $safe, 'size' => (int)$meta['size']]);
    }

    // ---- 放弃上传，清理会话 ----
    if ($action === 'upload_cancel') {
        $rm_tree($sess_dir);
        $json_out(['ok' => true]);
    }

    $json_out(['error' => '未知操作'], 400);
}

// 内部拖拽移动文件/文件夹（AJAX）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'move') {
    header('Content-Type: application/json; charset=utf-8');
    $src_rel = trim($_POST['src'] ?? '', '/\\');
    $dst_rel = trim($_POST['dst'] ?? '', '/\\');

    $src     = $src_rel !== '' ? realpath($base_dir . $src_rel) : false;
    $dst_dir = $dst_rel !== '' ? realpath($base_dir . $dst_rel) : rtrim($base_dir, '/\\');

    if (!$src || !$dst_dir || !is_dir($dst_dir)) {
        http_response_code(400);
        echo json_encode(['error' => '源文件或目标文件夹不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $src_n  = rtrim(str_replace('\\', '/', $src), '/');
    $dst_n  = rtrim(str_replace('\\', '/', $dst_dir), '/');
    $base_n = rtrim(str_replace('\\', '/', $base_dir), '/');
    if ($src_n === $base_n
        || strpos($src_n . '/', $base_n . '/') !== 0
        || strpos($dst_n . '/', $base_n . '/') !== 0) {
        http_response_code(400);
        echo json_encode(['error' => '路径越界'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (is_dir($src) && ($dst_n === $src_n || strpos($dst_n . '/', $src_n . '/') === 0)) {
        http_response_code(400);
        echo json_encode(['error' => '不能把文件夹移动到自身或其子目录'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $parent = rtrim(str_replace('\\', '/', dirname($src)), '/');
    if ($parent === $dst_n) {
        echo json_encode(['ok' => true, 'noop' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $dest = $dst_dir . DIRECTORY_SEPARATOR . basename($src);
    if (file_exists($dest)) {
        http_response_code(400);
        echo json_encode(['error' => '目标位置已存在同名文件/文件夹'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (@rename($src, $dest)) {
        cache_del_prefix('blog:page:');
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    } else {
        $e = error_get_last();
        http_response_code(500);
        echo json_encode(['error' => '移动失败：' . ($e['message'] ?? '未知错误')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function upload_err_msg(int $code): string {
    $map = [
        UPLOAD_ERR_INI_SIZE   => '文件超过服务器 upload_max_filesize 限制',
        UPLOAD_ERR_FORM_SIZE  => '文件超过表单大小限制',
        UPLOAD_ERR_PARTIAL    => '文件只上传了一部分（网络中断？）',
        UPLOAD_ERR_NO_FILE    => '未收到文件内容',
        UPLOAD_ERR_NO_TMP_DIR => '服务器临时目录缺失',
        UPLOAD_ERR_CANT_WRITE => '服务器无法写入临时文件',
        UPLOAD_ERR_EXTENSION  => 'PHP 扩展中止了上传',
    ];
    return $map[$code] ?? ('未知错误（code=' . $code . '）');
}

// 新建文件夹（提示创建结果，并说明是否会在前台展示）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['mkdir'])) {
    $dir  = is_dir($target) ? $target : $base_dir;
    // 允许中文等 Unicode 字母/数字；空格、斜杠等仍会被替换
    $name = preg_replace('/[^\p{L}\p{N}._\-]/u', '_', trim($_POST['mkdir']));
    $msg  = '';
    if ($name === null || $name === '' || $name === '.' || $name === '..') {
        $msg = '创建失败：文件夹名不合法';
    } else {
        $np = $dir . DIRECTORY_SEPARATOR . $name;
        if (is_dir($np)) {
            $msg = '创建失败：文件夹已存在';
        } elseif (!@mkdir($np, 0755)) {
            $msg = '创建失败：无法写入目录（' . $name . '）';
        } else {
            $msg = '文件夹已创建';
        }
    }
    header('Location: files.php?path=' . urlencode($rel) . '&msg=' . urlencode($msg)); exit;
}

// 删除
if (!empty($_GET['delete'])) {
    $item = realpath($base_dir . trim($_GET['delete'], '/\\'));
    if ($item && strpos($item . DIRECTORY_SEPARATOR, $base_dir) === 0 && $item !== rtrim($base_dir, '/\\')) {
        if (is_dir($item)) {
            // 递归删除
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($item, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) $f->isDir() ? rmdir($f) : unlink($f);
            rmdir($item);
        } else {
            unlink($item);
        }
        $msg = '已删除';
    }
    header('Location: files.php?path=' . urlencode($rel) . '&msg=' . urlencode($msg)); exit;
}

// 重命名
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['rename_path']) && isset($_POST['rename_to'])) {
    $old_rel  = trim($_POST['rename_path'], '/\\');
    $new_name = trim($_POST['rename_to']);
    // 安全校验：新名称不含路径分隔符，不为空
    if ($new_name && !preg_match('/[\/\\\\]/', $new_name)) {
        $old_full = realpath($base_dir . $old_rel);
        if ($old_full && strpos($old_full . DIRECTORY_SEPARATOR, $base_dir) === 0) {
            $dir_part = dirname($old_full);
            $new_full = $dir_part . DIRECTORY_SEPARATOR . $new_name;
            if (!file_exists($new_full)) {
                if (@rename($old_full, $new_full)) {
                    $msg = '重命名成功';
                } else {
                    $err = '重命名失败：' . (error_get_last()['message'] ?? '未知错误');
                }
            } else {
                $err = '目标名称已存在';
            }
        } else {
            $err = '源文件不存在或路径越界（路径：' . htmlspecialchars($old_rel) . '）';
        }
    } else {
        $err = '文件名不合法';
    }
    $redirect_msg = $err ?: $msg;
    $redirect_rel = isset($_POST['current_path']) ? trim($_POST['current_path'], '/\\') : $rel;
    header('Location: files.php?path=' . urlencode($redirect_rel) . '&msg=' . urlencode($redirect_msg)); exit;
}

// 下载
if (!empty($_GET['download'])) {
    $item = realpath($base_dir . trim($_GET['download'], '/\\'));
    if ($item && strpos($item . DIRECTORY_SEPARATOR, $base_dir) === 0 && is_file($item)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode(basename($item)) . '"');
        header('Content-Length: ' . filesize($item));
        readfile($item);
        exit;
    }
}

// ---- 读取目录内容 ----
$items = [];
if (is_dir($target)) {
    foreach (scandir($target) as $name) {
        if ($name === '.' || $name === '..' || $name[0] === '.') continue; // 隐藏点开头的内部目录/文件
        $full   = $target . DIRECTORY_SEPARATOR . $name;
        $is_dir = is_dir($full);
        $sub    = $rel ? $rel . '/' . $name : $name;
        // 计算公开URL（相对于 document_root）
        $doc_root_n    = rtrim(realpath($_SERVER['DOCUMENT_ROOT']), '/\\');
        $proj_root_n   = rtrim(realpath(__DIR__ . '/..'), '/\\');
        $uploads_root  = $proj_root_n . '/uploads';
        $file_full_n   = rtrim(realpath($full) ?: $full, '/\\');
        if (strpos($file_full_n, $doc_root_n) === 0) {
            $pub_url = str_replace('\\', '/', substr($file_full_n, strlen($doc_root_n)));
        } else {
            $pub_url = '/uploads/' . ltrim($sub, '/');
        }
        $items[] = [
            'name'       => $name,
            'is_dir'     => $is_dir,
            'size'       => $is_dir ? null : filesize($full),
            'mtime'      => filemtime($full),
            'path'       => $sub,
            'ext'        => $is_dir ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'public_url' => $is_dir ? '' : $pub_url,
        ];
    }
    usort($items, function($a, $b) { return $b['is_dir'] <=> $a['is_dir'] ?: strcmp($a['name'], $b['name']); });
}

// ---- 面包屑 ----
$breadcrumbs = [['label'=>'uploads','path'=>'']];
if ($rel) {
    $parts = explode('/', $rel);
    $acc   = '';
    foreach ($parts as $p) {
        $acc .= ($acc ? '/' : '') . $p;
        $breadcrumbs[] = ['label'=>$p,'path'=>$acc];
    }
}

/**
 * 移动端文件名缩略：超过 $max 个字符时，保留首 $keep 位 + ✳ + 末 $keep 位 + 扩展名
 * 文件夹名同理但无扩展名部分
 */
function short_name(string $name, int $max = 20, int $keep = 6): string {
    // 不依赖 mbstring：用 PCRE 按 UTF-8 字符拆分，服务器未装 mbstring 时也不会 500
    $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) $chars = str_split($name); // 非法 UTF-8 时退回按字节处理
    if (count($chars) <= $max) return htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

    $dot = strrpos($name, '.');
    if ($dot !== false && $dot > 0) {
        $base = substr($name, 0, $dot);
        $ext  = substr($name, $dot); // 含点，如 .zip
    } else {
        $base = $name;
        $ext  = '';
    }
    $base_chars = preg_split('//u', $base, -1, PREG_SPLIT_NO_EMPTY);
    if ($base_chars === false) $base_chars = str_split($base);
    $short = implode('', array_slice($base_chars, 0, $keep))
           . '✳'
           . implode('', array_slice($base_chars, -$keep))
           . $ext;
    return htmlspecialchars($short, ENT_QUOTES, 'UTF-8');
}

function fmt_size(int $b): string {
    if ($b < 1024)       return $b . ' B';
    if ($b < 1048576)    return round($b/1024,1) . ' KB';
    return round($b/1048576,1) . ' MB';
}

$img_exts = ['jpg','jpeg','png','gif','webp','svg','ico','bmp','tif','tiff','avif','heic'];

// ---- 文件类型辅助函数 ----
function file_type_category(string $ext): string {
    $cats = [
        'vid'  => ['mp4','webm','mov','avi','mkv','flv','m4v','wmv','ogv'],
        'aud'  => ['mp3','wav','ogg','flac','aac','m4a','opus','wma'],
        'pdf'  => ['pdf'],
        'doc'  => ['doc','docx','odt','rtf','txt','md'],
        'xls'  => ['xls','xlsx','ods','csv'],
        'ppt'  => ['ppt','pptx','odp','key'],
        'zip'  => ['zip','rar','7z','tar','gz','bz2','xz','tgz','dmg','iso'],
        'code' => ['js','ts','jsx','tsx','py','php','java','c','cpp','cs','go','rs','rb','sh','bash','html','htm','css','scss','json','xml','yaml','yml','toml','sql','vue','dart','kt','swift'],
        'font' => ['ttf','otf','woff','woff2','eot'],
    ];
    foreach ($cats as $cat => $exts) {
        if (in_array($ext, $exts)) return $cat;
    }
    return 'other';
}
function file_type_bg(string $ext): string {
    $map = [
        'img'=>'#f5f3ff','vid'=>'#fff1f2','aud'=>'#ecfdf5','pdf'=>'#fff7ed',
        'doc'=>'#eff6ff','xls'=>'#f0fdf4','ppt'=>'#fff7ed','zip'=>'#fafafa',
        'code'=>'#fefce8','font'=>'#fdf4ff','other'=>'#f4f4f5',
    ];
    $cat = file_type_category($ext);
    return $map[$cat] ?? '#f4f4f5';
}
function file_type_color(string $ext): string {
    $map = [
        'img'=>'#7c3aed','vid'=>'#dc2626','aud'=>'#059669','pdf'=>'#ea580c',
        'doc'=>'#2563eb','xls'=>'#16a34a','ppt'=>'#ea580c','zip'=>'#525252',
        'code'=>'#ca8a04','font'=>'#a21caf','other'=>'#71717a',
    ];
    $cat = file_type_category($ext);
    return $map[$cat] ?? '#71717a';
}
function file_type_svg(string $ext): string {
    $cat = file_type_category($ext);
    $color = file_type_color($ext);
    $svgs = [
        'vid'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 10l4.553-2.069A1 1 0 0121 8.87v6.26a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>',
        'aud'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19V6l12-3v13M9 19c0 1.105-1.343 2-3 2s-3-.895-3-2 1.343-2 3-2 3 .895 3 2zm12-3c0 1.105-1.343 2-3 2s-3-.895-3-2 1.343-2 3-2 3 .895 3 2zM9 10l12-3"/></svg>',
        'pdf'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>',
        'doc'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>',
        'xls'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 10h18M3 14h18M10 3v18M3 3h18v18H3z"/></svg>',
        'ppt'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18v12a1 1 0 01-1 1H4a1 1 0 01-1-1V4z"/></svg>',
        'zip'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"/></svg>',
        'code' => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/></svg>',
        'font' => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-3-3v6m-7 3h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>',
        'img'  => '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
        'other'=> '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>',
    ];
    $svg = $svgs[$cat] ?? $svgs['other'];
    return str_replace('stroke="currentColor"', 'stroke="' . $color . '"', $svg);
}

$page_title = '文件管理';
require '_layout.php';
?>

<?php if (!empty($_GET['msg'])): ?>
<div class="alert-success"><?= htmlspecialchars($_GET['msg']) ?></div>
<?php endif; ?>

<style>
  .admin-move-row { cursor: grab; }
  .admin-move-row.is-dragging { opacity: .45; }
  .admin-drop-hover td { background-color: #f4f4f5 !important; }
  .admin-crumb-drop.admin-drop-hover { outline: 1px dashed #a1a1aa; outline-offset: 2px; }
</style>

<!-- 面包屑 + 操作栏 -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
  <nav class="flex items-center flex-wrap gap-1 text-sm">
    <?php foreach ($breadcrumbs as $i => $bc): ?>
      <?php if ($i < count($breadcrumbs)-1): ?>
        <a href="files.php?path=<?= urlencode($bc['path']) ?>"
           class="admin-drop-dir admin-crumb-drop text-zinc-400 hover:text-zinc-900 transition"
           data-drop-dir="<?= htmlspecialchars($bc['path'], ENT_QUOTES, 'UTF-8') ?>"
           title="拖到这里可移到该目录"><?= htmlspecialchars($bc['label']) ?></a>
        <span class="text-zinc-300">/</span>
      <?php else: ?>
        <span class="text-zinc-800 font-medium"><?= htmlspecialchars($bc['label']) ?></span>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <div class="flex gap-2 flex-wrap">
    <!-- 新建文件夹 -->
    <form method="POST" class="flex gap-1">
      <input type="hidden" name="path" value="<?= htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') ?>">
      <input type="text" name="mkdir" placeholder="新建文件夹" class="field text-xs py-2 w-32">
      <button type="submit" class="btn-outline text-xs py-2 px-3">创建</button>
    </form>
    <!-- 上传 -->
    <label class="btn-primary cursor-pointer text-xs" id="uploadLabel">
      <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
      上传文件
      <input type="file" name="upload[]" multiple class="hidden" id="fileUploadInput">
    </label>
  </div>
</div>

<!-- 拖放区 -->
<div id="fileDropzone"
     class="mb-4 border-2 border-dashed border-zinc-200 bg-zinc-50 rounded text-center py-8 transition-colors"
     ondragover="event.preventDefault();this.classList.add('border-zinc-500','bg-zinc-100')"
     ondragleave="this.classList.remove('border-zinc-500','bg-zinc-100')"
     ondrop="handleDrop(event)">
  <svg class="w-7 h-7 mx-auto text-zinc-300 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
  </svg>
  <p class="text-xs text-zinc-400">拖拽文件到此处，或点击上方「上传文件」</p>
</div>

<!-- 上传进度区 -->
<div id="uploadProgressArea" class="hidden mb-4 bg-white border border-zinc-200 p-4 space-y-3">
  <div class="flex items-center justify-between">
    <span class="text-[10px] text-zinc-400 tracking-widest uppercase">上传进度</span>
    <span id="uploadStatusText" class="text-[11px] text-zinc-500"></span>
  </div>
  <div class="w-full bg-zinc-100 h-1.5 overflow-hidden">
    <div id="uploadTotalBar" class="h-full bg-zinc-900 transition-all duration-150" style="width:0%"></div>
  </div>
  <div id="uploadFileList" class="space-y-2 max-h-52 overflow-y-auto pt-1"></div>
  <p class="text-[10px] text-zinc-400 leading-relaxed">
    大文件会分片上传（每片 4MB），网络中断会自动重试；中途停止或关闭页面后，重新选择同一个文件即可从已上传的位置续传。
    文件会保存到开始上传时所在的文件夹。
  </p>
</div>

<!-- 文件列表 -->
<p class="mb-2 text-[10px] text-zinc-400">提示：按住文件或文件夹行，拖到目标文件夹、上方面包屑或「..」即可移动。</p>
<p id="moveStatus" class="mb-2 text-[11px] hidden" style="color:#71717a"></p>
<div class="bg-white border border-zinc-200 overflow-hidden">
  <?php if (empty($items)): ?>
    <p class="text-zinc-400 text-sm text-center py-16">文件夹为空</p>
  <?php else: ?>
  <table class="data-table">
    <thead>
      <tr>
        <th class="pl-4 w-8"></th>
        <th>名称</th>
        <th class="hidden sm:table-cell">大小</th>
        <th class="hidden md:table-cell">修改时间</th>
        <th class="text-right pr-4">操作</th>
      </tr>
    </thead>
    <tbody>
    <?php if ($rel !== ''): ?>
      <tr class="admin-drop-dir" data-drop-dir="<?= htmlspecialchars($parent_rel, ENT_QUOTES, 'UTF-8') ?>"
          title="拖到这里可移到上一级目录">
        <td class="pl-3 w-10">
          <span class="flex items-center justify-center w-9 h-9 rounded bg-zinc-50">
            <svg class="w-5 h-5 text-zinc-400" fill="currentColor" viewBox="0 0 20 20"><path d="M2 6a2 2 0 012-2h5l2 2h5a2 2 0 012 2v6a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg>
          </span>
        </td>
        <td colspan="4" class="max-w-0 w-full">
          <a href="files.php?path=<?= urlencode($parent_rel) ?>"
             class="font-medium text-zinc-800 hover:text-zinc-500 transition block truncate"
             title="上一级目录">..</a>
        </td>
      </tr>
    <?php endif; ?>
    <?php foreach ($items as $item): ?>
      <tr draggable="true"
          class="admin-move-row<?= $item['is_dir'] ? ' admin-drop-dir' : '' ?>"
          data-move-path="<?= htmlspecialchars($item['path'], ENT_QUOTES, 'UTF-8') ?>"
          <?php if ($item['is_dir']): ?>data-drop-dir="<?= htmlspecialchars($item['path'], ENT_QUOTES, 'UTF-8') ?>" title="拖动可移动；把其他文件拖到这里可移入此文件夹"<?php else: ?>title="拖动可移动到其他文件夹"<?php endif; ?>>
        <!-- 图标 -->
        <td class="pl-3 w-10">
          <?php if ($item['is_dir']): ?>
            <span class="flex items-center justify-center w-9 h-9 rounded bg-zinc-50">
              <svg class="w-5 h-5 text-zinc-400" fill="currentColor" viewBox="0 0 20 20"><path d="M2 6a2 2 0 012-2h5l2 2h5a2 2 0 012 2v6a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg>
            </span>
          <?php elseif (in_array($item['ext'], $img_exts)): ?>
            <span class="relative inline-block w-9 h-9 flex-shrink-0">
              <img src="../uploads/<?= htmlspecialchars($item['path']) ?>"
                   class="w-9 h-9 object-cover rounded admin-thumb"
                   data-fallback-bg="<?= htmlspecialchars(file_type_bg($item['ext'])) ?>"
                   data-fallback-svg="<?= base64_encode(file_type_svg($item['ext'])) ?>"
                   onerror="adminThumbFallback(this)">
              <span class="absolute bottom-0.5 right-0.5 bg-black/40 rounded-sm p-px flex items-center pointer-events-none">
                <svg class="w-2 h-2 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01"/></svg>
              </span>
            </span>
          <?php else: ?>
            <span class="flex items-center justify-center w-9 h-9 rounded" style="background:<?= file_type_bg($item['ext']) ?>">
              <?= file_type_svg($item['ext']) ?>
            </span>
          <?php endif; ?>
        </td>
        <!-- 名称 -->
        <td class="max-w-0 w-full">
          <?php if ($item['is_dir']): ?>
            <a href="files.php?path=<?= urlencode($item['path']) ?>" class="font-medium text-zinc-800 hover:text-zinc-500 transition block truncate">
              <span class="hidden sm:inline"><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="sm:hidden"><?= short_name($item['name']) ?></span>
              <?php if ($item['path'] === 'share'): ?>
                <span class="ml-2 inline-block align-middle text-[9px] px-1.5 py-0.5 bg-emerald-50 text-emerald-600 border border-emerald-200 rounded whitespace-nowrap">前台分享</span>
              <?php endif; ?>
            </a>
          <?php else: ?>
            <span class="text-zinc-700 block truncate">
              <span class="hidden sm:inline"><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="sm:hidden"><?= short_name($item['name']) ?></span>
            </span>
          <?php endif; ?>
        </td>
        <!-- 大小 -->
        <td class="hidden sm:table-cell text-zinc-400 text-xs">
          <?= $item['is_dir'] ? '—' : fmt_size($item['size']) ?>
        </td>
        <!-- 时间 -->
        <td class="hidden md:table-cell text-zinc-400 text-xs">
          <?= date('Y.m.d H:i', $item['mtime']) ?>
        </td>
        <!-- 操作 -->
        <td class="pr-3 sm:pr-4 w-px">
          <div class="flex items-center justify-end gap-1 sm:gap-3 flex-nowrap">
            <!-- 重命名：移动端显示图标，桌面端显示文字 -->
            <button onclick="openRename(this)"
                    data-path="<?= htmlspecialchars($item['path'], ENT_QUOTES, 'UTF-8') ?>"
                    data-name="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>"
                    title="重命名"
                    class="text-zinc-400 hover:text-zinc-800 transition">
              <!-- 移动端图标 -->
              <svg class="w-4 h-4 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
              <!-- 桌面端文字 -->
              <span class="hidden sm:inline text-[11px] whitespace-nowrap">重命名</span>
            </button>
            <?php if (!$item['is_dir']): ?>
            <!-- 下载：移动端图标，桌面端文字 -->
            <a href="files.php?download=<?= urlencode($item['path']) ?>"
               title="下载"
               class="text-zinc-400 hover:text-zinc-800 transition">
              <svg class="w-4 h-4 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
              <span class="hidden sm:inline text-[11px] whitespace-nowrap">下载</span>
            </a>
            <?php endif; ?>
            <!-- 删除：移动端图标，桌面端文字 -->
            <a href="files.php?path=<?= urlencode($rel) ?>&delete=<?= urlencode($item['path']) ?>"
               onclick="return confirmDelete(this)"
               data-name="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>"
               data-isdir="<?= $item['is_dir'] ? '1' : '0' ?>"
               title="删除"
               class="text-red-400 hover:text-red-600 transition">
              <svg class="w-4 h-4 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
              <span class="hidden sm:inline text-[11px] whitespace-nowrap">删除</span>
            </a>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <p id="emptyHint" class="hidden text-zinc-400 text-sm text-center py-16">文件夹为空</p>
</div>

<!-- 重命名弹层 -->
<div id="renameModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 hidden" onclick="if(event.target===this)closeRename()">
  <div class="bg-white shadow-xl w-[92vw] max-w-sm p-6 space-y-4">
    <h3 class="text-sm font-medium text-zinc-800 tracking-wide">重命名</h3>
    <div class="space-y-1">
      <p class="text-[11px] text-zinc-400 truncate" id="renameOldDisplay"></p>
      <input id="renameInput" type="text"
             class="field w-full text-sm py-2"
             placeholder="新文件名"
             onkeydown="if(event.key==='Enter')submitRename();if(event.key==='Escape')closeRename()">
    </div>
    <div class="flex justify-end gap-2 pt-1">
      <button onclick="closeRename()" class="btn-outline text-xs py-1.5 px-4">取消</button>
      <button onclick="submitRename()" class="btn-primary text-xs py-1.5 px-4">确认</button>
    </div>
  </div>
</div>
<!-- 隐藏表单，用于提交重命名 -->
<form id="renameForm" method="POST" action="files.php" class="hidden">
  <input type="hidden" name="current_path" id="renameCurrentPath" value="<?= htmlspecialchars($rel, ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="rename_path" id="renamePathInput">
  <input type="hidden" name="rename_to"   id="renameToInput">
</form>

<script>
const currentPath = '<?= addslashes(urlencode($rel)) ?>';

// ---- 删除确认 ----
function confirmDelete(el) {
  const name  = el.dataset.name;
  const isDir = el.dataset.isdir === '1';
  let msg = '确认删除「' + name + '」？';
  if (isDir) msg += '\n文件夹内所有文件将被删除！';
  return confirm(msg);
}

// ---- 重命名 ----
let _renamePath = '';
function openRename(btn) {
  const filePath = btn.dataset.path;
  const fileName = btn.dataset.name;
  _renamePath = filePath;
  document.getElementById('renameOldDisplay').textContent = '当前名称：' + fileName;
  const input = document.getElementById('renameInput');
  input.value = fileName;
  document.getElementById('renameModal').classList.remove('hidden');
  // 自动选中文件名（不含扩展名）
  requestAnimationFrame(() => {
    input.focus();
    const dot = fileName.lastIndexOf('.');
    if (dot > 0) {
      input.setSelectionRange(0, dot);
    } else {
      input.select();
    }
  });
}
function closeRename() {
  document.getElementById('renameModal').classList.add('hidden');
  _renamePath = '';
}
function submitRename() {
  const newName = document.getElementById('renameInput').value.trim();
  if (!newName) return;
  document.getElementById('renamePathInput').value = _renamePath;
  document.getElementById('renameToInput').value   = newName;
  document.getElementById('renameForm').submit();
}

// ===================== 分片上传队列（断点续传） =====================
// 说明：
//  - 每个文件按 4MB 切片；已收到的分片保存在服务器，重新选择同一文件会从断点继续
//  - 队列只追加不清空；上传串行执行，避免多个大文件互相抢带宽
//  - 每个任务的进度只增不减（shown 取历史最大值），重试时进度条不会回滚

const CHUNK_SIZE = 4 * 1024 * 1024; // 每片 4MB
const MAX_RETRY  = 5;               // 单个分片最多重试次数

const uploadArea = document.getElementById('uploadProgressArea');
const totalBar   = document.getElementById('uploadTotalBar');
const statusTx   = document.getElementById('uploadStatusText');
const fileListEl = document.getElementById('uploadFileList');

const jobs = [];   // 上传队列（只追加，不重置）
let jobSeq = 0;
let pumping = false;

document.getElementById('fileUploadInput').addEventListener('change', function () {
  if (this.files.length) startUpload(Array.from(this.files));
  this.value = ''; // 清空 value，才能再次选择同一个文件来接续上传
});

// 拖拽上传
function handleDrop(e) {
  e.preventDefault();
  document.getElementById('fileDropzone').classList.remove('border-zinc-500','bg-zinc-100');
  const files = Array.from(e.dataTransfer.files);
  if (files.length) startUpload(files);
}

function startUpload(files) {
  uploadArea.classList.remove('hidden');
  files.forEach(function (file) { enqueue(file); });
}

async function enqueue(file) {
  const fp = await fileFingerprint(file);

  // 同一个文件已有未完成任务：只续传或提示，绝不再开一个并行上传
  const existing = jobs.find(function (j) {
    return j.fp === fp && j.status !== 'done' && j.status !== 'canceled';
  });
  if (existing) {
    if (existing.status === 'paused' || existing.status === 'failed') {
      resumeJob(existing);
    } else {
      setJobStatus(existing, '该文件已在队列中');
    }
    return;
  }

  const job = {
    seq: ++jobSeq,
    fp: fp,
    file: file,
    status: 'queued',
    confirmed: 0,   // 服务器已确认的字节数
    shown: 0,       // 界面上显示过的最大字节数（保证进度不回滚）
    retry: 0,
    xhr: null,
    row: null, barEl: null, pctEl: null, statusEl: null, btnEl: null,
  };
  jobs.push(job);
  buildRow(job);
  setJobStatus(job, '等待上传');
  updateTotals();
  pump();
}

function buildRow(job) {
  const row = document.createElement('div');
  row.className = 'space-y-1';
  row.innerHTML = `
    <div class="flex justify-between items-center text-[11px] gap-3">
      <span class="text-zinc-600 truncate" title="${escHtml(job.file.name)}">${escHtml(job.file.name)}</span>
      <span class="text-zinc-400 flex-shrink-0">${humanSize(job.file.size)}</span>
    </div>
    <div class="flex items-center gap-2">
      <div class="flex-1 bg-zinc-100 h-1 overflow-hidden">
        <div data-role="bar" class="h-full bg-zinc-400 transition-all duration-100" style="width:0%"></div>
      </div>
      <span data-role="pct" class="text-[10px] text-zinc-400 w-10 text-right flex-shrink-0">0%</span>
      <button type="button" data-role="btn"
              class="text-[10px] text-zinc-500 hover:text-zinc-900 underline underline-offset-2 flex-shrink-0">暂停</button>
    </div>
    <div data-role="status" class="text-[10px] text-zinc-400"></div>`;

  job.row      = row;
  job.barEl    = row.querySelector('[data-role="bar"]');
  job.pctEl    = row.querySelector('[data-role="pct"]');
  job.statusEl = row.querySelector('[data-role="status"]');
  job.btnEl    = row.querySelector('[data-role="btn"]');
  job.btnEl.addEventListener('click', function () {
    if (job.status === 'paused' || job.status === 'failed') resumeJob(job);
    else if (job.status === 'queued' || job.status === 'uploading') pauseJob(job);
  });
  fileListEl.appendChild(row);
  updateRow(job);
}

function updateRow(job) {
  if (!job.btnEl) return;
  if (job.status === 'done' || job.status === 'canceled' || job.status === 'finishing') {
    job.btnEl.classList.add('hidden');
  } else {
    job.btnEl.classList.remove('hidden');
    job.btnEl.textContent = (job.status === 'paused' || job.status === 'failed') ? '继续' : '暂停';
  }
}

function setJobStatus(job, text, isError) {
  job.statusEl.textContent = text;
  job.statusEl.style.color = isError ? '#ef4444' : '';
}

function pauseJob(job) {
  if (job.status === 'uploading') {
    job.status = 'paused';
    if (job.xhr) { try { job.xhr.abort(); } catch (_) {} }
    setJobStatus(job, '已暂停，点击「继续」从已上传的位置续传');
  } else if (job.status === 'queued') {
    job.status = 'paused';
    setJobStatus(job, '已暂停，点击「继续」开始');
  }
  updateRow(job);
  updateTotals();
}

function resumeJob(job) {
  if (job.status !== 'paused' && job.status !== 'failed') return;
  job.status = 'queued';
  job.retry = 0;
  setJobStatus(job, '等待继续…');
  updateRow(job);
  pump();
}

async function pump() {
  if (pumping) return;
  pumping = true;
  try {
    for (;;) {
      const job = jobs.find(function (j) { return j.status === 'queued'; });
      if (!job) break;
      await runJob(job);
    }
  } finally {
    pumping = false;
    updateTotals();
  }
}

async function runJob(job) {
  job.status = 'uploading';
  job.retry = 0;
  updateRow(job);
  updateProgress(job);
  setJobStatus(job, '正在连接服务器…');

  let sess;
  try {
    sess = await api('upload_init', {
      id: job.fp,
      name: job.file.name,
      size: String(job.file.size),
      chunk_size: String(CHUNK_SIZE),
    });
  } catch (e) {
    if (e.conflict) {
      // 会话 ID 与服务器上已有会话的文件信息不一致（极少见）：加随机后缀重新开始
      job.fp = job.fp + randomHex(8);
      return runJob(job);
    }
    return failJob(job, '无法开始上传：' + e.message);
  }
  if (job.status !== 'uploading') return; // 初始化期间被暂停

  const total   = job.file.size;
  const missing = new Set(sess.missing || []);
  job.confirmed = Math.max(0, Math.min(total, sess.received_bytes || 0));
  if (job.confirmed > 0) {
    job.shown = Math.max(job.shown, job.confirmed);
    setJobStatus(job, '已找到上次进度，从 ' + Math.floor(job.confirmed / total * 100) + '% 继续');
  } else {
    setJobStatus(job, '上传中…');
  }
  updateProgress(job);
  updateTotals();

  if (missing.size === 0) return finishJob(job);

  const indexes = Array.from(missing).sort(function (a, b) { return a - b; });
  for (let n = 0; n < indexes.length; n++) {
    const idx = indexes[n];
    for (;;) {
      if (job.status !== 'uploading') return;
      try {
        await sendChunk(job, idx);
        job.confirmed = Math.min(total, job.confirmed + Math.min(CHUNK_SIZE, total - idx * CHUNK_SIZE));
        job.shown = Math.max(job.shown, job.confirmed);
        job.retry = 0;
        updateProgress(job);
        updateTotals();
        break;
      } catch (e) {
        if (e.aborted || job.status !== 'uploading') return; // 已暂停
        // 4xx 一般是确定性错误（会话失效、大小不符、登录过期），重试无意义
        if (e.status && e.status >= 400 && e.status < 500 && e.status !== 408 && e.status !== 429) {
          return failJob(job, '第 ' + (idx + 1) + ' 片上传失败：' + e.message);
        }
        job.retry++;
        if (job.retry > MAX_RETRY) {
          return failJob(job, '第 ' + (idx + 1) + ' 片连续失败 ' + MAX_RETRY + ' 次：' + e.message);
        }
        const wait = Math.min(15000, 1000 * Math.pow(2, job.retry - 1));
        setJobStatus(job, '网络异常，' + Math.round(wait / 1000) + ' 秒后重试（' + job.retry + '/' + MAX_RETRY + '）');
        await sleep(wait);
      }
    }
  }
  return finishJob(job);
}

function sendChunk(job, idx) {
  return new Promise(function (resolve, reject) {
    const start = idx * CHUNK_SIZE;
    const blob  = job.file.slice(start, Math.min(start + CHUNK_SIZE, job.file.size));

    const fd = new FormData();
    fd.append('action', 'upload_chunk');
    fd.append('id', job.fp);
    fd.append('index', String(idx));
    fd.append('chunk', blob, 'chunk');

    const xhr = new XMLHttpRequest();
    job.xhr = xhr;
    xhr.open('POST', 'files.php?path=' + currentPath);
    xhr.timeout = 120000; // 单个分片 2 分钟

    xhr.upload.addEventListener('progress', function (e) {
      if (!e.lengthComputable) return;
      // confirmed 之前已确认的字节 + 当前分片已发送字节；只往上取，天然不回滚
      const shown = Math.min(job.file.size, Math.max(job.shown, job.confirmed + e.loaded));
      job.shown = shown;
      updateProgress(job);
    });

    xhr.addEventListener('load', function () {
      job.xhr = null;
      if (xhr.responseURL && xhr.responseURL.indexOf('login.php') !== -1) {
        const err = new Error('登录已过期，请刷新页面重新登录');
        err.status = 401;
        return reject(err);
      }
      const data = parseJson(xhr.responseText);
      if (xhr.status >= 200 && xhr.status < 300 && data && data.ok) {
        resolve(data);
      } else {
        const err = new Error((data && data.error) || ('分片上传失败 (HTTP ' + xhr.status + ')'));
        err.status = xhr.status;
        reject(err);
      }
    });
    xhr.addEventListener('error', function () { job.xhr = null; reject(new Error('网络错误')); });
    xhr.addEventListener('timeout', function () { job.xhr = null; reject(new Error('分片上传超时')); });
    xhr.addEventListener('abort', function () {
      job.xhr = null;
      const err = new Error('已暂停');
      err.aborted = true;
      reject(err);
    });
    xhr.send(fd);
  });
}

async function finishJob(job) {
  job.status = 'finishing';
  updateRow(job);
  setJobStatus(job, '分片传完，服务器正在合并文件…');
  try {
    const res = await api('upload_finish', { id: job.fp });
    job.status = 'done';
    job.confirmed = job.file.size;
    job.shown     = job.file.size;
    updateProgress(job);
    updateRow(job);
    const renamed = res && res.filename && res.filename !== job.file.name;
    setJobStatus(job, '完成' + (renamed ? '（已保存为 ' + res.filename + '）' : ''));
  } catch (e) {
    if (e.missing && e.missing.length) {
      // 服务器仍缺分片：回到队列，重新初始化后会补传缺的分片
      job.status = 'queued';
      job.retry = 0;
      setJobStatus(job, '服务器缺少部分分片，正在补传…');
      updateRow(job);
      return;
    }
    return failJob(job, '合并失败：' + e.message);
  }
  updateTotals();
}

function failJob(job, msg) {
  job.status = 'failed';
  job.retry = 0;
  setJobStatus(job, msg, true);
  job.pctEl.textContent = '失败';
  job.barEl.style.background = '#ef4444';
  updateRow(job);
  updateTotals();
}

function updateProgress(job) {
  const size = job.file.size;
  let pct = size ? Math.floor(job.shown / size * 100) : (job.status === 'done' ? 100 : 0);
  if (job.status !== 'done' && job.status !== 'finishing') pct = Math.min(pct, 99);
  pct = Math.max(0, Math.min(100, pct));
  job.barEl.style.width = pct + '%';
  job.barEl.style.background = job.status === 'done' ? '#18181b' : '';
  job.pctEl.textContent = pct + '%';
}

function updateTotals() {
  if (!jobs.length) return;
  let total = 0, shown = 0, done = 0;
  jobs.forEach(function (j) {
    total += j.file.size;
    shown += Math.min(j.shown, j.file.size);
    if (j.status === 'done') done++;
  });
  const allDone = done === jobs.length;
  let pct = total ? Math.floor(shown / total * 100) : 0;
  pct = Math.max(0, Math.min(allDone ? 100 : 99, pct));
  totalBar.style.width = pct + '%';

  statusTx.textContent = done + ' / ' + jobs.length + ' 个文件完成';
  if (allDone) {
    const a = document.createElement('a');
    a.href = '#';
    a.className = 'underline underline-offset-2 ml-2 hover:text-zinc-900';
    a.textContent = '刷新文件列表';
    a.addEventListener('click', function (ev) { ev.preventDefault(); location.reload(); });
    statusTx.appendChild(document.createTextNode(' · '));
    statusTx.appendChild(a);
  }
}

// ---- 接口封装 ----
function api(action, fields) {
  return new Promise(function (resolve, reject) {
    const fd = new FormData();
    fd.append('action', action);
    Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'files.php?path=' + currentPath);
    xhr.timeout = 120000;
    xhr.addEventListener('load', function () {
      const data = parseJson(xhr.responseText);
      if (xhr.status >= 200 && xhr.status < 300 && data && data.ok !== false) {
        return resolve(data);
      }
      if (xhr.responseURL && xhr.responseURL.indexOf('login.php') !== -1) {
        return reject(new Error('登录已过期，请刷新页面重新登录'));
      }
      const err = new Error((data && data.error) || ('服务器返回异常 (HTTP ' + xhr.status + ')'));
      err.status = xhr.status;
      if (data && data.conflict) err.conflict = true;
      if (data && data.missing)  err.missing  = data.missing;
      reject(err);
    });
    xhr.addEventListener('error',   function () { reject(new Error('网络错误')); });
    xhr.addEventListener('timeout', function () { reject(new Error('请求超时')); });
    xhr.send(fd);
  });
}

function parseJson(text) {
  try { return JSON.parse(text); } catch (_) { return null; }
}

// 文件指纹：文件名 + 大小 + 修改时间 + 首尾各 64KB 内容。
// 只要选择的是同一个文件，指纹稳定，就能接上服务器上的未完成会话。
async function fileFingerprint(file) {
  const head = new Uint8Array(await file.slice(0, 65536).arrayBuffer());
  const tail = new Uint8Array(await file.slice(Math.max(0, file.size - 65536)).arrayBuffer());
  const meta = new TextEncoder().encode(file.name + '\u0000' + file.size + '\u0000' + (file.lastModified || 0));

  if (window.crypto && crypto.subtle && crypto.subtle.digest) {
    try {
      const buf = new Uint8Array(meta.length + head.length + tail.length);
      buf.set(meta, 0);
      buf.set(head, meta.length);
      buf.set(tail, meta.length + head.length);
      const digest = await crypto.subtle.digest('SHA-256', buf);
      return Array.from(new Uint8Array(digest)).map(function (b) {
        return b.toString(16).padStart(2, '0');
      }).join('');
    } catch (_) { /* 退回到下面的简单散列 */ }
  }

  let h1 = 0x811c9dc5, h2 = 0x1000193;
  function mix(bytes) {
    for (let i = 0; i < bytes.length; i++) {
      const c = bytes[i];
      h1 = Math.imul(h1 ^ c, 0x01000193) >>> 0;
      h2 = Math.imul(h2 ^ c, 0x85ebca6b) >>> 0;
      h2 = ((h2 << 13) | (h2 >>> 19)) >>> 0;
    }
  }
  mix(meta); mix(head); mix(tail);
  return h1.toString(16).padStart(8, '0') + h2.toString(16).padStart(8, '0');
}

function randomHex(n) {
  const bytes = new Uint8Array(Math.ceil(n / 2));
  (window.crypto || {}).getRandomValues
    ? crypto.getRandomValues(bytes)
    : bytes.forEach(function (_, i) { bytes[i] = Math.floor(Math.random() * 256); });
  return Array.from(bytes).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('').slice(0, n);
}

function humanSize(n) {
  if (n < 1024) return n + ' B';
  if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
  if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
  return (n / 1073741824).toFixed(2) + ' GB';
}

function sleep(ms) {
  return new Promise(function (r) { setTimeout(r, ms); });
}

function escHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>

<script>
// ---- 内部拖拽移动 ----
(function setupInternalDragMove() {
  const curRel   = <?= json_encode($rel) ?>;
  const curQuery = 'files.php?path=' + encodeURIComponent(curRel);

  const rows    = Array.from(document.querySelectorAll('.admin-move-row'));
  const targets = Array.from(document.querySelectorAll('.admin-drop-dir'));
  if (!rows.length) return;

  let dragSrc     = '';
  let dragRow     = null;
  let moving      = false;
  let statusTimer = null;

  function setMoveStatus(text, isError) {
    const el = document.getElementById('moveStatus');
    if (!el) return;
    clearTimeout(statusTimer);
    if (!text) { el.classList.add('hidden'); return; }
    el.classList.remove('hidden');
    el.textContent = text;
    el.style.color = isError ? '#ef4444' : '#71717a';
  }

  function updateEmptyState() {
    const hint = document.getElementById('emptyHint');
    if (!hint) return;
    const hasRows = document.querySelectorAll('.admin-move-row').length > 0;
    hint.classList.toggle('hidden', hasRows);
  }

  rows.forEach(function(row) {
    row.addEventListener('dragstart', function(e) {
      if (moving) { e.preventDefault(); return; }
      dragSrc = this.dataset.movePath || '';
      if (!dragSrc) return;
      dragRow = this;
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', dragSrc); } catch (_) {}
      this.classList.add('is-dragging');
    });
    row.addEventListener('dragend', function() {
      this.classList.remove('is-dragging');
      dragSrc = '';
      dragRow = null;
      document.querySelectorAll('.admin-drop-hover').forEach(function(el) {
        el.classList.remove('admin-drop-hover');
      });
    });
  });

  targets.forEach(function(t) {
    t.addEventListener('dragover', function(e) {
      if (!dragSrc || moving) return;
      e.preventDefault();
      try { e.dataTransfer.dropEffect = 'move'; } catch (_) {}
      this.classList.add('admin-drop-hover');
    });
    t.addEventListener('dragleave', function() {
      this.classList.remove('admin-drop-hover');
    });
    t.addEventListener('drop', function(e) {
      e.preventDefault();
      e.stopPropagation();
      this.classList.remove('admin-drop-hover');
      if (moving) return;
      const src = dragSrc || (e.dataTransfer ? e.dataTransfer.getData('text/plain') : '');
      const dst = this.dataset.dropDir !== undefined ? this.dataset.dropDir : '';
      if (!src || src === dst) return;
      // 立即隐藏被移动的行，再异步执行移动；失败时恢复
      const row = dragRow;
      moving = true;
      if (row) {
        row.style.display = 'none';
        row.classList.add('is-moving');
      }
      setMoveStatus('正在移动「' + src.split('/').pop() + '」…');
      moveItem(src, dst, row);
    });
  });

  function moveItem(src, dst, row) {
    const fd = new FormData();
    fd.append('action', 'move');
    fd.append('src', src);
    fd.append('dst', dst);
    const fail = function(msg) {
      if (row) {
        row.style.display = '';
        row.classList.remove('is-moving');
      }
      moving = false;
      setMoveStatus(msg, true);
    };
    fetch(curQuery, { method: 'POST', body: fd })
      .then(function(r) {
        return r.text().then(function(text) {
          let data = null;
          try { data = JSON.parse(text); } catch (_) {}
          if (r.ok && data && data.ok) {
            moving = false;
            if (data.noop) {
              if (row) { row.style.display = ''; row.classList.remove('is-moving'); }
              setMoveStatus('位置未变化');
            } else {
              if (row) row.remove();
              updateEmptyState();
              setMoveStatus('已移动');
            }
            statusTimer = setTimeout(function() { setMoveStatus(''); }, 2200);
          } else {
            fail((data && data.error) || ('移动失败 (HTTP ' + r.status + ')'));
          }
        });
      })
      .catch(function(err) { fail('移动出错：' + err.message); });
  }
})();
</script>

<script>
function adminThumbFallback(img) {
    var bg  = img.dataset.fallbackBg  || '#f4f4f5';
    var svg = img.dataset.fallbackSvg ? atob(img.dataset.fallbackSvg) : '';
    var wrap = img.parentNode;
    wrap.style.background = bg;
    wrap.style.borderRadius = '0.25rem';
    wrap.style.display = 'flex';
    wrap.style.alignItems = 'center';
    wrap.style.justifyContent = 'center';
    img.style.display = 'none';
    // remove badge too
    var badge = wrap.querySelector('.pointer-events-none');
    if (badge) badge.style.display = 'none';
    if (svg) {
        var tmp = document.createElement('span');
        tmp.innerHTML = svg;
        wrap.appendChild(tmp.firstElementChild);
    }
}
</script>

<?php require '_layout_end.php'; ?>
