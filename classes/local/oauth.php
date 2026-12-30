<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * OAuth: addresses, metadata documents and authorization requests.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * OAuth 2.1 server for the MCP address of each course.
 *
 * Follows the authorization part of the MCP specification of 2026-07-28.
 */
class oauth {
    /** @var string the only scope: the content of one course */
    public const SCOPE = 'course';
    /** @var string PATH_INFO of the authorization server metadata, the only discovery path that needs no web server setting */
    public const DISCOVERY = '/.well-known/openid-configuration';
    /** @var string start of the PATH_INFO of the protected resource metadata, followed by the course */
    public const RESOURCE = '/.well-known/oauth-protected-resource/';

    /**
     * Tells whether this site accepts OAuth connections.
     *
     * @return bool
     */
    public static function is_open(): bool {
        global $CFG;
        // Without HTTPS, codes and tokens could be read on the network. Only a local test does without it.
        $safe = is_https() || in_array(parse_url($CFG->wwwroot, PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
        return $safe && get_config('local_iacours', 'enabled') && get_config('local_iacours', 'oauth');
    }

    /**
     * Identifier of the authorization server.
     *
     * @return string
     */
    public static function issuer(): string {
        global $CFG;
        return $CFG->wwwroot . '/local/iacours/oauth.php';
    }

    /**
     * MCP address of a course.
     *
     * @param int $courseid
     * @return string
     */
    public static function resource(int $courseid): string {
        global $CFG;
        return $CFG->wwwroot . '/local/iacours/mcp.php/' . $courseid;
    }

    /**
     * Reads the course in a path such as "/12", or returns null.
     *
     * @param string $path
     * @return int|null
     */
    public static function course_in_path(string $path): ?int {
        return preg_match('~\A/([1-9]\d{0,9})\z~', $path, $m) ? (int)$m[1] : null;
    }

    /**
     * Value of the WWW-Authenticate header, which tells the AI where to ask for access.
     *
     * @param int $courseid
     * @param bool $refused whether a token was sent and refused
     * @return string
     */
    public static function challenge(int $courseid, bool $refused): string {
        return 'Bearer ' . ($refused ? 'error="invalid_token", ' : '')
            . 'resource_metadata="' . self::issuer() . self::RESOURCE . $courseid . '", scope="' . self::SCOPE . '"';
    }

    /**
     * Describes the MCP address of a course (RFC 9728).
     *
     * @param int $courseid
     * @return array
     */
    public static function resource_metadata(int $courseid): array {
        return [
            'resource' => self::resource($courseid),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * Describes the authorization server (RFC 8414, at the address of OpenID Connect Discovery).
     *
     * @return array
     */
    public static function server_metadata(): array {
        global $CFG;
        return [
            'issuer' => self::issuer(),
            'authorization_endpoint' => $CFG->wwwroot . '/local/iacours/authorize.php',
            'token_endpoint' => self::issuer() . '/token',
            'scopes_supported' => [self::SCOPE],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            // Clients refuse a document at this address without these three fields, although no ID token is ever issued.
            'jwks_uri' => self::issuer() . '/jwks',
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
    }

    /**
     * Checks an authorization request, once the client and its return address are known to be good.
     *
     * @param array $params parameters of the request
     * @return string|null OAuth error code, or null if the request is good
     */
    public static function request_error(array $params): ?string {
        if ($params['response_type'] !== 'code') {
            return 'unsupported_response_type';
        }
        $challenge = preg_match('/\A[A-Za-z0-9_-]{43}\z/', $params['code_challenge']);
        if (!$challenge || $params['code_challenge_method'] !== 'S256') {
            return 'invalid_request';
        }
        if (($params['scope'] ?? '') !== '' && $params['scope'] !== self::SCOPE) {
            return 'invalid_scope';
        }
        return self::requested_course($params['resource']) === null ? 'invalid_target' : null;
    }

    /**
     * Course of a "resource" parameter, or null if it is not an MCP address of this site.
     *
     * @param string $resource
     * @return int|null
     */
    public static function requested_course(string $resource): ?int {
        $start = substr(self::resource(0), 0, -2);
        return str_starts_with($resource, $start) ? self::course_in_path(substr($resource, strlen($start))) : null;
    }

    /**
     * Address that takes the teacher back to the AI.
     *
     * @param string $redirecturi return address, already checked
     * @param string $state value the client wants back
     * @param array $answer code or error
     * @return string
     */
    public static function return_url(string $redirecturi, string $state, array $answer): string {
        $answer += ($state === '' ? [] : ['state' => $state]) + ['iss' => self::issuer()];
        return $redirecturi . (str_contains($redirecturi, '?') ? '&' : '?') . http_build_query($answer, '', '&');
    }
}
