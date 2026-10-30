<?php
declare(strict_types=1);

/*
 * DevSet Bitrix
 *
 * Один самодостаточный файл для первичной настройки dev-копии Bitrix после разворота.
 *
 * Что умеет:
 * - читает подключение к БД из bitrix/.settings.php;
 * - меняет URL сайта в главном модуле через опции Bitrix main/server_name и main/update_devsrv:
 *   при доступном ядре использует COption::SetOptionString(), иначе пишет в b_option напрямую;
 * - показывает сайты через CSite::GetList() в контексте текущей площадки, а без ядра Bitrix
 *   падает обратно на чтение b_lang/b_lang_domain; меняет SERVER_NAME/домены через штатный CLang::Update;
 * - закрывает robots.txt от индексации, сохраняя боевой robots.txt_prod, и восстанавливает его обратно;
 * - включает/выключает http-auth: создает .htpasswd с логином dev и добавляет/удаляет auth-блок в .htaccess;
 *   при снятии авторизации .htpasswd не удаляется, чтобы не ломать соседние площадки;
 * - включает/выключает проксирование картинок: добавляет Rewrite-блок после RewriteEngine On;
 * - заменяет звездочки в bitrix/php_interface/dbconn.php на актуальные данные БД из bitrix/.settings.php;
 * - создает одноразовый временный файл для входа в админку под пользователем ID 1 и удаляет его после перехода;
 * - скачивает restore.php Bitrix в корень текущей площадки;
 * - удаляет сам devset.php, когда настройка dev-площадки закончена;
 * - принимает домены с http/https для проксирования и конвертирует IDN-домены в punycode, если доступен intl.
 * - не запускает PHP-сессию: CSRF-токен считается stateless, чтобы не конфликтовать с Bitrix session handlers.
 *
 * Все управляемые блоки в .htaccess помечаются DEVSET_* комментариями. Повторное нажатие кнопок
 * обновляет существующий блок, а не дублирует его.
 */

const DEVSET_ROBOTS_BODY = "User-agent: *\nDisallow: /\n";
const DEVSET_HTPASSWD_BODY = "dev:\$apr1\$i7rdkcgb\$912plklwHmBzpxnICZ4Y..\n";
const DEVSET_HTTP_AUTH_START = '# DEVSET_HTTP_AUTH_START';
const DEVSET_HTTP_AUTH_END = '# DEVSET_HTTP_AUTH_END';
const DEVSET_IMAGE_PROXY_START = '# DEVSET_IMAGE_PROXY_START';
const DEVSET_IMAGE_PROXY_END = '# DEVSET_IMAGE_PROXY_END';
const DEVSET_RESTORE_URL = 'https://www.1c-bitrix.ru/download/scripts/restore.php';

mysqli_report(MYSQLI_REPORT_OFF);

$root = __DIR__;
$sectionMessages = ['global' => [], 'restore' => [], 'main' => [], 'sites' => [], 'robots' => [], 'httpauth' => [], 'proxy' => [], 'dbconn' => [], 'adminlogin' => [], 'selfdelete' => []];
$sectionErrors = ['global' => [], 'restore' => [], 'main' => [], 'sites' => [], 'robots' => [], 'httpauth' => [], 'proxy' => [], 'dbconn' => [], 'adminlogin' => [], 'selfdelete' => []];
$activeSection = 'global';
$openSiteId = '';
$savedSiteOverride = null;
$adminLoginFile = '';
$bitrixFilesNotice = '';
$deletePhrases = [
    'Логи чисты, порты открыты, код пишется сам.',
    'Пускай компилятор радует с первого раза, а тесты всегда горят зеленым!',
    'Окружение развернуто без единого разрыва. Продуктивного кодинга!',
    'Скрипт отработал, магия случилась. Время писать лучший код!',
    'Погнали кодить!',
    'Дев-зона заряжена. Погнали делать фичи!',
    'Чистого кода и легких деплоев!',
    'Меньше багов, больше фич!',
    'Память не течет, процессор не греется, прод не падает.',
    'Скрипт умывает руки. Дальше дело за вашими гениальными коммитами!',
    'Дев-зона поднята. Помни: это не баг, это фича. Приятной работы!',
    'Время крушить бэклог и пилить фичи!',
    'Погнали делать красиво!',
    'Все системы в норме. Вы вышли на орбиту разработки. Жгите!',
    'Скрипт ВСЁ! Дев-зона ГОТОВА! Код сам себя не напишет — погнали!',
    'Инфраструктура заряжена на 100%. Время создавать шедевры!',
];
$deletePhrase = $deletePhrases[array_rand($deletePhrases)];
$host = currentHost();
$restoreExists = restoreExists($root);

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function currentHost(): string
{
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    $host = preg_replace('~^https?://~i', '', trim((string)$host));
    $host = preg_replace('~/.*$~', '', $host);

    if (substr_count($host, ':') === 1) {
        $host = preg_replace('~:\d+$~', '', $host);
    }

    return $host ?: 'localhost';
}

function currentOrigin(string $host): string
{
    $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    $isHttps = $proto === 'https'
        || (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';

    return ($isHttps ? 'https' : 'http') . '://' . $host;
}

function currentPath(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''));
    $path = strtok($uri, '?');

    return $path !== false && $path !== '' ? $path : basename(__FILE__);
}

function base64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64UrlDecode(string $value): string
{
    $padding = strlen($value) % 4;
    if ($padding > 0) {
        $value .= str_repeat('=', 4 - $padding);
    }

    $decoded = base64_decode(strtr($value, '-_', '+/'), true);

    return is_string($decoded) ? $decoded : '';
}

function redirectAfterPost(array $params = [], string $anchor = ''): void
{
    $url = currentPath();
    if ($params) {
        $url .= '?' . http_build_query($params);
    }
    if ($anchor !== '') {
        $url .= '#' . rawurlencode($anchor);
    }

    header('Location: ' . $url, true, 303);
    exit;
}

function redirectWithMessage(string $section, string $message, array $params = []): void
{
    $params = array_merge([
        'section' => $section,
        'notice' => base64UrlEncode($message),
    ], $params);

    redirectAfterPost($params, $section);
}

function redirectWithError(string $section, string $message, array $params = []): void
{
    $params = array_merge([
        'section' => $section,
        'error' => base64UrlEncode($message),
    ], $params);

    redirectAfterPost($params, $section);
}

function hostToAscii(string $host): string
{
    $port = '';
    if (substr_count($host, ':') === 1 && preg_match('~^(.+):(\d+)$~', $host, $matches)) {
        $host = $matches[1];
        $port = ':' . $matches[2];
    }

    if (preg_match('/[^\x20-\x7E]/', $host) && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') {
            $host = $ascii;
        }
    }

    return mb_strtolower($host) . $port;
}

function normalizeHost(string $host): string
{
    $host = trim($host);
    $host = preg_replace('~^https?://~i', '', $host);
    $host = preg_replace('~/.*$~', '', $host);
    $host = trim($host, " \t\n\r\0\x0B/");

    if (substr_count($host, ':') === 1) {
        $host = preg_replace('~:\d+$~', '', $host);
    }

    return hostToAscii($host);
}

function normalizeProxySource(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    $scheme = 'https';
    if (preg_match('~^(https?)://(.+)$~i', $value, $matches)) {
        $scheme = mb_strtolower($matches[1]);
        $value = $matches[2];
    }

    $host = preg_replace('~/.*$~', '', $value);
    $host = trim((string)$host, " \t\n\r\0\x0B/");
    if ($host === '') {
        return '';
    }

    return $scheme . '://' . hostToAscii($host);
}

function csrfToken(): string
{
    global $root;

    $settingsFile = $root . '/bitrix/.settings.php';
    $secret = $root . '|' . PHP_VERSION . '|' . (is_file($settingsFile) ? (string)filemtime($settingsFile) : 'no-settings');

    return hash_hmac('sha256', 'devset:' . currentHost(), $secret);
}

function checkCsrf(): void
{
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
        throw new RuntimeException('Ошибка проверки формы. Обновите страницу и повторите действие.');
    }
}

