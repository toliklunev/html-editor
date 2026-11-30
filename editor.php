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
 * Требования: PHP 7.1+ (проверено на 7.1–8.5).
 * Лицензия: MIT, Copyright (c) 2026 Anatoly Lunev (см. LICENSE).
 */
declare(strict_types=1);

const MAX_VERSIONS     = 50;               // сколько версий хранить на файл
const MIN_PASS_LEN     = 8;
const LOCK_AFTER       = 5;                // неудачных попыток входа до блокировки
const LOCK_SECONDS     = 60;               // длительность блокировки
const UPLOAD_MAX_BYTES = 10 * 1024 * 1024; // лимит загружаемой картинки
const LANGS            = ['en' => 'English', 'ru' => 'Русский']; // языки интерфейса
const LANG_COOKIE      = 'lp_lang';
const REPO_URL         = 'https://github.com/toliklunev/html-editor';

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
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
} else {
    // до PHP 7.3 параметра samesite нет — дописываем его в path
    session_set_cookie_params(0, '/; samesite=Lax', '', false, true);
}
session_start();

define('LANG', detect_lang());

ensure_dirs();
route();
exit;

/* ============================== Роутинг ============================== */

function route(): void
{
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

    // Смена языка: ?lang=xx на любой странице, выбор запоминается в cookie
    if (isset($_GET['lang'])) {
        $l = $_GET['lang'];
        if (is_string($l) && isset(LANGS[$l])) {
            // заголовок вручную: setcookie() принимает SameSite только с PHP 7.3
            header('Set-Cookie: ' . LANG_COOKIE . '=' . $l
                . '; Max-Age=31536000; Path=/; HttpOnly; SameSite=Lax', false);
        }
        $q = $_GET;
        unset($q['lang']);
        redirect(SELF_URL . ($q ? '?' . http_build_query($q) : ''));
    }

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
            json_out(['ok' => false, 'error' => t('Session expired. Please log in again.')], 401);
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

/*
 * Совместимость: код работает на PHP 7.1–8.x. Функции, которые завершают
 * запрос через exit, объявлены как void (тип never есть только с PHP 8.1);
 * расширения mbstring, ctype и fileinfo необязательны.
 */

/** Длина строки в символах UTF-8, даже без расширения mbstring. */
function text_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int)preg_match_all('/./su', $s);
}

/** Пробельный символ (замена ctype_space без расширения ctype). */
function is_space(string $ch): bool
{
    return $ch !== '' && strpos(" \t\n\r\f\v", $ch) !== false;
}

/* ============================ Локализация ============================ */
/*
 * Строки интерфейса пишутся в коде по-английски и служат ключами
 * словаря ru_strings() в конце файла. Подстановки — {имя}.
 */

/** Язык интерфейса: cookie, затем Accept-Language браузера, иначе английский. */
function detect_lang(): string
{
    $c = $_COOKIE[LANG_COOKIE] ?? '';
    if (is_string($c) && isset(LANGS[$c])) {
        return $c;
    }
    $best = 'en';
    $bestQ = -1.0;
    foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) {
        $bits = explode(';', trim($part));
        $code = strtolower((string)substr(trim($bits[0]), 0, 2));
        $q = 1.0;
        foreach (array_slice($bits, 1) as $b) {
            if (preg_match('/^\s*q=([0-9.]+)/', $b, $m)) {
                $q = (float)$m[1];
            }
        }
        if (isset(LANGS[$code]) && $q > $bestQ) {
            $best = $code;
            $bestQ = $q;
        }
    }
    return $best;
}

/** Перевод строки интерфейса с подстановкой {переменных} (результат — текст). */
function t(string $s, array $vars = []): string
{
    if (LANG === 'ru') {
        $s = ru_strings()[$s] ?? $s;
    }
    foreach ($vars as $k => $v) {
        $s = str_replace('{' . $k . '}', (string)$v, $s);
    }
    return $s;
}

/** Переводчик для шаблонов: в heredoc пишется {$T('Text')} — результат уже экранирован. */
function tr(): Closure
{
    return function (string $s, array $vars = []): string {
        return e(t($s, $vars));
    };
}

/** Как t(), но возвращает HTML: текст экранируется, значения $html вставляются как есть. */
function th(string $s, array $html = []): string
{
    $out = e(t($s));
    foreach ($html as $k => $v) {
        $out = str_replace('{' . $k . '}', (string)$v, $out);
    }
    return $out;
}

/** Переводы для встраиваемого JS: только ключи, которые скрипт использует как T('…'). */
function js_i18n(string $js): stdClass
{
    $out = [];
    if (LANG === 'ru' && preg_match_all('/\bT\(\'([^\']*)\'/', $js, $m)) {
        $dict = ru_strings();
        foreach (array_unique($m[1]) as $k) {
            if (isset($dict[$k])) {
                $out[$k] = $dict[$k];
            }
        }
    }
    return (object)$out;
}

/** Переключатель языка: ссылки на текущую страницу с ?lang=xx. */
function lang_switch(): string
{
    $items = [];
    foreach (LANGS as $code => $name) {
        if ($code === LANG) {
            $items[] = '<strong>' . e($name) . '</strong>';
            continue;
        }
        $q = $_GET;
        $q['lang'] = $code;
        $items[] = '<a href="' . e(SELF_URL . '?' . http_build_query($q)) . '" lang="' . $code . '">'
            . e($name) . '</a>';
    }
    return '<nav class="langs" aria-label="Language">' . implode(' · ', $items) . '</nav>';
}

function fmt_size(int $bytes): string
{
    return t('{n} B', ['n' => number_format($bytes, 0, '', LANG === 'ru' ? ' ' : ',')]);
}

/** @param DateTimeInterface|int $when */
function fmt_date($when, bool $seconds = false): string
{
    $fmt = (LANG === 'ru' ? 'd.m.Y H:i' : 'Y-m-d H:i') . ($seconds ? ':s' : '');
    return is_int($when) ? date($fmt, $when) : $when->format($fmt);
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function page_fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="' . LANG . '"><meta charset="utf-8"><p>' . e($msg)
        . '</p><p><a href="' . e(SELF_URL) . '">' . e(t('← Back')) . '</a></p>';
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
        page_fail(t('Invalid CSRF token. Reload the page and try again.'), 403);
    }
}

function check_csrf_json(): void
{
    if (!csrf_ok()) {
        json_out(['ok' => false, 'error' => t('Invalid CSRF token. Reload the page.')], 403);
    }
}

