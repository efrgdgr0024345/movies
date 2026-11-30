<?php
declare(strict_types=1);

const MOVIES_REPOSITORY = 'efrgdgr0024345/movies';
const MOVIES_BRANCH = 'main';
const MOVIES_CHECK = 'cpanel-website';
const MOVIES_PUBLIC_URL = 'https://easyai.com.au/movies/';
const MOVIES_REQUIRED_PAGES = ['index.html', 'events/index.html', 'missions/index.html', 'tickets/index.html'];
const MOVIES_PAGES = [...MOVIES_REQUIRED_PAGES, 'portal/index.html', 'plan/index.html'];
const MOVIES_MAX_RELEASE = 16 * 1024 * 1024;

final class MoviesInstallerError extends RuntimeException
{
}

function moviesSha(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[a-f0-9]{40}\z/', $value)) {
        throw new MoviesInstallerError('GitHub did not return a valid commit.');
    }

    return $value;
}

function moviesRequest(string $url, int $limit): string
{
    $body = '';
    $connection = curl_init($url);
    if ($connection === false) {
        throw new MoviesInstallerError('The server could not connect to GitHub.');
    }

    curl_setopt_array($connection, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Outdoor-Cultural-Movies-cPanel',
        CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
            if (strlen($body) + strlen($chunk) > $limit) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($connection);
    $status = (int) curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
    if ($ok !== true || $status !== 200) {
        $statusText = $status > 0 ? " (HTTP $status)" : '';
        throw new MoviesInstallerError('The server could not read the release from GitHub' . $statusText . '. Try again shortly.');
    }

    return $body;
}

function moviesCheckGitHub(callable $request): string
{
    $api = 'https://api.github.com/repos/' . MOVIES_REPOSITORY;
    $revision = json_decode($request("$api/git/ref/heads/" . MOVIES_BRANCH, 131072), true, 32, JSON_THROW_ON_ERROR);
    $sha = moviesSha($revision['object']['sha'] ?? null);
    $query = "$api/commits/$sha/check-runs?check_name=" . MOVIES_CHECK;
    $checks = json_decode($request($query, 1048576), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($checks['check_runs'] ?? null)) {
        throw new MoviesInstallerError('GitHub did not return the website check results.');
    }

    foreach ($checks['check_runs'] as $check) {
        if (($check['name'] ?? '') === MOVIES_CHECK
            && ($check['head_sha'] ?? '') === $sha
            && ($check['app']['slug'] ?? '') === 'github-actions'
            && ($check['status'] ?? '') === 'completed'
            && ($check['conclusion'] ?? '') === 'success') {
            return $sha;
        }
    }

    throw new MoviesInstallerError('The latest GitHub commit is waiting for a passing website check.');
}

function moviesArchiveFile(ZipArchive $zip, string $path, int $limit): string
{
    $metadata = $zip->statName($path);
    if ($metadata === false || $metadata['size'] > $limit) {
        throw new MoviesInstallerError('The GitHub archive is missing expected files or exceeds the release size limit.');
    }
    $bytes = $zip->getFromName($path);
    if (!is_string($bytes) || strlen($bytes) !== $metadata['size']) {
        throw new MoviesInstallerError('The GitHub archive could not be read.');
    }

    return $bytes;
}

function moviesPayload(callable $request, string $sha, string $storage, string $loaderPath): array
{
    $sha = moviesSha($sha);
    $archive = $request('https://codeload.github.com/' . MOVIES_REPOSITORY . "/zip/$sha", MOVIES_MAX_RELEASE);
    $file = tempnam($storage, 'release-');
    if ($file === false) {
        throw new MoviesInstallerError('The private release staging file could not be created.');
    }

    $zip = new ZipArchive();
    $open = false;
    try {
        if (file_put_contents($file, $archive) !== strlen($archive) || $zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new MoviesInstallerError('The GitHub release is not a readable ZIP archive.');
        }
        $open = true;
        unset($archive);

        $root = "movies-$sha/";
        $manifest = json_decode(
            moviesArchiveFile($zip, $root . 'release-manifest.json', 65536),
            true,
            16,
            JSON_THROW_ON_ERROR
        );
        $files = $manifest['files'] ?? [];
        if (($manifest['schema'] ?? null) !== 1
            || !is_array($files)
            || count($files) > 128
            || array_diff(MOVIES_REQUIRED_PAGES, array_keys($files))) {
            throw new MoviesInstallerError('The verified commit has an incomplete release manifest.');
        }

        if (array_key_exists('loader_sha256', $manifest)) {
            $digest = $manifest['loader_sha256'];
            if (!is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
                throw new MoviesInstallerError('The release has an invalid installer checksum.');
            }
            if (is_link($loaderPath) || !is_file($loaderPath)) {
                throw new MoviesInstallerError('The existing installer cannot be updated safely.');
            }
            if (hash_file('sha256', $loaderPath) !== $digest) {
                $updated = moviesArchiveFile($zip, $root . 'loader.php', 1048576);
                if (!str_starts_with($updated, "<?php\n") || !hash_equals($digest, hash('sha256', $updated))) {
                    throw new MoviesInstallerError('The installer update failed its integrity check.');
                }
                // The new installer validates the site layout on the next request.
                return ['loader' => $updated];
            }
        }

        $remaining = MOVIES_MAX_RELEASE;
        $payload = ['assets' => [], 'pages' => []];
        foreach ($files as $path => $digest) {
            $asset = is_string($path) && preg_match('/\Aassets\/[a-z0-9][a-z0-9.-]*\.(?:css|js|png|webp|woff2|txt)\z/', $path);
            if ((!$asset && !in_array($path, MOVIES_PAGES, true))
                || !is_string($digest)
                || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
                throw new MoviesInstallerError('The release contains a file outside the website.');
            }
            $bytes = moviesArchiveFile($zip, $root . 'dist/' . $path, $remaining);
            if (!hash_equals($digest, hash('sha256', $bytes))) {
                throw new MoviesInstallerError('A release file failed its integrity check.');
            }
            $remaining -= strlen($bytes);
            if ($asset) {
                $payload['assets'][basename($path)] = $bytes;
            } else {
                $payload['pages'][$path] = str_replace('./assets/', "./assets/$sha/", $bytes);
            }
        }
        if ($payload['assets'] === []) {
            throw new MoviesInstallerError('The checked release is missing its website assets.');
        }

        return $payload;
    } finally {
        if ($open) {
            $zip->close();
        }
        unlink($file);
    }
}

function moviesDirectory(string $path, int $mode): void
{
    if (is_link($path)
        || (!is_dir($path) && !@mkdir($path, $mode) && !is_dir($path))) {
        throw new MoviesInstallerError('A required website or private directory could not be opened.');
    }
}

function moviesPrivateDirectory(string $root, string $target): string
{
    $candidates = [];
    $publicRoots = [$root];
    $contextRoot = $_SERVER['CONTEXT_DOCUMENT_ROOT'] ?? '';
    if ($contextRoot !== '' && ($contextRoot = realpath($contextRoot)) !== false) {
        $publicRoots[] = $contextRoot;
    }
    for ($ancestor = $root; $ancestor !== dirname($ancestor); $ancestor = dirname($ancestor)) {
        if (in_array(basename($ancestor), ['public_html', 'httpdocs', 'htdocs', 'www'], true)) {
            $publicRoots[] = $ancestor;
            $candidates[] = dirname($ancestor);
        }
    }
    $candidates = array_reverse($candidates);
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $account = posix_getpwuid(posix_geteuid());
        if (is_array($account)) {
            $candidates[] = $account['dir'];
        }
    }
    $candidates[] = dirname($root);

    foreach (array_unique($candidates) as $candidate) {
        $base = realpath($candidate);
        if ($base === false || $base === '/' || !str_starts_with($root, $base . '/') || !is_writable($base)) {
            continue;
        }
        foreach ($publicRoots as $publicRoot) {
            if ($base === $publicRoot || str_starts_with($base, $publicRoot . '/')) {
                continue 2;
            }
        }
        $path = $base . '/.outdoor-cultural-movies-' . substr(hash('sha256', $target), 0, 16);
        moviesDirectory($path, 0700);
        if ((fileperms($path) & 0777) !== 0700) {
            throw new MoviesInstallerError('The installer needs a private directory with permissions 0700.');
        }

        return $path;
    }

    throw new MoviesInstallerError('The installer needs a writable private location above the website document root.');
}

function moviesState(string $path): array
{
    if (is_link($path)) {
        throw new MoviesInstallerError('The installer state could not be read safely.');
    }
    if (!file_exists($path)) {
        return [];
    }
    $bytes = is_file($path) ? file_get_contents($path) : false;
    $state = is_string($bytes) ? json_decode($bytes, true, 20, JSON_THROW_ON_ERROR) : null;
    if (!is_array($state) || $state === []) {
        throw new MoviesInstallerError('The installer state needs to be recovered from your hosting backup.');
    }

    return $state;
}

