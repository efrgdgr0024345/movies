<?php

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