function loadDbConfig(string $root): array
{
    $settingsFile = $root . '/bitrix/.settings.php';
    if (!is_file($settingsFile)) {
        throw new RuntimeException('Не найден файл bitrix/.settings.php');
    }

    $settings = include $settingsFile;
    $config = $settings['connections']['value']['default'] ?? null;
    if (!is_array($config)) {
        throw new RuntimeException('Не найдено подключение default в bitrix/.settings.php');
    }

    foreach (['host', 'database', 'login'] as $key) {
        if (!array_key_exists($key, $config) || $config[$key] === '') {
            throw new RuntimeException('В bitrix/.settings.php не заполнен параметр подключения: ' . $key);
        }
    }

    return $config;
}

function bootstrapBitrix(string $root): bool
{
    static $loaded = null;
    if ($loaded !== null) {
        return $loaded;
    }

    $prolog = $root . '/bitrix/modules/main/include/prolog_before.php';
    if (!is_file($prolog)) {
        $loaded = false;
        return false;
    }

    if (empty($_SERVER['DOCUMENT_ROOT'])) {
        $_SERVER['DOCUMENT_ROOT'] = $root;
    }

    if (!defined('NO_KEEP_STATISTIC')) {
        define('NO_KEEP_STATISTIC', true);
    }
    if (!defined('NOT_CHECK_PERMISSIONS')) {
        define('NOT_CHECK_PERMISSIONS', true);
    }
    if (!defined('BX_NO_ACCELERATOR_RESET')) {
        define('BX_NO_ACCELERATOR_RESET', true);
    }

    ob_start();
    require_once $prolog;
    ob_end_clean();

    $loaded = class_exists('COption') || class_exists('CLang');

    return $loaded;
}

function dbConnect(array $config): mysqli
{
    $db = new mysqli(
        (string)$config['host'],
        (string)$config['login'],
        (string)($config['password'] ?? ''),
        (string)$config['database'],
        isset($config['port']) ? (int)$config['port'] : 3306
    );

    if ($db->connect_error) {
        throw new RuntimeException('Ошибка подключения к БД: ' . $db->connect_error);
    }

    $charset = (string)($config['charset'] ?? 'utf8');
    if (!$db->set_charset($charset)) {
        $db->set_charset('utf8');
    }

    return $db;
}

function fetchOne(mysqli $db, string $sql, string $types = '', array $params = []): ?array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Ошибка SQL: ' . $db->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException('Ошибка выполнения SQL: ' . $stmt->error);
    }
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

function fetchAll(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Ошибка SQL: ' . $db->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException('Ошибка выполнения SQL: ' . $stmt->error);
    }
    $result = $stmt->get_result();
    $rows = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();

    return $rows;
}

function execSql(mysqli $db, string $sql, string $types = '', array $params = []): void
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Ошибка SQL: ' . $db->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException('Ошибка выполнения SQL: ' . $stmt->error);
    }
    $stmt->close();
}

function tableExists(mysqli $db, string $table): bool
{
    $row = fetchOne(
        $db,
        'SELECT 1 AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
        's',
        [$table]
    );

    return $row !== null;
}

function getOption(mysqli $db, string $name, string $default = ''): string
{
    if (class_exists('COption')) {
        $value = COption::GetOptionString('main', $name, $default);
        if ($value !== null && $value !== false) {
            return (string)$value;
        }
    }

    return getDbOption($db, $name, $default);
}

function getDbOption(mysqli $db, string $name, string $default = ''): string
{
    $row = fetchOne(
        $db,
        "SELECT VALUE FROM b_option WHERE MODULE_ID = 'main' AND NAME = ? AND (SITE_ID IS NULL OR SITE_ID = '') LIMIT 1",
        's',
        [$name]
    );

    return $row ? (string)$row['VALUE'] : $default;
}

function setOption(mysqli $db, string $name, string $value): void
{
    if (class_exists('COption')) {
        COption::SetOptionString('main', $name, $value);
    }

    execSql(
        $db,
        "UPDATE b_option SET VALUE = ? WHERE MODULE_ID = 'main' AND NAME = ? AND (SITE_ID IS NULL OR SITE_ID = '')",
        'ss',
        [$value, $name]
    );

    if ($db->affected_rows === 0 && getDbOption($db, $name, "\0") === "\0") {
        execSql(
            $db,
            "INSERT INTO b_option (MODULE_ID, NAME, VALUE, DESCRIPTION, SITE_ID) VALUES ('main', ?, ?, '', NULL)",
            'ss',
            [$name, $value]
        );
    }

    cleanBitrixCache('options');
}

function cleanBitrixCache(string $target = 'all'): void
{
    global $CACHE_MANAGER, $root;

    if (($target === 'all' || $target === 'options') && class_exists('\Bitrix\Main\Config\Option')) {
        \Bitrix\Main\Config\Option::set('main', '__devset_cache_touch', (string)time());
        \Bitrix\Main\Config\Option::delete('main', ['name' => '__devset_cache_touch']);
    }

    if (isset($CACHE_MANAGER) && is_object($CACHE_MANAGER)) {
        if ($target === 'all' || $target === 'options') {
            $CACHE_MANAGER->CleanDir('b_option');
        }
        if ($target === 'all' || $target === 'sites') {
            $CACHE_MANAGER->CleanDir('b_lang');
        }
    }

    if (($target === 'all' || $target === 'sites') && class_exists('\Bitrix\Main\SiteTable')) {
        \Bitrix\Main\SiteTable::cleanCache();
    }

    if ($target === 'all' || $target === 'options') {
        foreach (glob($root . '/bitrix/{managed_cache,_managed_cache}/MYSQL*/b_option', GLOB_BRACE) ?: [] as $cacheDir) {
            removeDirectory($cacheDir);
        }
    }
    if ($target === 'all' || $target === 'sites') {
        foreach (glob($root . '/bitrix/{managed_cache,_managed_cache}/MYSQL*/{b_lang,b_lang_domain,b_site_template}', GLOB_BRACE) ?: [] as $cacheDir) {
            removeDirectory($cacheDir);
        }
    }
}

function removeDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            removeDirectory($path);
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}

function getSites(mysqli $db): array
{
    if (class_exists('CSite')) {
        $sites = [];
        $result = CSite::GetList('sort', 'asc', []);
        while ($site = $result->Fetch()) {
            $domainText = (string)($site['DOMAINS'] ?? '');
            $site['DOMAINS'] = normalizeDomainsText($domainText);
            $sites[] = $site;
        }

        return $sites;
    }

    $sites = fetchAll(
        $db,
        'SELECT LID, NAME, SITE_NAME, DIR, ACTIVE, DEF, SERVER_NAME FROM b_lang ORDER BY SORT, LID'
    );

    if (tableExists($db, 'b_lang_domain')) {
        $domains = fetchAll($db, 'SELECT LID, DOMAIN FROM b_lang_domain ORDER BY LID, DOMAIN');
        foreach ($sites as &$site) {
            $site['DOMAINS'] = [];
            foreach ($domains as $domain) {
                if ($domain['LID'] === $site['LID']) {
                    $site['DOMAINS'][] = $domain['DOMAIN'];
                }
            }
        }
        unset($site);
    }

    return $sites;
}

function normalizeDomainsText(string $value): array
{
    $domains = [];
    foreach (preg_split('~[\r\n,;]+~', $value) ?: [] as $domain) {
        $domain = normalizeHost($domain);
        if ($domain !== '') {
            $domains[$domain] = $domain;
        }
    }

    return array_values($domains);
}

