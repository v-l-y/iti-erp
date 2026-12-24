<?php
declare(strict_types=1);

/**
 * Sends one fee reminder from a college's own SMS account (Fast2SMS, DLT route) or WhatsApp number (Meta Cloud API).
 * Both send a template approved beforehand, whose two blanks are the trainee's name and the amount.
 */
final class MessageGateway
{
    /** A DLT template blank takes at most 30 characters. */
    private const MAX_NAME = 30;

    /**
     * `retry` is true only when the message certainly did not leave. After a lost answer it may have, and a second
     * try could send and charge it twice.
     *
     * @param array{sender_id: string, template_id: string, template_language: ?string, secret: string} $sender
     * @return array{sent: bool, retry: bool, error: ?string}
     */
    public static function send(string $channel, array $sender, string $mobile, string $name, string $amount): array
    {
        // Fast2SMS separates the blanks with "|"; WhatsApp refuses line breaks inside one.
        $name = trim(preg_replace('/[|\s]+/u', ' ', $name));
        preg_match('/\A.{0,' . self::MAX_NAME . '}/us', $name, $short);
        $name = trim($short[0]);
        if ($channel === 'SMS') {
            return self::post(ApiConfig::get('SMS_API_URL', 'https://www.fast2sms.com/dev/bulkV2'), 'authorization: ' . $sender['secret'], [
                'route' => 'dlt',
                'sender_id' => $sender['sender_id'],
                'message' => $sender['template_id'],
                'variables_values' => $name . '|' . $amount,
                'numbers' => $mobile,
            ], static fn(array $answer): bool => ($answer['return'] ?? false) === true);
        }
        $text = static fn(string $value): array => ['type' => 'text', 'text' => $value];
        return self::post(
            rtrim(ApiConfig::get('WHATSAPP_API_URL', 'https://graph.facebook.com/v24.0'), '/') . '/' . $sender['sender_id'] . '/messages',
            'Authorization: Bearer ' . $sender['secret'],
            [
                'messaging_product' => 'whatsapp',
                'to' => '91' . $mobile,
                'type' => 'template',
                'template' => [
                    'name' => $sender['template_id'],
                    'language' => ['code' => $sender['template_language']],
                    'components' => [['type' => 'body', 'parameters' => [$text($name), $text($amount)]]],
                ],
            ],
            static fn(array $answer): bool => isset($answer['messages'][0]['id'])
        );
    }

    /** @return array{sent: bool, retry: bool, error: ?string} */
    private static function post(string $url, string $authorization, array $body, callable $accepted): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [$authorization, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($curl);
        $failure = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($response === false) {
            return ['sent' => false, 'retry' => in_array($failure, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true), 'error' => 'No answer from the message service: ' . curl_strerror($failure)];
        }
        $answer = json_decode($response, true);
        $answer = is_array($answer) ? $answer : [];
        if ($status < 300 && $accepted($answer)) return ['sent' => true, 'retry' => false, 'error' => null];
        // Fast2SMS explains a refusal in `message` (text or list), Meta in `error.message`.
        $reason = $answer['error']['message'] ?? $answer['message'] ?? '';
        $reason = is_array($reason) ? implode(' ', array_filter($reason, is_string(...))) : (string) $reason;
        preg_match('/\A.{0,300}/us', trim(preg_replace('/\s+/', ' ', $reason)), $short);
        return ['sent' => false, 'retry' => $status === 429, 'error' => ($short[0] ?? '') !== '' ? $short[0] : "The message service answered {$status}."];
    }
}
