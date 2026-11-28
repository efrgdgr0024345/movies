<?php
declare(strict_types=1);

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/movies/loader.php') {
    return false;
}

$directory = $_SERVER['DOCUMENT_ROOT'] . '/movies';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require $directory . '/loader.php';

$github = static function (string $url, int $limit): string {
    $fixtures = getenv('MOVIES_FIXTURES');
    $state = json_decode(file_get_contents("$fixtures/github.json"), true, 8, JSON_THROW_ON_ERROR);
    $api = 'https://api.github.com/repos/' . MOVIES_REPOSITORY;
    if ($url === "$api/git/ref/heads/main") {
        return json_encode(['object' => ['sha' => $state['sha']]], JSON_THROW_ON_ERROR);
    }
    if ($url === "$api/commits/{$state['sha']}/check-runs?check_name=" . MOVIES_CHECK) {
        return json_encode(['check_runs' => [[
            'name' => MOVIES_CHECK, 'head_sha' => $state['sha'], 'app' => ['slug' => 'github-actions'],
            'status' => 'completed', 'conclusion' => $state['conclusion'],
        ]]], JSON_THROW_ON_ERROR);
    }

    $prefix = 'https://codeload.github.com/' . MOVIES_REPOSITORY . '/zip/';
    if (!str_starts_with($url, $prefix)) {
        throw new RuntimeException('Unexpected GitHub fixture URL.');
    }
    $sha = moviesSha(substr($url, strlen($prefix)));
    $name = ($state['corrupt'] ?? false) ? "$sha-bad.zip" : "$sha.zip";
    $archive = file_get_contents("$fixtures/$name");
    if (!is_string($archive) || strlen($archive) > $limit) {
        throw new RuntimeException('Missing or oversized ZIP fixture.');
    }
    return $archive;
};

$booking = static function (string $action, array $config, array $fields, string $key = ''): array {
    file_put_contents(getenv('MOVIES_FIXTURES') . '/services.jsonl', json_encode([$action, $fields, $key]) . "\n", FILE_APPEND | LOCK_EX);
    $session = 'cs_live_fixture_' . substr($key, 0, 20);
    return match ($action) {
        'send-code' => ['status' => 'pending'],
        'verify-code' => ['status' => $fields['Code'] === '947351' ? 'approved' : 'pending'],
        'checkout' => ['id' => $session, 'url' => "https://checkout.stripe.com/c/pay/$session"],
        'send-pass' => ['sid' => 'SM_fixture', 'status' => 'queued'],
    };
};

moviesLoader($directory, $github, $booking);