function updateSite(mysqli $db, string $lid, string $serverName, array $domains): void
{
    $site = fetchOne($db, 'SELECT * FROM b_lang WHERE LID = ?', 's', [$lid]);
    if (!$site) {
        throw new RuntimeException('Сайт с ID ' . $lid . ' не найден.');
    }

    if (class_exists('CLang')) {
        $fields = [
            'ACTIVE' => $site['ACTIVE'] ?? 'Y',
            'SORT' => $site['SORT'] ?? '100',
            'DEF' => $site['DEF'] ?? 'N',
            'NAME' => $site['NAME'] ?? $lid,
            'DIR' => $site['DIR'] ?? '/',
            'SITE_NAME' => $site['SITE_NAME'] ?? '',
            'SERVER_NAME' => $serverName,
            'EMAIL' => $site['EMAIL'] ?? '',
            'LANGUAGE_ID' => $site['LANGUAGE_ID'] ?? 'ru',
            'DOC_ROOT' => $site['DOC_ROOT'] ?? '',
            'DOMAINS' => implode("\n", $domains),
            'CULTURE_ID' => $site['CULTURE_ID'] ?? '',
        ];

        $lang = new CLang();
        if (!$lang->Update($lid, $fields)) {
            $message = trim((string)($lang->LAST_ERROR ?? ''));
            if ($message === '' && isset($GLOBALS['APPLICATION']) && is_object($GLOBALS['APPLICATION'])) {
                $exception = $GLOBALS['APPLICATION']->GetException();
                if ($exception) {
                    $message = $exception->GetString();
                }
            }
            throw new RuntimeException('Bitrix не сохранил сайт ' . $lid . ($message !== '' ? ': ' . $message : '.'));
        }

        cleanBitrixCache('sites');
        return;
    }

    execSql($db, 'UPDATE b_lang SET SERVER_NAME = ?, DOMAIN_LIMITED = ? WHERE LID = ?', 'sss', [
        $serverName,
        $domains ? 'Y' : 'N',
        $lid,
    ]);

    if (tableExists($db, 'b_lang_domain')) {
        execSql($db, 'DELETE FROM b_lang_domain WHERE LID = ?', 's', [$lid]);
        foreach ($domains as $domain) {
            execSql($db, 'INSERT INTO b_lang_domain (LID, DOMAIN) VALUES (?, ?)', 'ss', [$lid, $domain]);
        }
    }

    cleanBitrixCache('sites');
}

function normalizeRobotsBody(string $body): string
{
    $lines = preg_split('~\R+~', trim($body)) ?: [];
    $lines = array_map(static function (string $line): string {
        return preg_replace('~\s+~', ' ', trim($line)) ?? trim($line);
    }, $lines);
    $lines = array_values(array_filter($lines, static function (string $line): bool {
        return $line !== '';
    }));

    return implode("\n", $lines);
}

function isClosedRobotsBody(string $body): bool
{
    return normalizeRobotsBody($body) === normalizeRobotsBody(DEVSET_ROBOTS_BODY);
}

function fetchRobotsOverHttp(string $host): array
{
    $url = 'http://' . $host . '/robots.txt';
    $body = false;
    $status = 0;
    $context = stream_context_create([
        'http' => [
            'timeout' => 5,
            'ignore_errors' => true,
            'header' => "Host: " . $host . "\r\n",
        ],
    ]);

    if ((bool)ini_get('allow_url_fopen')) {
        $body = @file_get_contents($url, false, $context);
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $header) {
                if (preg_match('~^HTTP/\S+\s+(\d+)~', $header, $matches)) {
                    $status = (int)$matches[1];
                    break;
                }
            }
        }
    }

    if ($body === false && function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Host: ' . $host],
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }

    if (!is_string($body)) {
        return ['ok' => false, 'url' => $url, 'status' => $status, 'body' => ''];
    }

    return ['ok' => $status === 0 || ($status >= 200 && $status < 400), 'url' => $url, 'status' => $status, 'body' => $body];
}

function robotsInfo(string $root, string $host): array
{
    $file = $root . '/robots.txt';
    $exists = is_file($file);
    $body = $exists ? (string)file_get_contents($file) : '';
    $http = fetchRobotsOverHttp($host);
    $httpOk = (bool)$http['ok'];
    $httpClosed = $httpOk && isClosedRobotsBody((string)$http['body']);

    return [
        'exists' => $exists,
        'closed' => $httpOk ? $httpClosed : isClosedRobotsBody($body),
        'source' => $httpOk ? 'http' : 'file',
        'http_ok' => $httpOk,
        'http_url' => (string)$http['url'],
        'http_status' => (int)$http['status'],
        'size' => $exists ? filesize($file) : 0,
    ];
}

function closeRobots(string $root): string
{
    $file = $root . '/robots.txt';
    if (is_file($file) && !isClosedRobotsBody((string)file_get_contents($file))) {
        $backup = $root . '/robots.txt_prod';
        if (file_exists($backup)) {
            $backup = $root . '/robots.txt_prod_' . date('Ymd_His');
        }
        if (!rename($file, $backup)) {
            throw new RuntimeException('Не удалось переименовать robots.txt в ' . basename($backup));
        }
    }

    if (file_put_contents($file, DEVSET_ROBOTS_BODY) === false) {
        throw new RuntimeException('Не удалось записать закрывающий robots.txt');
    }

    return 'robots.txt закрыт от индексации. Продовая версия сохранена рядом как robots.txt_prod.';
}

function findRobotsBackup(string $root): ?string
{
    $mainBackup = $root . '/robots.txt_prod';
    if (is_file($mainBackup)) {
        return $mainBackup;
    }

    $backups = glob($root . '/robots.txt_prod_*') ?: [];
    $backups = array_values(array_filter($backups, 'is_file'));
    usort($backups, static function (string $left, string $right): int {
        return filemtime($right) <=> filemtime($left);
    });

    return $backups[0] ?? null;
}

function restoreRobots(string $root): string
{
    $file = $root . '/robots.txt';
    $backup = findRobotsBackup($root);

    if (!$backup) {
        throw new RuntimeException('Не найден файл robots.txt_prod для восстановления.');
    }

    if (is_file($file)) {
        $body = (string)file_get_contents($file);
        if (!isClosedRobotsBody($body)) {
            throw new RuntimeException('Текущий robots.txt не является закрывающим. Восстановление остановлено, чтобы не затереть файл.');
        }
        if (!unlink($file)) {
            throw new RuntimeException('Не удалось удалить закрывающий robots.txt.');
        }
    }

    if (!rename($backup, $file)) {
        throw new RuntimeException('Не удалось восстановить robots.txt из ' . basename($backup) . '.');
    }

    return 'robots.txt восстановлен из ' . basename($backup) . '.';
}

function htaccessPath(string $root): string
{
    return $root . '/.htaccess';
}

function bitrixHomePath(string $root): string
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    if (preg_match('~^(/home/[^/]+)/(?:www|ext_www)(?:/|$)~', $root, $matches)) {
        return $matches[1];
    }

    if (function_exists('posix_getpwuid')) {
        $info = @posix_getpwuid(fileowner($root));
        if (is_array($info) && !empty($info['dir'])) {
            return rtrim((string)$info['dir'], '/');
        }
    }

    return dirname($root);
}

function htpasswdPath(string $root): string
{
    return bitrixHomePath($root) . '/.htpasswd';
}

function readHtaccess(string $root): string
{
    $file = htaccessPath($root);
    if (!is_file($file)) {
        return '';
    }

    $content = file_get_contents($file);
    if ($content === false) {
        throw new RuntimeException('Не удалось прочитать .htaccess.');
    }

    return $content;
}

function writeHtaccess(string $root, string $content): void
{
    $file = htaccessPath($root);
    if (file_put_contents($file, $content) === false) {
        throw new RuntimeException('Не удалось записать .htaccess.');
    }
}

function removeManagedBlock(string $content, string $start, string $end): string
{
    $pattern = '~' . preg_quote($start, '~') . '.*?' . preg_quote($end, '~') . '\R*~s';

    return preg_replace($pattern, '', $content) ?? $content;
}

function normalizeRewriteEngineSpacing(string $content): string
{
    $content = preg_replace(
        '~(^[ \t]*RewriteEngine[ \t]+On[ \t]*\R)(?:[ \t]*\R)+[ \t]*(Rewrite(?:Cond|Rule)\b)~mi',
        '$1' . "\t" . '$2',
        $content
    ) ?? $content;

    $content = preg_replace(
        '~(^[ \t]*RewriteEngine[ \t]+On[ \t]*\R)(Rewrite(?:Cond|Rule)\b)~mi',
        '$1' . "\t" . '$2',
        $content
    ) ?? $content;

    return $content;
}

function removeLegacyHttpAuthBlock(string $content): string
{
    return preg_replace(legacyHttpAuthPattern(), '', $content) ?? $content;
}

function legacyHttpAuthPattern(): string
{
    return '~^[ \t]*AuthType[ \t]+Basic[ \t]*\R'
        . '[ \t]*AuthName[ \t]+(?:"[^"\r\n]*"|[^\r\n]+)[ \t]*\R'
        . '[ \t]*AuthUserFile[ \t]+.+?\.htpasswd[ \t]*\R'
        . '[ \t]*Require[ \t]+valid-user[ \t]*\R*~mi';
}

