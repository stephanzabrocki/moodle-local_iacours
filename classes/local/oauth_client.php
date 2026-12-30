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
     * Only client addresses listed by the administrator are read, and only their approved return addresses are retained:
     * a stranger can neither ask a teacher for access nor make Moodle open an arbitrary address.
     *
     * @param string $id client_id sent by the client
     * @return self|null null if the client is unknown or its document is not valid
     */
    public static function load(string $id): ?self {
        global $CFG;
        if (!self::is_accepted($id) || !preg_match('~\Ahttps://[^/\s#@]+/[^\s#]+\z~', $id)) {
            return null;
        }
        $approved = self::approved_redirect_uris($id);
        if (!$approved) {
            return null;
        }
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $body = '';
        $toolarge = false;
        $response = $curl->get($id, [], [
            'CURLOPT_FOLLOWLOCATION' => 0,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_TIMEOUT' => 8,
            'CURLOPT_MAXFILESIZE_LARGE' => self::MAXSIZE,
            'CURLOPT_WRITEFUNCTION' => function ($handle, string $chunk) use (&$body, &$toolarge): int {
                if (strlen($body) + strlen($chunk) > self::MAXSIZE) {
                    $toolarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        // PHPUnit's curl mock returns the body directly instead of invoking
        // the write callback.
        if (is_string($response) && $response !== '') {
            $body = $response;
        }
        if ($toolarge || $curl->get_errno() || ($curl->get_info()['http_code'] ?? 0) != 200 || strlen($body) > self::MAXSIZE) {
            return null;
        }
        $client = self::parse($id, json_decode($body, true));
        if (!$client) {
            return null;
        }
        // Metadata can propose a new return address, but only an address
        // explicitly approved by the administrator is retained.
        $uris = array_values(array_filter(
            $client->redirecturis,
            fn($uri) => in_array($uri, $approved, true)
        ));
        return $uris ? new self($client->id, $client->name, $uris) : null;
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
     * Tells whether a return address was explicitly approved for a client.
     *
     * @param string $clientid client identifier
     * @param string $uri return address to check
     * @return bool
     */
    public static function is_redirect_accepted(string $clientid, string $uri): bool {
        if (!self::is_accepted($clientid)) {
            return false;
        }
        $approved = self::approved_redirect_uris($clientid);
        if (in_array($uri, $approved, true)) {
            return true;
        }
        // As in accepts(), a loopback application may choose its port when the
        // administrator approved the loopback address without a port.
        $wanted = self::without_port($uri);
        return $wanted !== null && in_array($wanted, array_map([self::class, 'without_port'], $approved), true);
    }

    /**
     * Tells whether an existing grant still has both required approvals.
     *
     * @param string $clientid client identifier
     * @param string $redirecturi return address stored with the grant
     * @return bool
     */
    public static function is_grant_allowed(string $clientid, string $redirecturi): bool {
        return self::is_accepted($clientid) && self::is_redirect_accepted($clientid, $redirecturi);
    }

    /**
     * Reads administrator-approved redirect addresses.
     *
     * Each non-comment line has the form client_id|redirect_uri.
     *
     * @param string $clientid client identifier
     * @return string[] approved addresses
     */
    private static function approved_redirect_uris(string $clientid): array {
        $lines = preg_split('/\R/', (string)get_config('local_iacours', 'oauthredirects'), -1, PREG_SPLIT_NO_EMPTY);
        $approved = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, 2));
            if (count($parts) !== 2 || $parts[0] !== $clientid || !self::valid_redirect_uri($parts[1])) {
                continue;
            }
            $approved[] = $parts[1];
        }
        return array_values(array_unique($approved));
    }

    /**
     * Checks the syntax of a return address.
     *
     * @param string $uri return address
     * @return bool
     */
    private static function valid_redirect_uri(string $uri): bool {
        return (bool)preg_match('~\Ahttps://[^/\s#@]+/[^\s#]*\z~', $uri) || (bool)preg_match(self::LOOPBACK, $uri);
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
        $uris = array_filter($uris, fn($uri) => is_string($uri) && self::valid_redirect_uri($uri));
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
