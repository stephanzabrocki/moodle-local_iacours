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
 * OAuth clients.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * An AI service that asks for access, described by the document published at its client_id address.
 */
class oauth_client {
    /** @var int maximum size of the document, in bytes */
    private const MAXSIZE = 20000;
    /** @var string loopback address: scheme and host, port, rest */
    private const LOOPBACK = '~\A(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d{1,5})?(/[^\s#]*)\z~';

    /**
     * Keeps the description of a client.
     *
     * @param string $id
     * @param string $name
     * @param string[] $redirecturis
     */
    private function __construct(
        /** @var string address of the document */
        public readonly string $id,
        /** @var string name the client gives itself */
        public readonly string $name,
        /** @var string[] allowed return addresses */
        private readonly array $redirecturis
    ) {
    }

    /**
     * Reads the document of a client.
     *
     * Only the addresses listed by the administrator are read: a stranger can neither ask a teacher for access,
     * nor make Moodle open an address.
     *
     * @param string $id client_id sent by the client
     * @return self|null null if the client is unknown or its document is not valid
     */
    public static function load(string $id): ?self {
        global $CFG;
        if (!self::is_accepted($id) || !preg_match('~\Ahttps://[^/\s#@]+/[^\s#]+\z~', $id)) {
            return null;
        }
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $body = $curl->get($id, [], [
            'CURLOPT_FOLLOWLOCATION' => 0, 'CURLOPT_CONNECTTIMEOUT' => 5, 'CURLOPT_TIMEOUT' => 8,
        ]);
        if ($curl->get_errno() || ($curl->get_info()['http_code'] ?? 0) != 200 || strlen($body) > self::MAXSIZE) {
            return null;
        }
        return self::parse($id, json_decode($body, true));
    }

    /**
     * Tells whether the administrator accepts this client.
     *
     * @param string $id client_id
     * @return bool
     */
    public static function is_accepted(string $id): bool {
        $accepted = preg_split('/\s+/', (string)get_config('local_iacours', 'oauthclients'), -1, PREG_SPLIT_NO_EMPTY);
        return in_array($id, $accepted, true);
    }

    /**
     * Checks the document of a client.
     *
     * @param string $id address of the document
     * @param mixed $document decoded document
     * @return self|null
     */
    private static function parse(string $id, mixed $document): ?self {
        if (!is_array($document) || ($document['client_id'] ?? null) !== $id) {
            return null;
        }
        $name = $document['client_name'] ?? null;
        $uris = $document['redirect_uris'] ?? null;
        // This server only knows public clients, protected by PKCE.
        $methods = (array)($document['token_endpoint_auth_methods_supported'] ?? []);
        $methods[] = $document['token_endpoint_auth_method'] ?? 'none';
        if (!is_string($name) || trim($name) === '' || !is_array($uris) || !in_array('none', $methods, true)) {
            return null;
        }
        $uris = array_filter($uris, fn($uri) => is_string($uri)
            && (preg_match('~\Ahttps://[^/\s#@]+/[^\s#]*\z~', $uri) || preg_match(self::LOOPBACK, $uri)));
        return $uris ? new self($id, \core_text::substr(trim($name), 0, 100), array_values($uris)) : null;
    }

    /**
     * Tells whether the client declared this return address.
     *
     * @param string $uri
     * @return bool
     */
    public function accepts(string $uri): bool {
        if (in_array($uri, $this->redirecturis, true)) {
            return true;
        }
        // An application on the teacher's computer listens on a port that changes each time (RFC 8252).
        $wanted = self::without_port($uri);
        return $wanted !== null && in_array($wanted, array_map([self::class, 'without_port'], $this->redirecturis), true);
    }

    /**
     * Tells whether an address points to the teacher's own computer.
     *
     * @param string $uri
     * @return bool
     */
    public static function is_loopback(string $uri): bool {
        return self::without_port($uri) !== null;
    }

    /**
     * Loopback address without its port, or null for any other address.
     *
     * @param string $uri
     * @return string|null
     */
    private static function without_port(string $uri): ?string {
        return preg_match(self::LOOPBACK, $uri, $m) ? $m[1] . $m[2] : null;
    }
}