function moviesAtomicWrite(string $path, string $bytes, int $mode, ?string $staging = null): void
{
    $staging ??= dirname($path);
    $temporary = tempnam($staging, '.movies-');
    if ($temporary === false) {
        throw new MoviesInstallerError('The server could not create a staging file.');
    }
    try {
        if (dirname($temporary) !== $staging
            || file_put_contents($temporary, $bytes) !== strlen($bytes)
            || !chmod($temporary, $mode)
            || !rename($temporary, $path)) {
            throw new MoviesInstallerError('The server could not activate a staged file.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function moviesUpdateLoader(string $path, string $storage, string $bytes): void
{
    $destination = stat(dirname($path));
    $private = stat($storage);
    $previous = file_get_contents($path);
    if ($destination === false || $private === false || $destination['dev'] !== $private['dev'] || !is_string($previous)) {
        throw new MoviesInstallerError('The installer cannot be replaced atomically. Upload the checked loader.php in cPanel.');
    }
    moviesAtomicWrite($storage . '/loader-previous.php', $previous, 0600);
    moviesAtomicWrite($path, $bytes, 0644, $storage);
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
}

function moviesSave(string $path, array $state): void
{
    moviesAtomicWrite($path, json_encode($state, JSON_THROW_ON_ERROR) . "\n", 0600);
}

function moviesWriteAssets(string $target, string $sha, array $assets): void
{
    $parent = $target . '/assets';
    $version = "$parent/$sha";
    moviesDirectory($parent, 0755);
    if (is_link($version)) {
        throw new MoviesInstallerError('The website asset directory points outside the release.');
    }
    if (is_dir($version)) {
        foreach ($assets as $name => $bytes) {
            $path = "$version/$name";
            if (is_link($path) || !is_file($path) || hash_file('sha256', $path) !== hash('sha256', $bytes)) {
                throw new MoviesInstallerError('Existing release assets differ from the checked commit.');
            }
        }
        return;
    }

    $staging = $parent . '/.movies-assets-' . bin2hex(random_bytes(8));
    moviesDirectory($staging, 0700);
    try {
        foreach ($assets as $name => $bytes) {
            moviesAtomicWrite("$staging/$name", $bytes, 0644);
        }
        if (!chmod($staging, 0755) || !rename($staging, $version)) {
            throw new MoviesInstallerError('The staged website assets could not be activated.');
        }
    } finally {
        if (is_dir($staging)) {
            foreach ($assets as $name => $bytes) {
                if (is_file("$staging/$name")) {
                    unlink("$staging/$name");
                }
            }
            rmdir($staging);
        }
    }
}

function moviesInstall(string $target, string $storage, string $sha, array $payload): void
{
    $stateFile = $storage . '/deployment.json';
    $state = moviesState($stateFile);
    $active = $state['active'] ?? null;
    $pending = $state['pending'] ?? null;
    if ($pending !== null && ($pending['sha'] ?? '') !== $sha) {
        throw new MoviesInstallerError('Finish the previously selected commit before installing another release.');
    }

    $previous = [];
    $hashes = [];
    // Publish the homepage after the linked pages. The assets have commit-specific URLs.
    foreach (array_intersect(array_reverse(MOVIES_PAGES), array_keys($payload['pages'])) as $path) {
        $destination = "$target/$path";
        moviesDirectory(dirname($destination), 0755);
        $previous[$path] = null;
        $hashes[$path] = hash('sha256', $payload['pages'][$path]);
        if (is_link($destination) || (file_exists($destination) && !is_file($destination))) {
            throw new MoviesInstallerError("The existing $path cannot be replaced safely.");
        }
        if (is_file($destination)) {
            $content = file_get_contents($destination);
            if (!is_string($content)) {
                throw new MoviesInstallerError("The existing $path could not be read.");
            }
            $known = [$active['pages'][$path] ?? null, $pending['pages'][$path] ?? null, $hashes[$path]];
            if (!in_array(hash('sha256', $content), $known, true)) {
                throw new MoviesInstallerError("The existing $path belongs to another installation. It was preserved.");
            }
            $previous[$path] = $content;
        }
    }

    moviesWriteAssets($target, $sha, $payload['assets']);
    $next = ['sha' => $sha, 'pages' => $hashes];
    moviesSave($stateFile, ['active' => $active, 'pending' => $next]);
    $written = [];
    try {
        foreach ($previous as $path => $original) {
            $page = $payload['pages'][$path];
            if ($page !== $original) {
                moviesAtomicWrite("$target/$path", $page, 0644);
                $written[] = $path;
            }
        }
        moviesSave($stateFile, ['active' => $next, 'pending' => null]);
    } catch (Throwable $failure) {
        foreach (array_reverse($written) as $path) {
            if ($previous[$path] === null) {
                if (!unlink("$target/$path")) {
                    throw new MoviesInstallerError('Installation was interrupted. Review the same release and retry.');
                }
            } else {
                moviesAtomicWrite("$target/$path", $previous[$path], 0644);
            }
        }
        moviesSave($stateFile, ['active' => $active, 'pending' => $pending]);
        throw $failure;
    }
}

function moviesPost(string $key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

function moviesRedirect(string $anchor = ''): never
{
    header('Location: loader.php' . $anchor, true, 303);
    exit;
}

function moviesEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function moviesSitePath(string $directory): array
{
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $target = realpath($directory);
    if ($root === false || $target !== $root . '/movies') {
        throw new MoviesInstallerError('Upload loader.php into the movies folder under the document root for easyai.com.au.');
    }
    $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    if (!$https && PHP_SAPI !== 'cli-server') {
        throw new MoviesInstallerError('Open the website over HTTPS.');
    }

    return [$root, $target, $https];
}

function moviesStartSession(string $storage, string $name, bool $https, string $sameSite = 'Strict'): void
{
    $guest = $sameSite === 'Lax';
    $sessions = $storage . ($guest ? '/guest-sessions' : '/sessions');
    moviesDirectory($sessions, 0700);
    if ((fileperms($sessions) & 0777) !== 0700) {
        throw new MoviesInstallerError('The site needs private session storage.');
    }
    session_save_path($sessions);
    session_name($name);
    session_set_cookie_params([
        'lifetime' => $guest ? 43200 : 0,
        'path' => '/movies/', 'secure' => $https, 'httponly' => true, 'samesite' => $sameSite,
    ]);
    $options = ['use_strict_mode' => 1];
    if ($guest) {
        $options['gc_maxlifetime'] = 43200;
    }
    if (!session_start($options)) {
        throw new MoviesInstallerError('The site could not start a private session.');
    }
}

function moviesStoryStore(string $storage, ?callable $change = null): array
{
    $lockPath = $storage . '/stories.lock';
    $lock = is_link($lockPath) ? false : fopen($lockPath, 'c');
    if ($lock === false) {
        throw new MoviesInstallerError('Stories are temporarily unavailable.');
    }

    try {
        if (!flock($lock, $change === null ? LOCK_SH : LOCK_EX)) {
            throw new MoviesInstallerError('Stories are temporarily unavailable.');
        }
        $file = $storage . '/stories.json';
        $state = moviesState($file);
        $stories = $state['stories'] ?? [];
        if ($change !== null) {
            $stories = $change($stories);
            moviesSave($file, ['stories' => $stories]);
        }

        return $stories;
    } finally {
        fclose($lock);
    }
}

function moviesJsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
}

function moviesStoriesApi(string $directory): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    try {
        [$root, $target] = moviesSitePath($directory);
        $storage = moviesPrivateDirectory($root, $target);
        if (!is_file($storage . '/deployment.json')) {
            throw new MoviesInstallerError('Story sharing is temporarily unavailable.');
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            $published = array_filter(moviesStoryStore($storage), static fn ($story) => $story['status'] === 'published');
            usort($published, static fn ($a, $b) => $b['publishedAt'] <=> $a['publishedAt']);
            $stories = array_map(static fn ($story) => ['name' => $story['name'], 'text' => $story['text']], $published);
            moviesJsonResponse(200, ['stories' => $stories]);
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            moviesJsonResponse(405, ['error' => 'This request is unavailable.']);
            return;
        }

        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($type !== 'application/json') {
            moviesJsonResponse(415, ['error' => 'Use the story form to send your story.']);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, 32769);
        $input = is_string($body) && strlen($body) <= 32768 ? json_decode($body, true, 8) : null;
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $text = is_string($input['text'] ?? null) ? trim($input['text']) : '';
        if (!preg_match('/\A.{1,1500}\z/us', $text) || !preg_match('/\A.{0,60}\z/u', $name)) {
            moviesJsonResponse(422, ['error' => 'Enter a story of up to 1,500 characters and a name of up to 60 characters.']);
            return;
        }
        moviesStoryStore($storage, static function (array $stories) use ($name, $text): array {
            $pending = array_filter($stories, static fn ($story) => $story['status'] === 'pending');
            if (count($pending) >= 200) {
                throw new MoviesInstallerError('Story submissions are full for now. Please try again later.');
            }
            $stories[bin2hex(random_bytes(16))] = [
                'name' => $name === '' ? 'Anonymous guest' : $name, 'text' => $text,
                'status' => 'pending', 'publishedAt' => 0,
            ];

            return $stories;
        });
        moviesJsonResponse(201, ['submitted' => true]);
    } catch (MoviesInstallerError $failure) {
        moviesJsonResponse(503, ['error' => $failure->getMessage()]);
    } catch (Throwable $failure) {
        error_log('Movies stories: ' . $failure->getMessage());
        moviesJsonResponse(503, ['error' => 'Story sharing is temporarily unavailable.']);
    }
}

function moviesReviewStory(string $storage, string $id, string $action): string
{
    if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        throw new MoviesInstallerError('Choose a story to review.');
    }

    moviesStoryStore($storage, static function (array $stories) use ($id, $action): array {
        $story = $stories[$id] ?? null;
        if ($story === null) {
            throw new MoviesInstallerError('That story is no longer in the queue.');
        }
        if ($action === 'publish-story' && $story['status'] === 'pending') {
            $stories[$id]['status'] = 'published';
            $stories[$id]['publishedAt'] = time();
        } elseif ($action === 'unpublish-story' && $story['status'] === 'published') {
            $stories[$id]['status'] = 'pending';
            $stories[$id]['publishedAt'] = 0;
        } elseif ($action === 'discard-story') {
            if ($story['status'] !== 'pending') {
                throw new MoviesInstallerError('Return the story to review before discarding it.');
            }
            unset($stories[$id]);
        }

        return $stories;
    });

    return match ($action) {
        'publish-story' => 'Story published.',
        'unpublish-story' => 'Story returned to review.',
        'discard-story' => 'Story discarded.',
    };
}

// BEGIN GENERATED BOOKING MODULES

const MOVIES_COUNTRIES = ['Australia', 'India', 'Lebanon', 'Vietnam', 'Italy', 'Samoa', 'Ethiopia'];
const MOVIES_GENRES = ['Romantic comedy', 'Comedy', 'Drama', 'Family', 'Documentary', 'Action'];
const MOVIES_MAP_AREAS = [
    'city' => 'Perth City',
    'south' => 'South Perth',
    'victoria' => 'Victoria Park',
    'north' => 'Mount Lawley',
];
const MOVIES_SERVICE_FIELDS = [
    'TWILIO_ACCOUNT_SID' => 'Twilio account SID',
    'TWILIO_AUTH_TOKEN' => 'Twilio auth token',
    'TWILIO_VERIFY_SERVICE_SID' => 'Twilio Verify service SID',
    'TWILIO_MESSAGING_SERVICE_SID' => 'Twilio messaging service SID',
    'STRIPE_SECRET_KEY' => 'Stripe secret key',
    'STRIPE_WEBHOOK_SECRET' => 'Stripe webhook signing secret',
];

final class MoviesBookingError extends RuntimeException
{
}

final class MoviesProviderError extends RuntimeException
{
}

function moviesBookingDb(string $storage): PDO
{
    if (!extension_loaded('pdo_sqlite')) {
        throw new MoviesBookingError('The host needs PHP SQLite to open phone bookings.', 503);
    }
    $path = $storage . '/bookings.sqlite';
    if (is_link($path)) {
        throw new MoviesBookingError('Booking storage is temporarily unavailable.', 503);
    }
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ((fileperms($path) & 0777) !== 0600 && !chmod($path, 0600)) {
        throw new MoviesBookingError('Booking storage is temporarily unavailable.', 503);
    }
    $db->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS members (
    phone TEXT PRIMARY KEY, name TEXT NOT NULL, countries TEXT NOT NULL, genres TEXT NOT NULL,
    opted_in_at INTEGER, updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS screenings (
    id TEXT PRIMARY KEY, film TEXT NOT NULL, venue TEXT NOT NULL, area TEXT NOT NULL,
    starts_at INTEGER NOT NULL, capacity INTEGER NOT NULL,
    adult_cents INTEGER NOT NULL, child_cents INTEGER NOT NULL, concession_cents INTEGER NOT NULL,
    listed INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS ticket_orders (
    id TEXT PRIMARY KEY, phone TEXT NOT NULL REFERENCES members(phone),
    request_id TEXT NOT NULL,
    screening_id TEXT NOT NULL REFERENCES screenings(id),
    adults INTEGER NOT NULL, children INTEGER NOT NULL, concessions INTEGER NOT NULL,
    total INTEGER NOT NULL, amount INTEGER NOT NULL,
    state TEXT NOT NULL, created_at INTEGER NOT NULL, checkout_expires_at INTEGER NOT NULL,
    checkout_id TEXT UNIQUE, checkout_url TEXT, payment_intent TEXT UNIQUE,
    pass_code TEXT UNIQUE, admitted INTEGER NOT NULL DEFAULT 0, sms_state TEXT NOT NULL DEFAULT 'pending',
    sms_attempted_at INTEGER,
    UNIQUE (phone, request_id),
    CHECK (total = adults + children + concessions),
    CHECK (admitted >= 0 AND admitted <= total)
);
CREATE INDEX IF NOT EXISTS ticket_orders_by_screening ON ticket_orders(screening_id, state);
CREATE TABLE IF NOT EXISTS refunded_payments (payment_intent TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS verify_limits (
    key TEXT PRIMARY KEY, started_at INTEGER NOT NULL, attempts INTEGER NOT NULL
);
SQL
    );

    return $db;
}

function moviesBookingQuery(PDO $db, string $sql, array $values = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function moviesBookingTransaction(PDO $db, callable $operation): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $operation();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function moviesBookingConfig(string $storage): array
{
    $saved = moviesState($storage . '/ticketing-config.json');
    $config = [];
    foreach (MOVIES_SERVICE_FIELDS as $key => $label) {
        $environment = getenv('MOVIES_' . $key);
        $config[$key] = is_string($environment) && $environment !== '' ? $environment : ($saved[$key] ?? '');
    }
    return $config;
}

function moviesVerificationReady(array $config): bool
{
    return $config['TWILIO_ACCOUNT_SID'] !== ''
        && $config['TWILIO_AUTH_TOKEN'] !== ''
        && $config['TWILIO_VERIFY_SERVICE_SID'] !== '';
}

function moviesCheckoutReady(array $config): bool
{
    return moviesVerificationReady($config)
        && $config['TWILIO_MESSAGING_SERVICE_SID'] !== ''
        && preg_match('/\A(?:sk|rk)_live_/', $config['STRIPE_SECRET_KEY']) === 1
        && $config['STRIPE_WEBHOOK_SECRET'] !== '';
}

function moviesServiceRequest(string $url, array $fields, array $headers, ?string $basic = null): array
{
    $curl = curl_init($url);
    if ($curl === false) {
        throw new MoviesProviderError('Unable to initialise the service request.');
    }
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 18,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $headers),
    ]);
    if ($basic !== null) {
        curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($curl, CURLOPT_USERPWD, $basic);
    }
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (!is_string($body) || $status < 200 || $status >= 300) {
        throw new MoviesProviderError('The service could not complete the request.', $status);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new MoviesProviderError('The service returned an unreadable response.');
    }
    return $decoded;
}

function moviesBookingService(string $operation, array $config, array $fields, string $idempotency = ''): array
{
    if ($operation === 'checkout') {
        return moviesServiceRequest('https://api.stripe.com/v1/checkout/sessions', $fields, [
            'Authorization: Bearer ' . $config['STRIPE_SECRET_KEY'],
            'Idempotency-Key: ' . $idempotency,
            'Stripe-Version: 2024-06-20',
        ]);
    }
    $account = rawurlencode($config['TWILIO_ACCOUNT_SID']);
    $service = rawurlencode($config['TWILIO_VERIFY_SERVICE_SID']);
    $url = match ($operation) {
        'send-code' => "https://verify.twilio.com/v2/Services/$service/Verifications",
        'verify-code' => "https://verify.twilio.com/v2/Services/$service/VerificationCheck",
        'send-pass' => "https://api.twilio.com/2010-04-01/Accounts/$account/Messages.json",
    };
    return moviesServiceRequest($url, $fields, [], $config['TWILIO_ACCOUNT_SID'] . ':' . $config['TWILIO_AUTH_TOKEN']);
}

function moviesMobile(mixed $value): string
{
    $phone = is_string($value) ? preg_replace('/[\s()-]+/', '', $value) : '';
    if (preg_match('/\A04[0-9]{8}\z/', $phone)) {
        return '+61' . substr($phone, 1);
    }
    if (preg_match('/\A(?:\+614[0-9]{8}|\+(?!61)[1-9][0-9]{7,14})\z/', $phone)) {
        return $phone;
    }
    throw new MoviesBookingError('Enter a mobile number, such as 04xx xxx xxx.', 422);
}

function moviesBookingText(mixed $value, int $limit): string
{
    $text = is_string($value) ? trim($value) : '';
    if (!preg_match('/\A.{1,' . $limit . '}\z/u', $text)) {
        throw new MoviesBookingError('Enter the requested name or description.', 422);
    }
    return $text;
}

function moviesFilmPreferences(mixed $value, array $options): array
{
    if (!is_array($value)) {
        return [];
    }
    return array_values(array_filter($options, static fn ($choice) => in_array($choice, $value, true)));
}

function moviesProfileDraft(array $input): array
{
    return [
        'name' => moviesBookingText($input['name'] ?? null, 90),
        'countries' => moviesFilmPreferences($input['countries'] ?? [], MOVIES_COUNTRIES),
        'genres' => moviesFilmPreferences($input['genres'] ?? [], MOVIES_GENRES),
        'marketing' => ($input['marketing'] ?? false) === true,
    ];
}

function moviesSaveMember(PDO $db, string $phone, array $profile): void
{
    $now = time();
    moviesBookingQuery($db, <<<'SQL'
INSERT INTO members (phone, name, countries, genres, opted_in_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
ON CONFLICT(phone) DO UPDATE SET
    name=excluded.name, countries=excluded.countries, genres=excluded.genres,
    opted_in_at=CASE WHEN excluded.opted_in_at IS NULL THEN NULL ELSE COALESCE(members.opted_in_at, excluded.opted_in_at) END,
    updated_at=excluded.updated_at
SQL
        , [
            $phone, $profile['name'], json_encode($profile['countries'], JSON_THROW_ON_ERROR),
            json_encode($profile['genres'], JSON_THROW_ON_ERROR), $profile['marketing'] ? $now : null, $now,
        ]);
}

function moviesLimitVerification(PDO $db, string $phone): void
{
    $now = time();
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    moviesBookingTransaction($db, static function () use ($db, $phone, $ip, $now): void {
        moviesBookingQuery($db, 'DELETE FROM verify_limits WHERE started_at < ?', [$now - 3600]);
        foreach (['phone:' . $phone => 4, 'ip:' . $ip => 15] as $scope => $limit) {
            $key = hash('sha256', $scope);
            $row = moviesBookingQuery($db, 'SELECT attempts FROM verify_limits WHERE key = ?', [$key])->fetch();
            if ($row && (int) $row['attempts'] >= $limit) {
                throw new MoviesBookingError('Too many code requests. Try again later.', 429);
            }
            moviesBookingQuery($db, 'INSERT INTO verify_limits VALUES (?, ?, 1) ON CONFLICT(key) DO UPDATE SET attempts=attempts+1', [$key, $now]);
        }
    });
}

function moviesPublicScreenings(PDO $db): array
{
    $rows = moviesBookingQuery($db, <<<'SQL'
SELECT s.*, s.capacity - COALESCE((SELECT SUM(t.total) FROM ticket_orders t
    WHERE t.screening_id=s.id AND t.state IN ('pending','paid')), 0) AS remaining
FROM screenings s WHERE s.listed=1 AND s.starts_at>? ORDER BY s.starts_at, s.film, s.venue
SQL
        , [time()])->fetchAll();

    return array_map(static fn ($row) => [
        'id' => $row['id'], 'film' => $row['film'], 'venue' => $row['venue'], 'area' => $row['area'],
        'startsAt' => (int) $row['starts_at'], 'remaining' => max(0, (int) $row['remaining']),
        'prices' => [
            'adult' => (int) $row['adult_cents'],
            'child' => (int) $row['child_cents'],
            'concession' => (int) $row['concession_cents'],
        ],
    ], $rows);
}

function moviesSignedInPhone(): ?string
{
    return ($_SESSION['memberUntil'] ?? 0) > time() ? ($_SESSION['memberPhone'] ?? null) : null;
}

function moviesBookingState(PDO $db, array $config): array
{
    $phone = moviesSignedInPhone();
    $member = $phone === null ? false : moviesBookingQuery($db, 'SELECT * FROM members WHERE phone=?', [$phone])->fetch();
    $tickets = !$member ? [] : moviesBookingQuery($db, <<<'SQL'
SELECT t.id, t.pass_code, t.total, t.admitted, s.film, s.venue, s.starts_at
FROM ticket_orders t JOIN screenings s ON s.id=t.screening_id
WHERE t.phone=? AND t.state='paid' ORDER BY s.starts_at DESC
SQL
        , [$phone])->fetchAll();

    $screenings = moviesPublicScreenings($db);
    $retry = $_GET['retry'] ?? null;
    if ($member && is_string($retry) && preg_match('/\A[a-f0-9-]{36}\z/', $retry)) {
        $reserve = moviesBookingQuery($db, "SELECT screening_id,total FROM ticket_orders WHERE phone=? AND request_id=? AND state='pending' AND checkout_expires_at>?",
            [$phone, $retry, time()])->fetch();
        foreach ($screenings as &$screening) {
            if ($reserve && $screening['id'] === $reserve['screening_id']) {
                $screening['remaining'] += (int) $reserve['total'];
            }
        }
        unset($screening);
    }
    return [
        'csrf' => $_SESSION['bookingCsrf'],
        'verificationReady' => moviesVerificationReady($config),
        'checkoutReady' => moviesCheckoutReady($config),
        'member' => !$member ? null : [
            'phone' => $member['phone'], 'name' => $member['name'],
            'countries' => json_decode($member['countries'], true, 8, JSON_THROW_ON_ERROR),
            'genres' => json_decode($member['genres'], true, 8, JSON_THROW_ON_ERROR),
            'marketing' => $member['opted_in_at'] !== null,
        ],
        'verifiedPhone' => $phone,
        'preferences' => ['countries' => MOVIES_COUNTRIES, 'genres' => MOVIES_GENRES],
        'screenings' => $screenings,
        'tickets' => array_map(static fn ($t) => [
            'id' => $t['id'], 'code' => $t['pass_code'], 'total' => (int) $t['total'], 'admitted' => (int) $t['admitted'],
            'film' => $t['film'], 'venue' => $t['venue'], 'startsAt' => (int) $t['starts_at'],
        ], $tickets),
    ];
}

function moviesBookingJsonInput(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json') {
        throw new MoviesBookingError('Use the website form to continue.', 415);
    }
    $body = file_get_contents('php://input', false, null, 0, 65537);
    $fields = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true, 16) : null;
    if (!is_array($fields)) {
        throw new MoviesBookingError('The request could not be read.', 400);
    }
    return $fields;
}

function moviesMemberApi(string $directory, callable $service): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        [$root, $target, $https] = moviesSitePath($directory);
        $storage = moviesPrivateDirectory($root, $target);
        if (!is_file($storage . '/deployment.json')) {
            throw new MoviesBookingError('Guest bookings are temporarily unavailable.', 503);
        }
        $db = moviesBookingDb($storage);
        $config = moviesBookingConfig($storage);
        moviesStartSession($storage, 'OCMMOVIESGUEST', $https, 'Lax');
        $_SESSION['bookingCsrf'] ??= bin2hex(random_bytes(32));

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            moviesJsonResponse(200, moviesBookingState($db, $config));
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            throw new MoviesBookingError('Use GET or POST.', 405);
        }
        $input = moviesBookingJsonInput();
        $csrf = $input['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['bookingCsrf'], $csrf)) {
            throw new MoviesBookingError('Reload the page and try again.', 403);
        }

        switch ($input['action'] ?? '') {
            case 'send-code':
                if (!moviesVerificationReady($config)) {
                    throw new MoviesBookingError('Text verification will open when the SMS service is connected.', 503);
                }
                $phone = moviesMobile($input['phone'] ?? null);
                $draft = ($input['mode'] ?? '') === 'join' ? moviesProfileDraft($input) : null;
                moviesLimitVerification($db, $phone);
                $started = $service('send-code', $config, ['To' => $phone, 'Channel' => 'sms']);
                if (($started['status'] ?? '') !== 'pending') {
                    throw new MoviesProviderError('The code request was not accepted.');
                }
                $_SESSION['verification'] = ['phone' => $phone, 'draft' => $draft, 'until' => time() + 600, 'tries' => 0];
                moviesJsonResponse(200, ['sent' => true, 'phone' => $phone]);
                return;
            case 'verify-code':
                $verification = $_SESSION['verification'] ?? [];
                if (($verification['until'] ?? 0) <= time() || ($verification['tries'] ?? 0) >= 5) {
                    throw new MoviesBookingError('Request a new code to continue.', 422);
                }
                $code = is_string($input['code'] ?? null) ? trim($input['code']) : '';
                if (!preg_match('/\A[0-9]{4,10}\z/', $code)) {
                    throw new MoviesBookingError('Enter the code sent to your phone.', 422);
                }
                $_SESSION['verification']['tries']++;
                $phone = $verification['phone'];
                try {
                    $result = $service('verify-code', $config, ['To' => $phone, 'Code' => $code]);
                } catch (MoviesProviderError $error) {
                    if (in_array($error->getCode(), [400, 404], true)) {
                        throw new MoviesBookingError('That code could not be verified. Try again or request a new one.', 422);
                    }
                    throw $error;
                }
                if (($result['status'] ?? '') !== 'approved') {
                    throw new MoviesBookingError('That code could not be verified. Try again.', 422);
                }
                if ($verification['draft'] !== null) {
                    moviesSaveMember($db, $phone, $verification['draft']);
                }
                session_regenerate_id(true);
                unset($_SESSION['verification']);
                $_SESSION['memberPhone'] = $phone;
                $_SESSION['memberUntil'] = time() + 43200;
                $_SESSION['bookingCsrf'] = bin2hex(random_bytes(32));
                break;
            case 'save-profile':
                $phone = moviesSignedInPhone();
                if ($phone === null) {
                    throw new MoviesBookingError('Verify your phone to save your details.', 401);
                }
                moviesSaveMember($db, $phone, moviesProfileDraft($input));
                break;
            case 'signout':
                $_SESSION = ['bookingCsrf' => bin2hex(random_bytes(32))];
                session_regenerate_id(true);
                break;
            case 'checkout':
                $phone = moviesSignedInPhone();
                if ($phone === null || !moviesBookingQuery($db, 'SELECT 1 FROM members WHERE phone=?', [$phone])->fetchColumn()) {
                    throw new MoviesBookingError('Verify your phone and complete your profile to book.', 401);
                }
                if (!moviesCheckoutReady($config)) {
                    throw new MoviesBookingError('Checkout will open when payment and ticket texts are connected.', 503);
                }
                $url = moviesStartCheckout($db, $config, $service, $phone, $input);
                moviesJsonResponse(200, ['checkoutUrl' => $url]);
                return;
            default:
                throw new MoviesBookingError('This booking action is unavailable.', 400);
        }
        moviesJsonResponse(200, moviesBookingState($db, $config));
    } catch (MoviesBookingError $error) {
        moviesJsonResponse($error->getCode() ?: 400, ['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Movies bookings: ' . $error::class . ' ' . $error->getCode());
        moviesJsonResponse(503, ['error' => 'The booking service is temporarily unavailable. Try again shortly.']);
    }
}

