<?php
declare(strict_types=1);

/**
 * Sends one message from a college's own SMS account (Fast2SMS, DLT route) or WhatsApp number (Meta Cloud API).
 * Both send a template approved beforehand, with its blanks filled in.
 */
final class MessageGateway
{
    /** Letters in one blank: DLT allows 30; Meta allows 1024 in the whole message. */
    private const MAX_VALUE = ['SMS' => 30, 'WHATSAPP' => 500];

    /**
     * `retry` is true only when the message certainly did not leave. `unclear` is true when it may have left although
     * no clear answer came back: a second try could send and charge it twice.
     *
     * @param array{sender_id: string, template_id: string, template_language: ?string, secret: string} $sender
     * @param list<string> $values the blanks of the template, in order
     * @return array{sent: bool, retry: bool, unclear: bool, error: ?string}
     */
    public static function send(string $channel, array $sender, string $mobile, array $values): array
    {
        // Fast2SMS separates the blanks with "|"; WhatsApp refuses line breaks inside one.
        $values = array_map(static function (string $value) use ($channel): string {
            preg_match('/\A.{0,' . self::MAX_VALUE[$channel] . '}/us', trim(preg_replace('/[|\s]+/u', ' ', $value)), $short);
            return trim($short[0]);
        }, $values);
        if ($channel === 'SMS') {
            return self::post(ApiConfig::get('SMS_API_URL', 'https://www.fast2sms.com/dev/bulkV2'), 'authorization: ' . $sender['secret'], [
                'route' => 'dlt',
                'sender_id' => $sender['sender_id'],
                'message' => $sender['template_id'],
                'variables_values' => implode('|', $values),
                'numbers' => $mobile,
            ], static fn(array $answer): bool => ($answer['return'] ?? false) === true);
        }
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
                    // A template without blanks has no parameters to pass.
                    'components' => $values === [] ? [] : [['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => $value], $values)]],
                ],
            ],
            static fn(array $answer): bool => isset($answer['messages'][0]['id'])
        );
    }

    /** @return array{sent: bool, retry: bool, unclear: bool, error: ?string} */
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
            $neverLeft = in_array($failure, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
            return ['sent' => false, 'retry' => $neverLeft, 'unclear' => !$neverLeft, 'error' => 'No answer from the message service: ' . curl_strerror($failure)];
        }
        $answer = json_decode($response, true);
        $unclear = $status >= 500 || ($status < 300 && !is_array($answer));
        $answer = is_array($answer) ? $answer : [];
        if ($status < 300 && $accepted($answer)) return ['sent' => true, 'retry' => false, 'unclear' => false, 'error' => null];
        // Fast2SMS explains a refusal in `message` (text or list), Meta in `error.message`.
        $reason = $answer['error']['message'] ?? $answer['message'] ?? '';
        $reason = is_array($reason) ? implode(' ', array_filter($reason, is_string(...))) : (string) $reason;
        preg_match('/\A.{0,300}/us', trim(preg_replace('/\s+/', ' ', $reason)), $short);
        return ['sent' => false, 'retry' => $status === 429, 'unclear' => $unclear, 'error' => ($short[0] ?? '') !== '' ? $short[0] : "The message service answered {$status}."];
    }
}
