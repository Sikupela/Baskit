<?php
/**
 * Auth middleware — session token validation for basketZA
 */

declare(strict_types=1);

namespace BasketZA\Middleware;

use BasketZA\Api\Response;
use BasketZA\Config\Database;

class Auth
{
    private static ?array $currentUser = null;

    /**
     * Require a valid Bearer token. Exits with 401 on failure.
     */
    public static function require(): array
    {
        $user = self::attempt();
        if ($user === null) {
            Response::unauthorized();
        }
        return $user;
    }

    /**
     * Try to authenticate without hard-failing.
     */
    public static function attempt(): ?array
    {
        if (self::$currentUser !== null) return self::$currentUser;

        $token = self::extractToken();
        if ($token === null) return null;

        $db = Database::getInstance();
        $row = $db->fetchOne(
            "SELECT s.user_id, s.expires_at, u.email, u.name
               FROM sessions s
               JOIN users   u ON u.id = s.user_id
              WHERE s.token = :token
                AND s.expires_at > NOW()",
            [':token' => $token]
        );

        if ($row === null) return null;

        self::$currentUser = $row;
        return $row;
    }

    /**
     * Generate a secure session token, store in DB.
     */
    public static function createSession(string $userId): string
    {
        $token = bin2hex(random_bytes(48)); // 96-char hex token
        $db    = Database::getInstance();

        $db->execute(
            "INSERT INTO sessions (token, user_id, user_agent, ip_address)
             VALUES (:token, :uid, :ua, :ip)",
            [
                ':token' => $token,
                ':uid'   => $userId,
                ':ua'    => $_SERVER['HTTP_USER_AGENT'] ?? '',
                ':ip'    => $_SERVER['REMOTE_ADDR']     ?? '',
            ]
        );

        return $token;
    }

    /**
     * Hash a password.
     */
    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4]);
    }

    /**
     * Verify a password against a hash.
     */
    public static function verifyPassword(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    /**
     * Revoke the current session token.
     */
    public static function revoke(string $token): void
    {
        Database::getInstance()->execute(
            "DELETE FROM sessions WHERE token = :token",
            [':token' => $token]
        );
    }

    private static function extractToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return $m[1];
        }
        return null;
    }
}
