<?php
/**
 * editor.php — мини-редактор лендингов.
 *
 * Кладётся в корень сайта и редактирует HTML-файлы в своей директории
 * и поддиректориях прямо на странице: текст, картинки, ссылки. Блоки
 * берутся из атрибута `editable`, а на странице без разметки их находит
 * свободный режим. Каждое сохранение создаёт версию; версии можно
 * сравнить, посмотреть и откатить.
 *
 * Вход по одному паролю (задаётся при первом открытии editor.php).
 * Служебные данные: lp-data/ (конфиг + версии), uploads/ (картинки).
 * Подробности: README.md, https://github.com/toliklunev/html-editor
 *
 * Требования: PHP 8.1+.
 * Лицензия: MIT, Copyright (c) 2026 Anatoly Lunev (см. LICENSE).
 */
declare(strict_types=1);

const MAX_VERSIONS     = 50;               // сколько версий хранить на файл
const MIN_PASS_LEN     = 8;
const LOCK_AFTER       = 5;                // неудачных попыток входа до блокировки
const LOCK_SECONDS     = 60;               // длительность блокировки
const UPLOAD_MAX_BYTES = 10 * 1024 * 1024; // лимит загружаемой картинки

define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/lp-data');
define('VERS_DIR', DATA_DIR . '/versions');
define('UPLOADS_DIR', BASE_DIR . '/uploads');
define('CONFIG_FILE', DATA_DIR . '/config.json');
define('THROTTLE_FILE', DATA_DIR . '/login-throttle.json');
define('SELF_URL', basename(__FILE__));

error_reporting(E_ALL);
ini_set('display_errors', '0');

session_name('LPEDITOR');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
session_start();

ensure_dirs();
route();
exit;

/* ============================== Роутинг ============================== */

function route(): void
{
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

    // Первый запуск: пароль ещё не задан
    if (!is_file(CONFIG_FILE)) {
        if ($action === 'setup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            do_setup();
        }
        view_setup();
        return;
    }

    switch ($action) {
        case 'login':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') do_login();
            view_login();
            return;
        case 'logout':
            require_auth_page();
            check_csrf_page();
            session_destroy();
            redirect(SELF_URL);
    }

    if (!is_authed()) {
        // Для AJAX отвечаем JSON-ошибкой, для страниц — форма входа
        if (in_array($action, ['save', 'upload', 'mark', 'source_save'], true)) {
            json_out(['ok' => false, 'error' => 'Сессия истекла. Войдите заново.'], 401);
        }
        view_login();
        return;
    }

    switch ($action) {
        case 'edit':        view_edit();      return;
        case 'markup':      view_markup();    return;
        case 'source':      view_source();    return;
        case 'save':        do_save();        return;
        case 'mark':        do_mark();        return;
        case 'source_save': do_source_save(); return;
        case 'upload':      do_upload();      return;
        case 'restore':     do_restore();     return;
        case 'preview':     view_preview();   return;
        case 'diff':        view_diff();      return;
        case 'passwd':      do_passwd();      return;
        default:            view_dashboard(); return;
    }
}

/* ============================== Хелперы ============================== */

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function page_fail(string $msg, int $code = 400): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<meta charset="utf-8"><p>' . e($msg) . '</p><p><a href="' . e(SELF_URL) . '">← Назад</a></p>';
    exit;
}

function ensure_dirs(): void
{
    foreach ([DATA_DIR, VERS_DIR, UPLOADS_DIR] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
    // Закрываем lp-data от прямого доступа (Apache); для nginx — см. README
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n");
    }
}

function load_config(): array
{
    $cfg = json_decode((string)@file_get_contents(CONFIG_FILE), true);
    return is_array($cfg) ? $cfg : [];
}

