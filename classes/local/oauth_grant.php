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
 * OAuth connections.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * OAuth connections: one teacher, one course and one AI service.
 *
 * A code or a token is a prefix, the public selector of the connection, and a secret. Only a hash is stored.
 * A genuine replay of a code or refresh token already used means that it was copied: the connection is then deleted.
 * A simple invalid parameter or an unknown secret does not revoke the connection.
 */
class oauth_grant {
    /** @var int lifetime of a code, in seconds */
    private const CODELIFE = 120;
    /** @var int lifetime of an access token, in seconds */
    private const ACCESSLIFE = HOURSECS;

    /**
     * Creates a connection and returns the code that the AI exchanges for tokens.
     *
     * @param int $userid teacher
     * @param int $courseid course
     * @param oauth_client $client AI service
     * @param string $redirecturi return address
     * @param string $challenge PKCE challenge
     * @param int $days lifetime, limited by the site setting
     * @param bool $tracking open the tracking of students by codes
     * @return string
     */
    public static function create(
        int $userid,
        int $courseid,
        oauth_client $client,
        string $redirecturi,
        string $challenge,
        int $days,
        bool $tracking = false
    ): string {
        global $DB;
        if (!oauth_client::is_grant_allowed($client->id, $redirecturi)) {
            throw new \moodle_exception('oauthbadredirect', 'local_iacours');
        }
        $now = time();
        $DB->delete_records_select(
            'local_iacours_oauth',
            'timeexpires < :now OR (accesshash IS NULL AND codeexpires < :codenow)',
            ['now' => $now, 'codenow' => $now]
        );
        $selector = bin2hex(random_bytes(16));
        $code = self::secret('iao_', $selector);
        $DB->insert_record('local_iacours_oauth', (object)[
            'selector' => $selector,
            'userid' => $userid,
            'courseid' => $courseid,
            'clientid' => $client->id,
            'clientname' => $client->name,
            'redirecturi' => $redirecturi,
            'challenge' => $challenge,
            'codehash' => hash('sha256', $code),
            'usedcodehash' => null,
            'refreshhistory' => '[]',
            'codeexpires' => $now + self::CODELIFE,
            'tracking' => (int)($tracking && tracking::is_allowed()),
            'timecreated' => $now,
            'timeexpires' => $now + token::limit_days($days) * DAYSECS,
        ]);
        return $code;
    }

    /**
     * Answers a request to the token address.
     *
     * @param array $params parameters of the request
     * @return array tokens, or "error" and its code
     */
    public static function answer(array $params): array {
        global $DB;
        [$field, $prefix, $column] = match ($params['grant_type'] ?? '') {
            'authorization_code' => ['code', 'iao_', 'codehash'],
            'refresh_token' => ['refresh_token', 'iar_', 'refreshhash'],
            default => [null, null, null],
        };
        if ($field === null) {
            return ['error' => 'unsupported_grant_type'];
        }
        if (isset($params['scope']) && $params['scope'] !== oauth::SCOPE) {
            return ['error' => 'invalid_scope'];
        }
        $value = $params[$field] ?? '';
        $selector = self::selector($prefix, $value);
        if ($selector === null) {
            return ['error' => $value === '' ? 'invalid_request' : 'invalid_grant'];
        }
        // A stranger must not make Moodle create a lock for each invented value.
        if (!$DB->record_exists('local_iacours_oauth', ['selector' => $selector])) {
            return ['error' => 'invalid_grant'];
        }
        // Two requests with the same code must not both succeed.
        $lock = \core\lock\lock_config::get_lock_factory('local_iacours')->get_lock("oauth_$selector", 5);
        if (!$lock) {
            return ['error' => 'invalid_grant'];
        }
        try {
            return self::exchange($selector, $column, $value, $params);
        } finally {
            $lock->release();
        }
    }