function writeHtpasswd(string $root): void
{
    $target = htpasswdPath($root);
    if (file_put_contents($target, DEVSET_HTPASSWD_BODY) === false) {
        throw new RuntimeException('Не удалось создать .htpasswd в ' . $target . '.');
    }
    @chmod($target, 0644);
}

function httpAuthBlock(string $root): string
{
    return DEVSET_HTTP_AUTH_START . "\n"
        . "AuthType Basic\n"
        . "AuthName \"BLOCKED\"\n"
        . "AuthUserFile " . htpasswdPath($root) . "\n"
        . "Require valid-user\n"
        . DEVSET_HTTP_AUTH_END . "\n";
}

function isHttpAuthEnabled(string $root): bool
{
    $content = readHtaccess($root);

    return strpos($content, DEVSET_HTTP_AUTH_START) !== false
        || preg_match(legacyHttpAuthPattern(), $content) === 1;
}

function enableHttpAuth(string $root): string
{
    writeHtpasswd($root);
    $content = readHtaccess($root);
    $content = removeManagedBlock($content, DEVSET_HTTP_AUTH_START, DEVSET_HTTP_AUTH_END);
    $content = removeLegacyHttpAuthBlock($content);
    writeHtaccess($root, httpAuthBlock($root) . "\n" . ltrim($content));

    return 'Сайт закрыт http-auth. Обновлен .haccess, файл .htpasswd добавлен в ' . htpasswdPath($root) . '.';
}

function disableHttpAuth(string $root): string
{
    $content = readHtaccess($root);
    $content = removeManagedBlock($content, DEVSET_HTTP_AUTH_START, DEVSET_HTTP_AUTH_END);
    $content = removeLegacyHttpAuthBlock($content);
    writeHtaccess($root, ltrim($content));

    return 'Блок http-auth удален из .htaccess. Файл ' . htpasswdPath($root) . ' не удалялся.';
}

function imageProxyBlock(string $source): string
{
    return DEVSET_IMAGE_PROXY_START . "\n"
        . "\t# Подгрузка изображений с боевого сайта\n"
        . "\tRewriteCond %{REQUEST_FILENAME} !-f\n"
        . "\tRewriteCond %{REQUEST_URI} \\.(gif|jpe?g|png|svg|webp)$\n"
        . "\tRewriteRule ^(.*)$ " . $source . "/\$1 [R,NC,L]\n"
        . "\t# Подгрузка изображений с боевого сайта\n"
        . DEVSET_IMAGE_PROXY_END . "\n";
}

function imageProxyDomain(string $root): string
{
    $content = readHtaccess($root);
    if (preg_match('~' . preg_quote(DEVSET_IMAGE_PROXY_START, '~') . '.*?RewriteRule\s+\^\(\.\*\)\$\s+(https?://[^/\s]+)/\$1\s+\[R,NC,L\].*?' . preg_quote(DEVSET_IMAGE_PROXY_END, '~') . '~s', $content, $matches)) {
        return $matches[1];
    }
    if (preg_match(legacyImageProxyPattern(), $content, $matches) && legacyImageProxyBlockLooksValid($matches[0])) {
        return $matches[1];
    }

    return '';
}

function legacyImageProxyPattern(): string
{
    return '~^[ \t]*(?:#.*\r?\n)?'
        . '(?:[ \t]*(?:RewriteCond\s+[^\r\n]+|#.*)\r?\n){1,10}'
        . '[ \t]*RewriteRule\s+\^\(\.\*\)\$\s+(https?://[^/\s]+)/\$1\s+\[R,NC,L\][^\r\n]*(?:\r?\n)?'
        . '(?:[ \t]*#.*(?:\r?\n)?)?~mi';
}

function removeLegacyImageProxyBlock(string $content): string
{
    return preg_replace_callback(legacyImageProxyPattern(), static function (array $matches): string {
        return legacyImageProxyBlockLooksValid($matches[0]) ? '' : $matches[0];
    }, $content) ?? $content;
}

function legacyImageProxyBlockLooksValid(string $block): bool
{
    return stripos($block, 'REQUEST_URI') !== false
        && preg_match('~gif|jpe\?g|jpe?g|png|svg|webp~i', $block) === 1;
}

function enableImageProxy(string $root, string $domain): string
{
    $source = normalizeProxySource($domain);
    if ($source === '') {
        throw new RuntimeException('Укажите домен, откуда стягивать картинки.');
    }

    $content = readHtaccess($root);
    $content = removeManagedBlock($content, DEVSET_IMAGE_PROXY_START, DEVSET_IMAGE_PROXY_END);
    $content = removeLegacyImageProxyBlock($content);
    $content = normalizeRewriteEngineSpacing($content);
    $block = imageProxyBlock($source);

    if (preg_match('~^[ \t]*RewriteEngine[ \t]+On[ \t]*(?:\R|$)~mi', $content, $matches, PREG_OFFSET_CAPTURE)) {
        $offset = $matches[0][1] + strlen($matches[0][0]);
        $content = substr($content, 0, $offset) . $block . substr($content, $offset);
    } else {
        $content .= "\n<IfModule mod_rewrite.c>\n\tOptions +FollowSymLinks\n\tRewriteEngine On\n" . $block . "</IfModule>\n";
    }

    writeHtaccess($root, $content);

    return 'Проксирование картинок включено с домена ' . $source . '.';
}

function disableImageProxy(string $root): string
{
    $content = readHtaccess($root);
    $content = removeManagedBlock($content, DEVSET_IMAGE_PROXY_START, DEVSET_IMAGE_PROXY_END);
    $content = removeLegacyImageProxyBlock($content);
    $content = normalizeRewriteEngineSpacing($content);
    writeHtaccess($root, $content);

    return 'Блок проксирования картинок удален из .htaccess.';
}

function dbconnPath(string $root): string
{
    return $root . '/bitrix/php_interface/dbconn.php';
}

function settingsDbValues(array $config): array
{
    return [
        'DBHost' => (string)($config['host'] ?? ''),
        'DBLogin' => (string)($config['login'] ?? ''),
        'DBPassword' => (string)($config['password'] ?? ''),
        'DBName' => (string)($config['database'] ?? ''),
    ];
}

function readDbconnValues(string $root): array
{
    $file = dbconnPath($root);
    $values = [
        'DBHost' => '',
        'DBLogin' => '',
        'DBPassword' => '',
        'DBName' => '',
    ];

    if (!is_file($file)) {
        return $values;
    }

    $content = file_get_contents($file);
    if ($content === false) {
        throw new RuntimeException('Не удалось прочитать bitrix/php_interface/dbconn.php.');
    }

    foreach (array_keys($values) as $name) {
        if (preg_match(dbconnAssignmentPattern($name), $content, $matches)) {
            $values[$name] = stripcslashes($matches[3]);
        }
    }

    return $values;
}

function phpStringLiteral(string $value): string
{
    return '"' . addcslashes($value, "\\\"") . '"';
}

function replaceDbconnValue(string $content, string $name, string $value): string
{
    $replacement = '$' . $name . ' = ' . phpStringLiteral($value) . ';';
    $pattern = dbconnAssignmentPattern($name);

    if (preg_match($pattern, $content) !== 1) {
        throw new RuntimeException('В dbconn.php не найдено присваивание $' . $name . '.');
    }

    return preg_replace_callback($pattern, static function (array $matches) use ($replacement): string {
        return $matches[1] . $replacement;
    }, $content, 1) ?? $content;
}

function dbconnAssignmentPattern(string $name): string
{
    return '~^((?![ \t]*(?://|#))[ \t]*)\$' . preg_quote($name, '~') . '\s*=\s*([\'"])(.*?)\2\s*;~m';
}

