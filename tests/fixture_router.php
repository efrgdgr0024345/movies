<?php
declare(strict_types=1);

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/movies/loader.php') {
    return false;
}

$directory = $_SERVER['DOCUMENT_ROOT'] . '/movies';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require $directory . '/loader.php';

moviesLoader($directory, static function (string $url, int $limit): string {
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
});
