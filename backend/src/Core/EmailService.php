<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiConfig.php';

/**
 * Email service using PHPMailer (if available) or native mail().
 * Configure SMTP via backend/.env:
 *   SMTP_HOST=smtp.example.com
 *   SMTP_PORT=587
 *   SMTP_USERNAME=user
 *   SMTP_PASSWORD=pass
 *   SMTP_ENCRYPTION=tls  (tls, ssl, or empty)
 *   MAIL_FROM_ADDRESS=noreply@iti-erp.local
 *   MAIL_FROM_NAME=ITI ERP
 *   APP_URL=http://127.0.0.1:5173  (frontend URL for links; APP_ORIGIN is used when it is not set)
 *   EMAIL_PRINCIPAL=principal@iti-erp.in     (Reply-To for principal emails)
 *   EMAIL_ADMINISTRATOR=administrator@iti-erp.in  (ERP support mailbox: Reply-To, and named in every email)
 *
 * For Hostinger (iti-erp.in):
 *   SMTP_HOST=smtp.hostinger.com
 *   SMTP_PORT=465
 *   SMTP_ENCRYPTION=ssl
 *   MAIL_FROM_ADDRESS=noreply@iti-erp.in
 */
final class EmailService
{
    private static ?self $instance = null;
    private bool $usePhpMailer = false;
    private array $config = [];
    /** Why the last email did not go out (see failure()). @var array{error: string, retry: bool, unclear: bool}|null */
    private ?array $failure = null;