function syncDbconnFromSettings(string $root, array $config): string
{
    $file = dbconnPath($root);
    if (!is_file($file)) {
        throw new RuntimeException('Не найден файл bitrix/php_interface/dbconn.php.');
    }

    $content = file_get_contents($file);
    if ($content === false) {
        throw new RuntimeException('Не удалось прочитать bitrix/php_interface/dbconn.php.');
    }

    foreach (settingsDbValues($config) as $name => $value) {
        $content = replaceDbconnValue($content, $name, $value);
    }

    if (file_put_contents($file, $content) === false) {
        throw new RuntimeException('Не удалось записать bitrix/php_interface/dbconn.php.');
    }

    return 'Звездочки в dbconn.php заменены данными из .settings.php.';
}

function randomHex(int $bytes = 8): string
{
    try {
        return bin2hex(random_bytes($bytes));
    } catch (Throwable $e) {
        if (function_exists('openssl_random_pseudo_bytes')) {
            $value = openssl_random_pseudo_bytes($bytes);
            if (is_string($value) && $value !== '') {
                return bin2hex($value);
            }
        }
    }

    return bin2hex(pack('N2', mt_rand(), mt_rand()));
}

function restorePath(string $root): string
{
    return $root . '/restore.php';
}

function restoreExists(string $root): bool
{
    return is_file(restorePath($root));
}

function uploadRestoreScript(string $root): void
{
    if (!is_writable($root)) {
        throw new RuntimeException('Нет прав на запись в корень сайта.');
    }

    $target = restorePath($root);
    $tmp = $root . '/restore.php.devset_' . randomHex(4) . '.tmp';
    $downloaded = false;
    $errors = [];

    if (function_exists('exec')) {
        $cmd = 'wget -q --timeout=30 --tries=2 -O '
            . escapeshellarg($tmp) . ' ' . escapeshellarg(DEVSET_RESTORE_URL) . ' 2>&1';
        $output = [];
        $code = 0;
        @exec($cmd, $output, $code);
        if ($code === 0 && is_file($tmp) && filesize($tmp) > 0) {
            $downloaded = true;
        } else {
            $errors[] = trim(implode("\n", $output));
            @unlink($tmp);
        }
    }

    if (!$downloaded) {
        $context = stream_context_create([
            'http' => [
                'timeout' => 30,
                'ignore_errors' => true,
            ],
        ]);
        $content = @file_get_contents(DEVSET_RESTORE_URL, false, $context);
        if (is_string($content) && $content !== '' && file_put_contents($tmp, $content, LOCK_EX) !== false) {
            $downloaded = true;
        }
    }

    if (!$downloaded || !is_file($tmp) || filesize($tmp) <= 0) {
        @unlink($tmp);
        $details = array_filter($errors) ? ' ' . implode(' ', array_filter($errors)) : '';
        throw new RuntimeException('Не удалось скачать restore.php.' . $details);
    }

    $head = file_get_contents($tmp, false, null, 0, 256);
    if (!is_string($head) || strpos($head, '<?') === false) {
        @unlink($tmp);
        throw new RuntimeException('Скачанный restore.php не похож на PHP-файл.');
    }

    if (!rename($tmp, $target)) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось сохранить restore.php в корень сайта.');
    }
    @chmod($target, 0644);
}

function createAdminLoginFile(string $root): string
{
    $content = <<<'PHP'
<?php
require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/header.php");
global $USER;
$USER->Authorize(1);
@unlink(__FILE__);
LocalRedirect("/bitrix/admin/");
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/footer.php");
?>
PHP;

    for ($i = 0; $i < 10; $i++) {
        $fileName = 'dev_admin_' . randomHex(8) . '.php';
        $path = $root . '/' . $fileName;
        if (file_exists($path)) {
            continue;
        }
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException('Не удалось создать временный файл входа в админку.');
        }
        @chmod($path, 0644);

        return $fileName;
    }

    throw new RuntimeException('Не удалось подобрать имя временного файла входа в админку.');
}

function adminLoginFiles(string $root): array
{
    $files = [];
    foreach (glob($root . '/dev_admin_*.php') ?: [] as $path) {
        $name = basename($path);
        if (preg_match('~^dev_admin_[a-f0-9]{16}\.php$~', $name)) {
            $files[] = $name;
        }
    }
    sort($files, SORT_STRING);

    return $files;
}

function deleteAdminLoginFiles(string $root): string
{
    $files = adminLoginFiles($root);
    $deleted = 0;
    foreach ($files as $file) {
        $path = $root . '/' . $file;
        if (is_file($path) && unlink($path)) {
            $deleted++;
        }
    }

    return $deleted > 0
        ? 'Удалено временных файлов входа в админку: ' . $deleted . '.'
        : 'Временных файлов входа в админку не найдено.';
}

