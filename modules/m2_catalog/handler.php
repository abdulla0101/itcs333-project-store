<?php
declare(strict_types=1);

/**
 * ITCS333 Project starter — m2_catalog handler (module under construction).
 * Implement the endpoints in contracts/ for your module.
 * The routing context is in $GLOBALS['__route'] ('area', 'rest', 'uri').
 * Use db() from src/db.php and the helpers in src/http.php.
 */

$rest = $GLOBALS['__route']['rest'] ?? '';

if (http_method() !== 'GET') {
    header('Allow: GET');
    send_error(405, 'METHOD_NOT_ALLOWED');
}

$pdo = db();
$productSql = 'SELECT id, category_id, name, price, stock FROM products';

// Return IDs, prices, and stock as JSON numbers
function catalogProduct(array $row): array
{
    return [
        'id'          => (int) $row['id'],
        'category_id' => (int) $row['category_id'],
        'name'        => $row['name'],
        'price'       => (float) $row['price'],
        'stock'       => (int) $row['stock']
    ];
}

//  List the categories
if ($rest === '/categories') {
    $stmt = $pdo->prepare('SELECT id, name FROM categories ORDER BY name');
    $stmt->execute();

    $categories = [];
    foreach ($stmt as $row) {
        $categories[] = [
            'id'   => (int) $row['id'],
            'name' => $row['name']
        ];
    }

    send_json(200, ['data' => $categories]);
}

//  List products, filtered by category and product name
if ($rest === '/products') {
    $conditions = [];
    $values = [];

    if (isset($_GET['category_id'])) {
        $categoryId = filter_var(
            $_GET['category_id'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($categoryId === false) {
            send_error(400, 'INVALID_CATEGORY');
        }

        $conditions[] = 'category_id = ?';
        $values[] = $categoryId;
    }

    $search = $_GET['q'] ?? '';
    if (!is_string($search)) {
        send_error(400, 'INVALID_SEARCH');
    }

    $search = trim($search);
    if ($search !== '') {
        // Treat %, _, and ! as ordinary characters in the search text
        $search = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $conditions[] = "LOWER(name) LIKE LOWER(?) ESCAPE '!'";
        $values[] = '%' . $search . '%';
    }

    if ($conditions) {
        $productSql .= ' WHERE ' . implode(' AND ', $conditions);
    }

    $stmt = $pdo->prepare($productSql . ' ORDER BY id');
    $stmt->execute($values);

    $products = [];
    foreach ($stmt as $row) {
        $products[] = catalogProduct($row);
    }

    send_json(200, ['data' => $products]);
}

// Get  product by id
if (preg_match('#^/products/([0-9]+)$#D', $rest, $matches)) {
    $stmt = $pdo->prepare($productSql . ' WHERE id = ?');
    $stmt->execute([$matches[1]]);
    $product = $stmt->fetch();

    if ($product !== false) {
        send_json(200, catalogProduct($product));
    }
}
send_error(404, 'NOT_FOUND');