function moviesTicketQuantities(array $input): array
{
    $quantities = [];
    foreach (['adult', 'child', 'concession'] as $type) {
        $count = $input[$type] ?? 0;
        if (!is_int($count) || $count < 0 || $count > 12) {
            throw new MoviesBookingError('Choose a whole number of tickets.', 422);
        }
        $quantities[$type] = $count;
    }
    if (array_sum($quantities) < 1 || array_sum($quantities) > 12) {
        throw new MoviesBookingError('Choose between one and twelve tickets.', 422);
    }
    return $quantities;
}

function moviesStartCheckout(PDO $db, array $config, callable $service, string $phone, array $input): string
{
    $request = $input['request'] ?? null;
    $screeningId = $input['screening'] ?? null;
    if (!is_string($request) || !preg_match('/\A[a-f0-9-]{36}\z/', $request)
        || !is_string($screeningId) || !preg_match('/\A[a-f0-9]{32}\z/', $screeningId)) {
        throw new MoviesBookingError('Choose a screening and start a new checkout.', 422);
    }
    $counts = moviesTicketQuantities($input);
    $total = array_sum($counts);
    $order = moviesBookingTransaction($db, static function () use ($db, $phone, $screeningId, $counts, $total, $request): array {
        $screening = moviesBookingQuery($db, 'SELECT * FROM screenings WHERE id=?', [$screeningId])->fetch();
        $existing = moviesBookingQuery($db, 'SELECT * FROM ticket_orders WHERE phone=? AND request_id=?', [$phone, $request])->fetch();
        if ($existing) {
            if ($existing['state'] !== 'pending' || (int) $existing['checkout_expires_at'] <= time()
                || $existing['screening_id'] !== $screeningId
                || [(int) $existing['adults'], (int) $existing['children'], (int) $existing['concessions']] !== array_values($counts)) {
                throw new MoviesBookingError('That checkout is closed. Start a new booking or view your passes.', 409);
            }
            return $existing + ['screening' => $screening];
        }
        if (!$screening || !$screening['listed'] || (int) $screening['starts_at'] <= time()) {
            throw new MoviesBookingError('This screening is no longer on sale.', 409);
        }
        $reserved = (int) moviesBookingQuery($db, "SELECT COALESCE(SUM(total),0) FROM ticket_orders WHERE screening_id=? AND state IN ('pending','paid')", [$screeningId])->fetchColumn();
        if ($reserved + $total > (int) $screening['capacity']) {
            throw new MoviesBookingError('There aren’t enough seats left for this group. Choose another session or fewer tickets.', 409);
        }
        $amount = $counts['adult'] * (int) $screening['adult_cents']
            + $counts['child'] * (int) $screening['child_cents']
            + $counts['concession'] * (int) $screening['concession_cents'];
        $now = time();
        $id = bin2hex(random_bytes(32));
        moviesBookingQuery($db, <<<'SQL'
INSERT INTO ticket_orders (id,phone,request_id,screening_id,adults,children,concessions,total,amount,state,created_at,checkout_expires_at)
VALUES (?,?,?,?,?,?,?,?,?,'pending',?,?)
SQL
            , [$id, $phone, $request, $screeningId, ...array_values($counts), $total, $amount, $now, $now + 1860]);
        return moviesBookingQuery($db, 'SELECT * FROM ticket_orders WHERE id=?', [$id])->fetch() + ['screening' => $screening];
    });
    $id = $order['id'];

    if ($order['checkout_url'] !== null) {
        return $order['checkout_url'];
    }

    $items = [];
    foreach (['adult' => 'Adult', 'child' => 'Child', 'concession' => 'Concession'] as $type => $label) {
        if ($counts[$type] > 0) {
            $items[] = [
                'quantity' => $counts[$type],
                'price_data' => [
                    'currency' => 'aud', 'unit_amount' => (int) $order['screening'][$type . '_cents'],
                    'product_data' => ['name' => $order['screening']['film'] . ' · ' . $label],
                ],
            ];
        }
    }

    try {
        $checkout = $service('checkout', $config, [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => $items,
            'client_reference_id' => $id,
            'metadata' => ['order_id' => $id],
            'expires_at' => (int) $order['checkout_expires_at'],
            'success_url' => MOVIES_PUBLIC_URL . 'portal/?order=' . $id . '#passes',
            'cancel_url' => MOVIES_PUBLIC_URL . 'tickets/?' . http_build_query(['screening' => $screeningId, 'retry' => $request] + $counts),
        ], $id);
    } catch (MoviesProviderError $error) {
        if (in_array($error->getCode(), [400, 401, 402, 403, 404, 422], true)) {
            moviesBookingQuery($db, "UPDATE ticket_orders SET state='cancelled' WHERE id=? AND state='pending' AND checkout_id IS NULL", [$id]);
        }
        throw $error;
    }
    $url = $checkout['url'] ?? null;
    $checkoutId = $checkout['id'] ?? null;
    if (!is_string($checkoutId) || !preg_match('/\Acs_[A-Za-z0-9_]{1,240}\z/', $checkoutId)
        || !is_string($url) || !str_starts_with($url, 'https://checkout.stripe.com/')) {
        throw new MoviesProviderError('The payment service did not return a valid checkout.');
    }
    moviesBookingQuery($db, 'UPDATE ticket_orders SET checkout_id=?, checkout_url=? WHERE id=? AND (checkout_id IS NULL OR checkout_id=?)',
        [$checkoutId, $url, $id, $checkoutId]);
    return $url;
}

