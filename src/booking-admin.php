<?php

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
