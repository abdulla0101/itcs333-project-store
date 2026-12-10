<?php
declare(strict_types=1);

$rest = rtrim($GLOBALS['__route']['rest'] ?? '', '/');
$method = http_method();

if (empty($_SESSION['user_id'])) {
    send_error(401, 'AUTH_REQUIRED');
}

$userId = (int) $_SESSION['user_id'];
$pdo = db();

// Prepare cart item response
function cartItem(array $row): array
{
    $price = (float) $row['price'];
    $qty = (int) $row['qty'];

    return [
        'id' => (int) $row['id'],
        'product_id' => (int) $row['product_id'],
        'qty' => $qty,
        'unit_price' => $price,
        'subtotal' => round($price * $qty, 2)
    ];
}

// Accept only whole numbers (5, "5", 5.0). Anything else returns 0.
function m3_whole($value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_float($value) && $value == floor($value) && abs($value) < 1e9) {
        return (int) $value;
    }
    if (is_string($value) && preg_match('/^[0-9]{1,9}$/', $value)) {
        return (int) $value;
    }
    return 0;
}

// GET: Display cart items
if ($method === 'GET' && $rest === '') {

    $stmt = $pdo->prepare(
        'SELECT c.id, c.product_id, c.qty, p.price
         FROM cart_items c
         JOIN products p ON p.id = c.product_id
         WHERE c.user_id = ?
         ORDER BY c.id'
    );

    $stmt->execute([$userId]);

    $items = [];
    $total = 0;

    foreach ($stmt->fetchAll() as $row) {
        $item = cartItem($row);
        $items[] = $item;
        $total += $item['subtotal'];
    }

    send_json(200, [
        'data' => $items,
        'total' => round($total, 2)
    ]);
}

// POST: Add product to cart
if ($method === 'POST' && $rest === '') {

    $body = json_body();

    $productId = m3_whole($body['product_id'] ?? null);
    $qty = m3_whole($body['qty'] ?? null);

    if ($productId < 1) {
        send_error(422, 'VALIDATION', [
            'fields' => ['product_id' => 'required']
        ]);
    }

    if ($qty < 1) {
        send_error(422, 'VALIDATION', [
            'fields' => ['qty' => 'must be >= 1']
        ]);
    }

    $stmt = $pdo->prepare(
        'SELECT id, price FROM products WHERE id = ?'
    );

    $stmt->execute([$productId]);
    $product = $stmt->fetch();

    if (!$product) {
        send_error(404, 'PRODUCT_NOT_FOUND');
    }

    $stmt = $pdo->prepare(
        'SELECT id, qty FROM cart_items
         WHERE user_id = ? AND product_id = ?'
    );
    $stmt->execute([$userId, $productId]);
    $existing = $stmt->fetch();

    if ($existing) {
        $id = (int) $existing['id'];
        $qty = (int) $existing['qty'] + $qty;

        $stmt = $pdo->prepare(
            'UPDATE cart_items SET qty = ?
             WHERE id = ? AND user_id = ?'
        );
        $stmt->execute([$qty, $id, $userId]);
    } else {
        $id = db_insert_and_get_id($pdo, 'cart_items', [
            'user_id' => $userId,
            'product_id' => $productId,
            'qty' => $qty
        ]);
    }

    send_json(201, cartItem([
        'id' => $id,
        'product_id' => $productId,
        'qty' => $qty,
        'price' => $product['price']
    ]));
}

// PATCH: Update cart item quantity
if ($method === 'PATCH' &&
    preg_match('#^/(\d+)$#', $rest, $matches)) {

    $id = (int) $matches[1];
    $body = json_body();
    $qty = m3_whole($body['qty'] ?? null);

    if ($qty < 1) {
        send_error(422, 'VALIDATION', [
            'fields' => ['qty' => 'must be >= 1']
        ]);
    }

    $stmt = $pdo->prepare(
        'SELECT c.id, c.product_id, p.price
         FROM cart_items c
         JOIN products p ON p.id = c.product_id
         WHERE c.id = ? AND c.user_id = ?'
    );

    $stmt->execute([$id, $userId]);
    $item = $stmt->fetch();

    if (!$item) {
        send_error(404, 'NOT_FOUND');
    }

    $stmt = $pdo->prepare(
        'UPDATE cart_items SET qty = ?
         WHERE id = ? AND user_id = ?'
    );

    $stmt->execute([$qty, $id, $userId]);

    send_json(200, cartItem([
        'id' => $id,
        'product_id' => $item['product_id'],
        'qty' => $qty,
        'price' => $item['price']
    ]));
}

// DELETE: Remove item from cart
if ($method === 'DELETE' &&
    preg_match('#^/(\d+)$#', $rest, $matches)) {

    $id = (int) $matches[1];

    $stmt = $pdo->prepare(
        'DELETE FROM cart_items
         WHERE id = ? AND user_id = ?'
    );

    $stmt->execute([$id, $userId]);

    if ($stmt->rowCount() === 0) {
        send_error(404, 'NOT_FOUND');
    }

    send_json(200, ['deleted' => true]);
}

send_error(404, 'NOT_FOUND');