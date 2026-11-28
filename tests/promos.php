<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require BASE_PATH . '/scripts/migrate.php';

use App\Core\Database;
use App\Repositories\AccountRepository;
use App\Repositories\PromoCodeRepository;
use App\Repositories\UserRepository;

$db = Database::connection();
$tag = bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(20));
$accounts = [];
$cookies = [];
$server = null;
$passed = 0;
$label = 'Promo fixture ' . $tag;
$runtime = BASE_PATH . '/tests/.runtime';
if (!is_dir($runtime)) {
    mkdir($runtime, 0700, true);
}

function promo_check(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
    echo 'PASS ' . $message . PHP_EOL;
}

function promo_http(string $client, string $path, ?array $data = null): array
{
    global $base, $cookies, $runtime;
    $cookies[$client] ??= tempnam($runtime, 'promo-cookie-');
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $cookies[$client],
        CURLOPT_COOKIEJAR => $cookies[$client],
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($data !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
    }
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }
    return [
        'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'body' => $body,
        'json' => json_decode($body, true),
    ];
}

function promo_row(int $id): array
{
    foreach ((new PromoCodeRepository())->forAdmin() as $row) {
        if ((int) $row['id'] === $id) {
            return $row;
        }
    }
    throw new RuntimeException('Missing promo fixture.');
}

