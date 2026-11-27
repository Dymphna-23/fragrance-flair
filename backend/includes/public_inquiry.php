<?php
/** Helpers for safely accepting and persisting public customer enquiries. */
declare(strict_types=1);

/** A browser may mistake the hidden contact check for a field to autofill. */
function public_inquiry_honeypot_is_spam(mixed $value, array $legitimateFields = []): bool
{
    if (!is_string($value) || trim($value) === '') return false;

    $candidate = mb_strtolower(trim($value));
    foreach ($legitimateFields as $field) {
        if (!is_string($field) || trim($field) === '') continue;
        if ($candidate === mb_strtolower(trim($field))) return false;
    }

    // Email values are a common autofill false positive for fields named "website".
    if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
        foreach ($legitimateFields as $field) {
            if (is_string($field) && filter_var(trim($field), FILTER_VALIDATE_EMAIL)
                && $candidate === mb_strtolower(trim($field))) return false;
        }
    }

    return true;
}

/** Insert and commit an enquiry before the caller is allowed to report success. */
function public_inquiry_create(PDO $pdo, array $fields, ?int $customerId, callable $staffAssigner): int
{
    if (!$pdo->beginTransaction()) throw new RuntimeException('The enquiry transaction could not be started.');
    try {
        // Staff selection locks rows, so it must happen inside this transaction.
        $staffId = $staffAssigner($pdo);
        $insert = $pdo->prepare('INSERT INTO inquiries (customer_id, assigned_to, assigned_at, name, email, phone, topic, message, status) VALUES (:customer_id, :assigned_to, :assigned_at, :name, :email, :phone, :topic, :message, \'new\')');
        $insert->execute([
            'customer_id' => $customerId,
            'assigned_to' => $staffId,
            'assigned_at' => $staffId ? date('Y-m-d H:i:s') : null,
            'name' => $fields['name'],
            'email' => $fields['email'],
            'phone' => $fields['phone'] !== '' ? $fields['phone'] : null,
            'topic' => $fields['topic'] !== '' ? $fields['topic'] : null,
            'message' => $fields['message'],
        ]);

        $id = (int) $pdo->lastInsertId();
        if (!$pdo->commit()) throw new RuntimeException('The enquiry transaction could not be committed.');
        return $id;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
