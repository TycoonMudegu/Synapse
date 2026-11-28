<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Env;
use App\Core\HttpException;
use App\Http\HttpClient;
use App\Repositories\ActivityRepository;
use App\Repositories\IntegrationRepository;
use App\Repositories\ProfileRepository;
use App\Repositories\SettingsRepository;
use App\Services\Documents\DocumentService;
use App\Services\Security\Crypto;
use App\Services\Security\GoogleOAuthConfig;

final class GmailService
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function __construct(private readonly HttpClient $http = new HttpClient()) {}

    public function configured(): bool
    {
        return GoogleOAuthConfig::clientId() !== '' &&
            GoogleOAuthConfig::clientSecret() !== '' &&
            Env::get('GOOGLE_REDIRECT_URI') !== '';
    }

    public function authorizationUrl(int $userId): string
    {
        if (!$this->configured()) {
            throw new HttpException(
                'Configure Google OAuth credentials and GOOGLE_REDIRECT_URI in the server environment first.',
            );
        }
        $settings = (new SettingsRepository())->get($userId, 'gmail');
        $scopes = ['openid', 'email', 'https://www.googleapis.com/auth/gmail.send'];
        if ($settings['monitor_enabled'] || $settings['response_tracking']) {
            $scopes[] = 'https://www.googleapis.com/auth/gmail.readonly';
        }
        $_SESSION['google_oauth'] = [
            'state' => bin2hex(random_bytes(32)),
            'user_id' => $userId,
            'expires' => time() + 600,
            'scopes' => implode(' ', $scopes),
            'redirect_uri' => Env::get('GOOGLE_REDIRECT_URI'),
        ];
        return 'https://accounts.google.com/o/oauth2/v2/auth?' .
            http_build_query([
                'client_id' => GoogleOAuthConfig::clientId(),
                'redirect_uri' => Env::get('GOOGLE_REDIRECT_URI'),
                'response_type' => 'code',
                'scope' => implode(' ', $scopes),
                'state' => $_SESSION['google_oauth']['state'],
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
            ]);
    }

    public function callback(int $userId, string $state, string $code): void
    {
        $pending = $_SESSION['google_oauth'] ?? [];
        unset($_SESSION['google_oauth']);
        if (
            $state === '' ||
            !hash_equals($pending['state'] ?? '', $state) ||
            ($pending['user_id'] ?? 0) !== $userId ||
            ($pending['expires'] ?? 0) < time() ||
            $code === ''
        ) {
            throw new HttpException(
                'The Gmail connection request expired or was rejected. Connect again.',
                400,
            );
        }
        $tokens = $this->tokenRequest([
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $pending['redirect_uri'] ?? Env::get('GOOGLE_REDIRECT_URI'),
        ]);
        if (empty($tokens['access_token']) || empty($tokens['refresh_token'])) {
            throw new HttpException(
                'Google did not grant offline access. Reconnect and grant the requested permissions.',
            );
        }
        $scopes = $tokens['scope'] ?? '';
        if (!str_contains($scopes, 'gmail.send')) {
            throw new HttpException('Gmail sending permission was not granted.');
        }
        $identity = $this->http->json(
            'GET',
            'https://www.googleapis.com/oauth2/v3/userinfo',
            headers: ['Authorization: Bearer ' . $tokens['access_token']],
        );
        if (empty($identity['email']) || empty($identity['email_verified'])) {
            throw new HttpException('Google did not return a verified sending identity.');
        }
        $tokens['expires_at'] = time() + (int) ($tokens['expires_in'] ?? 3600);
        (new IntegrationRepository())->connect(
            $userId,
            $identity['email'],
            Crypto::encrypt(json_encode($tokens, JSON_THROW_ON_ERROR)),
            $scopes,
        );
        (new ActivityRepository())->log(
            $userId,
            'gmail.connected',
            'Connected the Gmail sending account.',
        );
        if (str_contains($scopes, 'gmail.readonly')) {
            (new \App\Repositories\QueueRepository())->enqueue($userId, 'gmail_sync');
        }
    }

    private function tokenRequest(array $data): array
    {
        $response = $this->http->request(
            'POST',
            'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                ...$data,
                'client_id' => GoogleOAuthConfig::clientId(),
                'client_secret' => GoogleOAuthConfig::clientSecret(),
            ]),
        );
        $result = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($result) || empty($result['access_token'])) {
            throw new HttpException(
                'Google authentication failed. Reconnect Gmail and verify the OAuth configuration.',
            );
        }
        return $result;
    }

    private function token(int $userId): string
    {
        $repository = new IntegrationRepository();
        $connection =
            $repository->connection($userId) ??
            throw new HttpException('Connect Gmail in Settings first.');
        $tokens = json_decode(
            Crypto::decrypt($connection['encrypted_tokens']),
            true,
            64,
            JSON_THROW_ON_ERROR,
        );
        if (($tokens['expires_at'] ?? 0) < time() + 60) {
            $fresh = $this->tokenRequest([
                'grant_type' => 'refresh_token',
                'refresh_token' => $tokens['refresh_token'],
            ]);
            $tokens = array_replace($tokens, $fresh, [
                'expires_at' => time() + (int) ($fresh['expires_in'] ?? 3600),
            ]);
            $repository->tokens(
                $userId,
                Crypto::encrypt(json_encode($tokens, JSON_THROW_ON_ERROR)),
            );
        }
        return $tokens['access_token'];
    }

    public function disconnect(int $userId): void
    {
        $repository = new IntegrationRepository();
        $connection = $repository->connection($userId);
        $revoked = true;
        if ($connection) {
            $tokens = json_decode(
                Crypto::decrypt($connection['encrypted_tokens']),
                true,
                64,
                JSON_THROW_ON_ERROR,
            );
            try {
                $result = $this->http->request(
                    'POST',
                    'https://oauth2.googleapis.com/revoke',
                    ['Content-Type: application/x-www-form-urlencoded'],
                    http_build_query([
                        'token' => $tokens['refresh_token'] ?? $tokens['access_token'],
                    ]),
                );
                $revoked = $result['status'] === 200;
            } catch (\Throwable) {
                $revoked = false;
            }
        }
        $repository->disconnect($userId);
        (new \App\Services\Discovery\SourcePresetService())->refreshEmailHealth($userId);
        (new ActivityRepository())->log(
            $userId,
            'gmail.disconnected',
            'Removed stored Gmail credentials.',
        );
        if (!$revoked) {
            throw new HttpException(
                'Gmail is disconnected locally. Google revocation failed; remove Synapse access from your Google account permissions.',
            );
        }
    }

    public function send(
        int $userId,
        string $recipient,
        string $subject,
        string $body,
        array $documents = [],
        ?string $messageKey = null,
    ): array {
        $connection =
            (new IntegrationRepository())->connection($userId) ??
            throw new HttpException('Connect Gmail first.');
        $signature = (new SettingsRepository())->get($userId, 'gmail')['signature'];
        $mime = $this->mime(
            $connection['account_email'],
            $recipient,
            $subject,
            $body . ($signature !== '' ? "\n\n" . $signature : ''),
            $documents,
            $messageKey,
            $documents !== [] ? (new ProfileRepository())->get($userId)['full_name'] ?? '' : '',
        );
        $response = $this->http->json(
            'POST',
            self::API . '/messages/send',
            ['raw' => rtrim(strtr(base64_encode($mime), '+/', '-_'), '=')],
            ['Authorization: Bearer ' . $this->token($userId)],
        );
        if (empty($response['id'])) {
            throw new HttpException(
                'Gmail did not return a submission confirmation. Check Sent before taking further action.',
            );
        }
        return $response;
    }

    public function mime(
        string $from,
        string $to,
        string $subject,
        string $body,
        array $documents,
        ?string $key,
        string $applicantName = '',
    ): string {
        foreach ([$from, $to, $subject] as $header) {
            if (preg_match('/[\r\n\x00]/', $header)) {
                throw new HttpException('Email headers cannot contain line breaks.');
            }
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException('A valid sender and recipient are required.');
        }
        $boundary = 'jobflow_' . bin2hex(random_bytes(20));
        $headers = [
            'From: ' . $from,
            'To: ' . $to,
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Message-ID: <' . ($key ?? bin2hex(random_bytes(24))) . '@jobflow.local>',
            'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        ];
        $parts = [
            implode("\r\n", $headers),
            '',
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($body)),
        ];
        foreach ($documents as $document) {
            $extension = pathinfo($document['storage_path'], PATHINFO_EXTENSION);
            $label = match ($document['kind'] ?? '') {
                'master_cv', 'tailored_cv' => 'CV',
                'cover_letter' => 'Cover Letter',
                default => '',
            };
            $filename =
                trim($applicantName) !== '' && $label !== ''
                    ? trim($applicantName) . ' ' . $label . '.' . $extension
                    : $document['name'] ?? 'Document.' . $extension;
            $filename = trim(
                (string) preg_replace(
                    '/[\x00-\x1F\x7F]/u',
                    ' ',
                    basename(str_replace('\\', '/', $filename)),
                ),
            );
            $filename = $filename !== '' ? $filename : 'Document.' . $extension;
            $parts = [
                ...$parts,
                '--' . $boundary,
                'Content-Type: ' . $document['mime_type'],
                'Content-Disposition: attachment; ' . $this->filenameParameter($filename),
                'Content-Transfer-Encoding: base64',
                '',
                chunk_split(
                    base64_encode((new \App\Services\Documents\DocumentStorage())->read($document)),
                ),
            ];
        }
        $parts[] = '--' . $boundary . '--';
        return implode("\r\n", $parts);
    }

    private function filenameParameter(string $filename): string
    {
        if (!preg_match('/[^\x20-\x7E]/', $filename)) {
            return 'filename="' . addcslashes($filename, '\\"') . '"';
        }
        // RFC 2231 preserves Unicode names and folds long parameters without splitting characters.
        $chunks = mb_str_split($filename, 18, 'UTF-8');
        if (count($chunks) === 1) {
            return "filename*=UTF-8''" . rawurlencode($filename);
        }
        $parameters = [];
        foreach ($chunks as $index => $chunk) {
            $parameters[] =
                'filename*' .
                $index .
                '*=' .
                ($index === 0 ? "UTF-8''" : '') .
                rawurlencode($chunk);
        }
        return implode(";\r\n ", $parameters);
    }

    public function sync(int $userId, ?int $sourceId = null): int
    {
        $repository = new IntegrationRepository();
        $connection =
            $repository->connection($userId) ?? throw new HttpException('Connect Gmail first.');
        if (!str_contains($connection['scopes'], 'gmail.readonly')) {
            throw new HttpException(
                'Enable monitoring and reconnect Gmail to grant read-only permission.',
            );
        }
        $settings = (new SettingsRepository())->get($userId, 'gmail');
        $headers = ['Authorization: Bearer ' . $this->token($userId)];
        $messages = [];
        $emailSources =
            $sourceId !== null
                ? [(new \App\Repositories\SourceRepository())->get($userId, $sourceId)]
                : (new \App\Repositories\SourceRepository())->emailSources($userId);
        if ($sourceId !== null) {
            if (
                $emailSources[0]['adapter'] !== 'email_alert' ||
                !$emailSources[0]['permission_confirmed']
            ) {
                throw new HttpException('Select a permitted email-alert source.');
            }
            $settings['monitor_enabled'] = true;
            $settings['response_tracking'] = false;
            $settings['alert_query'] = '';
        }
        $siteQuery = \App\Services\Discovery\SourceCatalog::gmailQuery($emailSources);
        $queries = array_filter([trim($settings['alert_query']), $siteQuery]);
        $alertQuery = implode(' OR ', array_map(static fn($query) => '(' . $query . ')', $queries));
        if ($settings['response_tracking']) {
            foreach ($repository->threads($userId) as $thread) {
                $data = $this->http->json(
                    'GET',
                    self::API .
                        '/threads/' .
                        rawurlencode($thread['provider_thread_id']) .
                        '?format=full',
                    headers: $headers,
                );
                foreach ($data['messages'] ?? [] as $message) {
                    $messages[$message['id']] = [$message, (int) $thread['id']];
                }
            }
        }
        if ($settings['monitor_enabled'] && $alertQuery !== '') {
            $listing = $this->http->json(
                'GET',
                self::API .
                    '/messages?' .
                    http_build_query([
                        'q' => '(' . $alertQuery . ') newer_than:30d -in:sent',
                        'maxResults' => 50,
                    ]),
                headers: $headers,
            );
            foreach ($listing['messages'] ?? [] as $item) {
                $messages[$item['id']] = [
                    $this->http->json(
                        'GET',
                        self::API . '/messages/' . rawurlencode($item['id']) . '?format=full',
                        headers: $headers,
                    ),
                    $messages[$item['id']][1] ?? null,
                ];
            }
        }
        if ($settings['monitor_enabled'] && $siteQuery !== '') {
            (new \App\Repositories\SourceRepository())->emailHealth($userId, 'connected');
        }
        $count = 0;
        foreach ($messages as [$message, $applicationId]) {
            if (in_array('SENT', $message['labelIds'] ?? [], true)) {
                continue;
            }
            $values = [];
            foreach ($message['payload']['headers'] ?? [] as $header) {
                $values[strtolower($header['name'])] = $header['value'];
            }
            $body = $this->messageBody($message['payload'] ?? []);
            $matchedSources = [];
            $alertNeedsReview = false;
            if (!$applicationId) {
                foreach ($emailSources as $source) {
                    if (
                        \App\Services\Discovery\SourceCatalog::senderMatches(
                            $values['from'] ?? '',
                            $source['preset_key'],
                        )
                    ) {
                        $urls = (new \App\Services\Discovery\EmailAlertParser())->urls(
                            $body,
                            $source['preset_key'],
                        );
                        if ($urls) {
                            $matchedSources[] = [$source, $urls];
                        } elseif (
                            preg_match(
                                '/\b(?:jobs?|vacanc\w*|opportunit\w*|recommendations?|matches|roles?|positions?|hiring)\b/iu',
                                $values['subject'] ?? '',
                            )
                        ) {
                            $alertNeedsReview = true;
                        }
                    }
                }
                if (
                    trim($settings['alert_query']) === '' &&
                    $matchedSources === [] &&
                    !$alertNeedsReview
                ) {
                    continue;
                }
            }
            $type = $applicationId
                ? 'response'
                : ($alertNeedsReview && !$matchedSources
                    ? 'job_alert_needs_review'
                    : 'job_alert');
            if (
                $applicationId &&
                preg_match('/\binterview\b/i', ($values['subject'] ?? '') . ' ' . $body)
            ) {
                $type = 'interview_needs_review';
            }
            $stored = $repository->storeMessage($userId, [
                'application_id' => $applicationId,
                'gmail_id' => $message['id'],
                'thread_id' => $message['threadId'],
                'sender' => $values['from'] ?? '',
                'subject' => $values['subject'] ?? '(No subject)',
                'body' => mb_substr($body, 0, 100000),
                'snippet' => $message['snippet'] ?? '',
                'message_type' => $type,
                'has_attachments' => $this->hasAttachments($message['payload'] ?? []),
                'received_at' => date(
                    'Y-m-d H:i:s',
                    (int) ($message['internalDate'] ?? time() * 1000) / 1000,
                ),
            ]);
            foreach ($matchedSources as [$source, $urls]) {
                $messageId = $repository->messageId($userId, $message['id']);
                if ($messageId > 0) {
                    (new \App\Repositories\AlertRepository())->capture(
                        $userId,
                        $source,
                        $messageId,
                        ($values['subject'] ?? '') . "\n\n" . $body,
                        $urls,
                    );
                }
            }
            if ($stored) {
                $count++;
                (new ActivityRepository())->notify(
                    $userId,
                    'email',
                    $type === 'interview_needs_review'
                        ? 'Possible interview invitation'
                        : 'New application-related email',
                    mb_substr($values['subject'] ?? '', 0, 200),
                    '/inbox',
                );
            }
        }
        $repository->syncTime($userId);
        if (
            $emailSources &&
            $settings['monitor_enabled'] &&
            !(new SettingsRepository())->get($userId, 'automation')['paused']
        ) {
            (new \App\Repositories\QueueRepository())->enqueue($userId, 'discovery');
        }
        return $count;
    }

    private function messageBody(array $part): string
    {
        $content = '';
        if (
            isset($part['body']['data']) &&
            in_array($part['mimeType'] ?? '', ['text/plain', 'text/html'], true)
        ) {
            $decoded = base64_decode(strtr($part['body']['data'], '-_', '+/')) ?: '';
            $content =
                $part['mimeType'] === 'text/html'
                    ? (new \App\Services\Discovery\EmailAlertParser())->htmlToText($decoded)
                    : $decoded;
        }
        foreach ($part['parts'] ?? [] as $child) {
            $content .= "\n" . $this->messageBody($child);
        }
        return trim($content);
    }

    private function hasAttachments(array $part): bool
    {
        if (!empty($part['filename'])) {
            return true;
        }
        foreach ($part['parts'] ?? [] as $child) {
            if ($this->hasAttachments($child)) {
                return true;
            }
        }
        return false;
    }
}
