<?php
declare(strict_types=1);

const MOVIES_REPOSITORY = 'efrgdgr0024345/movies';
const MOVIES_BRANCH = 'main';
const MOVIES_CHECK = 'cpanel-website';
const MOVIES_PUBLIC_URL = 'https://easyai.com.au/movies/';
const MOVIES_PAGES = ['index.html', 'events/index.html', 'missions/index.html', 'tickets/index.html'];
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

function moviesPayload(callable $request, string $sha, string $storage): array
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
            || array_diff(MOVIES_PAGES, array_keys($files))) {
            throw new MoviesInstallerError('The verified commit has an incomplete release manifest.');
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

function moviesAtomicWrite(string $path, string $bytes, int $mode): void
{
    $temporary = tempnam(dirname($path), '.movies-');
    if ($temporary === false) {
        throw new MoviesInstallerError('The server could not create a staging file.');
    }
    try {
        if (dirname($temporary) !== dirname($path)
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
    foreach (array_reverse(MOVIES_PAGES) as $path) {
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

function moviesStoryResponse(int $status, array $payload): void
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
            moviesStoryResponse(200, ['stories' => $stories]);
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            moviesStoryResponse(405, ['error' => 'This request is unavailable.']);
            return;
        }

        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($type !== 'application/json') {
            moviesStoryResponse(415, ['error' => 'Use the story form to send your story.']);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, 32769);
        $input = is_string($body) && strlen($body) <= 32768 ? json_decode($body, true, 8) : null;
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $text = is_string($input['text'] ?? null) ? trim($input['text']) : '';
        if (!preg_match('/\A.{1,1500}\z/us', $text) || !preg_match('/\A.{0,60}\z/u', $name)) {
            moviesStoryResponse(422, ['error' => 'Enter a story of up to 1,500 characters and a name of up to 60 characters.']);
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
        moviesStoryResponse(201, ['submitted' => true]);
    } catch (MoviesInstallerError $failure) {
        moviesStoryResponse(503, ['error' => $failure->getMessage()]);
    } catch (Throwable $failure) {
        error_log('Movies stories: ' . $failure->getMessage());
        moviesStoryResponse(503, ['error' => 'Story sharing is temporarily unavailable.']);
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

function moviesLoader(string $directory, ?callable $request = null): void
{
    $request ??= 'moviesRequest';
    ini_set('display_errors', '0');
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
        $sessions = $storage . '/sessions';
        moviesDirectory($sessions, 0700);
        if ((fileperms($sessions) & 0777) !== 0700) {
            throw new MoviesInstallerError('The installer needs private session storage.');
        }
        session_save_path($sessions);
        session_name('OCMMOVIES');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/movies/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict',
        ]);
        if (!session_start(['use_strict_mode' => 1])) {
            throw new MoviesInstallerError('The installer could not start a private session.');
        }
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
                moviesInstall($target, $storage, $sha, moviesPayload($request, $sha, $storage));
                $current = $sha;
                $notice = 'The checked release is installed.';
            }
            if ($current !== null && in_array($action, ['publish-story', 'unpublish-story', 'discard-story'], true)) {
                $_SESSION['storyNotice'] = moviesReviewStory($storage, moviesPost('story_id'), $action);
                moviesRedirect('#review-stories');
            }
        }
    } catch (Throwable $failure) {
        $error = $failure instanceof MoviesInstallerError
            ? $failure->getMessage()
            : 'The installer could not finish. Check the hosting error log, then retry.';
        if (!$failure instanceof MoviesInstallerError) {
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
    input, button { min-height:44px; font:inherit; box-sizing:border-box }
    input { width:100%; border:1px solid #82748a; border-radius:.45rem; padding:.5rem }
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