function save_config(array $cfg): void
{
    atomic_write(CONFIG_FILE, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function atomic_write(string $path, string $content): bool
{
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function is_authed(): bool
{
    return !empty($_SESSION['lp_auth']);
}

function require_auth_page(): void
{
    if (!is_authed()) {
        view_login();
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    $t = (string)($_POST['csrf'] ?? '');
    return $t !== '' && hash_equals(csrf_token(), $t);
}

function check_csrf_page(): void
{
    if (!csrf_ok()) {
        page_fail('Недействительный CSRF-токен. Обновите страницу и повторите.', 403);
    }
}

function check_csrf_json(): void
{
    if (!csrf_ok()) {
        json_out(['ok' => false, 'error' => 'Недействительный CSRF-токен. Обновите страницу.'], 403);
    }
}

/** Проверяет относительный путь редактируемого файла и возвращает полный путь. */
function resolve_file(string $name, bool $json): string
{
    $fail = function (string $msg) use ($json): never {
        $json ? json_out(['ok' => false, 'error' => $msg], 400) : page_fail($msg);
    };
    if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')
        || $name[0] === '/' || str_contains($name, '//')) {
        $fail('Некорректное имя файла.');
    }
    // запрещены сегменты "..", "." и скрытые файлы/каталоги
    if (preg_match('#(^|/)\.#', $name)) {
        $fail('Некорректное имя файла.');
    }
    if (!preg_match('/\.html?$/i', $name)) {
        $fail('Редактировать можно только .html/.htm файлы.');
    }
    if (explode('/', $name, 2)[0] === 'lp-data') {
        $fail('Это служебная директория редактора.');
    }
    $path = BASE_DIR . '/' . $name;
    if (!is_file($path)) {
        $fail('Файл не найден: ' . $name);
    }
    // симлинки наружу тоже не редактируем
    $real = realpath($path);
    $base = realpath(BASE_DIR);
    if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
        $fail('Некорректное имя файла.');
    }
    return $path;
}

/** HTML-файлы в директории лендинга и её поддиректориях (относительные пути). */
function list_html_files(): array
{
    $skipDirs = ['lp-data', 'uploads'];
    $inner = new RecursiveDirectoryIterator(BASE_DIR, FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator(
        $inner,
        function (SplFileInfo $cur) use ($skipDirs): bool {
            $name = $cur->getFilename();
            if ($name !== '' && $name[0] === '.') {
                return false; // скрытые файлы и каталоги (.git и т.п.)
            }
            if ($cur->isDir()) {
                return !in_array($name, $skipDirs, true);
            }
            return (bool)preg_match('/\.html?$/i', $name);
        }
    );
    $it = new RecursiveIteratorIterator($filter);
    $it->setMaxDepth(8);

    $files = [];
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen(BASE_DIR) + 1);
        $files[] = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    return $files;
}

/** Абсолютный URL-путь до editor.php — не зависит от тега <base> на странице. */
function self_href(): string
{
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    return is_string($path) && $path !== '' ? $path : SELF_URL;
}

/** Относительный путь как href: каждый сегмент кодируется отдельно. */
function href_path(string $file): string
{
    return implode('/', array_map('rawurlencode', explode('/', $file)));
}

/**
 * Для файла из поддиректории добавляет <base>, чтобы относительные пути
 * картинок и стилей работали при отдаче страницы через editor.php.
 * В сохраняемый файл тег не попадает: сервер патчит исходник точечно.
 */
function inject_base(string $html, string $file): string
{
    $dir = dirname($file);
    if ($dir === '.' || $dir === '') {
        return $html;
    }
    if (preg_match('/<base[\s>]/i', $html)) {
        return $html; // у страницы уже есть свой base
    }
    $tag = "\n" . '<base data-lp-editor href="' . e($dir) . '/">';
    if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $pos = (int)$m[0][1] + strlen($m[0][0]);
        return substr_replace($html, $tag, $pos, 0);
    }
    return $tag . $html;
}

/* ============================== Версии ============================== */

function versions_dir(string $file): string
{
    return VERS_DIR . '/' . $file;
}

/** Снимает копию текущего состояния файла в хранилище версий. */
function snapshot(string $file): void
{
    $dir = versions_dir($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(2)) . '.html';
    copy(BASE_DIR . '/' . $file, $dir . '/' . $name);
    prune_versions($dir);
}

function prune_versions(string $dir): void
{
    $list = list_versions_raw($dir);
    foreach (array_slice($list, MAX_VERSIONS) as $old) {
        @unlink($dir . '/' . $old);
    }
}

/** Имена файлов версий, новые сначала. */
function list_versions_raw(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $list = array_values(array_filter(
        scandir($dir) ?: [],
        fn($f) => preg_match('/^\d{8}_\d{6}_[0-9a-f]+\.html$/', $f)
    ));
    rsort($list);
    return $list;
}

function version_path(string $file, string $ver, bool $json): string
{
    $fail = function (string $msg) use ($json): never {
        $json ? json_out(['ok' => false, 'error' => $msg], 400) : page_fail($msg);
    };
    if (!preg_match('/^\d{8}_\d{6}_[0-9a-f]+\.html$/', $ver)) {
        $fail('Некорректное имя версии.');
    }
    $path = versions_dir($file) . '/' . $ver;
    if (!is_file($path)) {
        $fail('Версия не найдена.');
    }
    return $path;
}

function version_date(string $ver): string
{
    $dt = DateTime::createFromFormat('Ymd_His', substr($ver, 0, 15));
    return $dt ? $dt->format('d.m.Y H:i:s') : $ver;
}

/* ========================= Патчинг HTML ========================= */
/*
 * Клиент присылает упорядоченный список правок для editable-элементов
 * ВЕРХНЕГО УРОВНЯ (не вложенных в другой editable): innerHTML и/или
 * атрибуты src/href. Сервер находит те же элементы в исходном файле
 * (в том же порядке) и заменяет только их содержимое — остальная
 * разметка файла остаётся байт-в-байт нетронутой.
 */

function patch_html(string $src, array $edits): array
{
    $void = array_flip(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
                        'link', 'meta', 'param', 'source', 'track', 'wbr']);
    $tagRe = '/<([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/';
    $out = $src;
    $offset = 0;
    $idx = 0;

    while (preg_match($tagRe, $out, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $full = $m[0][0];
        $pos = (int)$m[0][1];
        $tag = strtolower($m[1][0]);
        $attrs = $m[2][0];
        $afterOpen = $pos + strlen($full);

        // теги внутри HTML-комментариев — не элементы, пропускаем
        if ($skip = comment_skip($out, $pos)) {
            $offset = $skip;
            continue;
        }

        // Содержимое <script>/<style> не сканируем — там не бывает editable-элементов
        if ($tag === 'script' || $tag === 'style') {
            $close = stripos($out, '</' . $tag, $afterOpen);
            $offset = $close === false ? $afterOpen : $close + 1;
            continue;
        }

        if (!preg_match('/(?:^|\s)editable(?=[\s=\/]|$)/i', $attrs)) {
            $offset = $afterOpen;
            continue;
        }

        if (!array_key_exists($idx, $edits)) {
            return ['ok' => false, 'error' => 'Структура страницы изменилась: на диске больше editable-элементов, чем в редакторе. Перезагрузите страницу редактора.'];
        }
        $edit = $edits[$idx];
        $idx++;

        // 1) Атрибуты открывающего тега (разрешены только src и href)
        if (!empty($edit['attrs'])) {
            $newTag = $full;
            foreach (['src', 'href'] as $a) {
                if (array_key_exists($a, $edit['attrs'])) {
                    $newTag = set_attr_in_tag($newTag, $a, (string)$edit['attrs'][$a]);
                }
            }
            if ($newTag !== $full) {
                $out = substr_replace($out, $newTag, $pos, strlen($full));
                $afterOpen = $pos + strlen($newTag);
            }
        }

        if (isset($void[$tag])) {
            $offset = $afterOpen;
            continue;
        }

        // 2) innerHTML — от конца открывающего тега до парного закрывающего
        $closing = find_closing_tag($out, $tag, $afterOpen);
        if ($closing === null) {
            return ['ok' => false, 'error' => "Не найден закрывающий тег </{$tag}> для editable-элемента №{$idx}. Все editable-элементы должны иметь явный закрывающий тег."];
        }
        [$closeStart, $closeEnd] = $closing;
        if (array_key_exists('inner', $edit)) {
            $out = substr_replace($out, $edit['inner'], $afterOpen, $closeStart - $afterOpen);
            $offset = $afterOpen + strlen($edit['inner']) + ($closeEnd - $closeStart);
        } else {
            $offset = $closeEnd;
        }
    }

    if ($idx !== count($edits)) {
        return ['ok' => false, 'error' => 'Структура страницы изменилась: в редакторе больше editable-элементов, чем на диске. Перезагрузите страницу редактора.'];
    }
    return ['ok' => true, 'html' => $out];
}

/** Ищет парный закрывающий тег с учётом вложенных одноимённых. Возвращает [начало, конец]. */
function find_closing_tag(string $s, string $tag, int $from): ?array
{
    $len = strlen($s);
    $tl = strlen($tag);
    $depth = 1;
    $pos = $from;

    while ($pos < $len) {
        $close = stripos($s, '</' . $tag, $pos);
        if ($close === false) {
            return null;
        }
        $open = stripos($s, '<' . $tag, $pos);

        if ($open !== false && $open < $close) {
            $ch = $s[$open + 1 + $tl] ?? '';
            if ($ch === '>' || $ch === '/' || ctype_space($ch)) {
                $depth++;
            }
            $pos = $open + 1;
            continue;
        }

        $ch = $s[$close + 2 + $tl] ?? '';
        if ($ch === '>' || ctype_space($ch)) {
            $depth--;
            if ($depth === 0) {
                $gt = strpos($s, '>', $close);
                return $gt === false ? null : [$close, $gt + 1];
            }
        }
        $pos = $close + 1;
    }
    return null;
}

/** Заменяет (или добавляет) атрибут в строке открывающего тега. */
function set_attr_in_tag(string $tag, string $name, string $value): string
{
    $esc = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $re = '/(\s' . preg_quote($name, '/') . '\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s>]*)/i';
    if (preg_match($re, $tag)) {
        return (string)preg_replace_callback(
            $re,
            fn(array $m): string => $m[1] . '"' . $esc . '"',
            $tag,
            1
        );
    }
    if (substr($tag, -2) === '/>') {
        return substr($tag, 0, -2) . ' ' . $name . '="' . $esc . '" />';
    }
    return substr($tag, 0, -1) . ' ' . $name . '="' . $esc . '">';
}

/** Добавляет булев атрибут editable в строку открывающего тега. */
function add_editable_to_tag(string $tag): string
{
    if (substr($tag, -2) === '/>') {
        return substr($tag, 0, -2) . ' editable />';
    }
    return substr($tag, 0, -1) . ' editable>';
}

/** Удаляет атрибут из строки открывающего тега. */
function remove_attr_in_tag(string $tag, string $name): string
{
    return (string)preg_replace(
        '/\s' . preg_quote($name, '/') . '(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>\/]*))?(?=[\s>\/])/i',
        '',
        $tag,
        1
    );
}

/** Если $pos внутри HTML-комментария — вернуть позицию после его конца, иначе 0. */
function comment_skip(string $s, int $pos): int
{
    $start = strrpos(substr($s, 0, $pos), '<!--');
    if ($start === false) {
        return 0;
    }
    $end = strpos($s, '-->', $start);
    if ($end !== false && $end + 3 <= $pos) {
        return 0; // комментарий закрылся раньше
    }
    return $end === false ? strlen($s) : $end + 3;
}

/*
 * Режим разметки: клиент присылает желаемый набор editable-элементов
 * в виде пар (имя тега, порядковый номер среди тегов этого имени).
 * Сервер проходит по исходнику, добавляет атрибут editable нужным тегам
 * и снимает его с остальных. Нумерация на клиенте и сервере совпадает:
 * обе стороны считают элементы в порядке документа, не считая содержимое
 * комментариев и <script>/<style>.
 */
function apply_marks(string $src, array $marks): array
{
    $want = [];
    foreach ($marks as $mk) {
        $want[$mk['tag'] . ':' . $mk['n']] = false; // false = ещё не встречен
    }

    $tagRe = '/<([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/';
    $out = $src;
    $offset = 0;
    $seen = [];

    while (preg_match($tagRe, $out, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $full = $m[0][0];
        $pos = (int)$m[0][1];
        $tag = strtolower($m[1][0]);
        $attrs = $m[2][0];
        $afterOpen = $pos + strlen($full);

        if ($skip = comment_skip($out, $pos)) {
            $offset = $skip;
            continue;
        }
        if ($tag === 'script' || $tag === 'style') {
            $close = stripos($out, '</' . $tag, $afterOpen);
            $offset = $close === false ? $afterOpen : $close + 1;
            continue;
        }

        $n = $seen[$tag] = ($seen[$tag] ?? -1) + 1;
        $key = $tag . ':' . $n;
        $isWanted = array_key_exists($key, $want);
        if ($isWanted) {
            $want[$key] = true;
        }
        $has = (bool)preg_match('/(?:^|\s)editable(?=[\s=\/]|$)/i', $attrs);

        if ($isWanted && !$has) {
            $newTag = add_editable_to_tag($full);
        } elseif (!$isWanted && $has) {
            $newTag = remove_attr_in_tag($full, 'editable');
        } else {
            $offset = $afterOpen;
            continue;
        }
        $out = substr_replace($out, $newTag, $pos, strlen($full));
        $offset = $pos + strlen($newTag);
    }

    $missing = array_keys(array_filter($want, fn($v) => $v === false));
    if ($missing) {
        return ['ok' => false, 'error' => 'Не удалось найти в файле элементы: ' . implode(', ', $missing)
            . '. Возможно, эти блоки создаёт JavaScript страницы — их нельзя разметить; '
            . 'добавьте атрибут editable вручную через редактор кода.'];
    }
    return ['ok' => true, 'html' => $out];
}

/*
 * Свободный режим: правки адресуются не атрибутом editable, а парой
 * (имя тега, порядковый номер среди тегов этого имени) — как в разметке.
 * Файл при этом не содержит и не получает никаких атрибутов.
 * Сначала находим все блоки в исходных координатах, затем применяем
 * замены с конца файла, чтобы позиции не сдвигались.
 */
function patch_by_ordinal(string $src, array $edits): array
{
    $void = array_flip(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
                        'link', 'meta', 'param', 'source', 'track', 'wbr']);
    $want = [];
    foreach ($edits as $i => $e) {
        $want[$e['tag'] . ':' . $e['n']] = $i;
    }

    $tagRe = '/<([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/';
    $offset = 0;
    $seen = [];
    $found = []; // key => [начало тега, конец тега, начало закрывающего, конец закрывающего]

    while (preg_match($tagRe, $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $full = $m[0][0];
        $pos = (int)$m[0][1];
        $tag = strtolower($m[1][0]);
        $afterOpen = $pos + strlen($full);

        if ($skip = comment_skip($src, $pos)) {
            $offset = $skip;
            continue;
        }
        if ($tag === 'script' || $tag === 'style') {
            $close = stripos($src, '</' . $tag, $afterOpen);
            $offset = $close === false ? $afterOpen : $close + 1;
            continue;
        }

        $n = $seen[$tag] = ($seen[$tag] ?? -1) + 1;
        $key = $tag . ':' . $n;
        if (isset($want[$key])) {
            if (isset($void[$tag])) {
                $found[$key] = [$pos, $afterOpen, null, null];
            } else {
                $closing = find_closing_tag($src, $tag, $afterOpen);
                if ($closing === null) {
                    return ['ok' => false, 'error' => "Не найден закрывающий тег </{$tag}> для блока {$key}."];
                }
                $found[$key] = [$pos, $afterOpen, $closing[0], $closing[1]];
            }
        }
        // вложенные теги тоже считаем — нумерация должна совпадать с DOM
        $offset = $afterOpen;
    }

    if (count($found) !== count($want)) {
        $missing = implode(', ', array_keys(array_diff_key($want, $found)));
        return ['ok' => false, 'error' => 'Не удалось найти в файле блоки: ' . $missing
            . '. Возможно, страницу изменяет JavaScript. Перезагрузите редактор.'];
    }

    // блоки не должны пересекаться (редактор не присылает вложенные)
    $ranges = $found;
    uasort($ranges, fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $prevEnd = -1;
    foreach ($ranges as $r) {
        if ($r[0] < $prevEnd) {
            return ['ok' => false, 'error' => 'Редактируемые блоки пересекаются. Перезагрузите редактор.'];
        }
        $prevEnd = $r[3] ?? $r[1];
    }

    uasort($found, fn(array $a, array $b): int => $b[0] <=> $a[0]);
    $out = $src;
    foreach ($found as $key => [$ts, $te, $cs, $ce]) {
        $edit = $edits[$want[$key]];
        if ($cs !== null && isset($edit['inner']) && is_string($edit['inner'])) {
            $out = substr_replace($out, $edit['inner'], $te, $cs - $te);
        }
        if (!empty($edit['attrs'])) {
            $tagStr = substr($src, $ts, $te - $ts);
            $newTag = $tagStr;
            foreach (['src', 'href'] as $a) {
                if (array_key_exists($a, $edit['attrs'])) {
                    $newTag = set_attr_in_tag($newTag, $a, (string)$edit['attrs'][$a]);
                }
            }
            if ($newTag !== $tagStr) {
                $out = substr_replace($out, $newTag, $ts, $te - $ts);
            }
        }
    }
    return ['ok' => true, 'html' => $out];
}

/** Считает элементы с атрибутом editable в исходнике (для панели). */
function count_editable(string $src): int
{
    $tagRe = '/<([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/';
    $count = 0;
    $offset = 0;
    while (preg_match($tagRe, $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $pos = (int)$m[0][1];
        $tag = strtolower($m[1][0]);
        $afterOpen = $pos + strlen($m[0][0]);
        if ($skip = comment_skip($src, $pos)) {
            $offset = $skip;
            continue;
        }
        if ($tag === 'script' || $tag === 'style') {
            $close = stripos($src, '</' . $tag, $afterOpen);
            $offset = $close === false ? $afterOpen : $close + 1;
            continue;
        }
        if (preg_match('/(?:^|\s)editable(?=[\s=\/]|$)/i', $m[2][0])) {
            $count++;
        }
        $offset = $afterOpen;
    }
    return $count;
}

/* ============================== Экшены ============================== */

function do_setup(): never
{
    $p1 = (string)($_POST['pass1'] ?? '');
    $p2 = (string)($_POST['pass2'] ?? '');
    if (mb_strlen($p1) < MIN_PASS_LEN) {
        view_setup('Пароль должен быть не короче ' . MIN_PASS_LEN . ' символов.');
    }
    if ($p1 !== $p2) {
        view_setup('Пароли не совпадают.');
    }
    save_config([
        'password_hash' => password_hash($p1, PASSWORD_DEFAULT),
        'created'       => date('c'),
    ]);
    session_regenerate_id(true);
    $_SESSION['lp_auth'] = true;
    redirect(SELF_URL);
}

function throttle_check(): ?string
{
    if (!is_file(THROTTLE_FILE)) {
        return null;
    }
    $d = json_decode((string)file_get_contents(THROTTLE_FILE), true) ?: [];
    if (($d['fails'] ?? 0) >= LOCK_AFTER && time() < ($d['ts'] ?? 0) + LOCK_SECONDS) {
        return 'Слишком много неудачных попыток. Подождите минуту и попробуйте снова.';
    }
    return null;
}

function throttle_fail(): void
{
    $d = json_decode((string)@file_get_contents(THROTTLE_FILE), true) ?: [];
    $fails = (time() < ($d['ts'] ?? 0) + LOCK_SECONDS) ? ($d['fails'] ?? 0) + 1 : 1;
    @file_put_contents(THROTTLE_FILE, json_encode(['fails' => $fails, 'ts' => time()]), LOCK_EX);
}

function do_login(): never
{
    if ($msg = throttle_check()) {
        view_login($msg);
    }
    $cfg = load_config();
    $pass = (string)($_POST['password'] ?? '');
    if ($pass === '' || !password_verify($pass, (string)($cfg['password_hash'] ?? ''))) {
        throttle_fail();
        usleep(500_000);
        view_login('Неверный пароль.');
    }
    @unlink(THROTTLE_FILE);
    session_regenerate_id(true);
    $_SESSION['lp_auth'] = true;
    redirect(SELF_URL);
}

function do_passwd(): never
{
    check_csrf_page();
    $cfg = load_config();
    $old = (string)($_POST['old'] ?? '');
    $p1 = (string)($_POST['pass1'] ?? '');
    $p2 = (string)($_POST['pass2'] ?? '');
    if (!password_verify($old, (string)($cfg['password_hash'] ?? ''))) {
        redirect(SELF_URL . '?err=' . rawurlencode('Текущий пароль указан неверно.'));
    }
    if (mb_strlen($p1) < MIN_PASS_LEN) {
        redirect(SELF_URL . '?err=' . rawurlencode('Новый пароль должен быть не короче ' . MIN_PASS_LEN . ' символов.'));
    }
    if ($p1 !== $p2) {
        redirect(SELF_URL . '?err=' . rawurlencode('Новые пароли не совпадают.'));
    }
    $cfg['password_hash'] = password_hash($p1, PASSWORD_DEFAULT);
    save_config($cfg);
    redirect(SELF_URL . '?msg=passwd');
}

function do_save(): never
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);

    $edits = json_decode((string)($_POST['edits'] ?? ''), true);
    if (!is_array($edits)) {
        json_out(['ok' => false, 'error' => 'Некорректные данные правок.'], 400);
    }
    $by = (string)($_POST['by'] ?? 'attr'); // attr — по атрибутам editable, ordinal — свободный режим
    if (!in_array($by, ['attr', 'ordinal'], true)) {
        json_out(['ok' => false, 'error' => 'Некорректный способ адресации правок.'], 400);
    }
    $norm = [];
    foreach ($edits as $e) {
        if (!is_array($e)) {
            json_out(['ok' => false, 'error' => 'Некорректные данные правок.'], 400);
        }
        $n = [];
        if ($by === 'ordinal') {
            if (!isset($e['tag'], $e['n'])
                || !preg_match('/^[a-z][a-z0-9-]*$/i', (string)$e['tag'])
                || (!is_int($e['n']) && !ctype_digit((string)$e['n']))) {
                json_out(['ok' => false, 'error' => 'Некорректные данные правок.'], 400);
            }
            $n['tag'] = strtolower((string)$e['tag']);
            $n['n'] = (int)$e['n'];
        }
        if (isset($e['inner']) && is_string($e['inner'])) {
            $n['inner'] = $e['inner'];
        }
        foreach (['src', 'href'] as $a) {
            if (isset($e['attrs'][$a]) && is_string($e['attrs'][$a])) {
                $n['attrs'][$a] = $e['attrs'][$a];
            }
        }
        $norm[] = $n;
    }

    // Защита от перезаписи чужих правок: файл не должен был измениться с момента открытия
    clearstatcache(true, $path);
    $clientMtime = (string)($_POST['mtime'] ?? '');
    if ($clientMtime !== '' && $clientMtime !== (string)filemtime($path)) {
        json_out(['ok' => false, 'error' => 'Файл был изменён вне этого редактора. Перезагрузите страницу редактора, чтобы не затереть чужие правки.'], 409);
    }

    $src = (string)file_get_contents($path);
    $res = $by === 'ordinal' ? patch_by_ordinal($src, $norm) : patch_html($src, $norm);
    if (!$res['ok']) {
        json_out(['ok' => false, 'error' => $res['error']], 422);
    }

    $changed = $res['html'] !== $src;
    if ($changed) {
        snapshot($file);
        if (!atomic_write($path, $res['html'])) {
            json_out(['ok' => false, 'error' => 'Не удалось записать файл. Проверьте права на директорию.'], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_upload(): never
{
    check_csrf_json();
    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        json_out(['ok' => false, 'error' => 'Файл не получен.'], 400);
    }
    $f = $_FILES['image'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_out(['ok' => false, 'error' => 'Ошибка загрузки (код ' . (int)$f['error'] . ').'], 400);
    }
    if ((int)$f['size'] > UPLOAD_MAX_BYTES) {
        json_out(['ok' => false, 'error' => 'Файл больше ' . (UPLOAD_MAX_BYTES >> 20) . ' МБ.'], 400);
    }

    $mimeToExt = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($f['tmp_name']);
    if (!isset($mimeToExt[$mime])) {
        json_out(['ok' => false, 'error' => 'Разрешены только изображения: JPEG, PNG, GIF, WebP, AVIF.'], 400);
    }

    $name = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $mimeToExt[$mime];
    if (!move_uploaded_file($f['tmp_name'], UPLOADS_DIR . '/' . $name)) {
        json_out(['ok' => false, 'error' => 'Не удалось сохранить файл. Проверьте права на uploads/.'], 500);
    }
    // URL строится относительно редактируемого файла: странице из
    // поддиректории нужен префикс ../ до общей папки uploads в корне
    $fileParam = (string)($_POST['file'] ?? '');
    $prefix = '';
    if ($fileParam !== '') {
        resolve_file($fileParam, true);
        $prefix = str_repeat('../', substr_count($fileParam, '/'));
    }
    json_out(['ok' => true, 'url' => $prefix . 'uploads/' . $name]);
}

function do_mark(): never
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);

    $marks = json_decode((string)($_POST['marks'] ?? ''), true);
    if (!is_array($marks)) {
        json_out(['ok' => false, 'error' => 'Некорректные данные разметки.'], 400);
    }
    $norm = [];
    foreach ($marks as $mk) {
        if (!is_array($mk) || !isset($mk['tag'], $mk['n'])
            || !preg_match('/^[a-z][a-z0-9-]*$/i', (string)$mk['tag'])
            || (!is_int($mk['n']) && !ctype_digit((string)$mk['n']))) {
            json_out(['ok' => false, 'error' => 'Некорректные данные разметки.'], 400);
        }
        $norm[] = ['tag' => strtolower((string)$mk['tag']), 'n' => (int)$mk['n']];
    }

    clearstatcache(true, $path);
    $clientMtime = (string)($_POST['mtime'] ?? '');
    if ($clientMtime !== '' && $clientMtime !== (string)filemtime($path)) {
        json_out(['ok' => false, 'error' => 'Файл был изменён вне этого редактора. Перезагрузите страницу разметки.'], 409);
    }

    $src = (string)file_get_contents($path);
    $res = apply_marks($src, $norm);
    if (!$res['ok']) {
        json_out(['ok' => false, 'error' => $res['error']], 422);
    }
    $changed = $res['html'] !== $src;
    if ($changed) {
        snapshot($file);
        if (!atomic_write($path, $res['html'])) {
            json_out(['ok' => false, 'error' => 'Не удалось записать файл. Проверьте права на директорию.'], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_source_save(): never
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);
    if (!isset($_POST['content']) || !is_string($_POST['content'])) {
        json_out(['ok' => false, 'error' => 'Нет содержимого.'], 400);
    }
    $content = $_POST['content'];

    clearstatcache(true, $path);
    $clientMtime = (string)($_POST['mtime'] ?? '');
    if ($clientMtime !== '' && $clientMtime !== (string)filemtime($path)) {
        json_out(['ok' => false, 'error' => 'Файл был изменён вне этого редактора. Скопируйте свои правки, перезагрузите страницу и повторите.'], 409);
    }

    $src = (string)file_get_contents($path);
    $changed = $content !== $src;
    if ($changed) {
        snapshot($file);
        if (!atomic_write($path, $content)) {
            json_out(['ok' => false, 'error' => 'Не удалось записать файл. Проверьте права на директорию.'], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_restore(): never
{
    check_csrf_page();
    $file = (string)($_POST['file'] ?? '');
    resolve_file($file, false);
    $ver = (string)($_POST['ver'] ?? '');
    $vpath = version_path($file, $ver, false);

    snapshot($file); // текущее состояние тоже сохраняем перед откатом
    if (!atomic_write(BASE_DIR . '/' . $file, (string)file_get_contents($vpath))) {
        page_fail('Не удалось записать файл при откате.', 500);
    }
    redirect(SELF_URL . '?versions=' . rawurlencode($file) . '&msg=restored');
}

/* ============================== Страницы ============================== */

function layout(string $title, string $body): never
{
    $t = e($title);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{$t}</title>
<style>
:root { color-scheme: light; }
* { box-sizing: border-box; }
body { margin: 0; background: #f3f4f6; color: #111827;
       font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
.wrap { max-width: 720px; margin: 0 auto; padding: 32px 16px 64px; }
h1 { font-size: 22px; margin: 0 0 20px; }
h1 small { font-weight: 400; color: #6b7280; font-size: 14px; margin-left: 8px; }
.card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px;
        padding: 20px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(0,0,0,.04); }
.file-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.file-name { font-weight: 600; font-size: 16px; flex: 1 1 auto; min-width: 140px; }
.file-meta { color: #6b7280; font-size: 13px; }
.btn { display: inline-block; padding: 8px 14px; border-radius: 8px; border: 1px solid #d1d5db;
       background: #fff; color: #111827; text-decoration: none; font-size: 14px; cursor: pointer; }
.btn:hover { background: #f9fafb; }
.btn-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
.btn-primary:hover { background: #1d4ed8; }
.btn-danger { color: #b91c1c; border-color: #fca5a5; }
.btn-danger:hover { background: #fef2f2; }
.btn-sm { padding: 4px 10px; font-size: 13px; }
details { margin-top: 14px; }
summary { cursor: pointer; color: #2563eb; font-size: 14px; user-select: none; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
td, th { padding: 7px 8px; border-bottom: 1px solid #f3f4f6; text-align: left; }
th { color: #6b7280; font-weight: 500; font-size: 13px; }
td form { display: inline; }
input[type=password], input[type=text] { width: 100%; padding: 9px 12px; border: 1px solid #d1d5db;
       border-radius: 8px; font-size: 15px; margin: 4px 0 12px; }
label { font-size: 14px; color: #374151; }
.msg { padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 14px;
       background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
.msg-err { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
.muted { color: #6b7280; font-size: 13px; }
.topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.topbar form { margin: 0; }
.d-wrap { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow-x: auto;
          padding: 8px 0; font: 12.5px/1.55 ui-monospace, "Cascadia Code", Consolas, monospace; }
.d-line { display: grid; grid-template-columns: 3.2em 3.2em 1.1em 1fr; white-space: pre-wrap;
          word-break: break-all; }
.d-no { color: #9ca3af; text-align: right; padding-right: 8px; user-select: none; }
.d-mark { color: #6b7280; text-align: center; user-select: none; }
.d-text { padding-right: 12px; }
.d-add { background: #ecfdf5; } .d-add .d-text { color: #065f46; }
.d-del { background: #fef2f2; } .d-del .d-text { color: #991b1b; }
.d-skip { color: #6b7280; text-align: center; padding: 4px 0; background: #f9fafb;
          border-top: 1px dashed #e5e7eb; border-bottom: 1px dashed #e5e7eb;
          font: 12px system-ui, sans-serif; }
</style>
</head>
<body>
<div class="wrap">
{$body}
</div>
</body>
</html>
HTML;
    exit;
}

function view_setup(string $error = ''): never
{
    $err = $error !== '' ? '<div class="msg msg-err">' . e($error) . '</div>' : '';
    $self = e(SELF_URL);
    layout('Настройка редактора', <<<HTML
<h1>Первый запуск редактора</h1>
{$err}
<div class="card">
  <p>Задайте пароль для входа в режим редактирования (минимум 8 символов).</p>
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="setup">
    <label>Пароль</label>
    <input type="password" name="pass1" required autofocus>
    <label>Пароль ещё раз</label>
    <input type="password" name="pass2" required>
    <button class="btn btn-primary" type="submit">Сохранить и войти</button>
  </form>
</div>
<p class="muted">Пароль хранится в виде хеша в <code>lp-data/config.json</code>. Забыли пароль — удалите этот файл и задайте новый.</p>
HTML);
}

function view_login(string $error = ''): never
{
    $err = $error !== '' ? '<div class="msg msg-err">' . e($error) . '</div>' : '';
    $self = e(SELF_URL);
    layout('Вход в редактор', <<<HTML
<h1>Редактор лендинга</h1>
{$err}
<div class="card">
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="login">
    <label>Пароль</label>
    <input type="password" name="password" required autofocus>
    <button class="btn btn-primary" type="submit">Войти</button>
  </form>
</div>
HTML);
}

function view_dashboard(): never
{
    $self = e(SELF_URL);
    $csrf = e(csrf_token());
    $openFor = (string)($_GET['versions'] ?? '');

    $flash = '';
    $msgs = [
        'restored' => 'Версия восстановлена. Текущее состояние перед откатом тоже сохранено в версиях.',
        'passwd'   => 'Пароль изменён.',
    ];
    if (isset($_GET['msg'], $msgs[$_GET['msg']])) {
        $flash = '<div class="msg">' . e($msgs[$_GET['msg']]) . '</div>';
    }
    if (!empty($_GET['err'])) {
        $flash .= '<div class="msg msg-err">' . e((string)$_GET['err']) . '</div>';
    }

    $cards = '';
    $files = list_html_files();
    if (!$files) {
        $cards = '<div class="card">В этой директории нет HTML-файлов. Положите лендинг рядом с <code>' . $self . '</code>.</div>';
    }
    foreach ($files as $f) {
        $fe = e($f);
        $fu = e(rawurlencode($f));
        $fh = e(href_path($f));
        $size = number_format((float)filesize(BASE_DIR . '/' . $f), 0, '', ' ');
        $mtime = date('d.m.Y H:i', (int)filemtime(BASE_DIR . '/' . $f));
        $blocks = count_editable((string)file_get_contents(BASE_DIR . '/' . $f));
        $blocksNote = $blocks > 0 ? 'блоков: ' . $blocks : 'без разметки — авторежим';
        $versions = list_versions_raw(versions_dir($f));
        $vcount = count($versions);

        $fid = 'cmp-' . substr(md5($f), 0, 8);
        $vrows = <<<HTML
<tr>
  <td><input type="radio" name="a" value="current" form="{$fid}" title="что было"></td>
  <td><input type="radio" name="b" value="current" form="{$fid}" checked title="что стало"></td>
  <td><strong>Текущий файл</strong></td>
  <td class="muted">{$size} Б</td>
  <td></td>
</tr>
HTML;
        foreach ($versions as $i => $v) {
            $ve = e($v);
            $vd = e(version_date($v));
            $vsize = number_format((float)filesize(versions_dir($f) . '/' . $v), 0, '', ' ');
            $ca = $i === 0 ? ' checked' : '';
            $vrows .= <<<HTML
<tr>
  <td><input type="radio" name="a" value="{$ve}" form="{$fid}"{$ca} title="что было"></td>
  <td><input type="radio" name="b" value="{$ve}" form="{$fid}" title="что стало"></td>
  <td><a href="{$self}?action=diff&file={$fu}&a={$ve}&b=current" title="Сравнить эту версию с текущим файлом">{$vd}</a></td>
  <td class="muted">{$vsize} Б</td>
  <td style="text-align:right; white-space:nowrap">
    <a class="btn btn-sm" href="{$self}?action=preview&file={$fu}&ver={$ve}" target="_blank">Просмотр</a>
    <form method="post" action="{$self}" onsubmit="return confirm('Откатить {$fe} к версии от {$vd}?')">
      <input type="hidden" name="action" value="restore">
      <input type="hidden" name="csrf" value="{$csrf}">
      <input type="hidden" name="file" value="{$fe}">
      <input type="hidden" name="ver" value="{$ve}">
      <button class="btn btn-sm btn-danger" type="submit">Восстановить</button>
    </form>
  </td>
</tr>
HTML;
        }
        $vblock = $vcount === 0
            ? '<p class="muted" style="margin:10px 0 0">Версий пока нет — они появляются при каждом сохранении.</p>'
            : '<table><tr><th>было</th><th>стало</th><th>Версия <span style="font-weight:400">(клик — сравнить с текущим)</span></th><th>Размер</th><th></th></tr>'
              . $vrows . '</table>'
              . '<form id="' . $fid . '" method="get" action="' . $self . '" style="margin-top:10px">'
              . '<input type="hidden" name="action" value="diff">'
              . '<input type="hidden" name="file" value="' . $fe . '">'
              . '<button class="btn btn-sm" type="submit">🔀 Сравнить: было → стало</button></form>';
        $open = ($openFor === $f && $vcount > 0) ? ' open' : '';

        $cards .= <<<HTML
<div class="card">
  <div class="file-row">
    <span class="file-name">{$fe}</span>
    <span class="file-meta">{$size} Б · изменён {$mtime} · {$blocksNote}</span>
    <a class="btn" href="{$fh}" target="_blank">Открыть</a>
    <a class="btn" href="{$self}?action=markup&file={$fu}">Разметить</a>
    <a class="btn" href="{$self}?action=source&file={$fu}">Код</a>
    <a class="btn btn-primary" href="{$self}?action=edit&file={$fu}">Редактировать</a>
  </div>
  <details{$open}>
    <summary>Версии ({$vcount})</summary>
    {$vblock}
  </details>
</div>
HTML;
    }

    layout('Редактор лендинга', <<<HTML
<div class="topbar">
  <h1 style="margin:0">Редактор лендинга <small>HTML-файлы, включая поддиректории</small></h1>
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="logout">
    <input type="hidden" name="csrf" value="{$csrf}">
    <button class="btn btn-sm" type="submit">Выйти</button>
  </form>
</div>
{$flash}
{$cards}
<div class="card">
  <details>
    <summary>Сменить пароль</summary>
    <form method="post" action="{$self}" style="margin-top:12px; max-width:320px">
      <input type="hidden" name="action" value="passwd">
      <input type="hidden" name="csrf" value="{$csrf}">
      <label>Текущий пароль</label>
      <input type="password" name="old" required>
      <label>Новый пароль</label>
      <input type="password" name="pass1" required>
      <label>Новый пароль ещё раз</label>
      <input type="password" name="pass2" required>
      <button class="btn btn-primary" type="submit">Сменить</button>
    </form>
  </details>
</div>
<p class="muted">«Редактировать» работает с любой страницей: если блоки размечены атрибутом
<code>editable</code>, редактируются они; страницу без разметки редактор открывает в свободном
режиме — сам предлагает блоки, ничего не записывая в файл (из размеченной страницы он доступен
по ссылке «Все блоки»). «Разметить» закрепляет набор блоков в файле, «Код» — правка исходного HTML.</p>
HTML);
}

function view_edit(): never
{
    $file = (string)($_GET['file'] ?? '');
    $path = resolve_file($file, false);

    $html = inject_base((string)file_get_contents($path), $file);
    // страница без разметки (или ?all=1) редактируется в свободном режиме:
    // блоки выбирает эвристика, атрибуты в файл не записываются
    $mode = (isset($_GET['all']) || count_editable($html) === 0) ? 'free' : 'attr';
    $inject = editor_inject($file, csrf_token(), (string)filemtime($path), $mode);
    $p = strripos($html, '</body>');
    $html = $p !== false ? substr_replace($html, $inject, $p, 0) : $html . $inject;

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo $html;
    exit;
}

function view_preview(): never
{
    $file = (string)($_GET['file'] ?? '');
    resolve_file($file, false);
    $ver = (string)($_GET['ver'] ?? '');
    $vpath = version_path($file, $ver, false);

    $html = inject_base((string)file_get_contents($vpath), $file);
    $date = e(version_date($ver));
    $back = e(self_href() . '?versions=' . rawurlencode($file));
    $banner = <<<HTML
<div style="position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:2147483647;
background:#111827;color:#f9fafb;padding:10px 16px;border-radius:12px;
font:14px system-ui,sans-serif;box-shadow:0 10px 30px rgba(0,0,0,.35);white-space:nowrap">
Просмотр версии от {$date} &nbsp;·&nbsp; <a href="{$back}" style="color:#93c5fd">к списку версий</a>
</div>
HTML;
    $p = strripos($html, '</body>');
    $html = $p !== false ? substr_replace($html, $banner, $p, 0) : $html . $banner;

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo $html;
    exit;
}

/* ============================== Сравнение версий ============================== */

/** Возвращает [текст, подпись] для стороны сравнения: имя версии или current. */
function diff_side(string $file, string $ver): array
{
    if ($ver === '' || $ver === 'current') {
        return [(string)file_get_contents(BASE_DIR . '/' . $file), 'текущий файл'];
    }
    $vpath = version_path($file, $ver, false);
    return [(string)file_get_contents($vpath), 'версия от ' . version_date($ver)];
}

/** Построчный diff. Возвращает список операций ['='|'-'|'+', строка]. */
function diff_lines(string $old, string $new): array
{
    $a = explode("\n", $old);
    $b = explode("\n", $new);
    $na = count($a);
    $nb = count($b);

    // общий префикс и суффикс не участвуют в LCS
    $start = 0;
    while ($start < $na && $start < $nb && $a[$start] === $b[$start]) {
        $start++;
    }
    $endA = $na;
    $endB = $nb;
    while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
        $endA--;
        $endB--;
    }

    $ops = [];
    for ($i = 0; $i < $start; $i++) {
        $ops[] = ['=', $a[$i]];
    }

    $ma = $endA - $start;
    $mb = $endB - $start;
    if ($ma > 0 && $mb > 0 && $ma * $mb <= 2_000_000) {
        $ops = array_merge($ops, lcs_ops(array_slice($a, $start, $ma), array_slice($b, $start, $mb)));
    } else {
        // слишком большая или тривиальная середина — показываем как замену блока
        for ($i = $start; $i < $endA; $i++) {
            $ops[] = ['-', $a[$i]];
        }
        for ($j = $start; $j < $endB; $j++) {
            $ops[] = ['+', $b[$j]];
        }
    }

    for ($i = $endA; $i < $na; $i++) {
        $ops[] = ['=', $a[$i]];
    }
    return $ops;
}

/** LCS-диф двух списков строк (классическое ДП с обратным проходом). */
function lcs_ops(array $a, array $b): array
{
    $n = count($a);
    $m = count($b);
    $w = $m + 1;
    $dp = new SplFixedArray(($n + 1) * $w); // null трактуем как 0

    for ($i = $n - 1; $i >= 0; $i--) {
        $ai = $a[$i];
        for ($j = $m - 1; $j >= 0; $j--) {
            if ($ai === $b[$j]) {
                $dp[$i * $w + $j] = ($dp[($i + 1) * $w + $j + 1] ?? 0) + 1;
            } else {
                $x = $dp[($i + 1) * $w + $j] ?? 0;
                $y = $dp[$i * $w + $j + 1] ?? 0;
                $dp[$i * $w + $j] = $x >= $y ? $x : $y;
            }
        }
    }

    $ops = [];
    $i = 0;
    $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $ops[] = ['=', $a[$i]];
            $i++;
            $j++;
        } elseif (($dp[($i + 1) * $w + $j] ?? 0) >= ($dp[$i * $w + $j + 1] ?? 0)) {
            $ops[] = ['-', $a[$i]];
            $i++;
        } else {
            $ops[] = ['+', $b[$j]];
            $j++;
        }
    }
    for (; $i < $n; $i++) {
        $ops[] = ['-', $a[$i]];
    }
    for (; $j < $m; $j++) {
        $ops[] = ['+', $b[$j]];
    }
    return $ops;
}

/** HTML-рендер диффа: 3 строки контекста, длинные совпадения свёрнуты. */
function render_diff_html(array $ops): string
{
    $rows = []; // [тип, № в старом, № в новом, строка]
    $o = 1;
    $n = 1;
    foreach ($ops as [$t, $line]) {
        if ($t === '=') {
            $rows[] = ['=', $o++, $n++, $line];
        } elseif ($t === '-') {
            $rows[] = ['-', $o++, null, $line];
        } else {
            $rows[] = ['+', null, $n++, $line];
        }
    }

    $ctx = 3;
    $total = count($rows);
    $show = array_fill(0, $total, false);
    foreach ($rows as $i => $r) {
        if ($r[0] !== '=') {
            for ($k = max(0, $i - $ctx), $kEnd = min($total - 1, $i + $ctx); $k <= $kEnd; $k++) {
                $show[$k] = true;
            }
        }
    }

    $html = '';
    $skipped = 0;
    foreach ($rows as $i => [$t, $on, $nn, $line]) {
        if (!$show[$i]) {
            $skipped++;
            continue;
        }
        if ($skipped > 0) {
            $html .= '<div class="d-skip">⋯ пропущено одинаковых строк: ' . $skipped . '</div>';
            $skipped = 0;
        }
        $cls = $t === '-' ? 'd-del' : ($t === '+' ? 'd-add' : 'd-ctx');
        $html .= '<div class="d-line ' . $cls . '"><span class="d-no">' . ($on ?? '')
            . '</span><span class="d-no">' . ($nn ?? '')
            . '</span><span class="d-mark">' . ($t === '=' ? '' : $t)
            . '</span><span class="d-text">' . e($line) . '</span></div>';
    }
    if ($skipped > 0) {
        $html .= '<div class="d-skip">⋯ пропущено одинаковых строк: ' . $skipped . '</div>';
    }
    return $html;
}

function view_diff(): never
{
    $file = (string)($_GET['file'] ?? '');
    resolve_file($file, false);
    $a = (string)($_GET['a'] ?? 'current');
    $b = (string)($_GET['b'] ?? 'current');
    [$oldText, $labelA] = diff_side($file, $a);
    [$newText, $labelB] = diff_side($file, $b);

    $identical = $oldText === $newText;
    $ops = $identical ? [] : diff_lines($oldText, $newText);
    $add = 0;
    $del = 0;
    foreach ($ops as [$t]) {
        if ($t === '+') $add++;
        elseif ($t === '-') $del++;
    }
    $diffHtml = $identical
        ? '<p class="muted" style="padding:14px 18px;margin:0">Содержимое идентично — различий нет.</p>'
        : render_diff_html($ops);

    $fe = e($file);
    $fu = e(rawurlencode($file));
    $self = e(SELF_URL);
    $la = e($labelA);
    $lb = e($labelB);
    $swap = e(SELF_URL . '?action=diff&file=' . rawurlencode($file)
        . '&a=' . rawurlencode($b === '' ? 'current' : $b)
        . '&b=' . rawurlencode($a === '' ? 'current' : $a));

    layout('Сравнение: ' . $file, <<<HTML
<div class="topbar">
  <h1 style="margin:0">Сравнение: {$fe}</h1>
  <a class="btn btn-sm" href="{$self}?versions={$fu}">← К версиям</a>
</div>
<div class="card" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
  <span>
    <span style="background:#fef2f2;color:#991b1b;padding:2px 10px;border-radius:6px">{$la}</span>
    →
    <span style="background:#ecfdf5;color:#065f46;padding:2px 10px;border-radius:6px">{$lb}</span>
  </span>
  <span class="muted">добавлено: <b style="color:#065f46">+{$add}</b> · удалено: <b style="color:#991b1b">−{$del}</b></span>
  <a class="btn btn-sm" href="{$swap}">⇄ Поменять местами</a>
</div>
<div class="d-wrap">
{$diffHtml}
</div>
HTML);
}

function view_markup(): never
{
    $file = (string)($_GET['file'] ?? '');
    $path = resolve_file($file, false);

    $html = inject_base((string)file_get_contents($path), $file);
    $inject = markup_inject($file, csrf_token(), (string)filemtime($path));
    $p = strripos($html, '</body>');
    $html = $p !== false ? substr_replace($html, $inject, $p, 0) : $html . $inject;

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo $html;
    exit;
}

function view_source(): never
{
    $file = (string)($_GET['file'] ?? '');
    $path = resolve_file($file, false);
    $fe = e($file);
    $self = e(SELF_URL);
    $fu = e(rawurlencode($file));
    $src = e((string)file_get_contents($path));
    $cfgJs = json_encode([
        'file'     => $file,
        'csrf'     => csrf_token(),
        'mtime'    => (string)filemtime($path),
        'endpoint' => SELF_URL,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

    layout('Код: ' . $file, <<<HTML
<div class="topbar">
  <h1 style="margin:0">Код: {$fe}</h1>
  <span>
    <a class="btn btn-sm" href="{$self}">← Назад</a>
    <a class="btn btn-sm" href="{$self}?action=markup&file={$fu}">Разметить</a>
    <a class="btn btn-sm" href="{$self}?action=edit&file={$fu}">Визуальный редактор</a>
  </span>
</div>
<div class="card">
  <textarea id="lp-src" spellcheck="false" autocomplete="off" style="width:100%;height:calc(100vh - 280px);
    min-height:320px;font:13px/1.5 ui-monospace,'Cascadia Code',Consolas,monospace;border:1px solid #d1d5db;
    border-radius:8px;padding:12px;resize:vertical;white-space:pre;overflow:auto;color-scheme:light">{$src}</textarea>
  <div style="display:flex;gap:12px;align-items:center;margin-top:12px;flex-wrap:wrap">
    <button class="btn btn-primary" id="lp-save-btn" type="button">💾 Сохранить (Ctrl+S)</button>
    <span class="muted" id="lp-src-status">Каждое сохранение создаёт версию — откат на главной странице.</span>
  </div>
</div>
<script>
(function () {
  var C = {$cfgJs};
  var ta = document.getElementById('lp-src');
  var btn = document.getElementById('lp-save-btn');
  var st = document.getElementById('lp-src-status');
  var dirty = false;

  ta.addEventListener('input', function () {
    dirty = true;
    st.textContent = 'Есть несохранённые изменения';
  });
  window.addEventListener('beforeunload', function (ev) {
    if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
  });
  ta.addEventListener('keydown', function (ev) {
    if (ev.key === 'Tab') {
      ev.preventDefault();
      ta.setRangeText('  ', ta.selectionStart, ta.selectionEnd, 'end');
      dirty = true;
    }
  });
  document.addEventListener('keydown', function (ev) {
    var k = ev.key.toLowerCase();
    if ((ev.ctrlKey || ev.metaKey) && (k === 's' || k === 'ы')) {
      ev.preventDefault();
      save();
    }
  });
  btn.addEventListener('click', save);

  function save() {
    st.textContent = 'Сохранение…';
    var body = new URLSearchParams();
    body.set('action', 'source_save');
    body.set('file', C.file);
    body.set('csrf', C.csrf);
    body.set('mtime', C.mtime);
    body.set('content', ta.value);
    fetch(C.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString(),
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) throw new Error(j.error || 'Не удалось сохранить');
        dirty = false;
        C.mtime = j.mtime;
        st.textContent = j.changed ? 'Сохранено ✓ (создана версия)' : 'Изменений нет — сохранять нечего';
      })
      .catch(function (e2) { st.textContent = 'Ошибка: ' + e2.message; });
  }
})();
</script>
HTML);
}

/* ===================== Клиентская часть редактора ===================== */

function editor_inject(string $file, string $csrf, string $mtime, string $mode): string
{
    $self = self_href(); // абсолютный путь: страница может содержать <base>
    $cfg = json_encode([
        'file'        => $file,
        'csrf'        => $csrf,
        'mtime'       => $mtime,
        'mode'        => $mode,
        'endpoint'    => $self,
        'dashboard'   => $self,
        'versionsUrl' => $self . '?versions=' . rawurlencode($file),
        'markupUrl'   => $self . '?action=markup&file=' . rawurlencode($file),
        'editAllUrl'  => $self . '?action=edit&file=' . rawurlencode($file) . '&all=1',
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

    $runtime = <<<'JS'
(function () {
  'use strict';
  var CFG = window.__LP_CFG;
  var dirty = false;
  var saving = false;

  /* ---- стили режима редактирования (не сохраняются в файл) ---- */
  var style = document.createElement('style');
  style.setAttribute('data-lp-editor', '');
  style.textContent = [
    '[editable]{outline:2px dashed rgba(37,99,235,.5);outline-offset:3px;min-height:1em;transition:outline-color .15s}',
    '[editable]:hover{outline-color:rgba(37,99,235,.95)}',
    '[editable]:focus{outline:2px solid #2563eb;outline-offset:3px}',
    'img[editable]{cursor:pointer}',
    'img[editable]:hover{filter:brightness(.8)}',
    'body{padding-bottom:90px !important}',
    '#lp-bar{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483647;',
    'display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:center;',
    'background:#111827;color:#f9fafb;padding:10px 14px;border-radius:14px;',
    'box-shadow:0 10px 30px rgba(0,0,0,.35);max-width:calc(100vw - 24px);',
    "font:14px/1.4 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}",
    '#lp-bar button,#lp-bar a{font:inherit;border:0;border-radius:9px;padding:7px 13px;cursor:pointer;',
    'background:#374151;color:#f9fafb;text-decoration:none;white-space:nowrap}',
    '#lp-bar button:hover,#lp-bar a:hover{background:#4b5563}',
    '#lp-bar .lp-primary{background:#2563eb}',
    '#lp-bar .lp-primary:hover{background:#1d4ed8}',
    '#lp-bar .lp-fmt{min-width:36px;padding:7px 9px;text-align:center}',
    '#lp-bar .lp-b{font-weight:700}',
    '#lp-bar .lp-i{font-style:italic}',
    '#lp-bar .lp-u{text-decoration:underline}',
    '#lp-bar .lp-s{text-decoration:line-through}',
    '#lp-bar .lp-on{background:#2563eb;box-shadow:inset 0 0 0 1px #93c5fd}',
    '#lp-bar .lp-sep{width:1px;align-self:stretch;background:#4b5563;margin:0 3px}',
    '#lp-status{opacity:.8;white-space:nowrap;margin-right:2px}'
  ].join('');
  document.head.appendChild(style);

  /* ---- редактируемые блоки ---- */
  // В свободном режиме (страница без разметки или ?all=1) блоки выбирает
  // эвристика; атрибут editable ставится только в DOM и в файл не попадает,
  // а правки адресуются парой (тег, порядковый номер тега в документе).
  var BLOCK_TAGS = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'P', 'BLOCKQUOTE', 'FIGCAPTION',
    'LI', 'DT', 'DD', 'TD', 'TH', 'BUTTON'];
  var CONTAINER_TAGS = ['DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'HEADER', 'FOOTER', 'MAIN',
    'SPAN', 'A', 'STRONG', 'EM', 'B', 'I', 'U', 'SMALL', 'LABEL'];

  function hasText(el) { return /\S/.test(el.textContent || ''); }
  function hasDirectText(el) {
    for (var i = 0; i < el.childNodes.length; i++) {
      var n = el.childNodes[i];
      if (n.nodeType === 3 && /\S/.test(n.nodeValue)) return true;
    }
    return false;
  }
  function isVisible(el) { return el.getClientRects().length > 0; }
  function isCandidate(el) {
    if (el.closest('[data-lp-editor]')) return false;
    var t = el.tagName;
    if (t === 'IMG') return isVisible(el);
    if (BLOCK_TAGS.indexOf(t) !== -1) return hasText(el) && isVisible(el);
    if (CONTAINER_TAGS.indexOf(t) !== -1) return hasDirectText(el) && isVisible(el);
    return false;
  }
  function ordinalOf(el) {
    var tag = el.tagName.toLowerCase();
    var same = Array.prototype.filter.call(document.getElementsByTagName(tag), function (x) {
      return !x.closest('[data-lp-editor]');
    });
    return { tag: tag, n: same.indexOf(el) };
  }

  var ordinals = null;
  if (CFG.mode === 'free') {
    var set = Array.prototype.filter.call(document.querySelectorAll('*'), isCandidate);
    Array.prototype.forEach.call(document.querySelectorAll('[editable]'), function (el) {
      if (!el.closest('[data-lp-editor]') && set.indexOf(el) === -1) set.push(el);
    });
    // только блоки верхнего уровня — вложенные друг в друга не нужны
    set = set.filter(function (el) {
      return !set.some(function (b) { return b !== el && b.contains(el); });
    });
    // порядковые номера фиксируем до любых правок DOM — они соответствуют файлу
    ordinals = new Map();
    set.forEach(function (el) {
      ordinals.set(el, ordinalOf(el));
      el.setAttribute('editable', '');
    });
  }

  var all = Array.prototype.slice.call(document.querySelectorAll('[editable]'));
  // Верхнеуровневые (не вложенные в другой editable) — единица сохранения.
  // Порядок совпадает с порядком открывающих тегов в исходном файле.
  var top = all.filter(function (el) {
    return !(el.parentElement && el.parentElement.closest('[editable]'));
  });

  all.forEach(function (el) {
    if (el.tagName === 'IMG') {
      el.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        pickImage(el);
      });
    } else {
      el.setAttribute('contenteditable', 'true');
      el.setAttribute('spellcheck', 'false');
      el.addEventListener('input', markDirty);
    }
  });

  // картинки внутри блоков тоже заменяемы по клику
  top.forEach(function (el) {
    if (el.tagName === 'IMG') return;
    Array.prototype.forEach.call(el.querySelectorAll('img'), function (img) {
      if (img.hasAttribute('editable')) return; // уже обработана выше
      img.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        pickImage(img);
      });
    });
  });

  /* В режиме редактирования переходы по ссылкам отключены */
  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-lp-editor]')) return;
    if (ev.target.closest('a')) ev.preventDefault();
  }, true);

  window.addEventListener('beforeunload', function (ev) {
    if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
  });

  document.addEventListener('keydown', function (ev) {
    if (!ev.ctrlKey && !ev.metaKey) return;
    var k = ev.key.toLowerCase();
    // вторые варианты — те же клавиши в русской раскладке
    if (k === 's' || k === 'ы') {
      ev.preventDefault();
      save();
    } else if (k === 'k' || k === 'л') {
      ev.preventDefault();
      editLink();
    }
  });

  /* ---- отслеживание выделения ----
     Клик по кнопке панели уводит фокус из contenteditable и теряет
     выделение, поэтому запоминаем последнее выделение внутри editable
     и восстанавливаем его перед применением форматирования. */
  var lastRange = null;
  var stateButtons = {};

  function selectionHost(sel) {
    var n = sel && sel.anchorNode;
    if (!n) return null;
    if (n.nodeType === 3) n = n.parentElement;
    if (!n || !n.closest || n.closest('[data-lp-editor]')) return null;
    return n.closest('[editable]');
  }

  document.addEventListener('selectionchange', function () {
    var sel = document.getSelection();
    if (selectionHost(sel) && sel.rangeCount > 0) {
      lastRange = sel.getRangeAt(0).cloneRange();
    }
    updateFmtState();
  });

  function restoreSelection() {
    var sel = document.getSelection();
    if (selectionHost(sel)) return true;
    if (!lastRange) return false;
    var n = lastRange.commonAncestorContainer;
    var el = n.nodeType === 3 ? n.parentElement : n;
    var host = el && el.closest ? el.closest('[editable]') : null;
    if (!host) return false;
    host.focus({ preventScroll: true });
    sel.removeAllRanges();
    sel.addRange(lastRange);
    return true;
  }

  function applyFmt(cmd, value) {
    if (!restoreSelection()) {
      setStatus('Сначала поставьте курсор в редактируемый блок');
      return;
    }
    try { document.execCommand('styleWithCSS', false, false); } catch (e) {}
    document.execCommand(cmd, false, value || null);
    markDirty();
    updateFmtState();
  }

  function updateFmtState() {
    Object.keys(stateButtons).forEach(function (cmd) {
      var on = false;
      try { on = document.queryCommandState(cmd); } catch (e) {}
      stateButtons[cmd].classList.toggle('lp-on', on);
    });
  }

  /* ---- панель ---- */
  var bar = document.createElement('div');
  bar.id = 'lp-bar';
  bar.setAttribute('data-lp-editor', '');
  // панель не забирает фокус — иначе теряется выделение в тексте
  bar.addEventListener('mousedown', function (ev) { ev.preventDefault(); });

  var status = document.createElement('span');
  status.id = 'lp-status';
  status.textContent = all.length
    ? (CFG.mode === 'free' ? 'Свободный режим · блоков: ' : 'Редактирование · блоков: ') + all.length
    : 'Не нашлось редактируемых блоков';
  bar.appendChild(status);

  function addBtn(label, title, onClick, cls) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = label;
    if (title) b.title = title;
    if (cls) b.className = cls;
    b.addEventListener('click', onClick);
    bar.appendChild(b);
    return b;
  }
  function addLink(label, href) {
    var a = document.createElement('a');
    a.textContent = label;
    a.href = href;
    bar.appendChild(a);
    return a;
  }
  function addSep() {
    var s = document.createElement('span');
    s.className = 'lp-sep';
    bar.appendChild(s);
  }

  addSep();
  stateButtons.bold = addBtn('B', 'Жирный (Ctrl+B)',
    function () { applyFmt('bold'); }, 'lp-fmt lp-b');
  stateButtons.italic = addBtn('I', 'Курсив (Ctrl+I)',
    function () { applyFmt('italic'); }, 'lp-fmt lp-i');
  stateButtons.underline = addBtn('U', 'Подчёркнутый (Ctrl+U)',
    function () { applyFmt('underline'); }, 'lp-fmt lp-u');
  stateButtons.strikeThrough = addBtn('S', 'Зачёркнутый',
    function () { applyFmt('strikeThrough'); }, 'lp-fmt lp-s');
  addBtn('•', 'Маркированный список',
    function () { applyFmt('insertUnorderedList'); }, 'lp-fmt');
  addBtn('1.', 'Нумерованный список',
    function () { applyFmt('insertOrderedList'); }, 'lp-fmt');
  addBtn('🔗', 'Ссылка: выделите текст или поставьте курсор в ссылку (Ctrl+K)',
    editLink, 'lp-fmt');
  addBtn('🧹', 'Убрать форматирование с выделенного',
    function () { applyFmt('removeFormat'); }, 'lp-fmt');
  addBtn('↶', 'Отменить (Ctrl+Z)',
    function () { applyFmt('undo'); }, 'lp-fmt');
  addBtn('↷', 'Вернуть (Ctrl+Shift+Z)',
    function () { applyFmt('redo'); }, 'lp-fmt');
  addSep();
  addBtn('💾 Сохранить', 'Сохранить изменения (Ctrl+S)', save, 'lp-primary');
  addBtn('↺ Отменить всё', 'Перезагрузить страницу, отменив все несохранённые изменения', function () {
    if (!dirty || confirm('Отменить все несохранённые изменения?')) {
      dirty = false;
      location.reload();
    }
  });
  addLink('🕘 Версии', CFG.versionsUrl);
  if (CFG.mode === 'free') {
    addLink('✏ Разметить', CFG.markupUrl); // закрепить набор блоков в файле
  } else {
    addLink('✚ Все блоки', CFG.editAllUrl); // свободный режим поверх разметки
  }
  addLink('✔ Готово', CFG.dashboard);
  document.body.appendChild(bar);

  function setStatus(text) { status.textContent = text; }
  function markDirty() { dirty = true; setStatus('Есть несохранённые изменения'); }

  /* ---- ссылки: создание, правка, удаление ---- */
  function editLink() {
    if (!restoreSelection()) {
      alert('Выделите текст в редактируемом блоке или поставьте курсор внутрь ссылки.');
      return;
    }
    var sel = document.getSelection();
    var n = sel.anchorNode;
    if (n && n.nodeType === 3) n = n.parentElement;
    var a = n && n.closest ? n.closest('a') : null;

    if (a && a.closest('[editable]')) {
      var v = prompt('Адрес ссылки (пустое значение — убрать ссылку):', a.getAttribute('href') || '');
      if (v === null) return;
      if (v === '') {
        if (a.hasAttribute('editable')) {
          alert('Этот элемент сам является ссылкой — убрать её нельзя, можно только сменить адрес.');
          return;
        }
        while (a.firstChild) a.parentNode.insertBefore(a.firstChild, a);
        a.remove();
        setStatus('Ссылка убрана (не забудьте сохранить)');
      } else {
        a.setAttribute('href', v);
        setStatus('Ссылка изменена (не забудьте сохранить)');
      }
      markDirty();
      return;
    }

    if (sel.isCollapsed) {
      alert('Чтобы создать ссылку, сначала выделите текст.');
      return;
    }
    var range = sel.rangeCount ? sel.getRangeAt(0).cloneRange() : null;
    var v2 = prompt('Адрес ссылки:', 'https://');
    if (!v2 || v2 === 'https://') return;
    if (range) { sel.removeAllRanges(); sel.addRange(range); }
    document.execCommand('createLink', false, v2);
    markDirty();
    setStatus('Ссылка добавлена (не забудьте сохранить)');
  }

  /* ---- замена изображений ---- */
  function pickImage(img) {
    var input = document.createElement('input');
    input.type = 'file';
    input.accept = 'image/jpeg,image/png,image/gif,image/webp,image/avif';
    input.onchange = function () {
      var f = input.files && input.files[0];
      if (!f) return;
      var fd = new FormData();
      fd.append('action', 'upload');
      fd.append('csrf', CFG.csrf);
      fd.append('file', CFG.file);
      fd.append('image', f);
      setStatus('Загрузка изображения…');
      fetch(CFG.endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) throw new Error(j.error || 'Ошибка загрузки');
          img.setAttribute('src', j.url);
          markDirty();
          setStatus('Изображение заменено (не забудьте сохранить)');
        })
        .catch(function (e2) {
          setStatus('Ошибка загрузки');
          alert(e2.message);
        });
    };
    input.click();
  }

  /* ---- сбор правок и сохранение ---- */
  function collectEdits() {
    return top.map(function (el) {
      var entry = {};
      if (CFG.mode === 'free') {
        var o = ordinals.get(el);
        entry.tag = o.tag;
        entry.n = o.n;
      }
      if (el.tagName === 'IMG') {
        entry.attrs = { src: el.getAttribute('src') || '' };
        return entry;
      }
      var clone = el.cloneNode(true);
      clone.querySelectorAll('[data-lp-editor]').forEach(function (n) { n.remove(); });
      clone.querySelectorAll('[contenteditable]').forEach(function (n) {
        n.removeAttribute('contenteditable');
        n.removeAttribute('spellcheck');
      });
      entry.inner = clone.innerHTML;
      if (el.tagName === 'A') {
        entry.attrs = { href: el.getAttribute('href') || '' };
      }
      return entry;
    });
  }

  function save() {
    if (saving) return;
    saving = true;
    setStatus('Сохранение…');
    var body = new URLSearchParams();
    body.set('action', 'save');
    body.set('file', CFG.file);
    body.set('csrf', CFG.csrf);
    body.set('mtime', String(CFG.mtime));
    body.set('by', CFG.mode === 'free' ? 'ordinal' : 'attr');
    body.set('edits', JSON.stringify(collectEdits()));
    fetch(CFG.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString(),
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) throw new Error(j.error || 'Не удалось сохранить');
        dirty = false;
        CFG.mtime = j.mtime;
        if (CFG.mode === 'free') {
          // файл теперь совпадает с DOM — пересчитываем номера блоков,
          // иначе добавленные при правке теги сместили бы адресацию
          top.forEach(function (el) { ordinals.set(el, ordinalOf(el)); });
        }
        setStatus(j.changed ? 'Сохранено ✓ (создана версия)' : 'Изменений нет — сохранять нечего');
      })
      .catch(function (e2) {
        setStatus('Ошибка сохранения');
        alert('Ошибка сохранения: ' + e2.message);
      })
      .finally(function () { saving = false; });
  }
})();
JS;

    return "\n<script data-lp-editor>\nwindow.__LP_CFG = {$cfg};\n{$runtime}\n</script>\n";
}

/* =================== Клиентская часть режима разметки =================== */

function markup_inject(string $file, string $csrf, string $mtime): string
{
    $self = self_href(); // абсолютный путь: страница может содержать <base>
    $cfg = json_encode([
        'file'      => $file,
        'csrf'      => $csrf,
        'mtime'     => $mtime,
        'endpoint'  => $self,
        'dashboard' => $self,
        'editUrl'   => $self . '?action=edit&file=' . rawurlencode($file),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

    $runtime = <<<'JS'
(function () {
  'use strict';
  var CFG = window.__LP_CFG;
  var touched = false;

  var style = document.createElement('style');
  style.setAttribute('data-lp-editor', '');
  style.textContent = [
    '.lp-mk-cand{cursor:pointer}',
    '.lp-mk-cand:hover{outline:2px dashed rgba(107,114,128,.9);outline-offset:2px}',
    '.lp-mk-sel{outline:2px solid #2563eb !important;outline-offset:2px;background:rgba(37,99,235,.08)}',
    'body{padding-bottom:90px !important}',
    '#lp-bar{position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483647;',
    'display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:center;',
    'background:#111827;color:#f9fafb;padding:10px 14px;border-radius:14px;',
    'box-shadow:0 10px 30px rgba(0,0,0,.35);max-width:calc(100vw - 24px);',
    "font:14px/1.4 system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}",
    '#lp-bar button,#lp-bar a{font:inherit;border:0;border-radius:9px;padding:7px 13px;cursor:pointer;',
    'background:#374151;color:#f9fafb;text-decoration:none;white-space:nowrap}',
    '#lp-bar button:hover,#lp-bar a:hover{background:#4b5563}',
    '#lp-bar .lp-primary{background:#2563eb}',
    '#lp-bar .lp-primary:hover{background:#1d4ed8}',
    '#lp-status{opacity:.8;white-space:nowrap}'
  ].join('');
  document.head.appendChild(style);

  /* ---- кандидаты: блоки, которые имеет смысл делать редактируемыми ---- */
  var BLOCK_TAGS = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'P', 'BLOCKQUOTE', 'FIGCAPTION',
    'LI', 'DT', 'DD', 'TD', 'TH', 'BUTTON'];
  var CONTAINER_TAGS = ['DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'HEADER', 'FOOTER', 'MAIN',
    'SPAN', 'A', 'STRONG', 'EM', 'B', 'I', 'U', 'SMALL', 'LABEL'];

  function hasText(el) { return /\S/.test(el.textContent || ''); }
  function hasDirectText(el) {
    for (var i = 0; i < el.childNodes.length; i++) {
      var n = el.childNodes[i];
      if (n.nodeType === 3 && /\S/.test(n.nodeValue)) return true;
    }
    return false;
  }
  function isVisible(el) { return el.getClientRects().length > 0; }
  function isCandidate(el) {
    if (el.closest('[data-lp-editor]')) return false;
    var t = el.tagName;
    if (t === 'IMG') return isVisible(el);
    if (BLOCK_TAGS.indexOf(t) !== -1) return hasText(el) && isVisible(el);
    // контейнеры — только если несут текст непосредственно (не через детей)
    if (CONTAINER_TAGS.indexOf(t) !== -1) return hasDirectText(el) && isVisible(el);
    return false;
  }

  var candidates = Array.prototype.filter.call(document.querySelectorAll('*'), isCandidate);
  // уже размеченные элементы управляемы всегда, даже если эвристика их не выбрала бы
  Array.prototype.forEach.call(document.querySelectorAll('[editable]'), function (el) {
    if (!el.closest('[data-lp-editor]') && candidates.indexOf(el) === -1) candidates.push(el);
  });
  candidates.forEach(function (el) { el.classList.add('lp-mk-cand'); });

  var selected = [];
  function isSel(el) { return selected.indexOf(el) !== -1; }
  function select(el) {
    if (!isSel(el)) { selected.push(el); el.classList.add('lp-mk-sel'); }
  }
  function deselect(el) {
    var i = selected.indexOf(el);
    if (i !== -1) { selected.splice(i, 1); el.classList.remove('lp-mk-sel'); }
  }
  function clearAll() { selected.slice().forEach(deselect); }
  function autoSelect() {
    clearAll();
    // берём кандидатов верхнего уровня — не вложенных в другого кандидата
    candidates.forEach(function (el) {
      var p = el.parentElement;
      if (!p || !p.closest('.lp-mk-cand')) select(el);
    });
  }

  /* ---- панель ---- */
  var bar = document.createElement('div');
  bar.id = 'lp-bar';
  bar.setAttribute('data-lp-editor', '');
  bar.addEventListener('mousedown', function (ev) { ev.preventDefault(); });

  var status = document.createElement('span');
  status.id = 'lp-status';
  bar.appendChild(status);

  function addBtn(label, title, onClick, cls) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = label;
    if (title) b.title = title;
    if (cls) b.className = cls;
    b.addEventListener('click', onClick);
    bar.appendChild(b);
    return b;
  }
  function addLink(label, href) {
    var a = document.createElement('a');
    a.textContent = label;
    a.href = href;
    bar.appendChild(a);
    return a;
  }

  addBtn('💾 Сохранить разметку', 'Записать атрибуты editable в файл (создаётся версия)', saveMarks, 'lp-primary');
  addBtn('⚡ Авто', 'Автоматически предложить блоки заново', function () {
    touched = true;
    autoSelect();
    update();
  });
  addBtn('∅ Снять всё', 'Убрать выбор со всех блоков', function () {
    touched = true;
    clearAll();
    update();
  });
  addLink('↩ Отмена', CFG.dashboard);
  document.body.appendChild(bar);

  function update() {
    status.textContent = 'Разметка: кликайте по блокам · выбрано: ' + selected.length;
  }

  /* ---- стартовое состояние ---- */
  var pre = candidates.filter(function (el) { return el.hasAttribute('editable'); });
  if (pre.length) {
    pre.forEach(select); // страница уже размечена — показываем как есть
  } else {
    autoSelect();        // чистая страница — предлагаем автоматически
  }
  update();

  /* ---- взаимодействие со страницей ---- */
  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-lp-editor]')) return;
    ev.preventDefault();
    ev.stopPropagation();
    var el = ev.target.closest('.lp-mk-cand');
    if (!el) return;
    touched = true;
    if (isSel(el)) deselect(el); else select(el);
    update();
  }, true);

  document.addEventListener('submit', function (ev) {
    if (!ev.target.closest('[data-lp-editor]')) ev.preventDefault();
  }, true);

  window.addEventListener('beforeunload', function (ev) {
    if (touched) { ev.preventDefault(); ev.returnValue = ''; }
  });

  /* ---- сохранение ---- */
  function ordinalOf(el) {
    var tag = el.tagName.toLowerCase();
    var same = Array.prototype.filter.call(document.getElementsByTagName(tag), function (x) {
      return !x.closest('[data-lp-editor]');
    });
    return { tag: tag, n: same.indexOf(el) };
  }

  function saveMarks() {
    status.textContent = 'Сохранение…';
    var body = new URLSearchParams();
    body.set('action', 'mark');
    body.set('file', CFG.file);
    body.set('csrf', CFG.csrf);
    body.set('mtime', String(CFG.mtime));
    body.set('marks', JSON.stringify(selected.map(ordinalOf)));
    fetch(CFG.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString(),
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) throw new Error(j.error || 'Не удалось сохранить разметку');
        touched = false;
        location.href = CFG.editUrl; // сразу открываем режим редактирования
      })
      .catch(function (e2) {
        update();
        alert('Ошибка: ' + e2.message);
      });
  }
})();
JS;

    return "\n<script data-lp-editor>\nwindow.__LP_CFG = {$cfg};\n{$runtime}\n</script>\n";
}
