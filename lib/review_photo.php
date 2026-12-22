<?php
/**
 * 课后点评照片：Exif 读取 → 源片压缩 → 业务编号 → 一张照片一个 jpg + 一个同名 Exif JSON
 * ============================================================================
 * 设计要点：
 *   ① 完整 Exif 以服务端为准：手机大图超 post_max_size，static/js/review_photo.js 从源片抽取全部
 *      APP1/APP2/APP13 元数据段（Exif + XMP + MakerNote，通常几十 KB）作为 meta_file[] 随压缩图上传，
 *      服务端用 exif_read_data() + XMP 解析得到权威、完整的字段；exif_json[] 与压缩图本身仅作兜底。
 *   ② 一张照片两个独立文件（同名 .jpg / .json），数据库 lesson_review_photo 只存索引与尺寸，
 *      不存图片二进制，符合全站「文件落 upload/、库里只存路径」的约定。
 *   ③ upload/.htaccess 禁止直访 .json，原始 Exif JSON 一律走 review_exif.php 鉴权读取，
 *      避免 GPS 经纬度被未授权枚举；页面渲染时由服务端读文件展示摘要。
 *   ④ 编号 RV{排课ID}_{学员ID}_{两位序号}.jpg，序号在该点评内单调递增（含已删号不复用），
 *      文件名自带业务归属，重复上传不会撞名。
 *   ⑤ 压缩复用 config.php 的 image_compress_jpeg()（≤20KB / ≤800px / 白底转 JPEG），
 *      与头像、轮播、签名完全一致，避免 InfinityFree 空间膨胀。
 */
require_once __DIR__ . '/../config.php';

define('REVIEW_PHOTO_MAX_SRC', 5 * 1024 * 1024);   // 单张原图 ≤5MB
define('REVIEW_PHOTO_MAX_PER_REVIEW', 9);          // 单条点评最多 9 张
define('REVIEW_PHOTO_MAX_ONCE', 3);                // 单次最多上传 3 张

/** 常用字段中文标签（仅用于摘要优先展示，解析与落盘不做白名单裁剪） */
function review_exif_common_labels(): array {
    return [
        'Make' => '厂商', 'Model' => '机型', 'Software' => '软件', 'DateTime' => '文件时间',
        'DateTimeOriginal' => '拍摄时间', 'DateTimeDigitized' => '数字化时间',
        'ExposureTime' => '快门', 'FNumber' => '光圈', 'ISOSpeedRatings' => 'ISO',
        'ExposureProgram' => '曝光程序', 'FocalLength' => '焦距', 'Orientation' => '方向',
        'MeteringMode' => '测光', 'Flash' => '闪光灯', 'WhiteBalance' => '白平衡',
        'ColorSpace' => '色彩空间', 'PixelXDimension' => '像素宽', 'PixelYDimension' => '像素高',
        'XResolution' => 'X分辨率', 'YResolution' => 'Y分辨率', 'ResolutionUnit' => '分辨率单位',
        'ExifVersion' => 'Exif版本', 'ImageWidth' => '图像宽', 'ImageHeight' => '图像高',
    ];
}

/** 解析 Exif 分数字符串（如 "30/1"、"2400/100"、"30.5"） */
function review_exif_frac($v): float {
    if (is_array($v)) $v = (string)($v[0] ?? '');
    $s = trim((string)$v);
    if ($s === '') return 0.0;
    if (strpos($s, '/') !== false) {
        [$a, $b] = explode('/', $s, 2);
        $b = (float)$b;
        return $b > 0 ? (float)$a / $b : 0.0;
    }
    return (float)$s;
}

/** 度分秒 → 十进制度；S/W 取负 */
function review_exif_dms_to_decimal($dms, string $ref): ?float {
    if (!is_array($dms) || count($dms) < 2) return null;
    $deg = review_exif_frac($dms[0]);
    $min = review_exif_frac($dms[1]);
    $sec = isset($dms[2]) ? review_exif_frac($dms[2]) : 0.0;
    $val = $deg + $min / 60 + $sec / 3600;
    $ref = strtoupper(trim($ref));
    if ($ref === 'S' || $ref === 'W') $val = -$val;
    return round($val, 6);
}

/** 递归清洗 Exif 值：保留全部字段，只限制体积/深度/控制字符 */
function review_exif_clean_value($v, int $depth = 0) {
    if ($depth > 4) return null;
    if (is_array($v)) {
        if (count($v) > 100) $v = array_slice($v, 0, 100);
        $out = [];
        foreach ($v as $k => $x) {
            $c = review_exif_clean_value($x, $depth + 1);
            if ($c !== null) $out[is_int($k) ? $k : mb_substr((string)$k, 0, 80)] = $c;
        }
        return $out;
    }
    if (is_object($v) || is_resource($v)) return null;
    $s = (string)$v;
    if (strlen($s) > 1000) $s = mb_substr($s, 0, 1000);
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $s)) return null;
    // 明显的脚本注入串直接丢弃（真实相机不会在 Exif/XMP 里写这些）
    if (preg_match('/<\s*script|javascript\s*:|\bon\w+\s*=/i', $s)) return null;
    return $s;
}