    private function __construct()
    {
        $this->config = [
            'host' => ApiConfig::get('SMTP_HOST'),
            'port' => (int) (ApiConfig::get('SMTP_PORT') ?? '587'),
            'username' => ApiConfig::get('SMTP_USERNAME'),
            'password' => ApiConfig::get('SMTP_PASSWORD'),
            'encryption' => ApiConfig::get('SMTP_ENCRYPTION'), // tls, ssl, or null
            'from_address' => ApiConfig::get('MAIL_FROM_ADDRESS', 'noreply@iti-erp.local'),
            'from_name' => ApiConfig::get('MAIL_FROM_NAME', 'ITI ERP'),
            'app_url' => self::appUrl(),
            'principal_email' => ApiConfig::get('EMAIL_PRINCIPAL'),
            'administrator_email' => ApiConfig::get('EMAIL_ADMINISTRATOR'),
        ];

        // Try to load PHPMailer if available
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
            if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
                $this->usePhpMailer = true;
            }
        }
    }

    /** Frontend address for links in emails. APP_ORIGIN is the same address, so APP_URL is only an override. */
    public static function appUrl(): string
    {
        return rtrim(ApiConfig::get('APP_URL') ?? ApiConfig::get('APP_ORIGIN') ?? 'http://127.0.0.1:5173', '/');
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * The same service sending from an institute's own mailbox (see InstituteMailboxApi::settings), in the
     * institute's name. Replies go to that mailbox.
     */
    public function fromMailbox(array $mailbox, string $instituteName): self
    {
        $service = clone $this;
        $service->config = [
            'host' => $mailbox['smtp_host'],
            'port' => $mailbox['smtp_encryption'] === 'ssl' ? 465 : 587,
            'username' => $mailbox['email_address'],
            'password' => $mailbox['password'],
            'encryption' => $mailbox['smtp_encryption'],
            'from_address' => $mailbox['email_address'],
            'from_name' => $instituteName,
        ] + $this->config;
        return $service;
    }

    /** Sends a test email from the mailbox to itself; false when the mail server refuses it. */
    public function sendMailboxTest(): bool
    {
        // PHP's mail() ignores the mailbox settings, so without PHPMailer the test proves nothing.
        if (!$this->usePhpMailer) return false;
        $text = "This mailbox is ready. Fee reminders and other messages to trainees will be sent from this address.\n"
            . 'यह ईमेल तैयार है। छात्रों को फीस रिमाइंडर और दूसरे संदेश इसी पते से जाएँगे।';
        return $this->send(
            [['email' => $this->config['from_address'], 'name' => $this->config['from_name']]],
            $this->config['from_name'] . ': test email',
            '<p>' . nl2br($text) . '</p>',
            $text
        );
    }

    /**
     * Name shown in an email's subject and text: the institute it is sent for, or MAIL_FROM_NAME when no
     * institute applies. The From display name always stays MAIL_FROM_NAME.
     */
    private function label(?string $instituteName): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $instituteName));
        return $name !== '' ? $name : (string) $this->config['from_name'];
    }

    /**
     * Official name of the one institute a user is active in, or null for none or several.
     */
    private function supportName(): string
    {
        return $this->config['from_name'] . ' support';
    }

    public static function instituteNameForUser(PDO $pdo, int $userId): ?string
    {
        $query = $pdo->prepare(
            "SELECT DISTINCT i.official_name FROM user_institute_roles r JOIN institutes i ON i.id = r.institute_id
             WHERE r.user_id = ? AND r.status = 'ACTIVE' LIMIT 2"
        );
        $query->execute([$userId]);
        $names = $query->fetchAll(PDO::FETCH_COLUMN);
        return count($names) === 1 ? (string) $names[0] : null;
    }

    public function isConfigured(): bool
    {
        return $this->config['host'] !== null && $this->config['username'] !== null;
    }

    /**
     * Why the last email did not go out. `unclear` is true when the mail server took it but its answer was lost, so it
     * may have arrived; `retry` is false when a second try cannot help.
     *
     * @return array{error: string, retry: bool, unclear: bool}
     */
    public function failure(): array
    {
        return $this->failure ?? ['error' => 'Email send failed', 'retry' => true, 'unclear' => false];
    }

    /**
     * Send an email using PHPMailer or native mail().
     * @param array $to [{'email' => '', 'name' => ''}]
     * @param string $subject
     * @param string $htmlBody
     * @param string $textBody
     * @param string|null $replyToEmail Optional Reply-To email address
     * @param string|null $replyToName Optional Reply-To name
     * @return bool
     */
    public function send(array $to, string $subject, string $htmlBody, string $textBody, ?string $replyToEmail = null, ?string $replyToName = null): bool
    {
        $this->failure = null;
        if (!$this->isConfigured()) {
            error_log('EmailService: SMTP not configured; email not sent');
            return false;
        }

        if ($this->usePhpMailer) {
            return $this->sendWithPhpMailer($to, $subject, $htmlBody, $textBody, $replyToEmail, $replyToName);
        }
        return $this->sendWithNativeMail($to, $subject, $htmlBody, $textBody, $replyToEmail, $replyToName);
    }

    private function sendWithPhpMailer(array $to, string $subject, string $htmlBody, string $textBody, ?string $replyToEmail = null, ?string $replyToName = null): bool
    {
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            // A student login waits for this inside a database transaction; PHPMailer's default is 5 minutes.
            $mail->Timeout = 20;
            $mail->Host = $this->config['host'];
            $mail->Port = $this->config['port'];
            $mail->SMTPAuth = true;
            $mail->Username = $this->config['username'];
            $mail->Password = $this->config['password'];
            if ($this->config['encryption'] === 'ssl') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($this->config['encryption'] === 'tls') {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            }
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($this->config['from_address'], $this->config['from_name']);
            
            // Add Reply-To if provided
            if ($replyToEmail !== null) {
                $mail->addReplyTo($replyToEmail, $replyToName ?? '');
            }
            
            foreach ($to as $recipient) {
                $mail->addAddress($recipient['email'], $recipient['name'] ?? '');
            }
            $mail->Subject = $subject;
            $mail->Body = $htmlBody;
            $mail->AltBody = $textBody;
            $mail->isHTML(true);
            return $mail->send();
        } catch (\Throwable $e) {
            error_log('EmailService PHPMailer error: ' . $e->getMessage());
            // The mail server's answer to the last command; 0 when none came.
            $code = isset($mail) ? (int) ($mail->getSMTPInstance()->getError()['smtp_code'] ?? 0) : 0;
            $unclear = $code === 0 && str_contains($e->getMessage(), 'data not accepted');
            $refused = $code >= 500 && preg_match('/recipients failed|data not accepted/', $e->getMessage()) === 1;
            $this->failure = ['error' => trim(strip_tags($e->getMessage())), 'retry' => !$unclear && !$refused, 'unclear' => $unclear];
            return false;
        }
    }

    private function sendWithNativeMail(array $to, string $subject, string $htmlBody, string $textBody, ?string $replyToEmail = null, ?string $replyToName = null): bool
    {
        $headers = [
            'From: ' . $this->config['from_name'] . ' <' . $this->config['from_address'] . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="EMAIL_BOUNDARY"',
        ];

        if ($replyToEmail !== null) {
            $replyToHeader = $replyToName ? $replyToName . ' <' . $replyToEmail . '>' : $replyToEmail;
            $headers[] = 'Reply-To: ' . $replyToHeader;
        }

        $message = '';
        $message .= '--EMAIL_BOUNDARY' . "\r\n";
        $message .= 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
        $message .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
        $message .= $textBody . "\r\n\r\n";
        $message .= '--EMAIL_BOUNDARY' . "\r\n";
        $message .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
        $message .= 'Content-Transfer-Encoding: 8bit' . "\r\n\r\n";
        $message .= $htmlBody . "\r\n\r\n";
        $message .= '--EMAIL_BOUNDARY--';

        foreach ($to as $recipient) {
            $toHeader = $recipient['name'] ? $recipient['name'] . ' <' . $recipient['email'] . '>' : $recipient['email'];
            if (!mail($toHeader, $subject, $message, implode("\r\n", $headers))) {
                error_log('EmailService native mail() failed for ' . $recipient['email']);
                return false;
            }
        }
        return true;
    }

    /**
     * Render a template with variables.
     */
    public function renderTemplate(string $templateName, array $vars): array
    {
        $templateDir = dirname(__DIR__, 2) . '/templates/emails/';
        $htmlPath = $templateDir . $templateName . '.html.php';
        $textPath = $templateDir . $templateName . '.text.php';

        if (!is_file($htmlPath) || !is_file($textPath)) {
            throw new RuntimeException("Email template not found: $templateName");
        }

        // ERP support mailbox (EMAIL_ADMINISTRATOR): for problems with the app itself, shown in every email.
        $vars['supportEmail'] = $vars['supportEmail'] ?? $this->config['administrator_email'];
        extract($vars);
        ob_start();
        include $htmlPath;
        $html = ob_get_clean();

        ob_start();
        include $textPath;
        $text = ob_get_clean();

        return ['html' => $html, 'text' => $text];
    }

    /**
     * Send password reset email.
     */
    public function sendPasswordReset(string $toEmail, string $toName, string $resetToken, int $expiryMinutes = 30, ?string $instituteName = null): bool
    {
        $label = $this->label($instituteName);
        // The code travels in the URL fragment, which browsers never send to the server (no access-log copy).
        $resetUrl = $this->config['app_url'] . '/login#reset_token=' . rawurlencode($resetToken);
        $template = $this->renderTemplate('password-reset', [
            'toName' => $toName,
            'resetUrl' => $resetUrl,
            'resetToken' => $resetToken,
            'expiryMinutes' => $expiryMinutes,
            'appName' => $label,
            'appUrl' => $this->config['app_url'],
        ]);
        // Use administrator email as Reply-To for password resets
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            $label . ': reset your password',
            $template['html'],
            $template['text'],
            $this->config['administrator_email'],
            $this->supportName()
        );
    }

    /**
     * Send Principal invitation email.
     */
    public function sendPrincipalInvitation(string $toEmail, string $toName, string $invitationToken, int $expiryHours = 24): bool
    {
        $acceptUrl = $this->config['app_url'] . '/login#invite_token=' . rawurlencode($invitationToken);
        $template = $this->renderTemplate('principal-invitation', [
            'toName' => $toName,
            'acceptUrl' => $acceptUrl,
            'invitationToken' => $invitationToken,
            'expiryHours' => $expiryHours,
            'appName' => $this->config['from_name'],
            'appUrl' => $this->config['app_url'],
        ]);
        // Use principal email as Reply-To for principal invitations
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            'Invitation to join ' . $this->config['from_name'] . ' as Principal',
            $template['html'],
            $template['text'],
            $this->config['principal_email'] ?? $this->config['administrator_email'],
            $this->config['principal_email'] !== null ? $this->config['from_name'] . ' Principal' : $this->supportName()
        );
    }

    /**
     * Send Administrator invitation email (created by Principal).
     */
    public function sendAdministratorInvitation(string $toEmail, string $toName, string $username, string $temporaryPassword, string $loginUrl, ?string $instituteName = null): bool
    {
        $label = $this->label($instituteName);
        $template = $this->renderTemplate('administrator-invitation', [
            'toName' => $toName,
            'username' => $username,
            'temporaryPassword' => $temporaryPassword,
            'loginUrl' => $loginUrl,
            'appName' => $label,
            'appUrl' => $this->config['app_url'],
        ]);
        // Use administrator email as Reply-To for administrator invitations
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            $label . ': your ITI ERP Administrator account',
            $template['html'],
            $template['text'],
            $this->config['administrator_email'],
            $this->supportName()
        );
    }

    /** Send a trainee the balance of their fee account, in the college's wording (ReminderMessageApi). Call it on fromMailbox(), so it comes from the college. */
    public function sendFeeReminder(string $toEmail, string $toName, string $applicationNumber, string $balance, ?string $dueDate, string $message, ?string $instituteName = null): bool
    {
        $label = $this->label($instituteName);
        $template = $this->renderTemplate('fee-reminder', [
            'message' => strtr($message, ['{name}' => $toName, '{amount}' => 'Rs. ' . $balance, '{institute}' => $label]),
            'applicationNumber' => $applicationNumber,
            'balance' => $balance,
            'dueDate' => $dueDate === null ? null : (new DateTimeImmutable($dueDate))->format('d/m/Y'),
            'appName' => $label,
            'appUrl' => $this->config['app_url'],
        ]);
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            $label . ': fee reminder',
            $template['html'],
            $template['text']
        );
    }

    /** Send a trainee a notice, invitation or other message of the college. Call it on fromMailbox(), so it comes from the college. */
    public function sendNotice(string $toEmail, string $toName, string $subject, string $message, ?string $instituteName = null): bool
    {
        $label = $this->label($instituteName);
        $template = $this->renderTemplate('notice', ['subject' => $subject, 'message' => $message, 'appName' => $label]);
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            $label . ': ' . $subject,
            $template['html'],
            $template['text']
        );
    }

    /**
     * Send a student portal activation link. The student chooses their own password on activation;
     * the institute creator never receives the password or this token.
     */
    public function sendStudentActivation(string $toEmail, string $toName, string $username, string $activationToken, int $expiryHours = 24, ?string $instituteName = null): bool
    {
        $label = $this->label($instituteName);
        // The code travels in the URL fragment, which browsers never send to the server.
        $activationUrl = $this->config['app_url'] . '/login#invite_token=' . rawurlencode($activationToken);
        $template = $this->renderTemplate('student-activation', [
            'toName' => $toName,
            'username' => $username,
            'activationUrl' => $activationUrl,
            'expiryHours' => $expiryHours,
            'appName' => $label,
            'appUrl' => $this->config['app_url'],
        ]);
        return $this->send(
            [['email' => $toEmail, 'name' => $toName]],
            $label . ': activate your student account',
            $template['html'],
            $template['text'],
            $this->config['administrator_email'],
            $this->supportName()
        );
    }
}