function moviesNewPassCode(PDO $db): string
{
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
        $code = $letters[random_int(0, strlen($letters) - 1)] . str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT)
            . $letters[random_int(0, strlen($letters) - 1)] . $letters[random_int(0, strlen($letters) - 1)];
    } while (moviesBookingQuery($db, 'SELECT 1 FROM ticket_orders WHERE pass_code=?', [$code])->fetchColumn());

    return $code;
}

function moviesSendPass(PDO $db, array $config, callable $service, string $id, bool $retry = false): bool
{
    $now = time();
    $retryable = $retry ? "OR sms_state='failed' OR (sms_state='sending' AND sms_attempted_at<?)" : '';
    $values = $retry ? [$now, $id, $now - 180] : [$now, $id];
    $claim = moviesBookingQuery($db, "UPDATE ticket_orders SET sms_state='sending',sms_attempted_at=? WHERE id=? AND state='paid' AND (sms_state='pending' $retryable)", $values);
    if ($claim->rowCount() === 0) {
        return false;
    }
    $row = moviesBookingQuery($db, 'SELECT t.*, s.film, s.venue, s.starts_at FROM ticket_orders t JOIN screenings s ON s.id=t.screening_id WHERE t.id=?', [$id])->fetch();
    if ($row['state'] !== 'paid') {
        return false;
    }
    $date = (new DateTimeImmutable('@' . $row['starts_at']))->setTimezone(new DateTimeZone('Australia/Perth'))->format('D j M, g:ia');
    $message = "Outdoor Cultural Movies. Code {$row['pass_code']} admits {$row['total']} for {$row['film']}, $date at {$row['venue']}. Passes " . MOVIES_PUBLIC_URL . 'portal/#passes';
    $sent = false;
    try {
        $result = $service('send-pass', $config, [
            'To' => $row['phone'], 'MessagingServiceSid' => $config['TWILIO_MESSAGING_SERVICE_SID'], 'Body' => $message,
        ]);
        $sent = is_string($result['sid'] ?? null) && !in_array($result['status'] ?? '', ['failed', 'undelivered'], true);
    } catch (Throwable $error) {
        error_log('Movies ticket text: ' . $error::class . ' ' . $error->getCode());
    }
    moviesBookingQuery($db, "UPDATE ticket_orders SET sms_state=? WHERE id=? AND sms_state='sending'", [$sent ? 'sent' : 'failed', $id]);
    return $sent;
}

