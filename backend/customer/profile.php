<?php
/** Read and manage only the signed-in customer's own saved delivery addresses. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/customer_auth.php';

$customer = require_customer();
$pdo = db();

function profile_payload(PDO $pdo, array $customer): array
{
    $account = $pdo->prepare('SELECT c.first_name, c.last_name, c.email, c.phone, c.created_at FROM customers c WHERE c.id = :id LIMIT 1');
    $account->execute(['id' => $customer['id']]);
    $addresses = $pdo->prepare('SELECT id, label, recipient_name, phone, address_line1, address_line2, city, state_region, postal_code, landmark, delivery_instructions, is_default FROM customer_addresses WHERE customer_id = :id ORDER BY is_default DESC, updated_at DESC, id DESC');
    $addresses->execute(['id' => $customer['id']]);
    return ['ok' => true, 'customer' => $account->fetch() ?: $customer, 'addresses' => $addresses->fetchAll(), 'csrf_token' => csrf_token()];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    customer_json(profile_payload($pdo, $customer));
}
require_customer_post();
$action = (string) ($_POST['action'] ?? '');
$addressId = filter_var($_POST['address_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

try {
    if ($action === 'save') {
        $label = trim((string) ($_POST['label'] ?? 'Home'));
        $recipient = trim((string) ($_POST['recipient_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $line1 = trim((string) ($_POST['address_line1'] ?? ''));
        $line2 = trim((string) ($_POST['address_line2'] ?? ''));
        $city = trim((string) ($_POST['city'] ?? ''));
        $state = trim((string) ($_POST['state_region'] ?? ''));
        $postal = trim((string) ($_POST['postal_code'] ?? ''));
        $landmark = trim((string) ($_POST['landmark'] ?? ''));
        $notes = trim((string) ($_POST['delivery_instructions'] ?? ''));
        if ($label === '' || mb_strlen($label) > 80 || mb_strlen($recipient) < 2 || mb_strlen($recipient) > 190
            || strlen($phone) < 7 || strlen($phone) > 32 || $line1 === '' || mb_strlen($line1) > 255
            || mb_strlen($line2) > 255 || $city === '' || mb_strlen($city) > 100 || $state === '' || mb_strlen($state) > 100
            || mb_strlen($postal) > 24 || mb_strlen($landmark) > 190 || mb_strlen($notes) > 500) {
            customer_json(['ok' => false, 'message' => 'Please complete the required address fields.'], 422);
        }
        $pdo->beginTransaction();
        $addressCount = $pdo->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = :id');
        $addressCount->execute(['id' => $customer['id']]);
        $makeDefault = !$addressId && (int) $addressCount->fetchColumn() === 0;
        if (!empty($_POST['is_default']) || $makeDefault) {
            $pdo->prepare('UPDATE customer_addresses SET is_default = 0 WHERE customer_id = :id')->execute(['id' => $customer['id']]);
        }
        $values = ['label' => $label, 'recipient' => $recipient, 'phone' => $phone, 'line1' => $line1, 'line2' => $line2 ?: null, 'city' => $city, 'state' => $state, 'postal' => $postal ?: null, 'landmark' => $landmark ?: null, 'notes' => $notes ?: null, 'is_default' => (!empty($_POST['is_default']) || $makeDefault) ? 1 : 0];
        if ($addressId) {
            $statement = $pdo->prepare('UPDATE customer_addresses SET label=:label, recipient_name=:recipient, phone=:phone, address_line1=:line1, address_line2=:line2, city=:city, state_region=:state, postal_code=:postal, landmark=:landmark, delivery_instructions=:notes, is_default=:is_default WHERE id=:address_id AND customer_id=:customer_id');
            $statement->execute($values + ['address_id' => $addressId, 'customer_id' => $customer['id']]);
            if ($statement->rowCount() === 0) {
                $check = $pdo->prepare('SELECT 1 FROM customer_addresses WHERE id=:address_id AND customer_id=:customer_id');
                $check->execute(['address_id' => $addressId, 'customer_id' => $customer['id']]);
                if (!$check->fetchColumn()) {
                    $pdo->rollBack();
                    customer_json(['ok' => false, 'message' => 'That saved address was not found on your account.'], 404);
                }
            }
        } else {
            $statement = $pdo->prepare('INSERT INTO customer_addresses (customer_id, label, recipient_name, phone, address_line1, address_line2, city, state_region, postal_code, landmark, delivery_instructions, is_default) VALUES (:customer_id, :label, :recipient, :phone, :line1, :line2, :city, :state, :postal, :landmark, :notes, :is_default)');
            $statement->execute($values + ['customer_id' => $customer['id']]);
        }
        $pdo->commit();
        customer_json(profile_payload($pdo, $customer) + ['message' => 'Address saved.']);
    }

    if ($action === 'default') {
        $pdo->beginTransaction();
        $owns = $pdo->prepare('SELECT id FROM customer_addresses WHERE id=:address_id AND customer_id=:customer_id');
        $owns->execute(['address_id' => $addressId, 'customer_id' => $customer['id']]);
        if (!$owns->fetch()) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'message' => 'That saved address was not found on your account.'], 404);
        }
        $pdo->prepare('UPDATE customer_addresses SET is_default=0 WHERE customer_id=:customer_id')->execute(['customer_id' => $customer['id']]);
        $pdo->prepare('UPDATE customer_addresses SET is_default=1 WHERE id=:address_id AND customer_id=:customer_id')->execute(['address_id' => $addressId, 'customer_id' => $customer['id']]);
        $pdo->commit();
        customer_json(profile_payload($pdo, $customer) + ['message' => 'Default delivery address updated.']);
    }

    if ($action === 'delete') {
        $pdo->beginTransaction();
        $delete = $pdo->prepare('DELETE FROM customer_addresses WHERE id=:address_id AND customer_id=:customer_id');
        $delete->execute(['address_id' => $addressId, 'customer_id' => $customer['id']]);
        if ($delete->rowCount() < 1) {
            $pdo->rollBack();
            customer_json(['ok' => false, 'message' => 'That saved address was not found on your account.'], 404);
        }
        $hasDefault = $pdo->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id=:customer_id AND is_default=1');
        $hasDefault->execute(['customer_id' => $customer['id']]);
        if ((int) $hasDefault->fetchColumn() === 0) {
            $pdo->prepare('UPDATE customer_addresses SET is_default=1 WHERE customer_id=:customer_id ORDER BY updated_at DESC, id DESC LIMIT 1')->execute(['customer_id' => $customer['id']]);
        }
        $pdo->commit();
        customer_json(profile_payload($pdo, $customer) + ['message' => 'Address removed from your profile. Existing orders keep their delivery snapshot.']);
    }

    customer_json(['ok' => false, 'message' => 'Unknown profile action.'], 400);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Fragrance Flair customer profile update failed: ' . $exception->getMessage());
    customer_json(['ok' => false, 'message' => 'We could not update your profile. Please try again.'], 503);
}
