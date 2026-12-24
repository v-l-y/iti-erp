<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/** The college's own mailbox, from which its fee reminders are sent. Only the Principal sees or sets it. */
final class InstituteMailboxApi extends ApiModule
{
    public function mailboxRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/mailbox$#', $path, $m)) return false;
        if ($method === 'GET') $this->mailbox($session, (int) $m[1]);
        if ($method === 'POST') $this->saveMailbox($session, (int) $m[1]);
        return false;
    }

    /** The mailbox with its password as send settings, or null when the institute has not set one up. */
    public static function settings(PDO $db, int $instituteId): ?array
    {
        $query = $db->prepare('SELECT email_address, smtp_host, smtp_encryption, password_cipher FROM institute_mailboxes WHERE institute_id = ?');
        $query->execute([$instituteId]);
        $row = $query->fetch();
        if (!$row) return null;
        return ['email_address' => $row['email_address'], 'smtp_host' => $row['smtp_host'], 'smtp_encryption' => $row['smtp_encryption'],
            'password' => MailboxVault::reveal($row['password_cipher'])];
    }

    public static function exists(PDO $db, int $instituteId): bool
    {
        $query = $db->prepare('SELECT 1 FROM institute_mailboxes WHERE institute_id = ?');
        $query->execute([$instituteId]);
        return (bool) $query->fetchColumn();
    }

    private function mailbox(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->respond($instituteId);
    }

    private function respond(int $instituteId): never
    {
        $query = $this->db->prepare('SELECT email_address, smtp_host, smtp_encryption, updated_at FROM institute_mailboxes WHERE institute_id = ?');
        $query->execute([$instituteId]);
        ApiResponse::json(['data' => $query->fetch() ?: null]);
    }

    /** Sends a test email from the mailbox to itself and saves the mailbox only when that worked. */
    private function saveMailbox(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $this->security->requireStepUp($session);
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, [
            'email_address' => ['required' => true, 'type' => 'string', 'max' => 191, 'email' => true, 'label' => 'College email'],
            // A public server name only, so the ERP cannot be pointed at an address inside its own network.
            'smtp_host' => ['required' => true, 'type' => 'string', 'max' => 191, 'pattern' => '/^(?=.*[a-z])[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/i', 'label' => 'Mail server'],
            'password' => ['required' => true, 'type' => 'string', 'max' => 200, 'label' => 'App password'],
        ]);
        $encryption = $body['smtp_encryption'] ?? null;
        if (!in_array($encryption, ['ssl', 'tls'], true)) {
            ApiResponse::error('VALIDATION_FAILED', 'Choose the security type SSL or TLS.', 422);
        }
        $settings = [
            'email_address' => strtolower(trim($body['email_address'])),
            'smtp_host' => strtolower(trim($body['smtp_host'])),
            'smtp_encryption' => $encryption,
            'password' => $body['password'],
        ];
        // Google shows an app password in groups of four; the spaces are not part of it.
        if ($settings['smtp_host'] === 'smtp.gmail.com') $settings['password'] = preg_replace('/\s+/', '', $settings['password']);

        $name = $this->db->prepare('SELECT official_name FROM institutes WHERE id = ?');
        $name->execute([$instituteId]);
        if (!EmailService::getInstance()->fromMailbox($settings, (string) $name->fetchColumn())->sendMailboxTest()) {
            ApiResponse::error('MAILBOX_TEST_FAILED', 'The mail server did not accept this email and app password, so nothing was saved. Check both and try again.', 422);
        }

        $pdo = $this->db;
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO institute_mailboxes (institute_id, email_address, smtp_host, smtp_encryption, password_cipher, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE email_address = VALUES(email_address), smtp_host = VALUES(smtp_host),
                    smtp_encryption = VALUES(smtp_encryption), password_cipher = VALUES(password_cipher), updated_by = VALUES(updated_by)'
            )->execute([$instituteId, $settings['email_address'], $settings['smtp_host'], $encryption, MailboxVault::protect($settings['password']), $session['user_id']]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'INSTITUTE_MAILBOX_SAVED', 'SUCCESS');
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $this->respond($instituteId);
    }
}
