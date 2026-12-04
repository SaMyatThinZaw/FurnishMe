<?php
/**
 * Shared helpers for public contact submissions and the admin inbox.
 */

function contact_statuses(): array
{
    return ['new', 'read', 'archived'];
}

function contact_status_label(string $status): string
{
    $status = strtolower(trim($status));

    switch ($status) {
        case 'new':
            return 'New';
        case 'read':
            return 'Read';
        case 'archived':
            return 'Archived';
        default:
            return 'Unknown';
    }
}

function contact_table_available(PDO $pdo): bool
{
    $statement = $pdo->query(
        "SELECT 1 FROM information_schema.TABLES " .
        "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' " .
        "AND TABLE_TYPE = 'BASE TABLE' LIMIT 1"
    );

    return $statement !== false && $statement->fetchColumn() !== false;
}

function contact_submission_cooldown_remaining(): int
{
    $cooldownUntil = $_SESSION['contact_message_cooldown_until'] ?? 0;
    if (!is_int($cooldownUntil) && !is_string($cooldownUntil)) {
        return 0;
    }

    $ts = (int) $cooldownUntil;
    if ($ts <= time()) {
        unset($_SESSION['contact_message_cooldown_until']);
        return 0;
    }

    return max(0, $ts - time());
}

function contact_insert_message(PDO $pdo, array $input): bool
{
    if (!contact_table_available($pdo)) {
        return false;
    }

    $sql = 'INSERT INTO contact_messages (sender_name, sender_email, phone_number, subject, message_body, status, created_at, updated_at)
            VALUES (:sender_name, :sender_email, :phone_number, :subject, :message_body, :status, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)';

    $statement = $pdo->prepare($sql);

    return $statement->execute([
        'sender_name' => $input['name'],
        'sender_email' => $input['email'],
        'phone_number' => $input['phone'] ?? '',
        'subject' => $input['subject'],
        'message_body' => $input['message'],
        'status' => 'new',
    ]);
}

function contact_list_messages(PDO $pdo, array $criteria): array
{
    $status = $criteria['status'] ?? 'all';
    $search = $criteria['search'] ?? '';
    $limit = isset($criteria['limit']) ? max(1, (int) $criteria['limit']) : 20;
    $offset = isset($criteria['offset']) ? max(0, (int) $criteria['offset']) : 0;

    $sql = 'SELECT id, sender_name, sender_email, phone_number, subject, message_body, status, created_at, updated_at
            FROM contact_messages';
    $where = [];
    $parameters = [];

    if ($status !== 'all' && in_array($status, contact_statuses(), true)) {
        $where[] = 'status = :status';
        $parameters['status'] = $status;
    }

    $searchTerm = trim((string) $search);
    if ($searchTerm !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchTerm) . '%';
        $where[] = '(sender_name LIKE :search_name OR sender_email LIKE :search_email OR subject LIKE :search_subject)';
        $parameters['search_name'] = $like;
        $parameters['search_email'] = $like;
        $parameters['search_subject'] = $like;
    }

    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset';

    $statement = $pdo->prepare($sql);
    foreach ($parameters as $name => $value) {
        $statement->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->bindValue(':offset', $offset, PDO::PARAM_INT);

    $statement->execute();

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function contact_count_messages(PDO $pdo, string $status = 'all', string $search = ''): int
{
    $sql = 'SELECT COUNT(*) FROM contact_messages';
    $where = [];
    $parameters = [];

    if ($status !== 'all' && in_array($status, contact_statuses(), true)) {
        $where[] = 'status = :status';
        $parameters['status'] = $status;
    }

    $searchTerm = trim($search);
    if ($searchTerm !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchTerm) . '%';
        $where[] = '(sender_name LIKE :search_name OR sender_email LIKE :search_email OR subject LIKE :search_subject)';
        $parameters['search_name'] = $like;
        $parameters['search_email'] = $like;
        $parameters['search_subject'] = $like;
    }

    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $statement = $pdo->prepare($sql);
    foreach ($parameters as $name => $value) {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $statement->execute();

    return (int) $statement->fetchColumn();
}

function contact_get_message(PDO $pdo, int $messageId): ?array
{
    if (!contact_table_available($pdo)) {
        return null;
    }

    $statement = $pdo->prepare(
        'SELECT id, sender_name, sender_email, phone_number, subject, message_body, status, created_at, updated_at
         FROM contact_messages WHERE id = :id LIMIT 1'
    );
    $statement->execute(['id' => $messageId]);
    $message = $statement->fetch(PDO::FETCH_ASSOC);

    return $message === false ? null : $message;
}

/** Returns 'updated', 'stale', 'invalid_transition' or 'failed'. */
function contact_update_message_status(PDO $pdo, int $messageId, string $expectedStatus, string $newStatus): string
{
    if (!in_array($newStatus, contact_status_transitions($expectedStatus), true)) {
        return 'invalid_transition';
    }

    if (!contact_table_available($pdo)) {
        return 'failed';
    }

    $statement = $pdo->prepare(
        'UPDATE contact_messages SET status = :new_status, updated_at = CURRENT_TIMESTAMP
         WHERE id = :id AND status = :expected_status'
    );
    $statement->execute([
        'new_status' => $newStatus,
        'id' => $messageId,
        'expected_status' => $expectedStatus,
    ]);

    return $statement->rowCount() === 1 ? 'updated' : 'stale';
}

function contact_status_transitions(string $currentStatus): array
{
    $allowed = [
        'new' => ['read', 'archived'],
        'read' => ['new', 'archived'],
        'archived' => ['read'],
    ];

    return $allowed[$currentStatus] ?? [];
}
