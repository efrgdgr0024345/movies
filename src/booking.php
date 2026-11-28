<?php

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