function deleteSelfScript(): string
{
    $file = __FILE__;
    if (!is_file($file)) {
        throw new RuntimeException('Файл devset.php уже не найден.');
    }
    if (!is_writable(dirname($file))) {
        throw new RuntimeException('Нет прав на удаление файла из каталога ' . dirname($file) . '.');
    }
    if (!unlink($file)) {
        throw new RuntimeException('Не удалось удалить ' . basename($file) . '.');
    }

    return basename($file) . ' удален. Повторное открытие этого адреса уже не должно работать.';
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        checkCsrf();
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'upload_restore') {
            $activeSection = 'restore';
            uploadRestoreScript($root);
            redirectAfterPost(['section' => 'restore'], 'restore');
        }
    }

    if (!is_file($root . '/bitrix/.settings.php')) {
        throw new RuntimeException('Файлы сайтов на битриксе не найдены.');
    }

    $dbConfig = loadDbConfig($root);
    $db = dbConnect($dbConfig);

    $hasOptionTable = tableExists($db, 'b_option');
    $hasSiteTable = tableExists($db, 'b_lang');
    if (!$hasOptionTable && !$hasSiteTable) {
        throw new RuntimeException('Файлы сайтов на битриксе не найдены.');
    }
    if (!$hasOptionTable || !$hasSiteTable) {
        $missingTable = !$hasOptionTable ? 'b_option' : 'b_lang';
        throw new RuntimeException('Не найдена необходимая таблица Bitrix: ' . $missingTable . '.');
    }

    bootstrapBitrix($root);

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if ($action === 'save_main') {
            $activeSection = 'main';
            $keepMainDomain = (string)($_POST['main_domain_mode'] ?? 'change') === 'keep';
            if (!$keepMainDomain) {
                $domain = normalizeHost((string)($_POST['main_domain'] ?? ''));
                if ($domain === '') {
                    throw new RuntimeException('Укажите домен для главного модуля или нажмите "Не менять домен".');
                }
                setOption($db, 'server_name', $domain);
                if (getOption($db, 'server_name') !== $domain) {
                    throw new RuntimeException('Не удалось сохранить URL сайта в главном модуле.');
                }
            }
            $devValue = isset($_POST['update_devsrv']) ? 'Y' : 'N';
            setOption($db, 'update_devsrv', $devValue);
            if (getOption($db, 'update_devsrv', 'N') !== $devValue) {
                throw new RuntimeException('Не удалось сохранить галку "Установка для разработки".');
            }
            redirectWithMessage('main', $keepMainDomain
                ? 'Настройки главного модуля сохранены. URL сайта не менялся.'
                : 'Настройки главного модуля сохранены.');
        } elseif ($action === 'enable_dev') {
            $activeSection = 'main';
            setOption($db, 'update_devsrv', 'Y');
            redirectWithMessage('main', 'Галка "Установка для разработки" включена.');
        } elseif ($action === 'save_site') {
            $activeSection = 'sites';
            $lid = trim((string)($_POST['lid'] ?? ''));
            $openSiteId = $lid;
            $serverName = normalizeHost((string)($_POST['server_name'] ?? ''));
            $domains = normalizeDomainsText((string)($_POST['domains'] ?? ''));
            if ($lid === '') {
                throw new RuntimeException('Не передан ID сайта.');
            }
            if ($serverName === '') {
                throw new RuntimeException('Укажите URL сервера.');
            }
            updateSite($db, $lid, $serverName, $domains);
            $savedSiteOverride = [
                'LID' => $lid,
                'SERVER_NAME' => $serverName,
                'DOMAINS' => $domains,
            ];
            redirectWithMessage('sites', 'Настройки сайта ' . $lid . ' сохранены.', ['open_site' => $lid]);
        } elseif ($action === 'close_robots') {
            $activeSection = 'robots';
            redirectWithMessage('robots', closeRobots($root));
        } elseif ($action === 'restore_robots') {
            $activeSection = 'robots';
            redirectWithMessage('robots', restoreRobots($root));
        } elseif ($action === 'enable_httpauth') {
            $activeSection = 'httpauth';
            redirectWithMessage('httpauth', enableHttpAuth($root));
        } elseif ($action === 'disable_httpauth') {
            $activeSection = 'httpauth';
            redirectWithMessage('httpauth', disableHttpAuth($root));
        } elseif ($action === 'enable_image_proxy') {
            $activeSection = 'proxy';
            redirectWithMessage('proxy', enableImageProxy($root, (string)($_POST['proxy_domain'] ?? '')));
        } elseif ($action === 'disable_image_proxy') {
            $activeSection = 'proxy';
            redirectWithMessage('proxy', disableImageProxy($root));
        } elseif ($action === 'sync_dbconn') {
            $activeSection = 'dbconn';
            redirectWithMessage('dbconn', syncDbconnFromSettings($root, $dbConfig));
        } elseif ($action === 'create_admin_login_file') {
            $activeSection = 'adminlogin';
            $adminLoginFile = createAdminLoginFile($root);
            redirectAfterPost(['section' => 'adminlogin', 'admin_file' => $adminLoginFile], 'adminlogin');
        } elseif ($action === 'delete_admin_login_files') {
            $activeSection = 'adminlogin';
            redirectWithMessage('adminlogin', deleteAdminLoginFiles($root));
        } elseif ($action === 'delete_self') {
            $activeSection = 'selfdelete';
            deleteSelfScript();
            $dir = dirname(currentPath());
            $dir = $dir === '.' || $dir === DIRECTORY_SEPARATOR ? '/' : rtrim($dir, '/') . '/';
            header('Location: ' . $dir . '?devset_deleted=1', true, 303);
            exit;
        } else {
            throw new RuntimeException('Неизвестное действие.');
        }
    }

    $mainDomain = getOption($db, 'server_name');
    $isDev = getOption($db, 'update_devsrv', 'N') === 'Y';
    $sites = getSites($db);
    if (is_array($savedSiteOverride)) {
        foreach ($sites as &$site) {
            if ((string)($site['LID'] ?? '') === (string)$savedSiteOverride['LID']) {
                $site['SERVER_NAME'] = $savedSiteOverride['SERVER_NAME'];
                $site['DOMAINS'] = $savedSiteOverride['DOMAINS'];
                break;
            }
        }
        unset($site);
    }
    $robots = robotsInfo($root, $host);
    $httpAuthEnabled = isHttpAuthEnabled($root);
    $proxyDomain = imageProxyDomain($root);
    $settingsDbValues = settingsDbValues($dbConfig);
    $dbconnValues = readDbconnValues($root);
    $adminLoginFiles = adminLoginFiles($root);
    $restoreExists = restoreExists($root);
} catch (Throwable $e) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $params = [];
        if ($openSiteId !== '') {
            $params['open_site'] = $openSiteId;
        }
        redirectWithError($activeSection, $e->getMessage(), $params);
    }
    if (!isset($sectionErrors[$activeSection])) {
        $activeSection = 'global';
    }
    if ($e->getMessage() === 'Файлы сайтов на битриксе не найдены.') {
        $bitrixFilesNotice = $e->getMessage();
    } else {
        $sectionErrors[$activeSection][] = $e->getMessage();
    }
    $mainDomain = $mainDomain ?? '';
    $isDev = $isDev ?? false;
    $sites = $sites ?? [];
    $robots = $robots ?? ['exists' => false, 'closed' => false, 'source' => 'file', 'http_ok' => false, 'http_url' => '', 'http_status' => 0, 'size' => 0];
    $httpAuthEnabled = $httpAuthEnabled ?? false;
    $proxyDomain = $proxyDomain ?? '';
    $settingsDbValues = $settingsDbValues ?? ['DBHost' => '', 'DBLogin' => '', 'DBPassword' => '', 'DBName' => ''];
    $dbconnValues = $dbconnValues ?? ['DBHost' => '', 'DBLogin' => '', 'DBPassword' => '', 'DBName' => ''];
    $adminLoginFile = $adminLoginFile ?? '';
    $adminLoginFiles = $adminLoginFiles ?? [];
    $restoreExists = $restoreExists ?? false;
}

if (isset($_GET['open_site'])) {
    $openSiteId = trim((string)$_GET['open_site']);
}

if (isset($_GET['admin_file'])) {
    $file = trim((string)$_GET['admin_file']);
    if (preg_match('~^dev_admin_[a-f0-9]{16}\.php$~', $file)) {
        $adminLoginFile = $file;
        if (!in_array($file, $adminLoginFiles, true)) {
            $adminLoginFiles[] = $file;
            sort($adminLoginFiles, SORT_STRING);
        }
    }
}

$noticeSection = (string)($_GET['section'] ?? 'global');
if (!isset($sectionMessages[$noticeSection])) {
    $noticeSection = 'global';
}
if (isset($_GET['notice'])) {
    $notice = base64UrlDecode((string)$_GET['notice']);
    if ($notice !== '') {
        $sectionMessages[$noticeSection][] = $notice;
    }
}
if (isset($_GET['error'])) {
    $error = base64UrlDecode((string)$_GET['error']);
    if ($error !== '') {
        $sectionErrors[$noticeSection][] = $error;
    }
}