/** Проверяет относительный путь редактируемого файла и возвращает полный путь. */
function resolve_file(string $name, bool $json): string
{
    $fail = function (string $msg) use ($json): void {
        $json ? json_out(['ok' => false, 'error' => $msg], 400) : page_fail($msg);
    };
    if ($name === '' || strpos($name, "\0") !== false || strpos($name, '\\') !== false
        || $name[0] === '/' || strpos($name, '//') !== false) {
        $fail(t('Invalid file name.'));
    }
    // запрещены сегменты "..", "." и скрытые файлы/каталоги
    if (preg_match('#(^|/)\.#', $name)) {
        $fail(t('Invalid file name.'));
    }
    if (!preg_match('/\.html?$/i', $name)) {
        $fail(t('Only .html/.htm files can be edited.'));
    }
    if (explode('/', $name, 2)[0] === 'lp-data') {
        $fail(t('This is the editor service directory.'));
    }
    $path = BASE_DIR . '/' . $name;
    if (!is_file($path)) {
        $fail(t('File not found: {file}', ['file' => $name]));
    }
    // симлинки наружу тоже не редактируем
    $real = realpath($path);
    $base = realpath(BASE_DIR);
    if ($real === false || $base === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
        $fail(t('Invalid file name.'));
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
        function ($f) {
            return preg_match('/^\d{8}_\d{6}_[0-9a-f]+\.html$/', $f) === 1;
        }
    ));
    rsort($list);
    return $list;
}

function version_path(string $file, string $ver, bool $json): string
{
    $fail = function (string $msg) use ($json): void {
        $json ? json_out(['ok' => false, 'error' => $msg], 400) : page_fail($msg);
    };
    if (!preg_match('/^\d{8}_\d{6}_[0-9a-f]+\.html$/', $ver)) {
        $fail(t('Invalid version name.'));
    }
    $path = versions_dir($file) . '/' . $ver;
    if (!is_file($path)) {
        $fail(t('Version not found.'));
    }
    return $path;
}

function version_date(string $ver): string
{
    $dt = DateTime::createFromFormat('Ymd_His', substr($ver, 0, 15));
    return $dt ? fmt_date($dt, true) : $ver;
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
            return ['ok' => false, 'error' => t('The page structure has changed: the file on disk has more editable elements than the editor. Reload the editor page.')];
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
            return ['ok' => false, 'error' => t('Closing tag </{tag}> not found for editable element #{n}. All editable elements must have an explicit closing tag.', ['tag' => $tag, 'n' => $idx])];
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
        return ['ok' => false, 'error' => t('The page structure has changed: the editor has more editable elements than the file on disk. Reload the editor page.')];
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
            if ($ch === '>' || $ch === '/' || is_space($ch)) {
                $depth++;
            }
            $pos = $open + 1;
            continue;
        }

        $ch = $s[$close + 2 + $tl] ?? '';
        if ($ch === '>' || is_space($ch)) {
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
            function (array $m) use ($esc): string {
                return $m[1] . '"' . $esc . '"';
            },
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
    $start = strrpos((string)substr($s, 0, $pos), '<!--');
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

    $missing = array_keys(array_filter($want, function ($v) {
        return $v === false;
    }));
    if ($missing) {
        return ['ok' => false, 'error' => t('Elements not found in the file: {list}. These blocks may be created by the page JavaScript and cannot be marked up; add the editable attribute manually in the code editor.', ['list' => implode(', ', $missing)])];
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
                    return ['ok' => false, 'error' => t('Closing tag </{tag}> not found for block {key}.', ['tag' => $tag, 'key' => $key])];
                }
                $found[$key] = [$pos, $afterOpen, $closing[0], $closing[1]];
            }
        }
        // вложенные теги тоже считаем — нумерация должна совпадать с DOM
        $offset = $afterOpen;
    }

    if (count($found) !== count($want)) {
        $missing = implode(', ', array_keys(array_diff_key($want, $found)));
        return ['ok' => false, 'error' => t('Blocks not found in the file: {list}. The page may be modified by JavaScript. Reload the editor.', ['list' => $missing])];
    }

    // блоки не должны пересекаться (редактор не присылает вложенные)
    $ranges = $found;
    uasort($ranges, function (array $a, array $b): int {
        return $a[0] <=> $b[0];
    });
    $prevEnd = -1;
    foreach ($ranges as $r) {
        if ($r[0] < $prevEnd) {
            return ['ok' => false, 'error' => t('Editable blocks overlap. Reload the editor.')];
        }
        $prevEnd = $r[3] ?? $r[1];
    }

    uasort($found, function (array $a, array $b): int {
        return $b[0] <=> $a[0];
    });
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

function do_setup(): void
{
    $p1 = (string)($_POST['pass1'] ?? '');
    $p2 = (string)($_POST['pass2'] ?? '');
    if (text_len($p1) < MIN_PASS_LEN) {
        view_setup(t('The password must be at least {n} characters long.', ['n' => MIN_PASS_LEN]));
    }
    if ($p1 !== $p2) {
        view_setup(t('Passwords do not match.'));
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
        return t('Too many failed attempts. Wait a minute and try again.');
    }
    return null;
}

function throttle_fail(): void
{
    $d = json_decode((string)@file_get_contents(THROTTLE_FILE), true) ?: [];
    $fails = (time() < ($d['ts'] ?? 0) + LOCK_SECONDS) ? ($d['fails'] ?? 0) + 1 : 1;
    @file_put_contents(THROTTLE_FILE, json_encode(['fails' => $fails, 'ts' => time()]), LOCK_EX);
}

function do_login(): void
{
    if ($msg = throttle_check()) {
        view_login($msg);
    }
    $cfg = load_config();
    $pass = (string)($_POST['password'] ?? '');
    if ($pass === '' || !password_verify($pass, (string)($cfg['password_hash'] ?? ''))) {
        throttle_fail();
        usleep(500000);
        view_login(t('Wrong password.'));
    }
    @unlink(THROTTLE_FILE);
    session_regenerate_id(true);
    $_SESSION['lp_auth'] = true;
    redirect(SELF_URL);
}

function do_passwd(): void
{
    check_csrf_page();
    $cfg = load_config();
    $old = (string)($_POST['old'] ?? '');
    $p1 = (string)($_POST['pass1'] ?? '');
    $p2 = (string)($_POST['pass2'] ?? '');
    // в URL передаётся код ошибки, а не текст: текст переводится при показе
    if (!password_verify($old, (string)($cfg['password_hash'] ?? ''))) {
        redirect(SELF_URL . '?err=badold');
    }
    if (text_len($p1) < MIN_PASS_LEN) {
        redirect(SELF_URL . '?err=short');
    }
    if ($p1 !== $p2) {
        redirect(SELF_URL . '?err=mismatch');
    }
    $cfg['password_hash'] = password_hash($p1, PASSWORD_DEFAULT);
    save_config($cfg);
    redirect(SELF_URL . '?msg=passwd');
}