    /**
     * Exchanges a code or a refresh token for new tokens. The caller holds the lock of the connection.
     *
     * @param string $selector
     * @param string $column column with the expected hash
     * @param string $value code or refresh token
     * @param array $params parameters of the request
     * @return array tokens, or "error" and its code
     */
    private static function exchange(string $selector, string $column, string $value, array $params): array {
        global $DB;
        $grant = $DB->get_record('local_iacours_oauth', ['selector' => $selector]);
        if (!$grant) {
            return ['error' => 'invalid_grant'];
        }
        $providedhash = hash('sha256', $value);
        $clientmatches = hash_equals($grant->clientid, (string)($params['client_id'] ?? ''));
        $allowed = $grant->timeexpires >= time()
            && oauth_client::is_grant_allowed($grant->clientid, $grant->redirecturi)
            && token::is_teacher_allowed($grant->userid, $grant->courseid);
        // A wrong client or a withdrawn approval must never revoke a grant.
        if (!$clientmatches || !$allowed) {
            return ['error' => 'invalid_grant'];
        }
        $resource = oauth::resource($grant->courseid);
        if (($params['resource'] ?? $resource) !== $resource) {
            return ['error' => 'invalid_target'];
        }
        if ($column === 'codehash') {
            // These parameters are checked before any replay decision, so an
            // invalid request cannot be used to delete a connection.
            $proof = ($params['redirect_uri'] ?? '') === $grant->redirecturi
                && self::is_verifier($params['code_verifier'] ?? '', $grant->challenge);
            if (!$proof) {
                return ['error' => 'invalid_grant'];
            }
        }
        $currentmatches = hash_equals((string)$grant->$column, $providedhash);
        $replay = false;
        $history = [];
        if ($column === 'codehash') {
            $replay = hash_equals((string)$grant->usedcodehash, $providedhash);
        } else {
            $decoded = json_decode($grant->refreshhistory ?? '[]', true);
            $history = is_array($decoded) ? $decoded : [];
            $replay = in_array($providedhash, $history, true);
        }
        if ($replay) {
            $DB->delete_records('local_iacours_oauth', ['id' => $grant->id]);
            return ['error' => 'invalid_grant'];
        }
        if (!$currentmatches || ($column === 'codehash' && $grant->codeexpires < time())) {
            return ['error' => 'invalid_grant'];
        }
        $remaining = $grant->timeexpires - time();
        if ($remaining <= 0) {
            return ['error' => 'invalid_grant'];
        }
        $access = self::secret('iat_', $selector);
        $refresh = self::secret('iar_', $selector);
        $life = min(self::ACCESSLIFE, $remaining);
        $update = [
            'id' => $grant->id,
            'codehash' => null,
            'accesshash' => hash('sha256', $access),
            'accessexpires' => time() + $life,
            'refreshhash' => hash('sha256', $refresh),
        ];
        if ($column === 'codehash') {
            $update['usedcodehash'] = $providedhash;
        } else {
            // Keep hashes of old refresh tokens for replay detection, without
            // allowing this technical history to grow without bound.
            $history[] = (string)$grant->refreshhash;
            $history = array_values(array_unique($history));
            $update['refreshhistory'] = json_encode(array_slice($history, -100), JSON_THROW_ON_ERROR);
        }
        $DB->update_record('local_iacours_oauth', (object)$update);
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $life,
            'refresh_token' => $refresh,
            'scope' => oauth::SCOPE,
        ];
    }

    /**
     * Returns the connection if its access token is valid for this course and its teacher still has the capabilities.
     *
     * @param string $value access token sent by the AI
     * @param int $courseid course of the address that was called
     * @return \stdClass|null
     */
    public static function verify(string $value, int $courseid): ?\stdClass {
        global $DB;
        $selector = self::selector('iat_', $value);
        $grant = $selector === null ? null : $DB->get_record('local_iacours_oauth', ['selector' => $selector]);
        if (
            !$grant
            || !hash_equals((string)$grant->accesshash, hash('sha256', $value))
            || $grant->courseid != $courseid
            || min($grant->accessexpires, $grant->timeexpires) < time()
            || !oauth_client::is_grant_allowed($grant->clientid, $grant->redirecturi)
            || !token::is_teacher_allowed($grant->userid, $grant->courseid)
        ) {
            return null;
        }
        $DB->set_field('local_iacours_oauth', 'lastused', time(), ['id' => $grant->id]);
        return $grant;
    }

    /**
     * Makes a new code or token.
     *
     * @param string $prefix
     * @param string $selector
     * @return string
     */
    private static function secret(string $prefix, string $selector): string {
        return $prefix . $selector . '_' . bin2hex(random_bytes(32));
    }

    /**
     * Reads the selector of a code or token, or returns null if it is malformed.
     *
     * @param string $prefix
     * @param string $value
     * @return string|null
     */
    private static function selector(string $prefix, string $value): ?string {
        return preg_match("/\\A$prefix([0-9a-f]{32})_[0-9a-f]{64}\\z/", $value, $m) ? $m[1] : null;
    }

    /**
     * Checks the PKCE proof: only the program that started the request knows the verifier.
     *
     * @param string $verifier
     * @param string $challenge
     * @return bool
     */
    private static function is_verifier(string $verifier, string $challenge): bool {
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) && hash_equals($challenge, $computed);
    }
}
