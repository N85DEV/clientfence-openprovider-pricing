<?php

declare(strict_types=1);

use ClientFence\Mod\Oppricing\Store;

if (PHP_SAPI !== 'cli' || getenv('OPPRICING_DISPOSABLE') !== 'yes' || !isset($t, $di, $db, $domainId, $base)) {
    exit(2);
}

// Included by the guarded integration harness. No checkout, payment, registrar action or email is invoked.
$products = $services('product');
$product = $products->getMainDomainProduct();
$registration = ['action' => 'register', 'register_sld' => 'synthetic-owned', 'register_tld' => '.example', 'register_years' => 1];
$db->insert('cart_product', ['product_id' => $product->getId(), 'config' => Store::encode($registration)]);
$cartId = (int) $db->lastInsertId();
$cartAmount = static fn () => sprintf('%.2F', $products->getCartProductViewData($di['db']->load('CartProduct', $cartId))['price']);
$db->insert('client', ['email' => 'fixture@example.invalid', 'currency' => $base, 'status' => 'active']);
$client = (int) $db->lastInsertId();
$orders = [];
foreach (['standard', 'negotiated'] as $type) {
    $db->insert('client_order', [
        'client_id' => $client, 'currency' => $base, 'service_type' => 'domain', 'service_id' => $type === 'standard' ? $domainId : null,
        'product_id' => $product->getId(), 'period' => '1Y', 'status' => 'active', 'config' => Store::encode($registration),
    ]);
    $orders[$type] = (int) $db->lastInsertId();
}
$db->insert('client_order_meta', ['client_order_id' => $orders['negotiated'],
    'name' => ClientFence\Mod\Order\Service::META_DOMAIN_RENEWAL_PRICE, 'value' => '12.34']);
$renewalAmount = static function (string $type) use ($services, $di, $orders): string {
    $order = $di['db']->load('ClientOrder', $orders[$type]);
    $line = $services('invoice')->domainRenewal($order);
    if ($line === null) {
        throw new RuntimeException('Missing native renewal preview.');
    }

    return sprintf('%.2F', $line['amount']);
};
$db->insert('invoice', ['client_id' => $client, 'currency' => $base, 'approved' => 1, 'status' => 'unpaid']);
$invoiceId = (int) $db->lastInsertId();
$db->insert('invoice_item', ['invoice_id' => $invoiceId, 'rel_id' => $orders['standard'], 'type' => 'order',
    'task' => 'renew', 'price' => '18.00', 'quantity' => 1]);
$issued = (int) $db->lastInsertId();
$db->insert('invoice_quote', ['hash' => bin2hex(random_bytes(20)), 'client_id' => $client, 'currency' => $base, 'subject' => 'Test',
    'stage' => 'sent', 'proposal' => '', 'customer_notes' => '', 'admin_notes' => '',
    'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
$quoteId = (int) $db->lastInsertId();
$db->insert('invoice_quote_item', ['quote_id' => $quoteId, 'description' => 'Test registration', 'price' => '11.50']);
$stored = (int) $db->lastInsertId();
$agreements = static fn () => [
    $db->fetchAssociative('SELECT * FROM invoice WHERE id=?', [$invoiceId]),
    $db->fetchAssociative('SELECT * FROM invoice_item WHERE id=?', [$issued]),
    $db->fetchAssociative('SELECT * FROM invoice_quote WHERE id=?', [$quoteId]),
    $db->fetchAssociative('SELECT * FROM invoice_quote_item WHERE id=?', [$stored]),
    $db->fetchAllAssociative('SELECT * FROM client_order ORDER BY id'),
    $db->fetchAllAssociative('SELECT * FROM client_order_meta ORDER BY id'),
    $db->fetchAssociative('SELECT * FROM cart_product WHERE id=?', [$cartId]),
];
$beforeAgreements = $agreements();
$t->same('11.50', $cartAmount(), 'cart item initial amount');
$t->same('18.00', $renewalAmount('standard'), 'standard invoice renewal before update');
$t->same('12.34', $renewalAmount('negotiated'), 'negotiated renewal before update');