try {
    foreach (['admin', 'user', 'other'] as $role) {
        $accounts[$role] = (new UserRepository())->create(
            'Promo fixture',
            'promo-admin-' . $role . '-' . $tag . '@example.test',
            $password,
        );
        (new AccountRepository())->complete($accounts[$role]);
    }
    $db->prepare('UPDATE users SET is_admin = 1 WHERE id = ?')->execute([$accounts['admin']]);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) {
        throw new RuntimeException('Could not reserve an HTTP test port: ' . $error);
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://' . $address;
    // Inherit the environment directly: proc_open's explicit env array drops empty values,
    // which would let .env restore live provider credentials and the wrong DB password.
    putenv('APP_URL=' . $base);
    putenv('SESSION_SECURE=false');
    $server = proc_open(
        [PHP_BINARY, '-S', $address, '-t', 'Public', 'Public/router.php'],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $runtime . '/promo-http.log', 'a'],
            2 => ['file', $runtime . '/promo-http.log', 'a'],
        ],
        $pipes,
        BASE_PATH,
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the HTTP test server.');
    }
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($ready) {
            fclose($ready);
            break;
        }
        usleep(100000);
    }
    $csrf = [];
    foreach (['admin', 'user', 'other'] as $role) {
        $token = promo_http($role, '/api/auth/csrf')['json']['csrf_token'];
        $response = promo_http($role, '/login', [
            '_csrf' => $token,
            'email' => 'promo-admin-' . $role . '-' . $tag . '@example.test',
            'password' => $password,
        ]);
        promo_check($response['status'] === 200, $role . ' fixture can sign in');
        $csrf[$role] = promo_http($role, '/api/auth/csrf')['json']['csrf_token'];
    }
    $code = 'INVITE-' . strtoupper($tag);
    $input = [
        '_csrf' => $csrf['admin'],
        'code' => strtolower($code),
        'label' => $label,
        'enabled' => '1',
        'max_redemptions' => '1',
    ];
    promo_check(
        promo_http('guest', '/api/admin/promos', $input)['status'] === 401,
        'promo creation requires sign-in',
    );
    promo_check(
        promo_http('user', '/admin?tab=promos')['status'] === 403,
        'ordinary users cannot view promo administration',
    );
    promo_check(
        promo_http('user', '/api/admin/promos', array_replace($input, ['_csrf' => $csrf['user']]))[
            'status'
        ] === 403,
        'ordinary users cannot create promo codes',
    );
    $withoutCsrf = $input;
    unset($withoutCsrf['_csrf']);
    promo_check(
        promo_http('admin', '/api/admin/promos', $withoutCsrf)['status'] === 403,
        'promo creation requires a valid CSRF token',
    );
    $response = promo_http('admin', '/api/admin/promos', $input);
    promo_check(
        $response['status'] === 200 && $response['json']['ok'],
        'administrator creates a lifetime promo through the real endpoint',
    );
    parse_str(parse_url($response['json']['redirect'], PHP_URL_QUERY), $redirect);
    $id = (int) $redirect['promo'];
    $stored = $db->query('SELECT * FROM promo_codes WHERE id = ' . $id)->fetch();
    promo_check(
        $stored['code_hash'] === hash('sha256', $code) && !in_array($code, $stored, true),
        'creation stores only the normalized code hash',
    );
    promo_check(
        !array_key_exists('code_hash', promo_row($id)),
        'admin listing does not expose code hashes',
    );
    promo_check(
        promo_http('admin', '/api/admin/promos', $input)['status'] === 409,
        'duplicate codes are rejected regardless of letter case',
    );
    foreach (
        [
            ['code' => 'a b!'],
            ['code' => str_repeat('A', 65)],
            ['code' => ['invalid']],
            ['label' => ''],
            ['label' => str_repeat('x', 151)],
            ['max_redemptions' => '0'],
            ['max_redemptions' => '-1'],
            ['max_redemptions' => '1.5'],
            ['max_redemptions' => '1e2'],
            ['max_redemptions' => '4294967296'],
            ['expires_at' => '2030-02-30T12:00'],
            ['expires_at' => '2030-01-01T24:00'],
            ['expires_at' => '2030-01-01'],
            ['enabled' => 'yes'],
        ]
        as $invalid
    ) {
        promo_check(
            promo_http('admin', '/api/admin/promos', array_replace($input, $invalid))['status'] ===
                422,
            'invalid ' . array_key_first($invalid) . ' is rejected',
        );
    }
    promo_check(promo_row($id)['status'] === 'Active', 'available codes are shown as active');
    $redeem = ['_csrf' => $csrf['user'], 'code' => '  ' . strtolower($code) . '  '];
    promo_check(
        promo_http('user', '/api/billing/promo', $redeem)['status'] === 200 &&
            (new AccountRepository())->membership($accounts['user'])['plan'] === 'lifetime',
        'new admin-created code redeems as lifetime Plus',
    );
    promo_http('user', '/api/billing/promo', $redeem);
    promo_check(
        (int) promo_row($id)['redemption_count'] === 1 &&
            promo_row($id)['status'] === 'Fully redeemed',
        'repeat redemption counts once and the usage limit is visible',
    );
    promo_check(
        promo_http('other', '/api/billing/promo', ['_csrf' => $csrf['other'], 'code' => $code])[
            'status'
        ] === 422 && !(new AccountRepository())->membership($accounts['other'])['active'],
        'exhausted code cannot grant another account access',
    );
    foreach (['/api/admin/promos/' . $id, '/api/admin/promos/' . $id . '/enabled'] as $path) {
        promo_check(
            promo_http('user', $path, ['_csrf' => $csrf['user'], 'enabled' => '0'])['status'] ===
                403,
            'ordinary users cannot edit or disable a promo',
        );
        promo_check(
            promo_http('admin', $path, ['enabled' => '0'])['status'] === 403,
            'editing and availability changes require CSRF',
        );
    }
    $update = [
        '_csrf' => $csrf['admin'],
        'label' => $label . ' <script>alert(1)</script>',
        'enabled' => '1',
        'max_redemptions' => '',
        'expires_at' => '2037-11-28T16:30',
        'code' => 'REPLACEMENT',
    ];
    promo_check(
        promo_http('admin', '/api/admin/promos/' . $id, $update)['status'] === 200,
        'administrator can edit label, expiry and redemption limit',
    );
    $record = (new PromoCodeRepository())->get($id);
    promo_check(
        $record['expires_at'] === '2037-11-28 16:30:00' &&
            $record['max_redemptions'] === null &&
            promo_row($id)['status'] === 'Active',
        'expiry is stored in EAT and blank limits restore unlimited use',
    );
    promo_check(
        $db->query('SELECT code_hash FROM promo_codes WHERE id = ' . $id)->fetchColumn() ===
            hash('sha256', $code),
        'editing metadata preserves the original code',
    );
    $html = promo_http('admin', '/admin?tab=promos&promo=' . $id);
    promo_check(
        $html['status'] === 200 &&
            str_contains($html['body'], '<h1>Promo codes</h1>') &&
            str_contains($html['body'], 'Save changes') &&
            str_contains($html['body'], '2037-11-28T16:30'),
        'admin promo section renders the saved form and navigation',
    );
    promo_check(
        !str_contains($html['body'], $code) &&
            !str_contains($html['body'], hash('sha256', $code)) &&
            str_contains($html['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'),
        'promo page escapes labels and keeps code material private',
    );
    promo_check(
        promo_http('admin', '/api/admin/promos/' . $id . '/enabled', [
            '_csrf' => $csrf['admin'],
            'enabled' => '0',
        ])['status'] === 200 && promo_row($id)['status'] === 'Disabled',
        'administrator can disable a code',
    );
    promo_check(
        promo_http('other', '/api/billing/promo', ['_csrf' => $csrf['other'], 'code' => $code])[
            'status'
        ] === 422 &&
            (new AccountRepository())->membership($accounts['user'])['plan'] === 'lifetime',
        'disabled codes block new use while existing lifetime access remains',
    );
    promo_check(
        promo_http('admin', '/api/admin/promos/' . $id . '/enabled', [
            '_csrf' => $csrf['admin'],
            'enabled' => '1',
        ])['status'] === 200 && promo_row($id)['status'] === 'Active',
        'administrator can enable a code again',
    );
    promo_http(
        'admin',
        '/api/admin/promos/' . $id,
        array_replace($update, ['expires_at' => '2000-01-01T00:00']),
    );
    promo_check(
        promo_row($id)['status'] === 'Expired' &&
            promo_http('other', '/api/billing/promo', ['_csrf' => $csrf['other'], 'code' => $code])[
                'status'
            ] === 422,
        'expired code has the correct status and cannot redeem',
    );
    promo_http('admin', '/api/admin/promos/' . $id, array_replace($update, ['expires_at' => '']));
    promo_check(
        (new PromoCodeRepository())->get($id)['expires_at'] === null,
        'administrator can remove an expiry date',
    );
    promo_check(
        promo_http('admin', '/api/admin/promos/0', $update)['status'] === 404 &&
            promo_http('admin', '/api/admin/promos/0/enabled', [
                '_csrf' => $csrf['admin'],
                'enabled' => '1',
            ])['status'] === 404,
        'missing promo updates return not found',
    );
    $count = $db->prepare('SELECT COUNT(*) FROM promo_codes WHERE label LIKE ?');
    $count->execute([$label . '%']);
    promo_check(
        (int) $count->fetchColumn() === 1,
        'rejected requests leave no partial or duplicate promo codes',
    );
    echo $passed . " promo administration checks passed.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $db->prepare(
        'DELETE FROM promo_redemptions WHERE promo_code_id IN (SELECT id FROM promo_codes WHERE label LIKE ?)',
    )->execute([$label . '%']);
    $db->prepare('DELETE FROM promo_codes WHERE label LIKE ?')->execute([$label . '%']);
    foreach ($accounts as $userId) {
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    }
    foreach ($cookies as $cookie) {
        @unlink($cookie);
    }
}