$token = csrfToken();
$adminLoginUrl = $adminLoginFile !== '' ? currentOrigin($host) . '/' . rawurlencode($adminLoginFile) : '';
$restoreUrl = currentOrigin($host) . '/restore.php';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>DevSet Bitrix</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #101418;
            --panel: #171d24;
            --field: #0f141a;
            --text: #e6edf3;
            --muted: #98a4b3;
            --line: #2b3542;
            --accent: #4f8cff;
            --accent-dark: #6da0ff;
            --danger: #ef4444;
            --ok: #22c55e;
            --warn: #f59e0b;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font: 15px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
        }
        main {
            width: min(1120px, calc(100% - 32px));
            margin: 28px auto 48px;
        }
        h1 {
            margin: 0 0 4px;
            font-size: 28px;
            line-height: 1.15;
            letter-spacing: 0;
        }
        h2 {
            margin: 0 0 18px;
            font-size: 20px;
            line-height: 1.2;
            letter-spacing: 0;
        }
        h3 {
            margin: 0;
            font-size: 16px;
            line-height: 1.25;
            letter-spacing: 0;
        }
        .lead {
            margin: 0 0 22px;
            color: var(--muted);
        }
        .lead a {
            color: var(--text);
            text-decoration: none;
            font-weight: 700;
        }
        .lead a:hover {
            color: var(--accent-dark);
            text-decoration: underline;
        }
        .page-head {
            text-align: center;
        }
        .panel {
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 8px;
            padding: 20px;
            margin-top: 16px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, .22);
        }
        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .row {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        .between {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            align-items: center;
        }
        label {
            display: block;
            margin: 0 0 6px;
            color: var(--muted);
            font-size: 13px;
            font-weight: 600;
        }
        input[type="text"], textarea {
            width: 100%;
            border: 1px solid var(--line);
            border-radius: 6px;
            padding: 10px 11px;
            font: inherit;
            background: var(--field);
            color: var(--text);
        }
        textarea {
            min-height: 78px;
            resize: vertical;
        }
        input[type="checkbox"] {
            width: 18px;
            height: 18px;
            margin: 0;
        }
        button, .button {
            appearance: none;
            border: 1px solid var(--accent);
            border-radius: 6px;
            background: transparent;
            color: var(--accent);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 9px 14px;
            text-decoration: none;
            font: 600 14px/1.2 -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
        }
        button:hover, .button:hover { background: #162235; border-color: var(--accent-dark); color: var(--accent-dark); }
        .button.secondary, button.secondary {
            background: transparent;
            color: var(--accent);
        }
        .button.secondary:hover, button.secondary:hover {
            background: #162235;
            border-color: var(--accent);
        }
        button.danger {
            background: transparent;
            border-color: var(--danger);
            color: var(--danger);
        }
        button.danger:hover, .button.danger:hover {
            background: rgba(239, 68, 68, .12);
            border-color: var(--danger);
            color: #ff6b6b;
        }
        button.success, .button.success {
            background: transparent;
            border-color: var(--ok);
            color: var(--ok);
        }
        button.success:hover, .button.success:hover {
            background: rgba(34, 197, 94, .12);
            border-color: var(--ok);
            color: #4ade80;
        }
        button.restore-button {
            border-color: var(--accent);
            color: var(--accent);
            background: transparent;
        }
        button.restore-button:hover {
            background: #162235;
            border-color: var(--accent-dark);
            color: var(--accent-dark);
        }
        button.self-delete {
            width: 100%;
            min-height: 58px;
            border-color: var(--danger);
            color: #ff6b6b;
            text-align: center;
            white-space: normal;
            flex-direction: column;
            gap: 4px;
        }
        button.self-delete:hover {
            background: rgba(239, 68, 68, .14);
            border-color: #ff6b6b;
            color: #ff8585;
        }
        .self-delete-title {
            display: block;
            font-size: 16px;
            line-height: 1.25;
            font-weight: 700;
        }
        .self-delete-phrase {
            display: block;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.35;
            font-weight: 500;
        }
        .status {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            border-radius: 999px;
            padding: 5px 10px;
            font-size: 13px;
            font-weight: 700;
            background: #202936;
            color: var(--text);
        }
        .status.ok { background: rgba(34, 197, 94, .13); color: var(--ok); }
        .status.warn { background: rgba(245, 158, 11, .14); color: var(--warn); }
        .notice {
            border-radius: 8px;
            padding: 11px 13px;
            margin: 10px 0;
            border: 1px solid;
        }
        .notice.ok {
            color: var(--ok);
            background: rgba(34, 197, 94, .12);
            border-color: rgba(34, 197, 94, .32);
        }
        .notice.error {
            color: var(--danger);
            background: rgba(239, 68, 68, .12);
            border-color: rgba(239, 68, 68, .35);
        }
        .notice.info {
            color: #cbd5e1;
            background: rgba(79, 140, 255, .10);
            border-color: rgba(79, 140, 255, .28);
        }
        .soft-note {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.45;
            margin: 10px 0 14px;
        }
        .notice a {
            color: inherit;
            font-weight: 700;
        }
        .value {
            padding: 10px 11px;
            min-height: 40px;
            border: 1px solid var(--line);
            border-radius: 6px;
            background: var(--field);
            overflow-wrap: anywhere;
        }
        input:disabled, textarea:disabled {
            opacity: .48;
            cursor: not-allowed;
            background: #151a21;
        }
        .muted { color: var(--muted); }
        .site {
            border-top: 1px solid var(--line);
            padding-top: 16px;
            margin-top: 16px;
        }
        .site:first-of-type {
            border-top: 0;
            padding-top: 0;
            margin-top: 0;
        }
        details summary {
            cursor: pointer;
            list-style: none;
        }
        details summary::-webkit-details-marker { display: none; }
        .summary-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }
        .site-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .site-arrow {
            width: 22px;
            height: 22px;
            border: 1px solid var(--line);
            border-radius: 6px;
            color: var(--accent);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            transition: transform .16s ease, background .16s ease;
        }
        .site-arrow::before {
            content: "";
            width: 7px;
            height: 7px;
            border-right: 2px solid currentColor;
            border-bottom: 2px solid currentColor;
            transform: rotate(-45deg);
            margin-left: -2px;
        }
        details[open] .site-arrow::before {
            transform: rotate(45deg);
            margin-left: 0;
            margin-top: -3px;
        }
        .pill {
            display: inline-flex;
            border-radius: 999px;
            padding: 3px 8px;
            background: #202936;
            color: #cbd5e1;
            font-size: 12px;
            font-weight: 700;
        }
        form { margin: 0; }
        .actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
            margin-top: 14px;
        }
        @media (max-width: 720px) {
            main { width: min(100% - 20px, 1120px); margin-top: 16px; }
            .grid { grid-template-columns: 1fr; }
            .between, .summary-title { align-items: flex-start; flex-direction: column; }
            .site-title { align-items: flex-start; }
            button, .button { width: 100%; }
        }
    </style>
