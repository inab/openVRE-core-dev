<?php

namespace OpenVRE;


/**
 * Access token used to call the Airlock API on behalf of the logged user.
 *
 * With an Airlock audience configured (AIRLOCK_OIDC_AUDIENCE), the user's
 * token is exchanged in Keycloak (RFC 8693 token exchange) for one issued to
 * that audience, so Airlock still authenticates the real user. Without it,
 * the user's own token is forwarded.
 */
class AirlockTokenProvider
{
    private const GRANT_TYPE = "urn:ietf:params:oauth:grant-type:token-exchange";
    private const TOKEN_TYPE = "urn:ietf:params:oauth:token-type:access_token";
    private const SESSION_KEY = "airlockToken";
    private const EXPIRY_MARGIN = 30; // seconds


    public static function getToken(): string
    {
        $userToken = self::userToken();
        $audience = (string) ($GLOBALS['airlockOidcAudience'] ?? "");
        if ($audience === "") {
            return $userToken;
        }

        $cached = $_SESSION[self::SESSION_KEY] ?? null;
        if (is_array($cached) && $cached['subject'] === hash('sha256', $userToken) && $cached['expires'] > time()) {
            return $cached['token'];
        }

        $exchanged = self::exchange($userToken, $audience);
        $_SESSION[self::SESSION_KEY] = array(
            "token"   => $exchanged['access_token'],
            "expires" => time() + (int) ($exchanged['expires_in'] ?? 60) - self::EXPIRY_MARGIN,
            "subject" => hash('sha256', $userToken),
        );

        return $exchanged['access_token'];
    }


    /**
     * OIDC principal of the logged user as Airlock derives it from the bearer
     * token, "issuer|subject", read from the user's token claims. Null when
     * the token has no readable issuer and subject.
     */
    public static function principalId(): ?string
    {
        $parts = explode(".", self::userToken());
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = $payload === false ? null : json_decode($payload, true);
        if (empty($claims['iss']) || empty($claims['sub'])) {
            return null;
        }

        return $claims['iss'] . "|" . $claims['sub'];
    }


    /**
     * The user's access token. mod_auth_openidc refreshes the one in the
     * request environment, so it is preferred over the one stored in session.
     */
    private static function userToken(): string
    {
        if (!empty($_SERVER['OIDC_access_token'])) {
            return $_SERVER['OIDC_access_token'];
        }
        if (!empty($_SESSION['userToken']) && is_object($_SESSION['userToken']) && !$_SESSION['userToken']->hasExpired()) {
            return $_SESSION['userToken']->getToken();
        }

        throw new \UnexpectedValueException("No valid user token to authenticate against the Airlock. Please, log in again.");
    }


    private static function exchange(string $subjectToken, string $audience): array
    {
        if (!function_exists("curl_init")) {
            throw new AirlockException("PHP curl extension is required");
        }

        $ch = curl_init((string) $GLOBALS['airlockOidcTokenUrl']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array("Accept: application/json"));
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(array(
            "grant_type"           => self::GRANT_TYPE,
            "client_id"            => $GLOBALS['airlockOidcClientId'],
            "client_secret"        => $GLOBALS['airlockOidcClientSecret'],
            "subject_token"        => $subjectToken,
            "subject_token_type"   => self::TOKEN_TYPE,
            "requested_token_type" => self::TOKEN_TYPE,
            "audience"             => $audience,
        )));

        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = $raw === false ? curl_error($ch) : "";
        curl_close($ch);

        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($code !== 200 || !is_array($json) || empty($json['access_token'])) {
            $detail = $error ?: ($json['error_description'] ?? $json['error'] ?? "HTTP $code");
            throw new AirlockException("Cannot get an Airlock token from Keycloak: $detail", $code);
        }

        return $json;
    }
}