/** 清洗字段映射（全量保留，不做白名单裁剪） */
function review_exif_clean_map($map, int $max = 300): array {
    if (!is_array($map)) return [];
    $out = [];
    foreach ($map as $k => $v) {
        if (count($out) >= $max) break;
        $c = review_exif_clean_value($v);
        if ($c !== null && $c !== '') $out[mb_substr((string)$k, 0, 100)] = $c;
    }
    return $out;
}

/** 从 JPEG APP1 段解析 XMP 全部属性（含 DJI drone-dji 命名空间） */
function review_exif_xmp(string $file): array {
    $bytes = @file_get_contents($file, false, null, 0, 2 * 1024 * 1024);
    if (!is_string($bytes) || strlen($bytes) < 6 || substr($bytes, 0, 2) !== "\xFF\xD8") return [];
    $pos = 2; $xml = '';
    while ($pos + 4 <= strlen($bytes)) {
        if ($bytes[$pos] !== "\xFF") break;
        $marker = ord($bytes[$pos + 1]);
        if ($marker === 0xD9 || $marker === 0xDA) break;
        if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { $pos += 2; continue; }
        $len = unpack('n', substr($bytes, $pos + 2, 2))[1];
        if ($len < 2 || $pos + 2 + $len > strlen($bytes)) break;
        if ($marker === 0xE1 && substr($bytes, $pos + 4, 29) === 'http://ns.adobe.com/xap/1.0/' . "\0") {
            $xml = substr($bytes, $pos + 33, $len - 31);
            break;
        }
        $pos += 2 + $len;
    }
    if ($xml === '') return [];
    $xml = trim(preg_replace('/<\?xpacket[^>]*\?>/', '', $xml));
    if ($xml === '') return [];
    $out = [];
    $sx = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOERROR | LIBXML_NOWARNING);
    if ($sx !== false) {
        $walk = function ($node) use (&$walk, &$out) {
            foreach ($node->attributes() as $k => $v) $out[(string)$k] = (string)$v;
            foreach ($node->children() as $k => $child) {
                $txt = trim((string)$child);
                if ($txt !== '') $out[(string)$k] = $txt;
                $walk($child);
            }
        };
        $walk($sx);
    }
    // 正则补充：SimpleXML 常把命名空间前缀去掉（drone-dji:GPSLatitude → GPSLatitude），
    // 这里始终补采带前缀的原始属性名，确保 DJI / exif 命名空间的坐标能被识别。
    if (preg_match_all('/(?:<|\s)([A-Za-z_][\w.-]*:[\w.-]+)\s*=\s*["\']([^"\']*)["\']/', $xml, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            if (!isset($out[$x[1]])) $out[$x[1]] = html_entity_decode($x[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    if (preg_match_all('/<([A-Za-z_][\w.-]*:[\w.-]+)[^>]*>([^<]*)<\/\1>/', $xml, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            if (!isset($out[$x[1]])) $out[$x[1]] = html_entity_decode(trim($x[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return review_exif_clean_map($out, 120);
}

/** 判断经纬度是否有效（排除全零占位） */
function review_exif_gps_valid($lat, $lon): bool {
    return $lat !== null && $lon !== null && is_numeric($lat) && is_numeric($lon)
        && (abs((float)$lat) > 0.000001 || abs((float)$lon) > 0.000001)
        && abs((float)$lat) <= 90 && abs((float)$lon) <= 180;
}

/** 从 XMP 提取坐标（DJI drone-dji 十进制度 / exif:GPSLatitude 度分秒） */
function review_exif_xmp_gps(array $xmp): array {
    $lat = null; $lon = null; $src = '';
    foreach (['drone-dji:GPSLatitude', 'exif:GPSLatitude', 'photoshop:GPSLatitude'] as $k) {
        if (!isset($xmp[$k]) || $xmp[$k] === '') continue;
        $v = trim((string)$xmp[$k]);
        $ref = $xmp['exif:GPSLatitudeRef'] ?? '';
        if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*([NS])?\s*$/i', $v, $m)) {
            $lat = (float)$m[1];
            if (strtoupper($m[2] ?? $ref) === 'S') $lat = -abs($lat);
            $src = $k; break;
        }
        if (preg_match('/(\d+)[,;:\s]+(\d+(?:\.\d+)?)/', $v, $m)) {
            $lat = (float)$m[1] + (float)$m[2] / 60;
            if (stripos($v, 'S') !== false || strtoupper($ref) === 'S') $lat = -$lat;
            $src = $k; break;
        }
    }
    foreach (['drone-dji:GPSLongitude', 'exif:GPSLongitude', 'photoshop:GPSLongitude'] as $k) {
        if (!isset($xmp[$k]) || $xmp[$k] === '') continue;
        $v = trim((string)$xmp[$k]);
        $ref = $xmp['exif:GPSLongitudeRef'] ?? '';
        if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*([EW])?\s*$/i', $v, $m)) {
            $lon = (float)$m[1];
            if (strtoupper($m[2] ?? $ref) === 'W') $lon = -abs($lon);
            break;
        }
        if (preg_match('/(\d+)[,;:\s]+(\d+(?:\.\d+)?)/', $v, $m)) {
            $lon = (float)$m[1] + (float)$m[2] / 60;
            if (stripos($v, 'W') !== false || strtoupper($ref) === 'W') $lon = -$lon;
            break;
        }
    }
    return review_exif_gps_valid($lat, $lon)
        ? ['lat' => round((float)$lat, 6), 'lon' => round((float)$lon, 6), 'source' => $src] : [];
}

/** 服务端权威解析：完整 EXIF 所有段所有字段 + XMP + GPS 决策 */
function review_exif_parse_full(string $file): array {
    $raw = function_exists('exif_read_data') ? @exif_read_data($file, null, true, false) : false;
    $sections = []; $fields = [];
    if (is_array($raw)) {
        foreach ($raw as $sec => $part) {
            if (!is_array($part)) continue;
            $sections[$sec] = review_exif_clean_map($part);
            foreach ($sections[$sec] as $k => $v) {
                if (!isset($fields[$k]) || $fields[$k] === '') $fields[$k] = $v;
            }
        }
    }
    $xmp = review_exif_xmp($file);
    if ($xmp) $sections['XMP'] = $xmp;

    // GPS：先取 EXIF GPS；若全零占位/缺失则用 XMP（DJI 常见），否则明确标注未记录
    $gpsRaw = is_array($sections['GPS'] ?? null) ? $sections['GPS'] : [];
    $lat = review_exif_dms_to_decimal($gpsRaw['GPSLatitude'] ?? null, (string)($gpsRaw['GPSLatitudeRef'] ?? ''));
    $lon = review_exif_dms_to_decimal($gpsRaw['GPSLongitude'] ?? null, (string)($gpsRaw['GPSLongitudeRef'] ?? ''));
    $gps = [
        'lat' => $lat, 'lon' => $lon,
        'lat_ref' => (string)($gpsRaw['GPSLatitudeRef'] ?? ''),
        'lon_ref' => (string)($gpsRaw['GPSLongitudeRef'] ?? ''),
        'altitude' => isset($gpsRaw['GPSAltitude']) ? review_exif_frac($gpsRaw['GPSAltitude']) : null,
        'altitude_ref' => (string)($gpsRaw['GPSAltitudeRef'] ?? ''),
        'timestamp' => $gpsRaw['GPSTimeStamp'] ?? null,
        'datestamp' => (string)($gpsRaw['GPSDateStamp'] ?? ''),
        'raw' => $gpsRaw,
        'source' => 'exif',
        'note' => '',
    ];
    if (!review_exif_gps_valid($lat, $lon)) {
        $xgps = review_exif_xmp_gps($xmp);
        if ($xgps) {
            $gps['lat'] = $xgps['lat']; $gps['lon'] = $xgps['lon'];
            $gps['source'] = 'xmp:' . $xgps['source'];
            $gps['note'] = 'EXIF GPS 为全零占位，已采用 XMP 坐标';
        } else {
            $gps['lat'] = null; $gps['lon'] = null;
            $gps['source'] = 'none';
            $gps['note'] = $gpsRaw ? '源片 EXIF GPS 为全零占位（未记录定位），XMP 也无坐标' : '源片未记录 GPS';
        }
    }
    return ['source' => 'server', 'fields' => $fields, 'sections' => $sections, 'XMP' => $xmp, 'GPS' => $gps];
}

/** 兼容旧调用：读原片 Exif（全量） */
function review_exif_read(string $file): array {
    return review_exif_parse_full($file);
}

/** 清洗前端提交的 Exif JSON（全量字段保留，仅做安全限制；GPS 规范化） */
function review_exif_sanitize(array $e): array {
    $fields = review_exif_clean_map($e['fields'] ?? [], 300);
    $sections = [];
    foreach (($e['sections'] ?? []) as $sec => $part) {
        if (is_array($part)) $sections[mb_substr((string)$sec, 0, 40)] = review_exif_clean_map($part, 150);
    }
    $xmp = review_exif_clean_map($e['XMP'] ?? [], 120);
    $g = is_array($e['GPS'] ?? null) ? $e['GPS'] : [];
    $lat = isset($g['lat']) && is_numeric($g['lat']) ? round((float)$g['lat'], 6) : null;
    $lon = isset($g['lon']) && is_numeric($g['lon']) ? round((float)$g['lon'], 6) : null;
    if (!review_exif_gps_valid($lat, $lon)) {
        $xgps = review_exif_xmp_gps($xmp);
        if ($xgps) { $lat = $xgps['lat']; $lon = $xgps['lon']; }
        else { $lat = null; $lon = null; }
    }
    $gps = [
        'lat' => $lat, 'lon' => $lon,
        'lat_ref' => mb_substr((string)($g['lat_ref'] ?? ''), 0, 4),
        'lon_ref' => mb_substr((string)($g['lon_ref'] ?? ''), 0, 4),
        'altitude' => isset($g['altitude']) && is_numeric($g['altitude']) ? (float)$g['altitude'] : null,
        'altitude_ref' => mb_substr((string)($g['altitude_ref'] ?? ''), 0, 8),
        'timestamp' => review_exif_clean_value($g['timestamp'] ?? null),
        'datestamp' => mb_substr((string)($g['datestamp'] ?? ''), 0, 32),
        'raw' => review_exif_clean_map($g['raw'] ?? [], 60),
        'source' => mb_substr((string)($g['source'] ?? 'client'), 0, 60),
        'note' => mb_substr((string)($g['note'] ?? ''), 0, 200),
    ];
    $out = ['source' => $e['source'] ?? 'client', 'fields' => $fields, 'GPS' => $gps];
    if ($sections) $out['sections'] = $sections;
    if ($xmp) $out['XMP'] = $xmp;
    return $out;
}

/** 同名 Exif JSON 路径 */
function review_exif_json_path(string $jpgAbs): string {
    return preg_replace('/\.jpg$/i', '.json', $jpgAbs);
}

/** 写同名 Exif JSON 文件 */
function review_exif_write(string $jpgAbs, array $exif): void {
    file_put_contents(review_exif_json_path($jpgAbs),
        json_encode($exif, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** 按文件名读取 Exif JSON（容错：缺失/损坏返回空数组） */
function review_exif_load(string $filename): array {
    $safe = basename($filename);
    if ($safe === '' || !preg_match('/\.jpg$/i', $safe)) return [];
    $path = review_exif_json_path(UPLOAD_DIR . $safe);
    if (!is_file($path)) return [];
    $j = json_decode((string)@file_get_contents($path), true);
    return is_array($j) ? $j : [];
}

/** Exif 摘要 HTML（四端共用：常用字段 + GPS 状态 + 全部字段/XMP 折叠详情） */
function review_exif_summary_html(array $exif, int $photoId = 0): string {
    $f = is_array($exif['fields'] ?? null) ? $exif['fields'] : [];
    $xmp = is_array($exif['XMP'] ?? null) ? $exif['XMP'] : [];
    $gps = is_array($exif['GPS'] ?? null) ? $exif['GPS'] : [];
    if (!$f && !$xmp && !$gps) return '<div class="muted" style="font-size:12px">无 Exif 信息</div>';

    $rows = [];
    foreach (review_exif_common_labels() as $k => $zh) {
        if (isset($f[$k]) && $f[$k] !== '') {
            $rows[] = '<span style="display:inline-block;margin:2px 10px 2px 0;font-size:12px">'
                . xclean($zh) . '：<b>' . xclean((string)$f[$k]) . '</b></span>';
        }
    }

    // GPS：有效才显示经纬度；全零占位明确标注「未记录」，不再显示误导性的 0,0
    $gpsHtml = '';
    if (review_exif_gps_valid($gps['lat'] ?? null, $gps['lon'] ?? null)) {
        $raw = is_array($gps['raw'] ?? null) ? $gps['raw'] : [];
        $gpsHtml = '<div style="font-size:12px;margin-top:4px;color:#0a6">GPS：<b>'
            . xclean((string)$gps['lat']) . ', ' . xclean((string)$gps['lon']) . '</b>'
            . ' <span class="muted">（' . xclean((string)($gps['source'] ?? 'exif')) . '）</span>'
            . (isset($raw['GPSLatitude']) ? ' <span class="muted">原始 ' . xclean(json_encode($raw['GPSLatitude'], JSON_UNESCAPED_UNICODE))
                . ' ' . xclean((string)($gps['lat_ref'] ?? '')) . ' / '
                . xclean(json_encode($raw['GPSLongitude'], JSON_UNESCAPED_UNICODE))
                . ' ' . xclean((string)($gps['lon_ref'] ?? '')) . '</span>' : '')
            . '</div>';
    } elseif ($gps) {
        $gpsHtml = '<div style="font-size:12px;margin-top:4px;color:#999">GPS：未记录（'
            . xclean((string)($gps['note'] ?? '源片无 GPS 数据')) . '）</div>';
    }

    // 全部字段折叠详情：EXIF 全量 + XMP 全量，逐项可核对
    $detailRows = [];
    foreach ($f as $k => $v) {
        $detailRows[] = '<div style="padding:2px 0"><span class="muted">' . xclean((string)$k)
            . '：</span>' . xclean(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v) . '</div>';
    }
    foreach ($xmp as $k => $v) {
        $detailRows[] = '<div style="padding:2px 0"><span class="muted">XMP ' . xclean((string)$k)
            . '：</span>' . xclean(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v) . '</div>';
    }
    $detail = '<details style="margin-top:4px"><summary style="cursor:pointer;color:#06c;font-size:12px">'
        . '全部 Exif 详情（' . count($f) . ' 项' . ($xmp ? ' + XMP ' . count($xmp) . ' 项' : '') . '）›</summary>'
        . '<div style="max-height:260px;overflow:auto;background:#fafafa;border:1px solid #eee;padding:6px;margin-top:4px;font-size:12px">'
        . implode('', $detailRows) . '</div></details>';

    $link = $photoId > 0 ? ' <a href="' . site_url('review_exif.php?photo=' . $photoId)
        . '" target="_blank" style="font-size:12px">查看原始 JSON ›</a>' : '';
    return '<div style="margin-top:4px">' . implode('', $rows) . $gpsHtml . $detail . $link . '</div>';
}

/** 取某条点评的未删照片（含同名 Exif JSON 内容） */
function review_photos_of_review(PDO $pdo, int $reviewId): array {
    if ($reviewId <= 0) return [];
    $st = $pdo->prepare("SELECT * FROM lesson_review_photo WHERE review_id=? AND deleted_at='' ORDER BY id ASC");
    $st->execute([$reviewId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['exif'] = review_exif_load((string)$r['filename']);
    }
    unset($r);
    return $rows;
}

/** 批量取多条点评的照片，按 review_id 分组 */
function review_photos_grouped(PDO $pdo, array $reviewIds): array {
    $ids = array_values(array_unique(array_map('intval', $reviewIds)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT * FROM lesson_review_photo WHERE review_id IN ($in) AND deleted_at='' ORDER BY id ASC");
    $st->execute($ids);
    $group = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['exif'] = review_exif_load((string)$r['filename']);
        $group[(int)$r['review_id']][] = $r;
    }
    return $group;
}

/** 表单是否真的选了照片（未选择时浏览器可能提交空数组或 error=4） */
function review_photo_has_upload(string $field): bool {
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field] ?? null)) return false;
    $errs = $_FILES[$field]['error'] ?? null;
    if (!is_array($errs)) return (int)$errs === UPLOAD_ERR_OK;
    foreach ($errs as $e) { if ((int)$e === UPLOAD_ERR_OK) return true; }
    return false;
}

/** 上传一张或多张照片到指定点评 */
function review_photo_upload(PDO $pdo, int $reviewId, string $field, string $role, int $actorId, string $operator, int $maxOnce = REVIEW_PHOTO_MAX_ONCE): array {
    if (!in_array($role, ['coach', 'admin'], true)) return [false, '角色无效', []];
    if ($reviewId <= 0) return [false, '点评不存在', []];
    $st = $pdo->prepare("SELECT * FROM lesson_review WHERE id=?");
    $st->execute([$reviewId]);
    $rv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$rv) return [false, '点评不存在', []];
    if ($role === 'coach' && (int)$rv['coach_id'] !== $actorId) return [false, '只能给自己的点评上传照片', []];

    if (!isset($_FILES[$field]) || !is_array($_FILES[$field]['name'] ?? null)) {
        return [false, '请选择要上传的照片', []];
    }
    $f = $_FILES[$field];
    $cnt = count($f['name']);
    $maxOnce = max(1, min(9, $maxOnce));
    if ($cnt > $maxOnce) return [false, '单次最多上传 ' . $maxOnce . ' 张', []];

    $q = $pdo->prepare("SELECT COUNT(*) FROM lesson_review_photo WHERE review_id=? AND deleted_at=''");
    $q->execute([$reviewId]);
    $existing = (int)$q->fetchColumn();
    if ($existing + $cnt > REVIEW_PHOTO_MAX_PER_REVIEW) {
        return [false, '每条点评最多 ' . REVIEW_PHOTO_MAX_PER_REVIEW . ' 张照片', []];
    }

    $sid = (int)$rv['schedule_id'];
    $stuid = (int)$rv['student_id'];
    $now = date('Y-m-d H:i:s');
    $saved = [];
    // Exif 优先级：meta_file[]（源片全部元数据段，服务端权威全量解析）> exif_json[]（前端兜底）> 上传文件本身
    $postedExif = $_POST['exif_json'] ?? [];
    $metaFiles = $_FILES['meta_file'] ?? null;
    $ins = $pdo->prepare("INSERT INTO lesson_review_photo
        (review_id,schedule_id,student_id,filename,exif_file,width,height,bytes,uploaded_by,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?)");

    for ($i = 0; $i < $cnt; $i++) {
        $err = (int)($f['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err !== UPLOAD_ERR_OK) {
            $errTxt = $err === UPLOAD_ERR_FILE_SIZE
                ? '照片超过服务器单文件 2MB 上限，请刷新页面重新选图（页面会自动压缩）'
                : ($err === UPLOAD_ERR_PARTIAL ? '照片上传不完整，请重试' : '照片上传失败（错误码 ' . $err . '）');
            return [false, $errTxt, $saved];
        }
        $tmp = (string)$f['tmp_name'][$i];
        $size = (int)($f['size'][$i] ?? 0);
        if ($size <= 0 || $size > REVIEW_PHOTO_MAX_SRC) return [false, '单张原图不能超过 5MB', $saved];

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $tmp);
        finfo_close($finfo);
        $allow = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        if (!isset($allow[$mime])) return [false, '照片仅支持 jpg/png/webp/gif', $saved];

        // ① Exif 权威来源：源片元数据副本（服务端 exif_read_data + XMP 全量解析，含 DJI drone-dji）
        $exif = null;
        $metaTmp = is_array($metaFiles) ? (string)($metaFiles['tmp_name'][$i] ?? '') : '';
        if ($metaTmp !== '' && is_file($metaTmp) && (int)($metaFiles['error'][$i] ?? 1) === UPLOAD_ERR_OK) {
            $exif = review_exif_parse_full($metaTmp);
        }
        if ($exif === null) {
            $feRaw = is_array($postedExif) ? ($postedExif[$i] ?? null) : null;
            if ($feRaw !== null) {
                $fe = is_string($feRaw) ? json_decode($feRaw, true) : $feRaw;
                if (is_array($fe)) $exif = review_exif_sanitize($fe);
            }
        }
        if ($exif === null) $exif = review_exif_read($tmp);

        // ② GD 解码 + 透明图铺白底
        switch ($mime) {
            case 'image/jpeg': $im = @imagecreatefromjpeg($tmp); break;
            case 'image/png':  $im = @imagecreatefrompng($tmp);  break;
            case 'image/webp': $im = @imagecreatefromwebp($tmp); break;
            case 'image/gif':  $im = @imagecreatefromgif($tmp);  break;
            default: $im = false;
        }
        if (!$im) return [false, '照片解码失败', $saved];
        $cw = imagesx($im); $ch = imagesy($im);
        $canvas = imagecreatetruecolor($cw, $ch);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $cw - 1, $ch - 1, $white);
        imagecopy($canvas, $im, 0, 0, 0, 0, $cw, $ch);
        imagedestroy($im);

        // ③ 压缩（与头像同一策略，≤20KB / ≤800px）
        $data = image_compress_jpeg($canvas, UPLOAD_IMG_MAX_BYTES, 800, 160);
        if (strlen($data) > UPLOAD_IMG_MAX_BYTES) return [false, '照片压缩后仍超过 20KB', $saved];

        // ④ 业务编号：RV{排课ID}_{学员ID}_{两位序号}.jpg，序号按现存记录最大值 +1，文件已存在则递增
        $maxSeq = 0;
        $qs = $pdo->prepare("SELECT filename FROM lesson_review_photo WHERE review_id=?");
        $qs->execute([$reviewId]);
        $prefix = sprintf('RV%d_%d_', $sid, $stuid);
        foreach ($qs->fetchAll(PDO::FETCH_COLUMN) as $fn) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)\.jpg$/', (string)$fn, $m)) {
                $maxSeq = max($maxSeq, (int)$m[1]);
            }
        }
        $seq = $maxSeq + 1;
        do {
            $name = $prefix . sprintf('%02d', $seq) . '.jpg';
            $dst = UPLOAD_DIR . $name;
            $seq++;
        } while (is_file($dst) || is_file(review_exif_json_path($dst)));

        // ⑤ 一张照片一个 jpg + 一个同名 Exif JSON
        if (file_put_contents($dst, $data) === false) return [false, '照片写入失败', $saved];
        review_exif_write($dst, $exif);
        $jsonName = basename(review_exif_json_path($dst));

        // ⑥ 写索引行
        $vw = 0; $vh = 0;
        $sz = @getimagesize($dst);
        if (is_array($sz)) { $vw = (int)$sz[0]; $vh = (int)$sz[1]; }
        try {
            $ins->execute([$reviewId, $sid, $stuid, $name, $jsonName, $vw, $vh, strlen($data), $operator, $now]);
        } catch (PDOException $e) {
            @unlink($dst);
            @unlink(review_exif_json_path($dst));
            return [false, '照片索引写入失败', $saved];
        }
        $saved[] = ['id' => (int)$pdo->lastInsertId(), 'filename' => $name, 'exif_file' => $jsonName];
    }

    if ($saved) {
        log_operation('课后点评照片上传', '点评ID=' . $reviewId . ' 排课ID=' . $sid . ' 学员ID=' . $stuid
            . ' 新增 ' . count($saved) . ' 张：' . implode(',', array_column($saved, 'filename')) . '（操作人 ' . $operator . '）');
    }
    return [true, '已上传 ' . count($saved) . ' 张照片', $saved];
}

/** 删除照片（硬删除：数据库记录 + jpg + 同名 Exif JSON 一并清除，不可恢复） */
function review_photo_delete(PDO $pdo, int $photoId, string $role, int $actorId, string $operator): array {
    if (!in_array($role, ['coach', 'admin'], true)) return [false, '角色无效'];
    $st = $pdo->prepare("SELECT p.*, r.coach_id FROM lesson_review_photo p
                         LEFT JOIN lesson_review r ON p.review_id=r.id WHERE p.id=? AND p.deleted_at=''");
    $st->execute([$photoId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return [false, '照片不存在'];
    if ($role === 'coach' && (int)$p['coach_id'] !== $actorId) return [false, '只能删除自己点评的照片'];

    // 先删数据库记录，再删文件：DB 失败则文件还在，可按日志人工补删；反过来会留下孤儿记录
    $pdo->prepare("DELETE FROM lesson_review_photo WHERE id=?")->execute([$photoId]);
    $jpg  = UPLOAD_DIR . basename((string)$p['filename']);
    $json = UPLOAD_DIR . basename((string)$p['exif_file']);
    $jpgOk  = @unlink($jpg);
    $jsonOk = @unlink($json);
    log_operation('课后点评照片删除', '照片ID=' . $photoId . ' 文件=' . $p['filename']
        . '（数据库记录已删除；jpg=' . ($jpgOk ? '已删除' : '文件不存在或删除失败')
        . '，Exif JSON=' . ($jsonOk ? '已删除' : '文件不存在或删除失败') . '，操作人 ' . $operator . '）');
    return [true, '照片、Exif 数据及数据库记录已删除（不可恢复）'];
}

/** 查看原始 Exif JSON 的权限判定（四端共用） */
function review_photo_can_view(PDO $pdo, int $photoId, string $role, int $actorId): bool {
    if ($actorId <= 0) return false;
    $st = $pdo->prepare("SELECT r.coach_id, r.student_id FROM lesson_review_photo p
                         LEFT JOIN lesson_review r ON p.review_id=r.id WHERE p.id=? AND p.deleted_at=''");
    $st->execute([$photoId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return false;
    if ($role === 'admin') return true;
    if ($role === 'coach')   return (int)$r['coach_id'] === $actorId;
    if ($role === 'parent' || $role === 'student') return (int)$r['student_id'] === $actorId;
    return false;
}

/**
 * 四端共用的照片展示块：缩略图 + Exif 摘要 + 原始 JSON 链接 + 补传/删除表单
 * $canManage=true 用于教练/管理员；家长/学员只读（不渲染任何上传/删除控件）
 */
function review_photo_block_html(PDO $pdo, int $reviewId, string $actionUrl, bool $canManage): string {
    $photos = review_photos_of_review($pdo, $reviewId);
    $html = '';
    if ($photos) {
        $html .= '<div style="margin-top:8px;padding:8px;background:#fff;border:1px solid #eee;border-radius:4px">';
        $html .= '<div style="font-size:12px;color:#666;margin-bottom:4px">现场照片（' . count($photos)
            . ' 张，源片已压缩编号，Exif 存为同名 JSON）</div>';
        $group = 'rv-' . $reviewId;
        foreach ($photos as $p) {
            $fn = basename((string)$p['filename']);
            $imgUrl = site_url('upload/' . rawurlencode($fn));
            // 弹窗标题：文件名 + 尺寸体积 + 关键 Exif（纯文本，JS 用 textContent 渲染防注入）
            $cap = $fn . ' · ' . (int)$p['width'] . '×' . (int)$p['height'] . ' · ' . round((int)$p['bytes'] / 1024, 1) . 'KB';
            $ef = (is_array($p['exif']['fields'] ?? null) ? $p['exif']['fields'] : []);
            $exParts = [];
            foreach (['Model' => '机型', 'DateTimeOriginal' => '拍摄时间', 'ExposureTime' => '快门',
                      'FNumber' => '光圈', 'ISOSpeedRatings' => 'ISO'] as $ek => $zh) {
                if (isset($ef[$ek]) && $ef[$ek] !== '') $exParts[] = $zh . ' ' . $ef[$ek];
            }
            $eg = ($p['exif']['GPS'] ?? null);
            if (is_array($eg) && ($eg['lat'] ?? null) !== null && ($eg['lon'] ?? null) !== null) {
                $exParts[] = 'GPS ' . $eg['lat'] . ', ' . $eg['lon'];
            }
            if ($exParts) $cap .= ' · ' . implode(' · ', $exParts);

            $html .= '<div style="display:flex;gap:10px;align-items:flex-start;border-top:1px dashed #eee;padding:6px 0">';
            $html .= '<a href="' . $imgUrl . '" data-review-lightbox="1" data-group="' . $group
                . '" data-full="' . $imgUrl . '" data-caption="' . xclean($cap) . '" title="点击查看大图"'
                . ' style="cursor:zoom-in;display:inline-block"><img src="' . $imgUrl
                . '" alt="点评照片" style="width:88px;height:66px;object-fit:cover;border:1px solid #ddd;border-radius:3px"></a>';
            $html .= '<div style="flex:1;min-width:0">';
            $html .= '<div style="font-size:12px"><b>' . xclean($fn) . '</b> <span class="muted">'
                . (int)$p['width'] . '×' . (int)$p['height'] . ' · ' . round((int)$p['bytes'] / 1024, 1) . 'KB</span>';
            if ($canManage) {
                $html .= ' <form action="' . $actionUrl . '" method="post" style="display:inline;margin-left:8px">'
                    . csrf_field()
                    . '<input type="hidden" name="act" value="del"><input type="hidden" name="photo_id" value="' . (int)$p['id'] . '">'
                    . '<button type="submit" class="btn small red" onclick="return confirm(\'删除后照片文件、Exif 数据与数据库记录将一并清除，不可恢复。确定删除？\')">删除</button></form>';
            }
            $html .= '</div>';
            $html .= review_exif_summary_html($p['exif'] ?? [], (int)$p['id']);
            $html .= '</div></div>';
        }
        $html .= '</div>';
    }
    if ($canManage) {
        $html .= '<form action="' . $actionUrl . '" method="post" enctype="multipart/form-data" style="margin-top:6px">'
            . csrf_field()
            . '<input type="hidden" name="act" value="upload"><input type="hidden" name="review_id" value="' . $reviewId . '">'
            . '<input type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" data-review-photo-input="1" style="font-size:12px;max-width:100%">'
            . ' <button type="submit" class="small gray">补传照片</button>'
            . '<div class="muted" style="font-size:11px;margin-top:2px">1~3 张；选图即自动抽取源片全部元数据（Exif/XMP/MakerNote，服务端完整解析）→ 压缩 ≤20KB → 编号 RV{排课}_{学员}_序号，Exif 存为同名 .json（单条最多 9 张）</div>'
            . '</form>';
    }
    return $html;
}

/** 点评软删/恢复时联动照片（供 lib/trash.php 调用） */
function review_photos_soft_delete_for_review(PDO $pdo, int $reviewId, string $operator): void {
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare("SELECT id,filename FROM lesson_review_photo WHERE review_id=? AND deleted_at=''");
    $st->execute([$reviewId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return;
    $pdo->prepare("UPDATE lesson_review_photo SET deleted_at=? WHERE review_id=? AND deleted_at=''")
        ->execute([$now, $reviewId]);
    log_operation('课后点评照片联动删除', '点评ID=' . $reviewId . ' 照片 ' . count($rows) . ' 张（操作人 ' . $operator . '）');
}
function review_photos_restore_for_review(PDO $pdo, int $reviewId): void {
    $pdo->prepare("UPDATE lesson_review_photo SET deleted_at='' WHERE review_id=?")->execute([$reviewId]);
}
/** 点评被回收站彻底删除时，同步清理照片文件与索引行 */
function review_photos_purge_for_review(PDO $pdo, int $reviewId): void {
    $st = $pdo->prepare("SELECT filename, exif_file FROM lesson_review_photo WHERE review_id=?");
    $st->execute([$reviewId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        @unlink(UPLOAD_DIR . basename((string)$r['filename']));
        @unlink(UPLOAD_DIR . basename((string)$r['exif_file']));
    }
    $pdo->prepare("DELETE FROM lesson_review_photo WHERE review_id=?")->execute([$reviewId]);
}
