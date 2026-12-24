<?php
declare(strict_types=1);

require_once __DIR__ . '/../../Core/bootstrap.php';

/**
 * The wording of a fee reminder by email and by the buttons for one trainee. Bulk SMS and WhatsApp send the text
 * approved on DLT or by Meta instead.
 */
final class ReminderMessageApi extends ApiModule
{
    public const DEFAULT_MESSAGE = "Dear {name}, your fee of {amount} is still to be paid. Please pay it at the {institute} office.\n"
        . 'प्रिय {name}, आपकी {amount} फीस बाकी है। कृपया {institute} के कार्यालय में जमा करें।';
    private const BLANKS = ['{name}', '{amount}', '{institute}'];

    public function reminderMessageRoutes(string $method, string $path, ?array $session): bool
    {
        if (!preg_match('#^/api/institutes/([1-9][0-9]*)/reminder-message$#', $path, $m)) return false;
        if ($method === 'GET') {
            $this->authorizeInstitute($session, (int) $m[1], 'users.manage');
            $this->respond((int) $m[1]);
        }
        if ($method === 'POST') $this->save($session, (int) $m[1]);
        return false;
    }

    public static function message(PDO $db, int $instituteId): string
    {
        $query = $db->prepare('SELECT fee_reminder_message FROM institutes WHERE id = ?');
        $query->execute([$instituteId]);
        return $query->fetchColumn() ?: self::DEFAULT_MESSAGE;
    }

    private function respond(int $instituteId): never
    {
        ApiResponse::json(['data' => ['message' => self::message($this->db, $instituteId), 'default_message' => self::DEFAULT_MESSAGE]]);
    }

    private function save(array $session, int $instituteId): never
    {
        $this->security->csrfGuard($session);
        $this->authorizeInstitute($session, $instituteId, 'users.manage');
        $body = $this->validatedBody();
        ApiValidator::requireValid($body, ['message' => ['required' => true, 'type' => 'string', 'max' => 1000, 'label' => 'Message']]);
        $message = trim(str_replace("\r\n", "\n", $body['message']));
        preg_match_all('/\{[^{}]*\}/u', $message, $blanks);
        $unknown = array_diff($blanks[0], self::BLANKS);
        if ($unknown !== []) {
            ApiResponse::error('VALIDATION_FAILED', 'Only {name}, {amount} and {institute} can be used in the message, not ' . implode(', ', $unknown) . '.', 422);
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE institutes SET fee_reminder_message = ? WHERE id = ?')
                ->execute([$message === self::DEFAULT_MESSAGE ? null : $message, $instituteId]);
            $this->audit((int) $session['user_id'], null, $instituteId, 'REMINDER_MESSAGE_SAVED', 'SUCCESS');
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        $this->respond($instituteId);
    }
}