</head>
<body>
<main>
    <header class="page-head">
        <h1>DevSet Bitrix</h1>
        <p class="lead">Текущий домен из браузера: <a href="<?= h(currentOrigin($host)) ?>" target="_blank" rel="noopener"><?= h($host) ?></a></p>
    </header>

    <?php foreach ($sectionMessages['global'] as $message): ?>
        <div class="notice ok"><?= h($message) ?></div>
    <?php endforeach; ?>
    <?php foreach ($sectionErrors['global'] as $error): ?>
        <div class="notice error"><?= h($error) ?></div>
    <?php endforeach; ?>
    <?php if ($bitrixFilesNotice !== ''): ?>
        <div class="notice info"><?= h($bitrixFilesNotice) ?></div>
    <?php endif; ?>

    <section class="panel" id="restore">
        <div class="between">
            <h2>restore.php</h2>
        </div>
        <?php foreach ($sectionMessages['restore'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['restore'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <?php if ($restoreExists): ?>
            <div class="notice ok">
                Рестор загружен:
                <a href="<?= h($restoreUrl) ?>" target="_blank" rel="noopener"><?= h($restoreUrl) ?></a>
            </div>
        <?php endif; ?>
        <form method="post" class="actions">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="upload_restore">
            <button class="restore-button" type="submit">Залить restore.php</button>
        </form>
    </section>

    <section class="panel">
        <div class="between">
            <h2>Главный модуль</h2>
            <span class="status <?= $isDev ? 'ok' : 'warn' ?>">
                Установка для разработки: <?= $isDev ? 'включена' : 'выключена' ?>
            </span>
        </div>
        <?php foreach ($sectionMessages['main'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['main'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <p class="soft-note">
            Если ваша площадка в ext_www и у вас ядро bitrix симлинком на площадку www, то домен меняете только в "Сайты", тут домен должен остаться как у площадки в www.
        </p>
        <form method="post" id="main_settings_form">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="save_main">
            <input type="hidden" name="main_domain_mode" id="main_domain_mode" value="change">
            <div class="grid">
                <div>
                    <label>Сейчас в URL сайта</label>
                    <div class="value"><?= h($mainDomain ?: 'не задано') ?></div>
                </div>
                <div>
                    <label for="main_domain">Сменить на</label>
                    <input id="main_domain" type="text" name="main_domain" value="<?= h($host) ?>" autocomplete="off">
                </div>
            </div>
            <div class="actions">
                <label class="row" style="margin:0;color:var(--text);font-size:15px;font-weight:600;">
                    <input type="checkbox" name="update_devsrv" value="Y" <?= $isDev ? 'checked' : '' ?>>
                    Установка для разработки
                </label>
                <button class="secondary" type="button" id="main_keep_domain_btn">Не менять домен</button>
                <button type="submit">Сохранить главный модуль</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <h2>Сайты</h2>
        <?php foreach ($sectionMessages['sites'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['sites'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <?php if (!$sites): ?>
            <p class="muted">Сайты не найдены.</p>
        <?php endif; ?>
        <?php foreach ($sites as $site): ?>
            <?php
            $domains = $site['DOMAINS'] ?? [];
            $domainText = implode("\n", $domains);
            $isOpen = count($sites) === 1 || $openSiteId === (string)$site['LID'];
            ?>
            <details class="site" <?= $isOpen ? 'open' : '' ?>>
                <summary>
                    <div class="summary-title">
                        <div class="site-title">
                            <span class="site-arrow" aria-hidden="true"></span>
                            <h3>
                                <?= h($site['LID']) ?> · <?= h($site['NAME'] ?: $site['SITE_NAME'] ?: 'Без названия') ?>
                            </h3>
                        </div>
                        <span class="pill"><?= h($site['ACTIVE'] === 'Y' ? 'активен' : 'выключен') ?><?= $site['DEF'] === 'Y' ? ', по умолчанию' : '' ?></span>
                    </div>
                </summary>
                <form method="post" style="margin-top:16px;">
                    <input type="hidden" name="csrf" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="save_site">
                    <input type="hidden" name="lid" value="<?= h($site['LID']) ?>">
                    <div class="grid">
                        <div>
                            <label>Сейчас в Доменное имя</label>
                            <div class="value"><?= $domainText !== '' ? nl2br(h($domainText)) : '<span class="muted">не задано</span>' ?></div>
                        </div>
                        <div>
                            <label for="domains_<?= h($site['LID']) ?>">Сменить доменное имя</label>
                            <textarea id="domains_<?= h($site['LID']) ?>" name="domains"><?= h($host) ?></textarea>
                        </div>
                        <div>
                            <label>Сейчас в URL сервера</label>
                            <div class="value"><?= h((string)($site['SERVER_NAME'] ?? '') ?: 'не задано') ?></div>
                        </div>
                        <div>
                            <label for="server_<?= h($site['LID']) ?>">Сменить URL сервера</label>
                            <input id="server_<?= h($site['LID']) ?>" type="text" name="server_name" value="<?= h($host) ?>" autocomplete="off">
                        </div>
                    </div>
                    <div class="actions">
                        <button type="submit">Сохранить сайт <?= h($site['LID']) ?></button>
                    </div>
                </form>
            </details>
        <?php endforeach; ?>
    </section>

    <section class="panel">
        <div class="between">
            <h2>robots.txt</h2>
            <span class="status <?= $robots['closed'] ? 'ok' : 'warn' ?>">
                <?= $robots['closed'] ? 'закрыт от индексации' : ($robots['exists'] ? 'есть продовый robots.txt' : 'robots.txt отсутствует') ?>
            </span>
        </div>
        <?php foreach ($sectionMessages['robots'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['robots'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <p class="muted">
            Проверка статуса: <?= $robots['source'] === 'http' ? 'по HTTP ' . h($robots['http_url']) : 'по файлу robots.txt' ?>.
            Размер текущего файла: <?= h((string)$robots['size']) ?> байт
        </p>
        <div class="actions">
            <a class="button secondary" href="/robots.txt" target="_blank" rel="noopener">Просмотреть robots.txt</a>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="close_robots">
                <button class="danger" type="submit">Закрыть robots.txt от индексации</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="restore_robots">
                <button class="success" type="submit">Открыть robots.txt для индексации</button>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="between">
            <h2>http-auth</h2>
            <span class="status <?= $httpAuthEnabled ? 'ok' : 'warn' ?>">
                <?= $httpAuthEnabled ? 'авторизация включена' : 'авторизация выключена' ?>
            </span>
        </div>
        <?php foreach ($sectionMessages['httpauth'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['httpauth'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <div class="actions">
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="enable_httpauth">
                <button class="danger" type="submit">Закрыть сайт авторизацией</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="disable_httpauth">
                <button class="success" type="submit">Снять авторизацию</button>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="between">
            <h2>Проксирование картинок</h2>
            <span class="status <?= $proxyDomain !== '' ? 'ok' : 'warn' ?>">
                <?= $proxyDomain !== '' ? 'включено на домен: ' . h($proxyDomain) : 'выключено' ?>
            </span>
        </div>
        <?php foreach ($sectionMessages['proxy'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['proxy'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <div class="notice info">
            Можно вводить кириллические домены, они автоматически преобразуются в punycode.
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="enable_image_proxy">
            <div>
                <label for="proxy_domain">Откуда стягивать картинки</label>
                <input id="proxy_domain" type="text" name="proxy_domain" value="" placeholder="https://abri-kos.ru" autocomplete="off">
            </div>
            <div class="actions">
                <button type="submit">Сохранить проксирование</button>
            </div>
        </form>
        <form method="post" class="actions">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="disable_image_proxy">
            <button class="danger" type="submit">Снять проксирование</button>
        </form>
    </section>

    <section class="panel">
        <div class="between">
            <h2>Замена звездочек в dbconn.php</h2>
            <span class="pill">bitrix/php_interface/dbconn.php</span>
        </div>
        <?php foreach ($sectionMessages['dbconn'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['dbconn'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <div class="grid" style="margin-top:16px;">
            <div>
                <h3 style="margin-bottom:10px;">Данные БД из .settings.php</h3>
                <?php foreach ($settingsDbValues as $name => $value): ?>
                    <label><?= h($name) ?></label>
                    <div class="value" style="margin-bottom:10px;"><?= h($value !== '' ? $value : 'не задано') ?></div>
                <?php endforeach; ?>
            </div>
            <div>
                <h3 style="margin-bottom:10px;">Данные БД из dbconn.php</h3>
                <?php foreach ($dbconnValues as $name => $value): ?>
                    <label><?= h($name) ?></label>
                    <div class="value" style="margin-bottom:10px;"><?= h($value !== '' ? $value : 'не задано') ?></div>
                <?php endforeach; ?>
            </div>
        </div>
        <form method="post" class="actions">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="sync_dbconn">
            <button type="submit">Заменить звездочки данными из .settings.php</button>
        </form>
    </section>

    <section class="panel">
        <div class="between">
            <h2>Заход в админку по временному файлу</h2>
            <div class="row">
                <span class="pill">пользователь ID 1</span>
                <span class="status <?= count($adminLoginFiles) > 0 ? 'warn' : 'ok' ?>">
                    <?= count($adminLoginFiles) > 0
                        ? 'есть временные файлы: ' . h((string)count($adminLoginFiles))
                        : 'временных файлов нет' ?>
                </span>
            </div>
        </div>
        <?php foreach ($sectionMessages['adminlogin'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['adminlogin'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <?php if ($adminLoginUrl !== ''): ?>
            <div class="notice ok">
                Файл создан:
                <a href="<?= h($adminLoginUrl) ?>" target="_blank" rel="noopener"><?= h($adminLoginUrl) ?></a>.
                После перехода по ссылке файл будет удален.
            </div>
        <?php endif; ?>
        <?php if ($adminLoginFiles): ?>
            <p class="soft-note">
                Найдены временные файлы: <?= h(implode(', ', $adminLoginFiles)) ?>
            </p>
        <?php endif; ?>
        <form method="post" class="actions">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="create_admin_login_file">
            <button type="submit">Создать одноразовый файл</button>
        </form>
        <?php if ($adminLoginFiles): ?>
            <form method="post" class="actions">
                <input type="hidden" name="csrf" value="<?= h($token) ?>">
                <input type="hidden" name="action" value="delete_admin_login_files">
                <button class="danger" type="submit">Удалить временные файлы</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="panel">
        <?php foreach ($sectionMessages['selfdelete'] as $message): ?>
            <div class="notice ok"><?= h($message) ?></div>
        <?php endforeach; ?>
        <?php foreach ($sectionErrors['selfdelete'] as $error): ?>
            <div class="notice error"><?= h($error) ?></div>
        <?php endforeach; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($token) ?>">
            <input type="hidden" name="action" value="delete_self">
            <button class="self-delete" type="submit">
                <span class="self-delete-title">Удалить скрипт devset</span>
                <span class="self-delete-phrase"><?= h($deletePhrase) ?></span>
            </button>
        </form>
    </section>
</main>
<script>
    (function () {
        if (window.history && window.history.replaceState && /[?&](section|notice|error|admin_file|open_site|devset_deleted)=/.test(window.location.search)) {
            window.history.replaceState(null, document.title, window.location.pathname + window.location.hash);
        }

        var key = 'devset_scroll_y';
        var mainDomainInput = document.getElementById('main_domain');
        var mainDomainMode = document.getElementById('main_domain_mode');
        var mainKeepDomainButton = document.getElementById('main_keep_domain_btn');
        if (mainDomainInput && mainDomainMode && mainKeepDomainButton) {
            mainKeepDomainButton.addEventListener('click', function () {
                var keep = mainDomainMode.value !== 'keep';
                mainDomainMode.value = keep ? 'keep' : 'change';
                mainDomainInput.disabled = keep;
                mainKeepDomainButton.textContent = keep ? 'Менять домен' : 'Не менять домен';
            });
        }
        document.addEventListener('submit', function () {
            try {
                sessionStorage.setItem(key, String(window.scrollY || window.pageYOffset || 0));
            } catch (e) {}
        }, true);
        window.addEventListener('load', function () {
            try {
                var value = sessionStorage.getItem(key);
                if (value !== null) {
                    sessionStorage.removeItem(key);
                    window.scrollTo(0, parseInt(value, 10) || 0);
                }
            } catch (e) {}
        });
    })();
</script>
</body>
</html>
