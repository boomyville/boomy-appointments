<?php
declare(strict_types=1);

/*
 * Passkey (WebAuthn) sign-in for admin accounts.
 * Passkeys are "discoverable", so no email is typed at sign-in: the device says which account it is.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/webauthn/WebAuthn.php';

use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;

const PASSKEY_CHALLENGE_SECONDS = 300;
const PASSKEY_MAX_PER_USER = 10;

init_session();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function passkey_respond(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

/** The domain passkeys are bound to: the Root URL's host when it matches this request, else the request's host. */
function passkey_rp_id(): string
{
    $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $configured = strtolower((string) parse_url(trim((string) get_setting('root_url', '')), PHP_URL_HOST));
    if ($configured !== '' && ($host === $configured || str_ends_with($host, '.' . $configured))) {
        return $configured;
    }
    return $host !== '' ? $host : 'localhost';
}

function passkey_server(): WebAuthn
{
    // 'none' attestation: we do not care which make of device holds the key
    return new WebAuthn(get_site_name(), passkey_rp_id(), ['none'], true);
}

function passkey_ensure_table(): void
{
    get_db()->exec("CREATE TABLE IF NOT EXISTS passkeys (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT UNSIGNED NOT NULL,
        credential_id VARBINARY(1023) NOT NULL,
        public_key TEXT NOT NULL,
        sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
        name VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_passkey_credential (credential_id),
        KEY idx_passkey_user (user_id),
        CONSTRAINT fk_passkey_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function passkey_decode(mixed $value): string
{
    $binary = is_string($value) ? base64_decode(strtr($value, '-_', '+/'), true) : false;
    if ($binary === false || $binary === '') {
        throw new InvalidArgumentException('Malformed passkey data');
    }
    return $binary;
}

/** Returns the pending challenge once. It cannot be replayed. */
function passkey_take_challenge(string $key, ?string $logAs = null): array
{
    $pending = $_SESSION[$key] ?? null;
    unset($_SESSION[$key]);
    if (!$pending || $pending['expires'] < time()) {
        if ($logAs !== null) {
            // A sign-in with no (or an expired) challenge is either a stale tab or someone calling the endpoint directly.
            insert_login_attempt($logAs, false, 'passkey');
        }
        passkey_respond(['error' => 'The request timed out. Please try again.'], 400);
    }
    return $pending;
}

/** The library only checks that the origin ends with the domain, so also require a dot boundary. */
function passkey_check_origin(string $clientDataJson): void
{
    $data = json_decode($clientDataJson, true);
    $host = strtolower((string) parse_url((string) ($data['origin'] ?? ''), PHP_URL_HOST));
    $rpId = passkey_rp_id();
    if ($host !== $rpId && !str_ends_with($host, '.' . $rpId)) {
        throw new InvalidArgumentException('Unexpected origin');
    }
}

/** The signed-in admin. Exits with an error for anyone else. */
function passkey_require_admin(): array
{
    $user = require_api_user();
    if (($user['role'] ?? '') !== 'admin') {
        passkey_respond(['error' => 'forbidden'], 403);
    }
    return $user;
}

try {
    $action = (string) ($_GET['action'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        passkey_respond(['error' => 'method not allowed'], 405);
    }
    $data = json_decode((string) file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    if (!verify_csrf_token((string) ($data['csrf_token'] ?? ''))) {
        passkey_respond(['error' => 'Your session expired. Reload the page and try again.'], 400);
    }
    passkey_ensure_table();
    $db = get_db();

    if ($action === 'login_options') {
        $server = passkey_server();
        // No credential list (usernameless). User verification (PIN / biometric) is required.
        $args = $server->getGetArgs([], 60, true, true, true, true, true, 'required');
        $_SESSION['passkey_login'] = [
            'challenge' => $server->getChallenge()->getBinaryString(),
            'expires' => time() + PASSKEY_CHALLENGE_SECONDS,
        ];
        passkey_respond(['publicKey' => $args->publicKey]);
    }

    if ($action === 'login_verify') {
        if (login_attempts_exceeded('', 'passkey')) {
            header('Retry-After: 900');
            passkey_respond(['error' => 'Too many failed login attempts. Please wait 15 minutes and try again.'], 429);
        }
        $pending = passkey_take_challenge('passkey_login', '(expired passkey request)');
        $row = null;
        try {
            $stmt = $db->prepare('SELECT p.id AS passkey_id, p.public_key, p.sign_count, u.id, u.email, u.full_name, u.role
                FROM passkeys p JOIN users u ON u.id = p.user_id WHERE p.credential_id = ?');
            $stmt->execute([passkey_decode($data['id'] ?? null)]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') {
                throw new InvalidArgumentException('Unknown passkey');
            }
            if (passkey_decode($data['userHandle'] ?? null) !== (string) $row['id']) {
                throw new InvalidArgumentException('Passkey does not belong to this account');
            }
            $clientData = passkey_decode($data['clientDataJSON'] ?? null);
            passkey_check_origin($clientData);
            $server = passkey_server();
            $server->processGet(
                $clientData,
                passkey_decode($data['authenticatorData'] ?? null),
                passkey_decode($data['signature'] ?? null),
                $row['public_key'],
                $pending['challenge'],
                (int) $row['sign_count'],
                true
            );
        } catch (Throwable $e) {
            // Name the account when the passkey is one we know
            insert_login_attempt($row ? $row['email'] : '(unknown passkey)', false, 'passkey');
            error_log('Passkey sign-in failed: ' . $e->getMessage());
            passkey_respond(['error' => 'That passkey was not accepted. Sign in with your password instead.'], 401);
        }

        $db->prepare('UPDATE passkeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?')
            ->execute([(int) ($server->getSignatureCounter() ?? 0), $row['passkey_id']]);
        insert_login_attempt($row['email'], true, 'passkey');
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int) $row['id'],
            'email' => $row['email'],
            'full_name' => $row['full_name'],
            'role' => $row['role'],
        ];
        create_session_record((int) $row['id']);
        passkey_respond(['ok' => true, 'redirect' => 'admin.php']);
    }

    // Everything below manages the signed-in admin's own passkeys
    $user = passkey_require_admin();
    $userId = (int) $user['id'];

    if ($action === 'list') {
        $stmt = $db->prepare('SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id = ? ORDER BY id');
        $stmt->execute([$userId]);
        $rows = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'created' => format_app_datetime($r['created_at']),
            'last_used' => $r['last_used_at'] ? format_app_datetime($r['last_used_at']) : 'Never',
        ], $stmt->fetchAll());
        passkey_respond(['passkeys' => $rows]);
    }

    if ($action === 'register_options') {
        // Re-check the password so an unattended signed-in browser cannot add a permanent way in
        if (login_attempts_exceeded($user['email'])) {
            passkey_respond(['error' => 'Too many failed attempts. Please wait 15 minutes.'], 429);
        }
        if (!verify_user_credentials($user['email'], (string) ($data['password'] ?? ''))) {
            insert_login_attempt($user['email'], false);
            passkey_respond(['error' => 'Current password is incorrect.'], 403);
        }
        $stmt = $db->prepare('SELECT credential_id FROM passkeys WHERE user_id = ?');
        $stmt->execute([$userId]);
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($existing) >= PASSKEY_MAX_PER_USER) {
            passkey_respond(['error' => 'Passkey limit reached. Remove one first.'], 422);
        }
        $server = passkey_server();
        $args = $server->getCreateArgs((string) $userId, $user['email'], $user['full_name'] ?: $user['email'], 60, 'required', 'required', null, $existing);
        $_SESSION['passkey_register'] = [
            'challenge' => $server->getChallenge()->getBinaryString(),
            'expires' => time() + PASSKEY_CHALLENGE_SECONDS,
            'user_id' => $userId,
        ];
        passkey_respond(['publicKey' => $args->publicKey]);
    }

    if ($action === 'register_verify') {
        $pending = passkey_take_challenge('passkey_register');
        if ($pending['user_id'] !== $userId) {
            passkey_respond(['error' => 'Please try again.'], 400);
        }
        $clientData = passkey_decode($data['clientDataJSON'] ?? null);
        passkey_check_origin($clientData);
        $credential = passkey_server()->processCreate($clientData, passkey_decode($data['attestationObject'] ?? null), $pending['challenge'], true);
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 64) ?: 'Passkey';
        $db->prepare('INSERT INTO passkeys (user_id, credential_id, public_key, sign_count, name) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $credential->credentialId, $credential->credentialPublicKey, (int) $credential->signatureCounter, $name]);
        passkey_respond(['ok' => true]);
    }

    if ($action === 'delete') {
        $db->prepare('DELETE FROM passkeys WHERE id = ? AND user_id = ?')->execute([(int) ($data['id'] ?? 0), $userId]);
        passkey_respond(['ok' => true]);
    }

    passkey_respond(['error' => 'invalid action'], 400);
} catch (Throwable $e) {
    error_log('passkey_api.php: ' . $e->getMessage());
    passkey_respond(['error' => 'Passkey request failed.'], 500);
}
