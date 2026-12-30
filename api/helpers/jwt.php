<?php
declare(strict_types=1);

/**
 * JWT Helper Functions
 * Simple JWT implementation for password reset tokens
 */

/**
 * Ověří, že je nastavený skutečný tajný klíč. Repozitář je veřejný, zástupné hodnoty zná každý.
 *
 * @throws RuntimeException
 */
function requireJwtSecret(string $secret): string {
    $placeholders = ['your-secret-key-change-this-in-production', 'default-insecure-secret-change-in-production'];
    if (strlen($secret) < 32 || in_array($secret, $placeholders, true)) {
        throw new RuntimeException('JWT_SECRET v .env chybí, je kratší než 32 znaků nebo je zástupný');
    }
    return $secret;
}

/**
 * Generate JWT token
 * 
 * @param array $payload Data to encode in token
 * @param string $secret Secret key for signing
 * @param int $expiresIn Expiration time in seconds (default 1 hour)
 * @return string JWT token
 */
function generateJWT($payload, $secret, $expiresIn = 3600) {
    $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
    
    $payload['iat'] = time();
    $payload['exp'] = time() + $expiresIn;
    $payload = json_encode($payload);
    
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
    
    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $secret, true);
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
}

/**
 * Verify and decode JWT token
 * 
 * @param string $token JWT token to verify
 * @param string $secret Secret key for verification
 * @return array|null Decoded payload or null if invalid
 */
function verifyJWT($token, $secret) {
    $parts = explode('.', $token);
    
    if (count($parts) !== 3) {
        return null;
    }
    
    list($base64UrlHeader, $base64UrlPayload, $base64UrlSignature) = $parts;
    
    // Verify signature
    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $secret, true);
    $base64UrlSignatureCheck = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    // Use hash_equals() for constant-time comparison to prevent timing attacks
    if (!hash_equals($base64UrlSignature, $base64UrlSignatureCheck)) {
        return null;
    }
    
    // Decode payload: restore base64url padding per RFC 7515 before decoding
    $base64Payload = str_replace(['-', '_'], ['+', '/'], $base64UrlPayload);
    $pad = strlen($base64Payload) % 4;
    if ($pad) {
        $base64Payload .= str_repeat('=', 4 - $pad);
    }
    $payload = json_decode(base64_decode($base64Payload), true);
    
    if (!$payload) {
        return null;
    }
    
    // Check expiration
    if (isset($payload['exp']) && $payload['exp'] < time()) {
        return null;
    }
    
    return $payload;
}