function do_save(): void
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);

    $edits = json_decode((string)($_POST['edits'] ?? ''), true);
    if (!is_array($edits)) {
        json_out(['ok' => false, 'error' => t('Invalid edit data.')], 400);
    }
    $by = (string)($_POST['by'] ?? 'attr'); // attr — по атрибутам editable, ordinal — свободный режим
    if (!in_array($by, ['attr', 'ordinal'], true)) {
        json_out(['ok' => false, 'error' => t('Invalid edit addressing mode.')], 400);
    }
    $norm = [];
    foreach ($edits as $e) {
        if (!is_array($e)) {
            json_out(['ok' => false, 'error' => t('Invalid edit data.')], 400);
        }
        $n = [];
        if ($by === 'ordinal') {
            if (!isset($e['tag'], $e['n'])
                || !preg_match('/^[a-z][a-z0-9-]*$/i', (string)$e['tag'])
                || (!is_int($e['n']) && !preg_match('/^\d+$/', (string)$e['n']))) {
                json_out(['ok' => false, 'error' => t('Invalid edit data.')], 400);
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
        json_out(['ok' => false, 'error' => t('The file was changed outside this editor. Reload the editor page so as not to overwrite those changes.')], 409);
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
            json_out(['ok' => false, 'error' => t('Could not write the file. Check the directory permissions.')], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_upload(): void
{
    check_csrf_json();
    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        json_out(['ok' => false, 'error' => t('No file received.')], 400);
    }
    $f = $_FILES['image'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_out(['ok' => false, 'error' => t('Upload error (code {code}).', ['code' => (int)$f['error']])], 400);
    }
    if ((int)$f['size'] > UPLOAD_MAX_BYTES) {
        json_out(['ok' => false, 'error' => t('The file is larger than {n} MB.', ['n' => UPLOAD_MAX_BYTES >> 20])], 400);
    }

    $mimeToExt = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];
    // тип определяем по содержимому файла; без расширения fileinfo — через getimagesize()
    if (class_exists('finfo')) {
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    } else {
        $info = @getimagesize($f['tmp_name']);
        $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    }
    if (!isset($mimeToExt[$mime])) {
        json_out(['ok' => false, 'error' => t('Only images are allowed: JPEG, PNG, GIF, WebP, AVIF.')], 400);
    }

    $name = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $mimeToExt[$mime];
    if (!move_uploaded_file($f['tmp_name'], UPLOADS_DIR . '/' . $name)) {
        json_out(['ok' => false, 'error' => t('Could not save the file. Check the permissions of uploads/.')], 500);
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

function do_mark(): void
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);

    $marks = json_decode((string)($_POST['marks'] ?? ''), true);
    if (!is_array($marks)) {
        json_out(['ok' => false, 'error' => t('Invalid markup data.')], 400);
    }
    $norm = [];
    foreach ($marks as $mk) {
        if (!is_array($mk) || !isset($mk['tag'], $mk['n'])
            || !preg_match('/^[a-z][a-z0-9-]*$/i', (string)$mk['tag'])
            || (!is_int($mk['n']) && !preg_match('/^\d+$/', (string)$mk['n']))) {
            json_out(['ok' => false, 'error' => t('Invalid markup data.')], 400);
        }
        $norm[] = ['tag' => strtolower((string)$mk['tag']), 'n' => (int)$mk['n']];
    }

    clearstatcache(true, $path);
    $clientMtime = (string)($_POST['mtime'] ?? '');
    if ($clientMtime !== '' && $clientMtime !== (string)filemtime($path)) {
        json_out(['ok' => false, 'error' => t('The file was changed outside this editor. Reload the markup page.')], 409);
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
            json_out(['ok' => false, 'error' => t('Could not write the file. Check the directory permissions.')], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_source_save(): void
{
    check_csrf_json();
    $file = (string)($_POST['file'] ?? '');
    $path = resolve_file($file, true);
    if (!isset($_POST['content']) || !is_string($_POST['content'])) {
        json_out(['ok' => false, 'error' => t('No content.')], 400);
    }
    $content = $_POST['content'];

    clearstatcache(true, $path);
    $clientMtime = (string)($_POST['mtime'] ?? '');
    if ($clientMtime !== '' && $clientMtime !== (string)filemtime($path)) {
        json_out(['ok' => false, 'error' => t('The file was changed outside this editor. Copy your edits, reload the page and try again.')], 409);
    }

    $src = (string)file_get_contents($path);
    $changed = $content !== $src;
    if ($changed) {
        snapshot($file);
        if (!atomic_write($path, $content)) {
            json_out(['ok' => false, 'error' => t('Could not write the file. Check the directory permissions.')], 500);
        }
    }
    clearstatcache(true, $path);
    json_out(['ok' => true, 'changed' => $changed, 'mtime' => (string)filemtime($path)]);
}

function do_restore(): void
{
    check_csrf_page();
    $file = (string)($_POST['file'] ?? '');
    resolve_file($file, false);
    $ver = (string)($_POST['ver'] ?? '');
    $vpath = version_path($file, $ver, false);

    snapshot($file); // текущее состояние тоже сохраняем перед откатом
    if (!atomic_write(BASE_DIR . '/' . $file, (string)file_get_contents($vpath))) {
        page_fail(t('Could not write the file during the rollback.'), 500);
    }
    redirect(SELF_URL . '?versions=' . rawurlencode($file) . '&msg=restored');
}

/* ============================== Страницы ============================== */

function layout(string $title, string $body): void
{
    $t = e($title);
    $lang = LANG;
    $langs = lang_switch();
    $repo = th('{link} on GitHub', [
        'link' => '<a href="' . e(REPO_URL) . '" target="_blank" rel="noopener">html-editor</a>',
    ]);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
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
.langs { display: flex; justify-content: flex-end; gap: 6px; margin: -16px 0 12px;
         font-size: 13px; color: #6b7280; }
.langs a { color: #2563eb; text-decoration: none; }
.langs a:hover { text-decoration: underline; }
.langs strong { color: #111827; font-weight: 600; }
.foot { margin-top: 36px; text-align: center; font-size: 12px; color: #9ca3af; }
.foot a { color: #6b7280; }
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
{$langs}
{$body}
<footer class="foot">{$repo}</footer>
</div>
</body>
</html>
HTML;
    exit;
}

function view_setup(string $error = ''): void
{
    $T = tr();
    $err = $error !== '' ? '<div class="msg msg-err">' . e($error) . '</div>' : '';
    $self = e(SELF_URL);
    $note = th('The password is stored as a hash in {file}. If you forget it, delete this file and set a new one.',
        ['file' => '<code>lp-data/config.json</code>']);
    $body = <<<HTML
<h1>{$T('First run of the editor')}</h1>
{$err}
<div class="card">
  <p>{$T('Set a password for editing mode (at least {n} characters).', ['n' => MIN_PASS_LEN])}</p>
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="setup">
    <label>{$T('Password')}</label>
    <input type="password" name="pass1" required autofocus>
    <label>{$T('Repeat password')}</label>
    <input type="password" name="pass2" required>
    <button class="btn btn-primary" type="submit">{$T('Save and log in')}</button>
  </form>
</div>
<p class="muted">{$note}</p>
HTML;
    layout(t('Editor setup'), $body);
}

function view_login(string $error = ''): void
{
    $T = tr();
    $err = $error !== '' ? '<div class="msg msg-err">' . e($error) . '</div>' : '';
    $self = e(SELF_URL);
    $body = <<<HTML
<h1>{$T('Landing page editor')}</h1>
{$err}
<div class="card">
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="login">
    <label>{$T('Password')}</label>
    <input type="password" name="password" required autofocus>
    <button class="btn btn-primary" type="submit">{$T('Log in')}</button>
  </form>
</div>
HTML;
    layout(t('Log in to the editor'), $body);
}

function view_dashboard(): void
{
    $T = tr();
    $self = e(SELF_URL);
    $csrf = e(csrf_token());
    $openFor = (string)($_GET['versions'] ?? '');

    $msgs = [
        'restored' => t('The version has been restored. The state before the rollback was saved as a version too.'),
        'passwd'   => t('Password changed.'),
    ];
    $errs = [
        'badold'   => t('The current password is incorrect.'),
        'short'    => t('The new password must be at least {n} characters long.', ['n' => MIN_PASS_LEN]),
        'mismatch' => t('The new passwords do not match.'),
    ];
    $flash = '';
    $msg = $_GET['msg'] ?? '';
    if (is_string($msg) && isset($msgs[$msg])) {
        $flash .= '<div class="msg">' . e($msgs[$msg]) . '</div>';
    }
    $err = $_GET['err'] ?? '';
    if (is_string($err) && isset($errs[$err])) {
        $flash .= '<div class="msg msg-err">' . e($errs[$err]) . '</div>';
    }

    $cards = '';
    $files = list_html_files();
    if (!$files) {
        $cards = '<div class="card">'
            . th('There are no HTML files in this directory. Put the landing page next to {file}.',
                ['file' => '<code>' . $self . '</code>'])
            . '</div>';
    }
    foreach ($files as $f) {
        $fe = e($f);
        $fu = e(rawurlencode($f));
        $fh = e(href_path($f));
        $size = e(fmt_size((int)filesize(BASE_DIR . '/' . $f)));
        $mtime = $T('modified {date}', ['date' => fmt_date((int)filemtime(BASE_DIR . '/' . $f))]);
        $blocks = count_editable((string)file_get_contents(BASE_DIR . '/' . $f));
        $blocksNote = $blocks > 0 ? $T('blocks: {n}', ['n' => $blocks]) : $T('no markup, free mode');
        $versions = list_versions_raw(versions_dir($f));
        $vcount = count($versions);

        $fid = 'cmp-' . substr(md5($f), 0, 8);
        $vrows = <<<HTML
<tr>
  <td><input type="radio" name="a" value="current" form="{$fid}" title="{$T('before')}"></td>
  <td><input type="radio" name="b" value="current" form="{$fid}" checked title="{$T('after')}"></td>
  <td><strong>{$T('Current file')}</strong></td>
  <td class="muted">{$size}</td>
  <td></td>
</tr>
HTML;
        foreach ($versions as $i => $v) {
            $ve = e($v);
            $vd = e(version_date($v));
            $vsize = e(fmt_size((int)filesize(versions_dir($f) . '/' . $v)));
            $ca = $i === 0 ? ' checked' : '';
            // JSON-строка для confirm(): кавычки и апострофы в имени файла не ломают JS
            $confirm = e((string)json_encode(
                t('Restore {file} to the version of {date}?', ['file' => $f, 'date' => version_date($v)]),
                JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ));
            $vrows .= <<<HTML
<tr>
  <td><input type="radio" name="a" value="{$ve}" form="{$fid}"{$ca} title="{$T('before')}"></td>
  <td><input type="radio" name="b" value="{$ve}" form="{$fid}" title="{$T('after')}"></td>
  <td><a href="{$self}?action=diff&file={$fu}&a={$ve}&b=current" title="{$T('Compare this version with the current file')}">{$vd}</a></td>
  <td class="muted">{$vsize}</td>
  <td style="text-align:right; white-space:nowrap">
    <a class="btn btn-sm" href="{$self}?action=preview&file={$fu}&ver={$ve}" target="_blank">{$T('Preview')}</a>
    <form method="post" action="{$self}" onsubmit="return confirm({$confirm})">
      <input type="hidden" name="action" value="restore">
      <input type="hidden" name="csrf" value="{$csrf}">
      <input type="hidden" name="file" value="{$fe}">
      <input type="hidden" name="ver" value="{$ve}">
      <button class="btn btn-sm btn-danger" type="submit">{$T('Restore')}</button>
    </form>
  </td>
</tr>
HTML;
        }
        $vblock = $vcount === 0
            ? '<p class="muted" style="margin:10px 0 0">' . $T('No versions yet. They appear on every save.') . '</p>'
            : '<table><tr><th>' . $T('before') . '</th><th>' . $T('after') . '</th><th>' . $T('Version')
              . ' <span style="font-weight:400">' . $T('(click to compare with the current file)') . '</span></th>'
              . '<th>' . $T('Size') . '</th><th></th></tr>'
              . $vrows . '</table>'
              . '<form id="' . $fid . '" method="get" action="' . $self . '" style="margin-top:10px">'
              . '<input type="hidden" name="action" value="diff">'
              . '<input type="hidden" name="file" value="' . $fe . '">'
              . '<button class="btn btn-sm" type="submit">' . $T('🔀 Compare: before → after') . '</button></form>';
        $open = ($openFor === $f && $vcount > 0) ? ' open' : '';

        $cards .= <<<HTML
<div class="card">
  <div class="file-row">
    <span class="file-name">{$fe}</span>
    <span class="file-meta">{$size} · {$mtime} · {$blocksNote}</span>
    <a class="btn" href="{$fh}" target="_blank">{$T('Open')}</a>
    <a class="btn" href="{$self}?action=markup&file={$fu}">{$T('Mark up')}</a>
    <a class="btn" href="{$self}?action=source&file={$fu}">{$T('Code')}</a>
    <a class="btn btn-primary" href="{$self}?action=edit&file={$fu}">{$T('Edit')}</a>
  </div>
  <details{$open}>
    <summary>{$T('Versions ({n})', ['n' => $vcount])}</summary>
    {$vblock}
  </details>
</div>
HTML;
    }

    $note = th('“Edit” works with any page: if blocks are marked with the {attr} attribute, those are edited; a page without markup opens in free mode, where the editor suggests blocks itself without writing anything to the file (a marked-up page can switch to it via the “All blocks” link). “Mark up” pins down the set of blocks in the file, “Code” edits the HTML source.',
        ['attr' => '<code>editable</code>']);

    $body = <<<HTML
<div class="topbar">
  <h1 style="margin:0">{$T('Landing page editor')} <small>{$T('HTML files, including subdirectories')}</small></h1>
  <form method="post" action="{$self}">
    <input type="hidden" name="action" value="logout">
    <input type="hidden" name="csrf" value="{$csrf}">
    <button class="btn btn-sm" type="submit">{$T('Log out')}</button>
  </form>
</div>
{$flash}
{$cards}
<div class="card">
  <details>
    <summary>{$T('Change password')}</summary>
    <form method="post" action="{$self}" style="margin-top:12px; max-width:320px">
      <input type="hidden" name="action" value="passwd">
      <input type="hidden" name="csrf" value="{$csrf}">
      <label>{$T('Current password')}</label>
      <input type="password" name="old" required>
      <label>{$T('New password')}</label>
      <input type="password" name="pass1" required>
      <label>{$T('Repeat new password')}</label>
      <input type="password" name="pass2" required>
      <button class="btn btn-primary" type="submit">{$T('Change')}</button>
    </form>
  </details>
</div>
<p class="muted">{$note}</p>
HTML;
    layout(t('Landing page editor'), $body);
}

function view_edit(): void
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

function view_preview(): void
{
    $file = (string)($_GET['file'] ?? '');
    resolve_file($file, false);
    $ver = (string)($_GET['ver'] ?? '');
    $vpath = version_path($file, $ver, false);

    $T = tr();
    $html = inject_base((string)file_get_contents($vpath), $file);
    $back = e(self_href() . '?versions=' . rawurlencode($file));
    $banner = <<<HTML
<div style="position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:2147483647;
background:#111827;color:#f9fafb;padding:10px 16px;border-radius:12px;
font:14px system-ui,sans-serif;box-shadow:0 10px 30px rgba(0,0,0,.35);white-space:nowrap">
{$T('Viewing the version of {date}', ['date' => version_date($ver)])} &nbsp;·&nbsp; <a href="{$back}" style="color:#93c5fd">{$T('back to versions')}</a>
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
        return [(string)file_get_contents(BASE_DIR . '/' . $file), t('current file')];
    }
    $vpath = version_path($file, $ver, false);
    return [(string)file_get_contents($vpath), t('version of {date}', ['date' => version_date($ver)])];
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
    if ($ma > 0 && $mb > 0 && $ma * $mb <= 2000000) {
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
            $html .= '<div class="d-skip">' . e(t('⋯ identical lines skipped: {n}', ['n' => $skipped])) . '</div>';
            $skipped = 0;
        }
        $cls = $t === '-' ? 'd-del' : ($t === '+' ? 'd-add' : 'd-ctx');
        $html .= '<div class="d-line ' . $cls . '"><span class="d-no">' . ($on ?? '')
            . '</span><span class="d-no">' . ($nn ?? '')
            . '</span><span class="d-mark">' . ($t === '=' ? '' : $t)
            . '</span><span class="d-text">' . e($line) . '</span></div>';
    }
    if ($skipped > 0) {
        $html .= '<div class="d-skip">' . e(t('⋯ identical lines skipped: {n}', ['n' => $skipped])) . '</div>';
    }
    return $html;
}

function view_diff(): void
{
    $T = tr();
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
        ? '<p class="muted" style="padding:14px 18px;margin:0">' . $T('The contents are identical, no differences.') . '</p>'
        : render_diff_html($ops);
    $stats = th('added: {add} · removed: {del}', [
        'add' => '<b style="color:#065f46">+' . $add . '</b>',
        'del' => '<b style="color:#991b1b">−' . $del . '</b>',
    ]);

    $fu = e(rawurlencode($file));
    $self = e(SELF_URL);
    $la = e($labelA);
    $lb = e($labelB);
    $swap = e(SELF_URL . '?action=diff&file=' . rawurlencode($file)
        . '&a=' . rawurlencode($b === '' ? 'current' : $b)
        . '&b=' . rawurlencode($a === '' ? 'current' : $a));

    $body = <<<HTML
<div class="topbar">
  <h1 style="margin:0">{$T('Compare: {file}', ['file' => $file])}</h1>
  <a class="btn btn-sm" href="{$self}?versions={$fu}">{$T('← Back to versions')}</a>
</div>
<div class="card" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
  <span>
    <span style="background:#fef2f2;color:#991b1b;padding:2px 10px;border-radius:6px">{$la}</span>
    →
    <span style="background:#ecfdf5;color:#065f46;padding:2px 10px;border-radius:6px">{$lb}</span>
  </span>
  <span class="muted">{$stats}</span>
  <a class="btn btn-sm" href="{$swap}">{$T('⇄ Swap')}</a>
</div>
<div class="d-wrap">
{$diffHtml}
</div>
HTML;
    layout(t('Compare: {file}', ['file' => $file]), $body);
}

function view_markup(): void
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

function view_source(): void
{
    $T = tr();
    $file = (string)($_GET['file'] ?? '');
    $path = resolve_file($file, false);
    $self = e(SELF_URL);
    $fu = e(rawurlencode($file));
    $src = e((string)file_get_contents($path));

    $script = <<<'JS'
(function () {
  var C = window.__LP_SRC;
  var I18N = C.i18n || {};
  function T(s, v) {
    s = I18N[s] || s;
    if (v) Object.keys(v).forEach(function (k) { s = s.split('{' + k + '}').join(String(v[k])); });
    return s;
  }
  var ta = document.getElementById('lp-src');
  var btn = document.getElementById('lp-save-btn');
  var st = document.getElementById('lp-src-status');
  var dirty = false;

  ta.addEventListener('input', function () {
    dirty = true;
    st.textContent = T('Unsaved changes');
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
    // второй вариант — та же клавиша в русской раскладке
    if ((ev.ctrlKey || ev.metaKey) && (k === 's' || k === 'ы')) {
      ev.preventDefault();
      save();
    }
  });
  btn.addEventListener('click', save);

  function save() {
    st.textContent = T('Saving…');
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
        if (!j.ok) throw new Error(j.error || T('Could not save'));
        dirty = false;
        C.mtime = j.mtime;
        st.textContent = j.changed ? T('Saved ✓ (version created)') : T('No changes, nothing to save');
      })
      .catch(function (e2) { st.textContent = T('Error: {msg}', { msg: e2.message }); });
  }
})();
JS;

    $cfgJs = json_encode([
        'file'     => $file,
        'csrf'     => csrf_token(),
        'mtime'    => (string)filemtime($path),
        'endpoint' => SELF_URL,
        'i18n'     => js_i18n($script),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

    $body = <<<HTML
<div class="topbar">
  <h1 style="margin:0">{$T('Code: {file}', ['file' => $file])}</h1>
  <span>
    <a class="btn btn-sm" href="{$self}">{$T('← Back')}</a>
    <a class="btn btn-sm" href="{$self}?action=markup&file={$fu}">{$T('Mark up')}</a>
    <a class="btn btn-sm" href="{$self}?action=edit&file={$fu}">{$T('Visual editor')}</a>
  </span>
</div>
<div class="card">
  <textarea id="lp-src" spellcheck="false" autocomplete="off" style="width:100%;height:calc(100vh - 280px);
    min-height:320px;font:13px/1.5 ui-monospace,'Cascadia Code',Consolas,monospace;border:1px solid #d1d5db;
    border-radius:8px;padding:12px;resize:vertical;white-space:pre;overflow:auto;color-scheme:light">{$src}</textarea>
  <div style="display:flex;gap:12px;align-items:center;margin-top:12px;flex-wrap:wrap">
    <button class="btn btn-primary" id="lp-save-btn" type="button">{$T('💾 Save (Ctrl+S)')}</button>
    <span class="muted" id="lp-src-status">{$T('Every save creates a version; roll back from the dashboard.')}</span>
  </div>
</div>
<script>
window.__LP_SRC = {$cfgJs};
{$script}
</script>
HTML;
    layout(t('Code: {file}', ['file' => $file]), $body);
}

/* ===================== Клиентская часть редактора ===================== */

function editor_inject(string $file, string $csrf, string $mtime, string $mode): string
{
    $self = self_href(); // абсолютный путь: страница может содержать <base>
    $cfg = [
        'file'        => $file,
        'csrf'        => $csrf,
        'mtime'       => $mtime,
        'mode'        => $mode,
        'endpoint'    => $self,
        'dashboard'   => $self,
        'versionsUrl' => $self . '?versions=' . rawurlencode($file),
        'markupUrl'   => $self . '?action=markup&file=' . rawurlencode($file),
        'editAllUrl'  => $self . '?action=edit&file=' . rawurlencode($file) . '&all=1',
    ];

    $runtime = <<<'JS'
(function () {
  'use strict';
  var CFG = window.__LP_CFG;
  var I18N = CFG.i18n || {};
  function T(s, v) {
    s = I18N[s] || s;
    if (v) Object.keys(v).forEach(function (k) { s = s.split('{' + k + '}').join(String(v[k])); });
    return s;
  }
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
      setStatus(T('Put the cursor in an editable block first'));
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
  status.textContent = !all.length ? T('No editable blocks found')
    : CFG.mode === 'free' ? T('Free mode · blocks: {n}', { n: all.length })
    : T('Editing · blocks: {n}', { n: all.length });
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
  stateButtons.bold = addBtn('B', T('Bold (Ctrl+B)'),
    function () { applyFmt('bold'); }, 'lp-fmt lp-b');
  stateButtons.italic = addBtn('I', T('Italic (Ctrl+I)'),
    function () { applyFmt('italic'); }, 'lp-fmt lp-i');
  stateButtons.underline = addBtn('U', T('Underline (Ctrl+U)'),
    function () { applyFmt('underline'); }, 'lp-fmt lp-u');
  stateButtons.strikeThrough = addBtn('S', T('Strikethrough'),
    function () { applyFmt('strikeThrough'); }, 'lp-fmt lp-s');
  addBtn('•', T('Bulleted list'),
    function () { applyFmt('insertUnorderedList'); }, 'lp-fmt');
  addBtn('1.', T('Numbered list'),
    function () { applyFmt('insertOrderedList'); }, 'lp-fmt');
  addBtn('🔗', T('Link: select text or put the cursor in a link (Ctrl+K)'),
    editLink, 'lp-fmt');
  addBtn('🧹', T('Clear formatting of the selection'),
    function () { applyFmt('removeFormat'); }, 'lp-fmt');
  addBtn('↶', T('Undo (Ctrl+Z)'),
    function () { applyFmt('undo'); }, 'lp-fmt');
  addBtn('↷', T('Redo (Ctrl+Shift+Z)'),
    function () { applyFmt('redo'); }, 'lp-fmt');
  addSep();
  addBtn(T('💾 Save'), T('Save changes (Ctrl+S)'), save, 'lp-primary');
  addBtn(T('↺ Discard all'), T('Reload the page, discarding all unsaved changes'), function () {
    if (!dirty || confirm(T('Discard all unsaved changes?'))) {
      dirty = false;
      location.reload();
    }
  });
  addLink(T('🕘 Versions'), CFG.versionsUrl);
  if (CFG.mode === 'free') {
    addLink(T('✏ Mark up'), CFG.markupUrl); // закрепить набор блоков в файле
  } else {
    addLink(T('✚ All blocks'), CFG.editAllUrl); // свободный режим поверх разметки
  }
  addLink(T('✔ Done'), CFG.dashboard);
  document.body.appendChild(bar);

  function setStatus(text) { status.textContent = text; }
  function markDirty() { dirty = true; setStatus(T('Unsaved changes')); }

  /* ---- ссылки: создание, правка, удаление ---- */
  function editLink() {
    if (!restoreSelection()) {
      alert(T('Select text in an editable block or put the cursor inside a link.'));
      return;
    }
    var sel = document.getSelection();
    var n = sel.anchorNode;
    if (n && n.nodeType === 3) n = n.parentElement;
    var a = n && n.closest ? n.closest('a') : null;

    if (a && a.closest('[editable]')) {
      var v = prompt(T('Link address (an empty value removes the link):'), a.getAttribute('href') || '');
      if (v === null) return;
      if (v === '') {
        if (a.hasAttribute('editable')) {
          alert(T('This element is a link itself: it cannot be removed, only its address can be changed.'));
          return;
        }
        while (a.firstChild) a.parentNode.insertBefore(a.firstChild, a);
        a.remove();
        markDirty();
        setStatus(T('Link removed (remember to save)'));
      } else {
        a.setAttribute('href', v);
        markDirty();
        setStatus(T('Link changed (remember to save)'));
      }
      return;
    }

    if (sel.isCollapsed) {
      alert(T('To create a link, select some text first.'));
      return;
    }
    var range = sel.rangeCount ? sel.getRangeAt(0).cloneRange() : null;
    var v2 = prompt(T('Link address:'), 'https://');
    if (!v2 || v2 === 'https://') return;
    if (range) { sel.removeAllRanges(); sel.addRange(range); }
    document.execCommand('createLink', false, v2);
    markDirty();
    setStatus(T('Link added (remember to save)'));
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
      setStatus(T('Uploading image…'));
      fetch(CFG.endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) throw new Error(j.error || T('Upload failed'));
          img.setAttribute('src', j.url);
          markDirty();
          setStatus(T('Image replaced (remember to save)'));
        })
        .catch(function (e2) {
          setStatus(T('Upload failed'));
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
    setStatus(T('Saving…'));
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
        if (!j.ok) throw new Error(j.error || T('Could not save'));
        dirty = false;
        CFG.mtime = j.mtime;
        if (CFG.mode === 'free') {
          // файл теперь совпадает с DOM — пересчитываем номера блоков,
          // иначе добавленные при правке теги сместили бы адресацию
          top.forEach(function (el) { ordinals.set(el, ordinalOf(el)); });
        }
        setStatus(j.changed ? T('Saved ✓ (version created)') : T('No changes, nothing to save'));
      })
      .catch(function (e2) {
        setStatus(T('Save failed'));
        alert(T('Save failed: {msg}', { msg: e2.message }));
      })
      .finally(function () { saving = false; });
  }
})();
JS;

    $cfg = json_encode($cfg + ['i18n' => js_i18n($runtime)],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    return "\n<script data-lp-editor>\nwindow.__LP_CFG = {$cfg};\n{$runtime}\n</script>\n";
}

/* =================== Клиентская часть режима разметки =================== */

function markup_inject(string $file, string $csrf, string $mtime): string
{
    $self = self_href(); // абсолютный путь: страница может содержать <base>
    $cfg = [
        'file'      => $file,
        'csrf'      => $csrf,
        'mtime'     => $mtime,
        'endpoint'  => $self,
        'dashboard' => $self,
        'editUrl'   => $self . '?action=edit&file=' . rawurlencode($file),
    ];

    $runtime = <<<'JS'
(function () {
  'use strict';
  var CFG = window.__LP_CFG;
  var I18N = CFG.i18n || {};
  function T(s, v) {
    s = I18N[s] || s;
    if (v) Object.keys(v).forEach(function (k) { s = s.split('{' + k + '}').join(String(v[k])); });
    return s;
  }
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

  addBtn(T('💾 Save markup'), T('Write the editable attributes to the file (a version is created)'), saveMarks, 'lp-primary');
  addBtn(T('⚡ Auto'), T('Suggest blocks automatically again'), function () {
    touched = true;
    autoSelect();
    update();
  });
  addBtn(T('∅ Clear all'), T('Deselect all blocks'), function () {
    touched = true;
    clearAll();
    update();
  });
  addLink(T('↩ Cancel'), CFG.dashboard);
  document.body.appendChild(bar);

  function update() {
    status.textContent = T('Markup: click blocks to toggle · selected: {n}', { n: selected.length });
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
    status.textContent = T('Saving…');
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
        if (!j.ok) throw new Error(j.error || T('Could not save the markup'));
        touched = false;
        location.href = CFG.editUrl; // сразу открываем режим редактирования
      })
      .catch(function (e2) {
        update();
        alert(T('Error: {msg}', { msg: e2.message }));
      });
  }
})();
JS;

    $cfg = json_encode($cfg + ['i18n' => js_i18n($runtime)],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    return "\n<script data-lp-editor>\nwindow.__LP_CFG = {$cfg};\n{$runtime}\n</script>\n";
}

/* ============================== Переводы ============================== */
/*
 * Русский словарь: ключ — английская строка из кода. Чтобы добавить язык,
 * впишите его в LANGS и заведите такой же словарь (и ветку в t()).
 */

function ru_strings(): array
{
    static $dict = null;
    if ($dict !== null) {
        return $dict;
    }
    return $dict = [
        // общее
        '← Back' => '← Назад',
        '{link} on GitHub' => '{link} на GitHub',
        '{n} B' => '{n} Б',
        'Session expired. Please log in again.' => 'Сессия истекла. Войдите заново.',
        'Invalid CSRF token. Reload the page and try again.' => 'Недействительный CSRF-токен. Обновите страницу и повторите.',
        'Invalid CSRF token. Reload the page.' => 'Недействительный CSRF-токен. Обновите страницу.',
        'Invalid file name.' => 'Некорректное имя файла.',
        'Only .html/.htm files can be edited.' => 'Редактировать можно только .html/.htm файлы.',
        'This is the editor service directory.' => 'Это служебная директория редактора.',
        'File not found: {file}' => 'Файл не найден: {file}',
        'Invalid version name.' => 'Некорректное имя версии.',
        'Version not found.' => 'Версия не найдена.',

        // сохранение и патчинг
        'The page structure has changed: the file on disk has more editable elements than the editor. Reload the editor page.'
            => 'Структура страницы изменилась: на диске больше editable-элементов, чем в редакторе. Перезагрузите страницу редактора.',
        'Closing tag </{tag}> not found for editable element #{n}. All editable elements must have an explicit closing tag.'
            => 'Не найден закрывающий тег </{tag}> для editable-элемента №{n}. Все editable-элементы должны иметь явный закрывающий тег.',
        'The page structure has changed: the editor has more editable elements than the file on disk. Reload the editor page.'
            => 'Структура страницы изменилась: в редакторе больше editable-элементов, чем на диске. Перезагрузите страницу редактора.',
        'Elements not found in the file: {list}. These blocks may be created by the page JavaScript and cannot be marked up; add the editable attribute manually in the code editor.'
            => 'Не удалось найти в файле элементы: {list}. Возможно, эти блоки создаёт JavaScript страницы — их нельзя разметить; добавьте атрибут editable вручную через редактор кода.',
        'Closing tag </{tag}> not found for block {key}.' => 'Не найден закрывающий тег </{tag}> для блока {key}.',
        'Blocks not found in the file: {list}. The page may be modified by JavaScript. Reload the editor.'
            => 'Не удалось найти в файле блоки: {list}. Возможно, страницу изменяет JavaScript. Перезагрузите редактор.',
        'Editable blocks overlap. Reload the editor.' => 'Редактируемые блоки пересекаются. Перезагрузите редактор.',
        'Invalid edit data.' => 'Некорректные данные правок.',
        'Invalid edit addressing mode.' => 'Некорректный способ адресации правок.',
        'Invalid markup data.' => 'Некорректные данные разметки.',
        'No content.' => 'Нет содержимого.',
        'The file was changed outside this editor. Reload the editor page so as not to overwrite those changes.'
            => 'Файл был изменён вне этого редактора. Перезагрузите страницу редактора, чтобы не затереть чужие правки.',
        'The file was changed outside this editor. Reload the markup page.'
            => 'Файл был изменён вне этого редактора. Перезагрузите страницу разметки.',
        'The file was changed outside this editor. Copy your edits, reload the page and try again.'
            => 'Файл был изменён вне этого редактора. Скопируйте свои правки, перезагрузите страницу и повторите.',
        'Could not write the file. Check the directory permissions.' => 'Не удалось записать файл. Проверьте права на директорию.',
        'Could not write the file during the rollback.' => 'Не удалось записать файл при откате.',

        // загрузка картинок
        'No file received.' => 'Файл не получен.',
        'Upload error (code {code}).' => 'Ошибка загрузки (код {code}).',
        'The file is larger than {n} MB.' => 'Файл больше {n} МБ.',
        'Only images are allowed: JPEG, PNG, GIF, WebP, AVIF.' => 'Разрешены только изображения: JPEG, PNG, GIF, WebP, AVIF.',
        'Could not save the file. Check the permissions of uploads/.' => 'Не удалось сохранить файл. Проверьте права на uploads/.',

        // вход и пароль
        'Editor setup' => 'Настройка редактора',
        'First run of the editor' => 'Первый запуск редактора',
        'Set a password for editing mode (at least {n} characters).' => 'Задайте пароль для входа в режим редактирования (минимум {n} символов).',
        'Password' => 'Пароль',
        'Repeat password' => 'Пароль ещё раз',
        'Save and log in' => 'Сохранить и войти',
        'The password is stored as a hash in {file}. If you forget it, delete this file and set a new one.'
            => 'Пароль хранится в виде хеша в {file}. Забыли пароль — удалите этот файл и задайте новый.',
        'The password must be at least {n} characters long.' => 'Пароль должен быть не короче {n} символов.',
        'Passwords do not match.' => 'Пароли не совпадают.',
        'Log in to the editor' => 'Вход в редактор',
        'Log in' => 'Войти',
        'Log out' => 'Выйти',
        'Wrong password.' => 'Неверный пароль.',
        'Too many failed attempts. Wait a minute and try again.' => 'Слишком много неудачных попыток. Подождите минуту и попробуйте снова.',
        'Change password' => 'Сменить пароль',
        'Current password' => 'Текущий пароль',
        'New password' => 'Новый пароль',
        'Repeat new password' => 'Новый пароль ещё раз',
        'Change' => 'Сменить',
        'Password changed.' => 'Пароль изменён.',
        'The current password is incorrect.' => 'Текущий пароль указан неверно.',
        'The new password must be at least {n} characters long.' => 'Новый пароль должен быть не короче {n} символов.',
        'The new passwords do not match.' => 'Новые пароли не совпадают.',

        // панель
        'Landing page editor' => 'Редактор лендинга',
        'HTML files, including subdirectories' => 'HTML-файлы, включая поддиректории',
        'There are no HTML files in this directory. Put the landing page next to {file}.'
            => 'В этой директории нет HTML-файлов. Положите лендинг рядом с {file}.',
        'modified {date}' => 'изменён {date}',
        'blocks: {n}' => 'блоков: {n}',
        'no markup, free mode' => 'без разметки — свободный режим',
        'Open' => 'Открыть',
        'Mark up' => 'Разметить',
        'Code' => 'Код',
        'Edit' => 'Редактировать',
        '“Edit” works with any page: if blocks are marked with the {attr} attribute, those are edited; a page without markup opens in free mode, where the editor suggests blocks itself without writing anything to the file (a marked-up page can switch to it via the “All blocks” link). “Mark up” pins down the set of blocks in the file, “Code” edits the HTML source.'
            => '«Редактировать» работает с любой страницей: если блоки размечены атрибутом {attr}, редактируются они; страницу без разметки редактор открывает в свободном режиме — сам предлагает блоки, ничего не записывая в файл (из размеченной страницы он доступен по ссылке «Все блоки»). «Разметить» закрепляет набор блоков в файле, «Код» — правка исходного HTML.',

        // версии и сравнение
        'Versions ({n})' => 'Версии ({n})',
        'No versions yet. They appear on every save.' => 'Версий пока нет — они появляются при каждом сохранении.',
        'before' => 'было',
        'after' => 'стало',
        'Version' => 'Версия',
        '(click to compare with the current file)' => '(клик — сравнить с текущим)',
        'Size' => 'Размер',
        'Current file' => 'Текущий файл',
        'Compare this version with the current file' => 'Сравнить эту версию с текущим файлом',
        'Preview' => 'Просмотр',
        'Restore' => 'Восстановить',
        'Restore {file} to the version of {date}?' => 'Откатить {file} к версии от {date}?',
        'The version has been restored. The state before the rollback was saved as a version too.'
            => 'Версия восстановлена. Текущее состояние перед откатом тоже сохранено в версиях.',
        '🔀 Compare: before → after' => '🔀 Сравнить: было → стало',
        'Viewing the version of {date}' => 'Просмотр версии от {date}',
        'back to versions' => 'к списку версий',
        'Compare: {file}' => 'Сравнение: {file}',
        '← Back to versions' => '← К версиям',
        'current file' => 'текущий файл',
        'version of {date}' => 'версия от {date}',
        'added: {add} · removed: {del}' => 'добавлено: {add} · удалено: {del}',
        '⇄ Swap' => '⇄ Поменять местами',
        '⋯ identical lines skipped: {n}' => '⋯ пропущено одинаковых строк: {n}',
        'The contents are identical, no differences.' => 'Содержимое идентично — различий нет.',

        // редактор кода
        'Code: {file}' => 'Код: {file}',
        'Visual editor' => 'Визуальный редактор',
        '💾 Save (Ctrl+S)' => '💾 Сохранить (Ctrl+S)',
        'Every save creates a version; roll back from the dashboard.' => 'Каждое сохранение создаёт версию — откат на главной странице.',

        // панель редактирования на странице
        'No editable blocks found' => 'Не нашлось редактируемых блоков',
        'Free mode · blocks: {n}' => 'Свободный режим · блоков: {n}',
        'Editing · blocks: {n}' => 'Редактирование · блоков: {n}',
        'Put the cursor in an editable block first' => 'Сначала поставьте курсор в редактируемый блок',
        'Bold (Ctrl+B)' => 'Жирный (Ctrl+B)',
        'Italic (Ctrl+I)' => 'Курсив (Ctrl+I)',
        'Underline (Ctrl+U)' => 'Подчёркнутый (Ctrl+U)',
        'Strikethrough' => 'Зачёркнутый',
        'Bulleted list' => 'Маркированный список',
        'Numbered list' => 'Нумерованный список',
        'Link: select text or put the cursor in a link (Ctrl+K)' => 'Ссылка: выделите текст или поставьте курсор в ссылку (Ctrl+K)',
        'Clear formatting of the selection' => 'Убрать форматирование с выделенного',
        'Undo (Ctrl+Z)' => 'Отменить (Ctrl+Z)',
        'Redo (Ctrl+Shift+Z)' => 'Вернуть (Ctrl+Shift+Z)',
        '💾 Save' => '💾 Сохранить',
        'Save changes (Ctrl+S)' => 'Сохранить изменения (Ctrl+S)',
        '↺ Discard all' => '↺ Отменить всё',
        'Reload the page, discarding all unsaved changes' => 'Перезагрузить страницу, отменив все несохранённые изменения',
        'Discard all unsaved changes?' => 'Отменить все несохранённые изменения?',
        '🕘 Versions' => '🕘 Версии',
        '✏ Mark up' => '✏ Разметить',
        '✚ All blocks' => '✚ Все блоки',
        '✔ Done' => '✔ Готово',
        'Unsaved changes' => 'Есть несохранённые изменения',
        'Select text in an editable block or put the cursor inside a link.'
            => 'Выделите текст в редактируемом блоке или поставьте курсор внутрь ссылки.',
        'Link address (an empty value removes the link):' => 'Адрес ссылки (пустое значение — убрать ссылку):',
        'This element is a link itself: it cannot be removed, only its address can be changed.'
            => 'Этот элемент сам является ссылкой — убрать её нельзя, можно только сменить адрес.',
        'Link removed (remember to save)' => 'Ссылка убрана (не забудьте сохранить)',
        'Link changed (remember to save)' => 'Ссылка изменена (не забудьте сохранить)',
        'To create a link, select some text first.' => 'Чтобы создать ссылку, сначала выделите текст.',
        'Link address:' => 'Адрес ссылки:',
        'Link added (remember to save)' => 'Ссылка добавлена (не забудьте сохранить)',
        'Uploading image…' => 'Загрузка изображения…',
        'Upload failed' => 'Ошибка загрузки',
        'Image replaced (remember to save)' => 'Изображение заменено (не забудьте сохранить)',
        'Saving…' => 'Сохранение…',
        'Could not save' => 'Не удалось сохранить',
        'Saved ✓ (version created)' => 'Сохранено ✓ (создана версия)',
        'No changes, nothing to save' => 'Изменений нет — сохранять нечего',
        'Save failed' => 'Ошибка сохранения',
        'Save failed: {msg}' => 'Ошибка сохранения: {msg}',
        'Error: {msg}' => 'Ошибка: {msg}',

        // режим разметки
        '💾 Save markup' => '💾 Сохранить разметку',
        'Write the editable attributes to the file (a version is created)' => 'Записать атрибуты editable в файл (создаётся версия)',
        '⚡ Auto' => '⚡ Авто',
        'Suggest blocks automatically again' => 'Автоматически предложить блоки заново',
        '∅ Clear all' => '∅ Снять всё',
        'Deselect all blocks' => 'Убрать выбор со всех блоков',
        '↩ Cancel' => '↩ Отмена',
        'Markup: click blocks to toggle · selected: {n}' => 'Разметка: кликайте по блокам · выбрано: {n}',
        'Could not save the markup' => 'Не удалось сохранить разметку',
    ];
}
