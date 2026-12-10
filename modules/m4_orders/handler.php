<?php
declare(strict_types=1);

/**
 * m4_orders handler — checkout, order history, order detail.
 * Contract: contracts/orders.md
 */

$rest = rtrim($GLOBALS['__route']['rest'] ?? '', '/');
$method = http_method();
$pdo = db();

/** Return the logged-in user's id or stop with 401. */
function m4_require_user(): int
{
    if (empty($_SESSION['user_id'])) {
        send_error(401, 'AUTH_REQUIRED');
    }
    return (int) $_SESSION['user_id'];
}

/** True if the given user has the admin flag. */
function m4_is_admin(PDO $pdo, int $uid): bool
{
    $stmt = $pdo->prepare('SELECT is_admin FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    return $row && (int) $row['is_admin'] === 1;
}

/** Load the items of one order in contract shape. */
function m4_items(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare(
        'SELECT product_id, qty, unit_price FROM order_items WHERE order_id = ? ORDER BY id'
    );
    $stmt->execute([$orderId]);
    return array_map(static function (array $r): array {
        return [
            'product_id' => (int) $r['product_id'],
            'qty' => (int) $r['qty'],
            'unit_price' => (float) $r['unit_price'],
        ];
    }, $stmt->fetchAll());
}

/** Build the full order shape from an orders row. */
function m4_order_shape(PDO $pdo, array $o): array
{
    return [
        'id' => (int) $o['id'],
        'user_id' => (int) $o['user_id'],
        'total' => (float) $o['total'],
        'created_at' => (string) $o['created_at'],
        'items' => m4_items($pdo, (int) $o['id']),
    ];
}

/** Undo the open transaction (if any), then send an error. */
function m4_fail(PDO $pdo, int $status, string $code, array $extra = []): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    send_error($status, $code, $extra);
}

switch (true) {
    // POST /api/orders — checkout
    case $method === 'POST' && $rest === '': {
        $uid = m4_require_user();

        $pdo->beginTransaction();
        try {
            // Read the cart with current prices and stock.
            $stmt = $pdo->prepare(
                'SELECT c.product_id, c.qty, p.price, p.stock
                 FROM cart_items c JOIN products p ON p.id = c.product_id
                 WHERE c.user_id = ? ORDER BY c.id'
            );
            $stmt->execute([$uid]);
            $lines = $stmt->fetchAll();

            if (count($lines) === 0) {
                m4_fail($pdo, 400, 'CART_EMPTY');
            }

            // Merge duplicate cart lines for the same product.
            $byProduct = [];
            foreach ($lines as $l) {
                $pid = (int) $l['product_id'];
                if (!isset($byProduct[$pid])) {
                    $byProduct[$pid] = [
                        'qty' => 0,
                        'unit_price' => (float) $l['price'],
                        'stock' => (int) $l['stock'],
                    ];
                }
                $byProduct[$pid]['qty'] += (int) $l['qty'];
            }

            // Check stock for every product before changing anything.
            $total = 0.0;
            foreach ($byProduct as $pid => $it) {
                if ($it['qty'] > $it['stock']) {
                    m4_fail($pdo, 409, 'INSUFFICIENT_STOCK', ['product_id' => $pid]);
                }
                $total += $it['unit_price'] * $it['qty'];
            }
            $total = round($total, 2);

            // Create the order.
            $orderId = db_insert_and_get_id($pdo, 'orders', [
                'user_id' => $uid,
                'total' => $total,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);

            // Add items and decrement stock.
            $dec = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?');
            foreach ($byProduct as $pid => $it) {
                db_insert_and_get_id($pdo, 'order_items', [
                    'order_id' => $orderId,
                    'product_id' => $pid,
                    'qty' => $it['qty'],
                    'unit_price' => $it['unit_price'],
                ]);
                $dec->execute([$it['qty'], $pid, $it['qty']]);
                if ($dec->rowCount() === 0) {
                    // Someone else bought the stock after our check.
                    m4_fail($pdo, 409, 'INSUFFICIENT_STOCK', ['product_id' => $pid]);
                }
            }

            // Clear the cart.
            $pdo->prepare('DELETE FROM cart_items WHERE user_id = ?')->execute([$uid]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $o = $pdo->prepare('SELECT id, user_id, total, created_at FROM orders WHERE id = ?');
        $o->execute([$orderId]);
        send_json(201, m4_order_shape($pdo, $o->fetch()));
    }

    // GET /api/orders — current user's history
    case $method === 'GET' && $rest === '': {
        $uid = m4_require_user();
        $stmt = $pdo->prepare(
            'SELECT id, total, created_at FROM orders WHERE user_id = ? ORDER BY id DESC'
        );
        $stmt->execute([$uid]);
        $data = array_map(static function (array $r): array {
            return [
                'id' => (int) $r['id'],
                'total' => (float) $r['total'],
                'created_at' => (string) $r['created_at'],
            ];
        }, $stmt->fetchAll());
        send_json(200, ['data' => $data]);
    }

    // GET /api/orders/{id} — one order (owner or admin)
    case $method === 'GET' && preg_match('#^/(\d+)$#', $rest, $mm): {
        $uid = m4_require_user();
        $id = (int) $mm[1];

        $stmt = $pdo->prepare('SELECT id, user_id, total, created_at FROM orders WHERE id = ?');
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            send_error(404, 'NOT_FOUND');
        }
        if ((int) $order['user_id'] !== $uid && !m4_is_admin($pdo, $uid)) {
            send_error(403, 'FORBIDDEN');
        }
        send_json(200, m4_order_shape($pdo, $order));
    }

    default:
        send_error(404, 'NOT_FOUND');
}