function moviesSignedStripeEvent(string $body, string $signature, string $secret): array
{
    $timestamp = '';
    $signatures = [];
    foreach (explode(',', $signature) as $part) {
        [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($name === 't' && ctype_digit($value)) {
            $timestamp = $value;
        } elseif ($name === 'v1') {
            $signatures[] = $value;
        }
    }
    if ($secret === '' || $timestamp === '' || abs(time() - (int) $timestamp) > 300) {
        throw new MoviesBookingError('Invalid payment signature.', 400);
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    foreach ($signatures as $provided) {
        if (hash_equals($expected, $provided)) {
            $event = json_decode($body, true, 32);
            if (is_array($event)) {
                return $event;
            }
            break;
        }
    }
    throw new MoviesBookingError('Invalid payment signature.', 400);
}

function moviesApplyStripeEvent(PDO $db, array $event): ?string
{
    $type = $event['type'] ?? '';
    $object = $event['data']['object'] ?? [];
    if ($type === 'charge.refunded') {
        $intent = $object['payment_intent'] ?? null;
        if (is_string($intent) && ($object['refunded'] ?? false) === true) {
            moviesBookingTransaction($db, static function () use ($db, $intent): void {
                moviesBookingQuery($db, 'INSERT OR IGNORE INTO refunded_payments VALUES (?)', [$intent]);
                moviesBookingQuery($db, "UPDATE ticket_orders SET state='refunded' WHERE payment_intent=? AND state='paid'", [$intent]);
            });
        }
        return null;
    }
    if (!in_array($type, ['checkout.session.completed', 'checkout.session.expired', 'checkout.session.async_payment_succeeded'], true)) {
        return null;
    }
    $id = $object['metadata']['order_id'] ?? null;
    $session = $object['id'] ?? null;
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id) || !is_string($session)) {
        return null;
    }
    return moviesBookingTransaction($db, static function () use ($db, $id, $session, $type, $object): ?string {
        $order = moviesBookingQuery($db, 'SELECT * FROM ticket_orders WHERE id=?', [$id])->fetch();
        if (!$order || ($order['checkout_id'] !== null && $order['checkout_id'] !== $session)
            || ($object['client_reference_id'] ?? null) !== $id) {
            return null;
        }
        if ($type === 'checkout.session.expired') {
            moviesBookingQuery($db, "UPDATE ticket_orders SET state='expired',checkout_id=? WHERE id=? AND state='pending'", [$session, $id]);
            return null;
        }
        $intent = $object['payment_intent'] ?? null;
        if (($object['mode'] ?? '') !== 'payment' || ($object['payment_status'] ?? '') !== 'paid'
            || ($object['currency'] ?? '') !== 'aud' || ($object['amount_total'] ?? null) !== (int) $order['amount']
            || !is_string($intent)) {
            return null;
        }
        if ($order['state'] === 'paid') {
            return $id;
        }
        if ($order['state'] !== 'pending') {
            return null;
        }
        if (moviesBookingQuery($db, 'SELECT 1 FROM refunded_payments WHERE payment_intent=?', [$intent])->fetchColumn()) {
            moviesBookingQuery($db, "UPDATE ticket_orders SET state='refunded',checkout_id=?,payment_intent=? WHERE id=?", [$session, $intent, $id]);
            return null;
        }
        moviesBookingQuery($db, "UPDATE ticket_orders SET state='paid',checkout_id=?,payment_intent=?,pass_code=? WHERE id=?",
            [$session, $intent, moviesNewPassCode($db), $id]);
        return $id;
    });
}

function moviesTicketWebhook(string $directory, callable $service): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            throw new MoviesBookingError('Payment webhooks use POST.', 405);
        }
        [$root, $target] = moviesSitePath($directory);
        $storage = moviesPrivateDirectory($root, $target);
        $config = moviesBookingConfig($storage);
        $body = file_get_contents('php://input', false, null, 0, 1048577);
        if (!is_string($body) || strlen($body) > 1048576) {
            throw new MoviesBookingError('Invalid payment event.', 400);
        }
        $event = moviesSignedStripeEvent($body, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $config['STRIPE_WEBHOOK_SECRET']);
        if (($event['livemode'] ?? false) !== true) {
            moviesJsonResponse(200, ['received' => true]);
            return;
        }
        $db = moviesBookingDb($storage);
        $paid = moviesApplyStripeEvent($db, $event);
        if ($paid !== null) {
            moviesSendPass($db, $config, $service, $paid);
        }
        moviesJsonResponse(200, ['received' => true]);
    } catch (MoviesBookingError $error) {
        moviesJsonResponse($error->getCode() ?: 400, ['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        error_log('Movies payment webhook: ' . $error::class . ' ' . $error->getCode());
        moviesJsonResponse(503, ['error' => 'The payment event could not be recorded.']);
    }
}

const MOVIES_BOOKING_HOST_ACTIONS = [
    'save-services', 'add-screening', 'unlist-screening', 'find-pass', 'admit-pass', 'resend-pass',
];

function moviesTicketPrice(string $value): int
{
    if (!preg_match('/\A([0-9]{1,4})(?:\.([0-9]{1,2}))?\z/', $value, $match)) {
        throw new MoviesBookingError('Enter ticket prices in Australian dollars.', 422);
    }
    $cents = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0');
    if ($cents < 50) {
        throw new MoviesBookingError('Paid tickets start at $0.50 AUD.', 422);
    }
    return $cents;
}

function moviesFindPass(PDO $db, string $code): array|false
{
    return moviesBookingQuery($db, <<<'SQL'
SELECT t.id,t.pass_code,t.total,t.admitted,t.state,t.sms_state,t.sms_attempted_at,s.film,s.venue,s.starts_at
FROM ticket_orders t JOIN screenings s ON s.id=t.screening_id
WHERE t.pass_code=?
SQL
        , [$code])->fetch();
}

function moviesBookingHostAction(string $storage, string $action, callable $service): string
{
    if ($action === 'save-services') {
        $file = $storage . '/ticketing-config.json';
        $settings = moviesState($file);
        $formats = [
            'TWILIO_ACCOUNT_SID' => '/\AAC[a-fA-F0-9]{32}\z/',
            'TWILIO_AUTH_TOKEN' => '/\A[A-Za-z0-9]{20,100}\z/',
            'TWILIO_VERIFY_SERVICE_SID' => '/\AVA[a-fA-F0-9]{32}\z/',
            'TWILIO_MESSAGING_SERVICE_SID' => '/\AMG[a-fA-F0-9]{32}\z/',
            'STRIPE_SECRET_KEY' => '/\A[rs]k_live_[A-Za-z0-9_]{10,240}\z/',
            'STRIPE_WEBHOOK_SECRET' => '/\Awhsec_[A-Za-z0-9_]{16,240}\z/',
        ];
        foreach (MOVIES_SERVICE_FIELDS as $key => $label) {
            $value = trim(moviesPost($key));
            if ($value !== '') {
                if (!preg_match($formats[$key], $value)) {
                    throw new MoviesBookingError("$label has an unexpected format.", 422);
                }
                $settings[$key] = $value;
            }
        }
        if ($settings !== []) {
            moviesSave($file, $settings);
        }
        return 'Service settings saved.';
    }

    $db = moviesBookingDb($storage);
    if ($action === 'add-screening') {
        $film = moviesBookingText(moviesPost('film'), 120);
        $venue = moviesBookingText(moviesPost('venue'), 120);
        $area = moviesPost('area');
        $capacity = filter_var(moviesPost('capacity'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $value = moviesPost('starts_at');
        $starts = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('Australia/Perth'));
        $adult = moviesTicketPrice(moviesPost('adult_price'));
        $child = moviesTicketPrice(moviesPost('child_price'));
        $concession = moviesTicketPrice(moviesPost('concession_price'));
        if (($area !== '' && !isset(MOVIES_MAP_AREAS[$area])) || $capacity === false
            || !$starts || $starts->format('Y-m-d\TH:i') !== $value || $starts->getTimestamp() <= time()) {
            throw new MoviesBookingError('Choose a future Perth date and time, a location and a valid capacity.', 422);
        }
        if ($concession >= $adult) {
            throw new MoviesBookingError('Set the concession price below the adult price.', 422);
        }
        moviesBookingQuery($db, 'INSERT INTO screenings VALUES (?,?,?,?,?,?,?,?,?,1)', [
            bin2hex(random_bytes(16)), $film, $venue, $area, $starts->getTimestamp(), $capacity, $adult, $child, $concession,
        ]);
        return 'Screening listed.';
    }
    if ($action === 'unlist-screening') {
        moviesBookingQuery($db, 'UPDATE screenings SET listed=0 WHERE id=?', [moviesPost('screening_id')]);
        return 'Screening closed to new bookings.';
    }

    $code = strtoupper(preg_replace('/[\s-]+/', '', moviesPost('pass_code')));
    if (!preg_match('/\A[A-Z][0-9]{5}[A-Z]{2}\z/', $code)) {
        throw new MoviesBookingError('Enter the code from the guest’s phone.', 422);
    }
    $pass = moviesFindPass($db, $code);
    if (!$pass) {
        throw new MoviesBookingError('No pass matches that code.', 404);
    }
    $_SESSION['ticketDeskCode'] = $code;
    if ($action === 'find-pass') {
        return 'Pass found. Check the film, venue and date before admitting anyone.';
    }
    if ($pass['state'] !== 'paid') {
        throw new MoviesBookingError('This pass is unavailable for entry.', 409);
    }
    if ($action === 'resend-pass') {
        $config = moviesBookingConfig($storage);
        if (!moviesCheckoutReady($config) || !moviesSendPass($db, $config, $service, $pass['id'], true)) {
            throw new MoviesBookingError('The entry text could not be resent. The guest can open their pass in the portal.', 503);
        }
        return 'The entry text has been sent.';
    }

    $arriving = filter_var(moviesPost('arriving'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
    if ($arriving === false) {
        throw new MoviesBookingError('Enter how many people are arriving.', 422);
    }
    $updated = moviesBookingQuery($db, "UPDATE ticket_orders SET admitted=admitted+? WHERE id=? AND state='paid' AND admitted+?<=total",
        [$arriving, $pass['id'], $arriving]);
    if ($updated->rowCount() !== 1) {
        throw new MoviesBookingError('This pass has fewer admissions remaining.', 409);
    }
    return $arriving === 1 ? 'Admitted one guest.' : "Admitted $arriving guests.";
}

function moviesExportMarketing(string $storage): never
{
    $db = moviesBookingDb($storage);
    $members = moviesBookingQuery($db, 'SELECT phone,name,countries,genres,opted_in_at FROM members WHERE opted_in_at IS NOT NULL ORDER BY opted_in_at DESC');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="outdoor-cultural-movies-sms-list.csv"');
    $file = fopen('php://output', 'wb');
    fputcsv($file, ['Mobile', 'Name', 'Film countries', 'Genres', 'Opted in (UTC)'], ',', '"', '');
    while ($row = $members->fetch()) {
        $name = preg_match('/\A[=+\-@\x00-\x20]/', $row['name']) ? "'" . $row['name'] : $row['name'];
        fputcsv($file, [
            "'" . $row['phone'], $name, implode(', ', json_decode($row['countries'], true)),
            implode(', ', json_decode($row['genres'], true)), gmdate(DATE_ATOM, (int) $row['opted_in_at']),
        ], ',', '"', '');
    }
    fclose($file);
    exit;
}

function moviesHostTicketPanel(string $storage, string $csrf): void
{
    try {
        $db = moviesBookingDb($storage);
        $config = moviesBookingConfig($storage);
        $passes = isset($_SESSION['ticketDeskCode']) ? moviesFindPass($db, $_SESSION['ticketDeskCode']) : false;
        $screenings = moviesPublicScreenings($db);
        $contacts = (int) $db->query('SELECT COUNT(*) FROM members WHERE opted_in_at IS NOT NULL')->fetchColumn();
    } catch (Throwable $error) {
        error_log('Movies ticket tools: ' . $error::class . ' ' . $error->getCode());
        echo '<section id="ticket-desk"><h2>Ticket desk</h2><p>Enable PHP SQLite to open the ticket tools.</p></section>';
        return;
    }
    ?>
<section class="story-review" id="ticket-desk" aria-labelledby="ticket-desk-title">
  <h2 id="ticket-desk-title">Ticket desk</h2>
  <form method="post" action="loader.php#ticket-desk">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <label for="entry-code">Code on the guest’s phone</label>
    <input id="entry-code" name="pass_code" type="text" maxlength="16" autocapitalize="characters" autocomplete="off" required>
    <button name="action" value="find-pass">Find pass</button>
  </form>
  <?php if ($passes): ?>
    <article>
      <p><strong><?= moviesEscape($passes['film']) ?></strong> · <?= moviesEscape($passes['venue']) ?></p>
      <p><?= moviesEscape((new DateTimeImmutable('@' . $passes['starts_at']))->setTimezone(new DateTimeZone('Australia/Perth'))->format('D j M Y, g:ia')) ?> Perth time</p>
      <p>Code <code><?= moviesEscape($passes['pass_code']) ?></code></p>
      <?php if ($passes['state'] === 'paid'): ?>
        <?php $remaining = (int) $passes['total'] - (int) $passes['admitted'] ?>
        <p><?= (int) $passes['total'] ?> booked · <?= (int) $passes['admitted'] ?> admitted · <?= $remaining ?> remaining</p>
        <?php if ($remaining > 0): ?>
          <form method="post" action="loader.php#ticket-desk">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="pass_code" value="<?= moviesEscape($passes['pass_code']) ?>">
            <label for="arriving">Arriving now</label>
            <input id="arriving" name="arriving" type="number" min="1" max="<?= $remaining ?>" value="<?= $remaining ?>" required>
            <button name="action" value="admit-pass">Admit guests</button>
          </form>
        <?php endif ?>
        <?php if (in_array($passes['sms_state'], ['pending', 'failed'], true)
            || ($passes['sms_state'] === 'sending' && (int) $passes['sms_attempted_at'] < time() - 180)): ?>
          <form method="post" action="loader.php#ticket-desk">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="pass_code" value="<?= moviesEscape($passes['pass_code']) ?>">
            <button name="action" value="resend-pass">Send entry text</button>
          </form>
        <?php endif ?>
      <?php else: ?>
        <p>This pass is unavailable for entry.</p>
      <?php endif ?>
    </article>
  <?php endif ?>
  <details>
    <summary>Screenings on sale</summary>
    <?php if ($screenings === []): ?><p>There are no upcoming screenings listed.</p><?php endif ?>
    <?php foreach ($screenings as $screening): ?>
      <form method="post" action="loader.php#ticket-desk">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="screening_id" value="<?= moviesEscape($screening['id']) ?>">
        <p><?= moviesEscape($screening['film']) ?> · <?= moviesEscape($screening['venue']) ?> ·
          <?= moviesEscape((new DateTimeImmutable('@' . $screening['startsAt']))->setTimezone(new DateTimeZone('Australia/Perth'))->format('j M, g:ia')) ?> ·
          <?= $screening['remaining'] ?> seats</p>
        <button name="action" value="unlist-screening">Close sales</button>
      </form>
    <?php endforeach ?>
    <form method="post" action="loader.php#ticket-desk">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <label for="screening-film">Film</label><input id="screening-film" name="film" maxlength="120" required>
      <label for="screening-venue">Venue</label><input id="screening-venue" name="venue" maxlength="120" required>
      <label for="screening-area">Map area</label>
      <select id="screening-area" name="area">
        <option value="">Other location</option>
        <?php foreach (MOVIES_MAP_AREAS as $area => $name): ?><option value="<?= $area ?>"><?= moviesEscape($name) ?></option><?php endforeach ?>
      </select>
      <label for="screening-start">Date and time in Perth</label><input id="screening-start" type="datetime-local" name="starts_at" required>
      <label for="screening-capacity">Seats</label><input id="screening-capacity" type="number" name="capacity" min="1" max="100000" required>
      <label for="adult-price">Adult price in AUD</label><input id="adult-price" name="adult_price" inputmode="decimal" required>
      <label for="child-price">Child price in AUD</label><input id="child-price" name="child_price" inputmode="decimal" required>
      <label for="concession-price">Pensioner or disability concession in AUD</label><input id="concession-price" name="concession_price" inputmode="decimal" required>
      <button name="action" value="add-screening">List screening</button>
    </form>
  </details>
  <details>
    <summary>SMS updates list</summary>
    <p><?= $contacts ?> guests currently opted in.</p>
    <a href="loader.php?marketing=1">Download the opt-in list</a>
  </details>
  <details>
    <summary>SMS and payment settings</summary>
    <p>Text verification <?= moviesVerificationReady($config) ? 'settings are saved' : 'needs Twilio settings' ?>. Ticket checkout <?= moviesCheckoutReady($config) ? 'settings are saved' : 'needs payment and ticket-text settings' ?>.</p>
    <p>Stripe webhook <code><?= moviesEscape(MOVIES_PUBLIC_URL . 'loader.php?ticket-webhook=1') ?></code></p>
    <form method="post" action="loader.php#ticket-desk" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <?php foreach (MOVIES_SERVICE_FIELDS as $key => $label): ?>
        <label for="setting-<?= $key ?>"><?= moviesEscape($label) ?></label>
        <input id="setting-<?= $key ?>" name="<?= $key ?>" type="password" placeholder="<?= $config[$key] === '' ? 'Enter credential' : 'Saved' ?>" autocomplete="new-password">
      <?php endforeach ?>
      <button name="action" value="save-services">Save service settings</button>
    </form>
  </details>
</section>
    <?php
}

// END GENERATED BOOKING MODULES

function moviesLoader(string $directory, ?callable $request = null, ?callable $service = null): void
{
    $request ??= 'moviesRequest';
    $service ??= 'moviesBookingService';
    ini_set('display_errors', '0');
    if (($_GET['members'] ?? null) === '1') {
        moviesMemberApi($directory, $service);
        return;
    }
    if (($_GET['ticket-webhook'] ?? null) === '1') {
        moviesTicketWebhook($directory, $service);
        return;
    }
    if (($_GET['stories'] ?? null) === '1') {
        moviesStoriesApi($directory);
        return;
    }
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');

    $error = '';
    $notice = '';
    $ready = false;
    $configured = false;
    $signedIn = false;
    $current = null;
    $selection = null;
    $lock = null;
    $stories = [];

    try {
        [$root, $target, $https] = moviesSitePath($directory);
        if (!extension_loaded('curl') || !class_exists(ZipArchive::class)) {
            throw new MoviesInstallerError('Enable the curl and zip PHP extensions in cPanel.');
        }

        $storage = moviesPrivateDirectory($root, $target);
        $authFile = $storage . '/auth.json';
        moviesStartSession($storage, 'OCMMOVIES', $https);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

        $lockPath = $storage . '/installer.lock';
        $lock = is_link($lockPath) ? false : fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new MoviesInstallerError('The installer is busy. Try again shortly.');
        }

        $auth = moviesState($authFile);
        $deployment = moviesState($storage . '/deployment.json');
        $current = $deployment['active']['sha'] ?? null;
        $pending = $deployment['pending']['sha'] ?? null;
        $configured = $auth !== [];
        if (($configured && !is_string($auth['pin'] ?? null)) || (!$configured && $deployment !== [])) {
            throw new MoviesInstallerError('The installer PIN record needs to be recovered from your hosting backup.');
        }
        $signedIn = $configured && ($_SESSION['signedInUntil'] ?? 0) > time();
        $ready = true;
        if ($signedIn && isset($_SESSION['storyNotice'])) {
            $notice = $_SESSION['storyNotice'];
            unset($_SESSION['storyNotice']);
        }
        if ($signedIn && isset($_SESSION['ticketNotice'])) {
            $notice = $_SESSION['ticketNotice'];
            unset($_SESSION['ticketNotice']);
        }
        if ($signedIn && isset($_SESSION['loaderNotice'])) {
            $notice = 'Installer updated. Continue with the checked website commit below.';
            unset($_SESSION['loaderNotice']);
        }
        if (($_GET['marketing'] ?? null) === '1' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
            if (!$signedIn || $current === null) {
                http_response_code(403);
                throw new MoviesInstallerError('Sign in with your PIN to export your SMS list.');
            }
            moviesExportMarketing($storage);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!hash_equals($_SESSION['csrf'], moviesPost('csrf'))) {
                throw new MoviesInstallerError('This form expired. Reload the installer and try again.');
            }
            $action = moviesPost('action');
            if ($action === 'setup' && !$configured) {
                $pin = moviesPost('pin');
                if (!preg_match('/\A[0-9]{6,12}\z/', $pin) || !hash_equals($pin, moviesPost('confirm'))) {
                    throw new MoviesInstallerError('Choose and confirm a PIN of 6 to 12 digits.');
                }
                moviesSave($authFile, ['pin' => password_hash($pin, PASSWORD_DEFAULT), 'failures' => 0, 'retryAfter' => 0]);
                moviesRedirect();
            }
            if ($action === 'signin' && $configured && !$signedIn) {
                $retryAfter = $auth['retryAfter'] ?? 0;
                if ($retryAfter > time()) {
                    throw new MoviesInstallerError('Too many incorrect attempts. Try again in ten minutes.');
                }
                $pin = moviesPost('pin');
                if (!preg_match('/\A[0-9]{6,12}\z/', $pin) || !password_verify($pin, $auth['pin'])) {
                    $auth['failures'] = ($retryAfter > 0 ? 0 : ($auth['failures'] ?? 0)) + 1;
                    $auth['retryAfter'] = $auth['failures'] >= 5 ? time() + 600 : 0;
                    moviesSave($authFile, $auth);
                    throw new MoviesInstallerError('That PIN did not match.');
                }
                $auth['failures'] = $auth['retryAfter'] = 0;
                moviesSave($authFile, $auth);
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                $_SESSION['signedInUntil'] = time() + 1800;
                unset($_SESSION['selection']);
                moviesRedirect();
            }
            if (!$signedIn) {
                throw new MoviesInstallerError('Sign in with your PIN to manage the website release.');
            }
            if ($action === 'signout') {
                $_SESSION = [];
                session_regenerate_id(true);
                moviesRedirect();
            }
            if ($action === 'check') {
                unset($_SESSION['selection']);
                $sha = $pending !== null ? moviesSha($pending) : moviesCheckGitHub($request);
                $_SESSION['selection'] = ['sha' => $sha, 'until' => time() + 600];
            }
            if ($action === 'install') {
                $choice = $_SESSION['selection'] ?? [];
                unset($_SESSION['selection']);
                if (($choice['until'] ?? 0) <= time() || ($choice['sha'] ?? '') !== moviesPost('commit')) {
                    throw new MoviesInstallerError('Check GitHub and review the commit again before installing.');
                }
                $sha = moviesSha($choice['sha']);
                $loaderPath = $target . '/loader.php';
                $payload = moviesPayload($request, $sha, $storage, $loaderPath);
                if (isset($payload['loader'])) {
                    moviesUpdateLoader($loaderPath, $storage, $payload['loader']);
                    $_SESSION['selection'] = ['sha' => $sha, 'until' => time() + 600];
                    $_SESSION['loaderNotice'] = true;
                    moviesRedirect();
                }
                moviesInstall($target, $storage, $sha, $payload);
                $current = $sha;
                $notice = 'The checked release is installed.';
            }
            if ($current !== null && in_array($action, ['publish-story', 'unpublish-story', 'discard-story'], true)) {
                $_SESSION['storyNotice'] = moviesReviewStory($storage, moviesPost('story_id'), $action);
                moviesRedirect('#review-stories');
            }
            if ($current !== null && in_array($action, MOVIES_BOOKING_HOST_ACTIONS, true)) {
                $_SESSION['ticketNotice'] = moviesBookingHostAction($storage, $action, $service);
                moviesRedirect('#ticket-desk');
            }
        }
    } catch (Throwable $failure) {
        $expectedError = $failure instanceof MoviesInstallerError || $failure instanceof MoviesBookingError;
        $error = $expectedError
            ? $failure->getMessage()
            : 'The installer could not finish. Check the hosting error log, then retry.';
        if (!$expectedError) {
            error_log('Movies installer: ' . $failure->getMessage());
        }
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    if ($signedIn && $current !== null) {
        try {
            $stories = array_reverse(moviesStoryStore($storage), true);
        } catch (Throwable $failure) {
            $error = $error ?: 'Story review is temporarily unavailable.';
            error_log('Movies stories: ' . $failure->getMessage());
        }
    }
    if ($signedIn && ($_SESSION['selection']['until'] ?? 0) > time()) {
        $selection = $_SESSION['selection']['sha'];
    }
    $csrf = moviesEscape($_SESSION['csrf'] ?? '');
    ?>
<!doctype html>
<html lang="en-AU">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Outdoor Cultural Movies installer</title>
  <style>
    :root { color-scheme: dark; font: 100%/1.5 system-ui, sans-serif; background:#0d1127; color:#fff6df }
    main { max-width:32rem; margin:clamp(1rem, 7vw, 5rem) auto; padding:clamp(1rem, 4vw, 2rem); border:1px solid #4a4353; border-radius:1rem; background:#191d38 }
    h1 { font-size:clamp(1.65rem, 5vw, 2.3rem); line-height:1.12; margin:0 0 1rem }
    form { margin:1rem 0 }
    label { display:block; margin-top:.7rem }
    input, select, button { min-height:44px; font:inherit; box-sizing:border-box }
    input, select { width:100%; border:1px solid #82748a; border-radius:.45rem; padding:.5rem }
    details { margin-top:1rem }
    summary { cursor:pointer; font-weight:700 }
    button { margin-top:.6rem; background:#ae2940; color:#fff; border:0; border-radius:99rem; padding:.5rem 1.2rem; font-weight:650; cursor:pointer }
    :focus-visible { outline:3px solid #f6c774; outline-offset:3px }
    a { color:#f6c774 }
    code { overflow-wrap:anywhere }
    .story-review { margin-top:2rem; padding-top:1rem; border-top:1px solid #4a4353 }
    .story-review article { margin:1rem 0; padding:1rem; border:1px solid #4a4353; border-radius:.75rem }
    .story-review article p { margin:0 0 .65rem; white-space:pre-wrap; overflow-wrap:anywhere }
    .story-review form { margin:0 }
    .error { color:#ffbfc6 }
    .notice { color:#b9efcc }
  </style>
</head>
<body>
<main>
  <h1>Outdoor Cultural Movies installer</h1>
  <?php if ($error !== ''): ?><p class="error" role="alert"><?= moviesEscape($error) ?></p><?php endif ?>
  <?php if ($notice !== ''): ?><p class="notice" role="status"><?= moviesEscape($notice) ?></p><?php endif ?>
  <?php if ($ready && !$configured): ?>
    <p>Set a PIN to manage installation and updates.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="setup">
      <label for="pin">PIN (6 to 12 digits)</label>
      <input id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]{6,12}" autocomplete="new-password" required>
      <label for="confirm">Confirm PIN</label>
      <input id="confirm" name="confirm" type="password" inputmode="numeric" pattern="[0-9]{6,12}" autocomplete="new-password" required>
      <button type="submit">Set PIN</button>
    </form>
  <?php elseif ($ready && !$signedIn): ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="action" value="signin">
      <label for="pin">Installer PIN</label>
      <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" required>
      <button type="submit">Sign in</button>
    </form>
  <?php elseif ($ready): ?>
    <?php if ($current !== null): ?>
      <p><a href="./">Open the website</a></p>
      <p>Installed commit <code><?= moviesEscape($current) ?></code></p>
    <?php else: ?>
      <p>Check GitHub to find a tested release for <a href="<?= MOVIES_PUBLIC_URL ?>">easyai.com.au/movies</a>.</p>
    <?php endif ?>
    <?php if ($selection !== null && $selection !== $current): ?>
      <p>Checked commit <a href="https://github.com/<?= MOVIES_REPOSITORY ?>/commit/<?= moviesEscape($selection) ?>"><code><?= moviesEscape($selection) ?></code></a></p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="install">
        <input type="hidden" name="commit" value="<?= moviesEscape($selection) ?>">
        <button type="submit">Install this checked commit</button>
      </form>
    <?php elseif ($selection !== null): ?>
      <p>The latest checked release is installed.</p>
    <?php endif ?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <button name="action" value="check">Check GitHub</button>
      <button name="action" value="signout">Lock installer</button>
    </form>
    <?php if ($current !== null): ?>
      <?php moviesHostTicketPanel($storage, $csrf) ?>
      <section class="story-review" id="review-stories" aria-labelledby="story-review-title">
        <h2 id="story-review-title">Review community stories</h2>
        <p>Published stories appear on the Missions page.</p>
        <?php foreach (['pending' => 'Awaiting review', 'published' => 'Published'] as $status => $heading): ?>
          <h3><?= $heading ?></h3>
          <?php $group = array_filter($stories, static fn ($story) => $story['status'] === $status) ?>
          <?php if ($group === []): ?><p>No stories here yet.</p><?php endif ?>
          <?php foreach ($group as $id => $story): ?>
            <article>
              <p><strong><?= moviesEscape($story['name']) ?></strong></p>
              <p><?= moviesEscape($story['text']) ?></p>
              <form method="post" action="loader.php#review-stories">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="story_id" value="<?= moviesEscape($id) ?>">
                <?php if ($status === 'pending'): ?>
                  <button name="action" value="publish-story">Publish story</button>
                  <button name="action" value="discard-story">Discard story</button>
                <?php else: ?>
                  <button name="action" value="unpublish-story">Return to review</button>
                <?php endif ?>
              </form>
            </article>
          <?php endforeach ?>
        <?php endforeach ?>
      </section>
    <?php endif ?>
  <?php endif ?>
</main>
</body>
</html>
    <?php
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    moviesLoader(__DIR__);
}
